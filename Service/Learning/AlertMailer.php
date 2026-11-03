<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Magento\Backend\Model\UrlFactory as BackendUrlFactory;
use Magento\Framework\App\Area;
use Magento\Framework\Escaper;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Model\Config;
use Psr\Log\LoggerInterface;

/**
 * Optional immediate email for newly opened alerts (alerts/email_immediately, off by default).
 *
 * Same sender identity, recipients and transport as the weekly summary (template panth_aivisibility_alert).
 * Throttled per (store, series, type): an alert is not emailed when an alert of the same key was emailed
 * within alerts/email_throttle_hours. All due alerts of one detection run go out in one email; the send time
 * is stored in each alert's details (emailed_at). Real alerts only; never throws.
 */
class AlertMailer
{
    private const ALERTS_ROUTE = 'panth_aivisibility/alert/index';
    private const LOG_PREFIX = '[Panth_AiVisibility] alert email: ';

    /**
     * @param Config $config
     * @param AlertRepository $repository
     * @param AlertText $text
     * @param TransportBuilder $transportBuilder
     * @param StoreManagerInterface $storeManager
     * @param Emulation $emulation
     * @param BackendUrlFactory $backendUrlFactory
     * @param Escaper $escaper
     * @param DateTime $dateTime
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly AlertRepository $repository,
        private readonly AlertText $text,
        private readonly TransportBuilder $transportBuilder,
        private readonly StoreManagerInterface $storeManager,
        private readonly Emulation $emulation,
        private readonly BackendUrlFactory $backendUrlFactory,
        private readonly Escaper $escaper,
        private readonly DateTime $dateTime,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Whether a key emailed at $lastEmailed is still inside the throttle window
     *
     * @param int|null $lastEmailed Unix time of the last email, null = never
     * @param int $now
     * @param int $hours Throttle hours
     * @return bool
     */
    public static function isThrottled(?int $lastEmailed, int $now, int $hours): bool
    {
        return $lastEmailed !== null && $now - $lastEmailed < max(1, $hours) * 3600;
    }

    /**
     * Email newly opened alerts when switched on
     *
     * @param array[] $alerts Opened alert rows (with alert_id; simulated rows are ignored)
     * @return int Alerts included in the email (0 when nothing was sent)
     */
    public function notify(array $alerts): int
    {
        try {
            if ($alerts === [] || !$this->config->alertsEmailImmediately()) {
                return 0;
            }
            $recipients = $this->config->emailRecipients();
            if ($recipients === []) {
                $this->logger->warning(self::LOG_PREFIX . 'switched on but no valid recipient is configured.');
                return 0;
            }
            $now = (int)$this->dateTime->gmtTimestamp();
            $hours = $this->config->alertsEmailThrottleHours();
            $due = [];
            foreach ($alerts as $alert) {
                if (!is_array($alert) || empty($alert['alert_id']) || !empty($alert['is_simulated'])) {
                    continue;
                }
                $last = $this->repository->lastEmailedAt(
                    (int)$alert['store_id'],
                    (string)$alert['series'],
                    (string)$alert['alert_type']
                );
                if (!self::isThrottled($last, $now, $hours)) {
                    $due[] = $alert;
                }
            }
            if ($due === []) {
                return 0;
            }
            if (!$this->deliver($due, $recipients)) {
                return 0;
            }
            $at = gmdate('Y-m-d H:i:s', $now);
            foreach ($due as $alert) {
                $this->repository->markEmailed((int)$alert['alert_id'], $at);
            }
            return count($due);
        } catch (\Throwable $e) {
            $this->logger->warning(self::LOG_PREFIX . 'failed: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Escaped HTML fragment listing the alerts
     *
     * @param array[] $alerts
     * @param string $alertsUrl
     * @return string
     */
    public function html(array $alerts, string $alertsUrl): string
    {
        $items = '';
        foreach ($alerts as $alert) {
            $items .= '<li>' . $this->escaper->escapeHtml($this->storeName((int)($alert['store_id'] ?? 0)))
                . ': ' . $this->escaper->escapeHtml($this->text->describe($alert)) . '</li>';
        }
        $html = '<p>' . $this->escaper->escapeHtml(
            (string)__('These AI crawler or AI visit numbers moved far outside their normal level:')
        ) . '</p><ul>' . $items . '</ul>';
        if ($alertsUrl !== '') {
            $html .= '<p><a href="' . $this->escaper->escapeUrl($alertsUrl) . '">'
                . $this->escaper->escapeHtml((string)__('Open the alerts page')) . '</a></p>';
        }
        return $html . '<p>' . $this->escaper->escapeHtml((string)__(
            'Mark alerts as "Useful" or "Not useful" there: the alerts adapt to your answers.'
        )) . '</p>';
    }

    /**
     * Render and send one email
     *
     * @param array[] $alerts
     * @param string[] $recipients
     * @return bool
     */
    private function deliver(array $alerts, array $recipients): bool
    {
        $storeId = $this->defaultStoreId();
        $site = $this->storeName($storeId);
        $vars = [
            'subject' => (string)__('AI Visibility: %1 new alert(s) for %2', count($alerts), $site),
            'site_name' => $site,
            'alert_html' => $this->html($alerts, $this->alertsUrl()),
        ];
        $emulating = false;
        try {
            $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
            $emulating = true;
            $this->transportBuilder
                ->setTemplateIdentifier(Config::EMAIL_TEMPLATE_ALERT)
                ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
                ->setTemplateVars($vars)
                ->setFromByScope($this->config->emailSender(), $storeId);
            foreach ($recipients as $recipient) {
                $this->transportBuilder->addTo($recipient);
            }
            $this->transportBuilder->getTransport()->sendMessage();
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning(self::LOG_PREFIX . 'send failed: ' . $e->getMessage());
            return false;
        } finally {
            if ($emulating) {
                $this->emulation->stopEnvironmentEmulation();
            }
        }
    }

    /**
     * Admin alerts page URL (no secret key: opened later, after login), '' when it cannot be built
     *
     * @return string
     */
    private function alertsUrl(): string
    {
        try {
            $url = $this->backendUrlFactory->create();
            $url->turnOffSecretKey();
            return (string)$url->getUrl(self::ALERTS_ROUTE);
        } catch (\Throwable $e) {
            $this->logger->warning(self::LOG_PREFIX . 'alerts page link could not be built: ' . $e->getMessage());
            return '';
        }
    }

    /**
     * Default store view (sender identity and template scope)
     *
     * @return int
     */
    private function defaultStoreId(): int
    {
        try {
            $store = $this->storeManager->getDefaultStoreView();
            if ($store !== null) {
                return (int)$store->getId();
            }
        } catch (\Throwable $e) {
            unset($e);
        }
        return Store::DEFAULT_STORE_ID;
    }

    /**
     * Store view name, or "Store view N" when it cannot be loaded
     *
     * @param int $storeId
     * @return string
     */
    private function storeName(int $storeId): string
    {
        try {
            $store = $this->storeManager->getStore($storeId);
            $name = method_exists($store, 'getFrontendName') ? (string)$store->getFrontendName() : '';
            return $name !== '' ? $name : (string)$store->getName();
        } catch (\Throwable $e) {
            return (string)__('Store view %1', $storeId);
        }
    }
}
