<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Block\Adminhtml\Order\View;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ResourceConnection;
use Panth\AiVisibility\Api\SourceClassifierInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\Source\AttributionModel;

/**
 * "AI Attribution" section on the admin order view page.
 *
 * Reads the panth_aiv_order row of the order in the request (order_id); renders nothing
 * when the order has no AI attribution. An order tagged only as probable AI (channel probable_ai) shows the
 * estimate, the visit time and the landing page: it has no credited source and no first / last touch.
 * An order tagged as browser agent (channel webmcp, experimental) shows "Browser agent (WebMCP)" with the first
 * and last tool call time: it is its own channel, never shown as a confirmed AI source.
 */
class Attribution extends Template
{
    public const CHANNEL_PROBABLE = 'probable_ai';
    public const CHANNEL_WEBMCP = 'webmcp';

    private const TABLE = 'panth_aiv_order';

    /**
     * @var array|null|false false = not loaded yet
     */
    private $row = false;

    /**
     * @param Context $context
     * @param ResourceConnection $resource
     * @param SourceClassifierInterface $sourceClassifier
     * @param Config $config
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly ResourceConnection $resource,
        private readonly SourceClassifierInterface $sourceClassifier,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Attribution row of the current order, or null
     *
     * @return array|null
     */
    public function getAttribution(): ?array
    {
        if ($this->row !== false) {
            return $this->row;
        }
        $this->row = null;
        $orderId = (int)$this->getRequest()->getParam('order_id');
        if ($orderId <= 0) {
            return null;
        }
        try {
            $connection = $this->resource->getConnection();
            $select = $connection->select()
                ->from($this->resource->getTableName(self::TABLE))
                ->where('order_id = ?', $orderId)
                ->limit(1);
            $row = $connection->fetchRow($select);
            $this->row = is_array($row) && $row !== [] ? $row : null;
        } catch (\Throwable $e) {
            $this->_logger->warning('[Panth_AiVisibility] Order attribution not loaded: ' . $e->getMessage());
        }
        return $this->row;
    }

    /**
     * Display name of a source code
     *
     * @param string|null $code
     * @return string
     */
    public function getSourceName(?string $code): string
    {
        $code = trim((string)$code);
        if ($code === '') {
            return '';
        }
        try {
            $name = trim($this->sourceClassifier->nameFor($code));
        } catch (\Throwable $e) {
            return $code;
        }
        return $name !== '' ? $name : $code;
    }

    /**
     * Whether the last touch gets the credit (general/attribution_model)
     *
     * @return bool
     */
    public function isLastTouchModel(): bool
    {
        return $this->config->attributionModel() === AttributionModel::LAST;
    }

    /**
     * Whether the order only carries a probable AI tag (channel probable_ai): an estimate, never a credited source
     *
     * @return bool
     */
    public function isProbable(): bool
    {
        $row = $this->getAttribution();
        return $row !== null && (string)($row['channel'] ?? '') === self::CHANNEL_PROBABLE;
    }

    /**
     * Whether the order carries a browser agent tag (channel webmcp): its own channel, never a credited AI source
     *
     * @return bool
     */
    public function isWebmcp(): bool
    {
        $row = $this->getAttribution();
        return $row !== null && (string)($row['channel'] ?? '') === self::CHANNEL_WEBMCP;
    }

    /**
     * Source code credited by the configured attribution model ('' for a probable AI or browser agent tag,
     * which credit nothing)
     *
     * @return string
     */
    public function getCreditedSource(): string
    {
        $row = $this->getAttribution();
        if ($row === null || $this->isProbable() || $this->isWebmcp()) {
            return '';
        }
        return (string)($this->isLastTouchModel() ? $row['last_source'] ?? '' : $row['first_source'] ?? '');
    }

    /**
     * Human label of the attribution channel
     *
     * @param string|null $channel
     * @param mixed $probability Stored probability (0-1) of a probable AI tag
     * @return string
     */
    public function getChannelLabel(?string $channel, $probability = null): string
    {
        if ($channel === self::CHANNEL_PROBABLE) {
            return is_numeric($probability)
                ? (string)__('Probable AI (estimated, %1%)', (int)round((float)$probability * 100))
                : (string)__('Probable AI (estimated)');
        }
        $labels = [
            'referral' => __('AI assistant referral'),
            self::CHANNEL_WEBMCP => __('Browser agent (WebMCP)'),
            'agent_checkout' => __('Agent checkout'),
        ];
        $channel = (string)$channel;
        return isset($labels[$channel]) ? (string)$labels[$channel] : $channel;
    }

    /**
     * Format a stored UTC datetime in the admin locale and the configured timezone
     *
     * @param string|null $utc
     * @return string
     */
    public function formatUtc(?string $utc): string
    {
        $utc = trim((string)$utc);
        if ($utc === '' || str_starts_with($utc, '0000-00-00')) {
            return '';
        }
        try {
            $date = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
            return (string)$this->_localeDate->formatDateTime(
                $date,
                \IntlDateFormatter::MEDIUM,
                \IntlDateFormatter::SHORT
            );
        } catch (\Throwable $e) {
            return $utc;
        }
    }

    /**
     * Render nothing when the order has no AI attribution
     *
     * @return string
     */
    protected function _toHtml()
    {
        if ($this->getAttribution() === null) {
            return '';
        }
        return parent::_toHtml();
    }
}
