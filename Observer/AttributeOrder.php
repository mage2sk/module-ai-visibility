<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Observer;

use Magento\Framework\App\Area;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Panth\AiVisibility\Api\AttributionCookieInterface;
use Panth\AiVisibility\Model\Attribution;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Agent\AgentCookie;
use Panth\AiVisibility\Service\Learning\ProbableCookie;
use Psr\Log\LoggerInterface;

/**
 * Copies the signed AI attribution cookie onto newly placed orders.
 *
 * Precedence: a valid confirmed attribution is stored as channel "referral" and always wins. Without one,
 * a valid signed browser agent cookie (WebMCP shop tools used, experimental) is stored as channel "webmcp"
 * with the source code "webmcp" and no probability, as long as WebMCP and its call tracking are switched
 * on. Only when neither applies, a signed probable AI cookie (hidden traffic model) at or above the
 * probable threshold is stored as channel "probable_ai" with its probability and the neutral source code
 * "probable_ai".
 *
 * Listens to sales_model_service_quote_submit_success (one-page checkout; dispatched inside the
 * try block of QuoteManagement::submitQuote(), so an exception escaping from here would undo the
 * checkout) and to checkout_submit_all_after, which multishipping checkout dispatches with all
 * its orders under "orders". The one-page checkout also dispatches checkout_submit_all_after
 * (with a single "order"); that call is skipped because the order was handled already, and the
 * INSERT IGNORE keeps a second row out in any case. Every failure is caught and logged at warning level.
 */
class AttributeOrder implements ObserverInterface
{
    public const TABLE = 'panth_aiv_order';
    public const CHANNEL_REFERRAL = 'referral';
    public const CHANNEL_PROBABLE = 'probable_ai';
    public const SOURCE_PROBABLE = 'probable_ai';

    /**
     * Browser agent orders (1.3, experimental): the shopper's browser agent used the WebMCP shop tools
     * (signed agent cookie) and there is no confirmed AI referral. Its own channel: never mixed into
     * referral or probable AI figures.
     */
    public const CHANNEL_WEBMCP = 'webmcp';
    public const SOURCE_WEBMCP = 'webmcp';
    public const EVENT_SUBMIT_ALL_AFTER = 'checkout_submit_all_after';

    private const SOURCE_MAX = 64;
    private const PATH_MAX = 512;

    /**
     * @param AttributionCookieInterface $attributionCookie
     * @param ResourceConnection $resource
     * @param State $appState
     * @param Config $config
     * @param LoggerInterface $logger
     * @param ProbableCookie $probableCookie
     * @param AgentCookie $agentCookie
     */
    public function __construct(
        private readonly AttributionCookieInterface $attributionCookie,
        private readonly ResourceConnection $resource,
        private readonly State $appState,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
        private readonly ProbableCookie $probableCookie,
        private readonly AgentCookie $agentCookie
    ) {
    }

    /**
     * Record the AI attribution of the order placed by the current visitor
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        try {
            if ($this->isAdminArea()) {
                return;
            }
            $orders = $this->orders($observer);
            if ($orders === []) {
                return;
            }
            $tag = null;
            foreach ($orders as $order) {
                $orderId = (int)$order->getEntityId();
                if ($orderId <= 0 || !$this->config->isEnabled((int)$order->getStoreId())) {
                    continue;
                }
                if ($tag === null) {
                    $tag = $this->resolveTag();
                    if ($tag === false) {
                        return;
                    }
                }
                try {
                    if ($tag instanceof Attribution) {
                        $this->insert($orderId, $tag);
                    } elseif (isset($tag['agent'])) {
                        $this->insertWebmcp($orderId, $tag);
                    } else {
                        $this->insertProbable($orderId, $tag);
                    }
                } catch (\Throwable $e) {
                    $this->logger->warning(
                        '[Panth_AiVisibility] Order attribution skipped for order ' . $orderId . ': ' . $e->getMessage()
                    );
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] Order attribution skipped: ' . $e->getMessage());
        }
    }

    /**
     * Confirmed attribution of the visitor, else a browser agent tag, else a probable AI tag at or above the
     * threshold, else false
     *
     * @return Attribution|array|false
     */
    private function resolveTag()
    {
        $attribution = $this->attributionCookie->read();
        if ($attribution !== null && !$this->isExpired($attribution)) {
            return $attribution;
        }
        $agent = $this->agentTag();
        if ($agent !== null) {
            return $agent;
        }
        if (!$this->config->hiddenEnabled()) {
            return false;
        }
        $probable = $this->probableCookie->read();
        if ($probable === null || $probable['probability'] * 100 < $this->config->hiddenProbableThreshold()) {
            return false;
        }
        return $probable;
    }

    /**
     * Browser agent tag (first and last tool call) when WebMCP and its tracking are on and the agent cookie is valid
     *
     * @return array|null array{agent: true, first_at: int, last_at: int}
     */
    private function agentTag(): ?array
    {
        if (!$this->config->webmcpEnabled() || !$this->config->webmcpTrackCalls()) {
            return null;
        }
        try {
            $agent = $this->agentCookie->read();
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] Agent cookie not read: ' . $e->getMessage());
            return null;
        }
        if ($agent === null) {
            return null;
        }
        $firstAt = max(0, (int)($agent['first_at'] ?? 0));
        $lastAt = max(0, (int)($agent['last_at'] ?? 0));
        return ['agent' => true, 'first_at' => $firstAt > 0 ? $firstAt : $lastAt, 'last_at' => max($lastAt, $firstAt)];
    }

    /**
     * Orders carried by the event: "orders" (multishipping) or "order" (one-page checkout)
     *
     * @param Observer $observer
     * @return OrderInterface[]
     */
    private function orders(Observer $observer): array
    {
        $event = $observer->getEvent();
        $orders = $event->getData('orders');
        if (is_array($orders)) {
            return array_values(array_filter($orders, static fn ($order): bool => $order instanceof OrderInterface));
        }
        if ($event->getName() === self::EVENT_SUBMIT_ALL_AFTER) {
            // One-page checkout: already attributed on sales_model_service_quote_submit_success.
            return [];
        }
        $order = $event->getData('order');
        return $order instanceof OrderInterface ? [$order] : [];
    }

    /**
     * Whether the order is being placed from the admin panel (no shopper cookie there)
     *
     * @return bool
     */
    private function isAdminArea(): bool
    {
        try {
            return $this->appState->getAreaCode() === Area::AREA_ADMINHTML;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Defensive window check on top of the cookie service: the last touch must lie within the window
     *
     * @param Attribution $attribution
     * @return bool
     */
    private function isExpired(Attribution $attribution): bool
    {
        $lastAt = max($attribution->lastAt, $attribution->firstAt);
        if ($lastAt <= 0) {
            return false;
        }
        return $lastAt < time() - $this->config->attributionWindowDays() * 86400;
    }

    /**
     * INSERT IGNORE one attribution row; an existing row for the order is kept
     *
     * @param int $orderId
     * @param Attribution $attribution
     * @return void
     */
    private function insert(int $orderId, Attribution $attribution): void
    {
        $first = $this->cut($attribution->firstSource, self::SOURCE_MAX);
        $last = $this->cut($attribution->lastSource, self::SOURCE_MAX);
        if ($first === '' && $last === '') {
            return;
        }
        if ($first === '') {
            $first = $last;
        } elseif ($last === '') {
            $last = $first;
        }
        $firstAt = $attribution->firstAt > 0 ? $attribution->firstAt : $attribution->lastAt;
        $lastAt = $attribution->lastAt > 0 ? $attribution->lastAt : $firstAt;
        $now = time();
        if ($firstAt > 0 && $lastAt > 0 && $firstAt < $now - $this->config->attributionWindowDays() * 86400) {
            // First touch older than the attribution window: credit the last touch only.
            $first = $last;
            $firstAt = $lastAt;
        }
        $landing = $this->cut($attribution->landingPath, self::PATH_MAX);

        $row = [
            'order_id' => $orderId,
            'channel' => self::CHANNEL_REFERRAL,
            'first_source' => $first,
            'first_at' => gmdate('Y-m-d H:i:s', $firstAt > 0 ? $firstAt : $now),
            'last_source' => $last,
            'last_at' => gmdate('Y-m-d H:i:s', $lastAt > 0 ? $lastAt : $now),
            'landing_path' => $landing !== '' ? $landing : null,
            'created_at' => gmdate('Y-m-d H:i:s', $now),
            'is_simulated' => 0,
        ];
        $this->write($row);
    }

    /**
     * INSERT IGNORE one probable AI row (channel probable_ai, never a confirmed source)
     *
     * @param int $orderId
     * @param array $probable array{probability: float, at: int, landing_path: string}
     * @return void
     */
    private function insertProbable(int $orderId, array $probable): void
    {
        $now = time();
        $at = gmdate('Y-m-d H:i:s', $probable['at'] > 0 ? $probable['at'] : $now);
        $landing = $this->cut($probable['landing_path'], self::PATH_MAX);
        $this->write([
            'order_id' => $orderId,
            'channel' => self::CHANNEL_PROBABLE,
            'first_source' => self::SOURCE_PROBABLE,
            'first_at' => $at,
            'last_source' => self::SOURCE_PROBABLE,
            'last_at' => $at,
            'landing_path' => $landing !== '' ? $landing : null,
            'probability' => round(max(0.0, min(1.0, $probable['probability'])), 4),
            'created_at' => gmdate('Y-m-d H:i:s', $now),
            'is_simulated' => 0,
        ]);
    }

    /**
     * INSERT IGNORE one browser agent row (channel webmcp, source webmcp, no landing page, no probability)
     *
     * @param int $orderId
     * @param array $agent array{agent: true, first_at: int, last_at: int}
     * @return void
     */
    private function insertWebmcp(int $orderId, array $agent): void
    {
        $now = time();
        $firstAt = $agent['first_at'] > 0 ? $agent['first_at'] : $now;
        $lastAt = $agent['last_at'] > 0 ? $agent['last_at'] : $firstAt;
        $this->write([
            'order_id' => $orderId,
            'channel' => self::CHANNEL_WEBMCP,
            'first_source' => self::SOURCE_WEBMCP,
            'first_at' => gmdate('Y-m-d H:i:s', $firstAt),
            'last_source' => self::SOURCE_WEBMCP,
            'last_at' => gmdate('Y-m-d H:i:s', $lastAt),
            'landing_path' => null,
            'probability' => null,
            'created_at' => gmdate('Y-m-d H:i:s', $now),
            'is_simulated' => 0,
        ]);
    }

    /**
     * INSERT IGNORE a row; an existing row for the order is kept
     *
     * @param array $row
     * @return void
     */
    private function write(array $row): void
    {
        $connection = $this->resource->getConnection();
        $columns = array_map([$connection, 'quoteIdentifier'], array_keys($row));
        $sql = sprintf(
            'INSERT IGNORE INTO %s (%s) VALUES (%s)',
            $connection->quoteIdentifier($this->resource->getTableName(self::TABLE)),
            implode(', ', $columns),
            implode(', ', array_fill(0, count($row), '?'))
        );
        $connection->query($sql, array_values($row));
    }

    /**
     * Trim and cut a value to a column length
     *
     * @param string $value
     * @param int $length
     * @return string
     */
    private function cut(string $value, int $length): string
    {
        return trim(mb_substr(trim($value), 0, $length));
    }
}
