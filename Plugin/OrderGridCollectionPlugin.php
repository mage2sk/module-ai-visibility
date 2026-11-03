<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Plugin;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\View\Element\UiComponent\DataProvider\CollectionFactory;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\Source\AttributionModel;
use Psr\Log\LoggerInterface;

/**
 * Adds the ai_source and probable_ai fields to the admin order grid collection.
 *
 * LEFT JOINs panth_aiv_order twice (1:1 on order_id, so the row count never changes) under module-specific
 * aliases: confirmed attribution rows (channel other than probable_ai) give ai_source, the first or last
 * touch column depending on general/attribution_model; probable-AI rows (channel probable_ai) give
 * probable_ai = their probability (0-1). The two never mix: a probable order has no AI source and a
 * confirmed order has no probability. Browser agent rows (channel webmcp, experimental) are stored with the
 * source code "webmcp" in both touch columns, so they reach ai_source as "webmcp", which the column and the
 * filter (AiSourceOptions::WEBMCP_VALUE) show as "Browser agent (WebMCP)"; they never get a probability.
 * The probable_ai filter (a range) compares whole percent (0-100), the
 * unit the grid cell shows. Simulated attribution rows are not joined. Every other data source
 * is returned untouched.
 */
class OrderGridCollectionPlugin
{
    public const REQUEST_NAME = 'sales_order_grid_data_source';
    public const FIELD = 'ai_source';
    public const ALIAS = 'panth_aiv_ord';
    public const PROBABLE_FIELD = 'probable_ai';
    public const PROBABLE_ALIAS = 'panth_aiv_prob';
    public const CHANNEL_PROBABLE = 'probable_ai';

    private const TABLE = 'panth_aiv_order';

    /**
     * Whether panth_aiv_order exists (checked once per request)
     *
     * @var bool|null
     */
    private ?bool $tableExists = null;

    /**
     * @param ResourceConnection $resource
     * @param Config $config
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Join the AI attribution onto the sales order grid collection
     *
     * @param CollectionFactory $subject
     * @param mixed $result
     * @param mixed $requestName
     * @return mixed
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterGetReport(CollectionFactory $subject, $result, $requestName)
    {
        if ($requestName !== self::REQUEST_NAME || !$result instanceof AbstractDb) {
            return $result;
        }
        try {
            $select = $result->getSelect();
            if (isset($select->getPart(Select::FROM)[self::ALIAS]) || !$this->tableExists()) {
                return $result;
            }
            $table = $this->resource->getTableName(self::TABLE);
            $channel = $this->resource->getConnection()->quote(self::CHANNEL_PROBABLE);
            $column = self::ALIAS . '.' . $this->sourceColumn();
            $select->joinLeft(
                [self::ALIAS => $table],
                self::ALIAS . '.order_id = main_table.entity_id AND ' . self::ALIAS . '.is_simulated = 0'
                . ' AND ' . self::ALIAS . '.channel <> ' . $channel,
                [self::FIELD => $column]
            );
            $result->addFilterToMap(self::FIELD, $column);
            if (!isset($select->getPart(Select::FROM)[self::PROBABLE_ALIAS])) {
                $probability = self::PROBABLE_ALIAS . '.probability';
                $select->joinLeft(
                    [self::PROBABLE_ALIAS => $table],
                    self::PROBABLE_ALIAS . '.order_id = main_table.entity_id AND '
                    . self::PROBABLE_ALIAS . '.is_simulated = 0 AND ' . self::PROBABLE_ALIAS . '.channel = ' . $channel,
                    [self::PROBABLE_FIELD => $probability]
                );
                $result->addFilterToMap(self::PROBABLE_FIELD, self::probablePercent());
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] Order grid AI source join skipped: ' . $e->getMessage());
        }
        return $result;
    }

    /**
     * Filter expression of the probable_ai column: the probability in whole percent
     *
     * @return Expression
     */
    public static function probablePercent(): Expression
    {
        return new Expression('ROUND(' . self::PROBABLE_ALIAS . '.probability * 100)');
    }

    /**
     * Whether the attribution table exists (the grid must keep working when it does not, e.g. mid-upgrade)
     *
     * @return bool
     */
    private function tableExists(): bool
    {
        if ($this->tableExists === null) {
            try {
                $this->tableExists = $this->resource->getConnection()->isTableExists(
                    $this->resource->getTableName(self::TABLE)
                );
            } catch (\Throwable $e) {
                $this->tableExists = false;
            }
        }
        return $this->tableExists;
    }

    /**
     * Attribution column credited by the configured model
     *
     * @return string
     */
    private function sourceColumn(): string
    {
        return $this->config->attributionModel() === AttributionModel::LAST ? 'last_source' : 'first_source';
    }
}
