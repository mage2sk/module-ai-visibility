<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Readiness;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Service\Recommendation\Rule\Support\StockStatusLookup;
use Panth\AiVisibility\Service\Rollup;

/**
 * Set-based catalogue reads of the readiness features for bounded product lists (IN lists of at most
 * CHUNK IDs, every query bound): which products are enabled and visible in a store view, EAV values with
 * store-over-default fallback, indexed prices, stock, approved reviews, URL paths and bot response times.
 *
 * Works with entity_id (Open Source) and row_id (staging) attribute links. Store view 0 reads default
 * values and skips the website filter.
 */
class CatalogScope
{
    public const CHUNK = 500;

    private const ENTITY_TYPE = 'catalog_product';
    private const ENTITY_TABLE = 'catalog_product_entity';
    private const WEBSITE_TABLE = 'catalog_product_website';
    private const PRICE_INDEX_TABLE = 'catalog_product_index_price';
    private const STOCK_TABLE = 'cataloginventory_stock_status';
    private const REVIEW_TABLE = 'review';
    private const REVIEW_STORE_TABLE = 'review_store';
    private const REVIEW_ENTITY_TABLE = 'review_entity';
    private const REVIEW_ENTITY_PRODUCT = 'product';
    private const REVIEW_APPROVED = 1;
    private const STATUS_ENABLED = 1;
    private const VISIBLE = [2, 3, 4];
    private const NOT_LOGGED_IN = 0;
    private const VALUE_TYPES = ['int', 'varchar', 'text', 'decimal', 'datetime'];

    /**
     * @var array<string, array{id: int, type: string}|null>
     */
    private array $attributes = [];

    /**
     * @var string|null
     */
    private ?string $linkField = null;

    /**
     * @param ResourceConnection $resource
     * @param StoreManagerInterface $storeManager
     * @param StockStatusLookup $stock
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $storeManager,
        private readonly StockStatusLookup $stock
    ) {
    }

    /**
     * First $limit enabled, visible products of the store view's website, lowest ID first
     *
     * @param int $storeId
     * @param int $limit
     * @return int[]
     */
    public function eligibleIds(int $storeId, int $limit): array
    {
        $bind = [];
        $sql = $this->eligibleSql($storeId, $bind);
        if ($sql === null || $limit < 1) {
            return [];
        }
        return array_map(
            'intval',
            $this->connection()->fetchCol($sql . ' ORDER BY e.entity_id ASC LIMIT ' . (int)$limit, $bind)
        );
    }

    /**
     * The products of the list that are enabled and visible in the store view, with their updated_at
     *
     * @param int $storeId
     * @param int[] $ids At most CHUNK IDs
     * @return array<int, string> product id => updated_at (UTC), lowest ID first
     */
    public function filterEligible(int $storeId, array $ids): array
    {
        $ids = self::cleanIds($ids);
        $bind = [];
        $sql = $ids === [] ? null : $this->eligibleSql($storeId, $bind, true);
        if ($sql === null) {
            return [];
        }
        $sql .= ' AND e.entity_id IN (' . self::placeholders(count($ids)) . ') ORDER BY e.entity_id ASC';
        $result = [];
        foreach ($this->connection()->fetchPairs($sql, array_merge($bind, $ids)) as $id => $updated) {
            $result[(int)$id] = (string)$updated;
        }
        return $result;
    }

    /**
     * Whether a product attribute exists
     *
     * @param string $code
     * @return bool
     */
    public function hasAttribute(string $code): bool
    {
        return $this->attribute($code) !== null;
    }

    /**
     * Non-empty values of a product attribute (store value over default)
     *
     * @param string $code
     * @param int $storeId
     * @param int[] $ids At most CHUNK IDs
     * @return array<int, string> Products without a value are left out
     */
    public function attributeValues(string $code, int $storeId, array $ids): array
    {
        $ids = self::cleanIds($ids);
        $attribute = $this->attribute($code);
        if ($ids === [] || $attribute === null) {
            return [];
        }
        $link = $this->linkField();
        $table = $this->table(self::ENTITY_TABLE . '_' . $attribute['type']);
        $bind = [$attribute['id']];
        $sql = 'SELECT e.entity_id, d.value AS default_value'
            . ($storeId > 0 ? ', s.value AS store_value' : ', NULL AS store_value')
            . ' FROM ' . $this->table(self::ENTITY_TABLE) . ' AS e'
            . ' LEFT JOIN ' . $table . ' AS d ON d.' . $link . ' = e.' . $link
            . ' AND d.attribute_id = ? AND d.store_id = 0';
        if ($storeId > 0) {
            $sql .= ' LEFT JOIN ' . $table . ' AS s ON s.' . $link . ' = e.' . $link
                . ' AND s.attribute_id = ? AND s.store_id = ?';
            array_push($bind, $attribute['id'], $storeId);
        }
        $sql .= ' WHERE e.entity_id IN (' . self::placeholders(count($ids)) . ')';
        $result = [];
        foreach ($this->connection()->fetchAll($sql, array_merge($bind, $ids)) as $row) {
            $value = $row['store_value'] ?? null;
            if ($value === null) {
                $value = $row['default_value'] ?? null;
            }
            $value = is_scalar($value) ? trim((string)$value) : '';
            if ($value !== '') {
                $result[(int)$row['entity_id']] = $value;
            }
        }
        return $result;
    }

    /**
     * Products with a positive price: indexed minimal price (not logged in) or the price attribute
     *
     * @param int $storeId
     * @param int[] $ids At most CHUNK IDs
     * @return array<int, true>
     */
    public function priced(int $storeId, array $ids): array
    {
        $ids = self::cleanIds($ids);
        if ($ids === []) {
            return [];
        }
        $result = [];
        foreach ($this->attributeValues('price', 0, $ids) as $id => $price) {
            if ((float)$price > 0.0) {
                $result[$id] = true;
            }
        }
        $connection = $this->connection();
        if ($storeId > 0 && $connection->isTableExists($this->resource->getTableName(self::PRICE_INDEX_TABLE))) {
            $sql = 'SELECT DISTINCT p.entity_id FROM ' . $this->table(self::PRICE_INDEX_TABLE) . ' AS p'
                . ' WHERE p.website_id = ? AND p.customer_group_id = ? AND p.min_price > 0'
                . ' AND p.entity_id IN (' . self::placeholders(count($ids)) . ')';
            $bind = array_merge([$this->websiteId($storeId), self::NOT_LOGGED_IN], $ids);
            foreach ($connection->fetchCol($sql, $bind) as $id) {
                $result[(int)$id] = true;
            }
        }
        return $result;
    }

    /**
     * Products that are in stock (salable) for the store view, same stock source as the recommendation rules
     *
     * @param int $storeId
     * @param int[] $ids At most CHUNK IDs
     * @return array<int, true>
     */
    public function inStock(int $storeId, array $ids): array
    {
        $ids = self::cleanIds($ids);
        if ($ids === []) {
            return [];
        }
        $sql = 'SELECT e.entity_id FROM ' . $this->table(self::ENTITY_TABLE) . ' AS e'
            . ' WHERE e.entity_id IN (' . self::placeholders(count($ids)) . ')'
            . ' AND ' . $this->stock->inStockCondition($storeId, 'e');
        return array_fill_keys(array_map('intval', $this->connection()->fetchCol($sql, $ids)), true);
    }

    /**
     * Products with a known stock status (in or out of stock) for the store view
     *
     * @param int $storeId
     * @param int[] $ids At most CHUNK IDs
     * @return array<int, true>
     */
    public function stockKnown(int $storeId, array $ids): array
    {
        $ids = self::cleanIds($ids);
        if ($ids === []) {
            return [];
        }
        $mode = $this->stock->mode($storeId);
        if ($mode['mode'] === StockStatusLookup::MODE_MSI) {
            $sql = 'SELECT DISTINCT e.entity_id FROM ' . $this->table(self::ENTITY_TABLE) . ' AS e'
                . ' INNER JOIN ' . $this->table('inventory_stock_' . (int)$mode['stock_id']) . ' AS i ON i.sku = e.sku'
                . ' WHERE e.entity_id IN (' . self::placeholders(count($ids)) . ')';
            $bind = $ids;
        } else {
            $sql = 'SELECT DISTINCT s.product_id FROM ' . $this->table(self::STOCK_TABLE) . ' AS s'
                . ' WHERE s.website_id IN (?, ?) AND s.product_id IN (' . self::placeholders(count($ids)) . ')';
            $bind = array_merge([0, (int)$mode['website_id']], $ids);
        }
        return array_fill_keys(array_map('intval', $this->connection()->fetchCol($sql, $bind)), true);
    }

    /**
     * Approved reviews per product shown in the store view (every store view for store 0)
     *
     * @param int $storeId
     * @param int[] $ids At most CHUNK IDs
     * @return array<int, int> Products without reviews are left out
     */
    public function reviewCounts(int $storeId, array $ids): array
    {
        $ids = self::cleanIds($ids);
        $connection = $this->connection();
        if ($ids === [] || !$connection->isTableExists($this->resource->getTableName(self::REVIEW_TABLE))) {
            return [];
        }
        $bind = [self::REVIEW_ENTITY_PRODUCT];
        $sql = 'SELECT r.entity_pk_value, COUNT(DISTINCT r.review_id)'
            . ' FROM ' . $this->table(self::REVIEW_TABLE) . ' AS r'
            . ' INNER JOIN ' . $this->table(self::REVIEW_ENTITY_TABLE) . ' AS re ON re.entity_id = r.entity_id'
            . ' AND re.entity_code = ?';
        if ($storeId > 0) {
            $sql .= ' INNER JOIN ' . $this->table(self::REVIEW_STORE_TABLE) . ' AS rs ON rs.review_id = r.review_id'
                . ' AND rs.store_id = ?';
            $bind[] = $storeId;
        }
        $bind[] = self::REVIEW_APPROVED;
        $sql .= ' WHERE r.status_id = ? AND r.entity_pk_value IN (' . self::placeholders(count($ids)) . ')'
            . ' GROUP BY r.entity_pk_value';
        $result = [];
        foreach ($connection->fetchPairs($sql, array_merge($bind, $ids)) as $id => $count) {
            $result[(int)$id] = (int)$count;
        }
        return $result;
    }

    /**
     * URL path of each product in the store view: the rewrite without category path, else the shortest
     *
     * @param int $storeId
     * @param int[] $ids At most CHUNK IDs
     * @return array<int, string> Products without a URL rewrite are left out
     */
    public function productPaths(int $storeId, array $ids): array
    {
        $ids = self::cleanIds($ids);
        if ($ids === [] || $storeId <= 0) {
            return [];
        }
        $sql = 'SELECT u.entity_id, u.request_path, u.metadata'
            . ' FROM ' . $this->table(Rollup::URL_REWRITE_TABLE) . ' AS u'
            . ' WHERE u.entity_type = ? AND u.redirect_type = 0 AND u.store_id = ?'
            . ' AND u.entity_id IN (' . self::placeholders(count($ids)) . ')';
        $best = [];
        foreach ($this->connection()->fetchAll($sql, array_merge([Rollup::TYPE_PRODUCT, $storeId], $ids)) as $row) {
            $id = (int)$row['entity_id'];
            $path = (string)$row['request_path'];
            $rank = [($row['metadata'] ?? null) === null ? 0 : 1, strlen($path), $path];
            if (!isset($best[$id]) || $rank < $best[$id]) {
                $best[$id] = $rank;
            }
        }
        return array_map(static fn (array $rank): string => $rank[2], $best);
    }

    /**
     * Mean bot response time per product page since $sinceDay (real rows of panth_aiv_path_daily)
     *
     * @param int $storeId
     * @param int[] $ids At most CHUNK IDs
     * @param string $sinceDay 'Y-m-d'
     * @return array<int, float> ms; products without timed hits are left out
     */
    public function botMs(int $storeId, array $ids, string $sinceDay): array
    {
        $ids = self::cleanIds($ids);
        if ($ids === []) {
            return [];
        }
        $bind = [Rollup::TYPE_PRODUCT, $sinceDay];
        $sql = 'SELECT p.entity_id, SUM(p.total_ms) AS total_ms, SUM(p.timed_hits) AS timed'
            . ' FROM ' . $this->table(Rollup::PATH_DAILY_TABLE) . ' AS p'
            . ' WHERE p.entity_type = ? AND p.day >= ? AND p.is_simulated = 0';
        if ($storeId > 0) {
            $sql .= ' AND p.store_id = ?';
            $bind[] = $storeId;
        }
        $sql .= ' AND p.entity_id IN (' . self::placeholders(count($ids)) . ') GROUP BY p.entity_id';
        $result = [];
        foreach ($this->connection()->fetchAll($sql, array_merge($bind, $ids)) as $row) {
            $timed = (int)$row['timed'];
            if ($timed > 0) {
                $result[(int)$row['entity_id']] = (float)$row['total_ms'] / $timed;
            }
        }
        return $result;
    }

    /**
     * Bound "?, ?, ..." list
     *
     * @param int $count
     * @return string
     */
    public static function placeholders(int $count): string
    {
        return implode(', ', array_fill(0, max(1, $count), '?'));
    }

    /**
     * Positive, unique integer IDs (first CHUNK only)
     *
     * @param array $ids
     * @return int[]
     */
    public static function cleanIds(array $ids): array
    {
        $clean = [];
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $clean[$id] = $id;
            }
        }
        return array_slice(array_values($clean), 0, self::CHUNK);
    }

    /**
     * SELECT of enabled, visible products of the store view (WHERE clause open for more conditions)
     *
     * @param int $storeId
     * @param array $bind Filled with the positional parameters
     * @param bool $withUpdated Select updated_at as second column
     * @return string|null Null when the status or visibility attribute is missing
     */
    private function eligibleSql(int $storeId, array &$bind, bool $withUpdated = false): ?string
    {
        $status = $this->attribute('status');
        $visibility = $this->attribute('visibility');
        if ($status === null || $visibility === null) {
            return null;
        }
        $link = $this->linkField();
        $int = $this->table(self::ENTITY_TABLE . '_int');
        $sql = 'SELECT DISTINCT e.entity_id' . ($withUpdated ? ', e.updated_at' : '')
            . ' FROM ' . $this->table(self::ENTITY_TABLE) . ' AS e'
            . " INNER JOIN $int AS sd ON sd.$link = e.$link AND sd.store_id = 0 AND sd.attribute_id = ?"
            . " INNER JOIN $int AS vd ON vd.$link = e.$link AND vd.store_id = 0 AND vd.attribute_id = ?";
        $bind = [$status['id'], $visibility['id']];
        $statusValue = 'sd.value';
        $visibilityValue = 'vd.value';
        if ($storeId > 0) {
            $sql .= " LEFT JOIN $int AS ss ON ss.$link = e.$link AND ss.attribute_id = ? AND ss.store_id = ?"
                . " LEFT JOIN $int AS vs ON vs.$link = e.$link AND vs.attribute_id = ? AND vs.store_id = ?"
                . ' INNER JOIN ' . $this->table(self::WEBSITE_TABLE) . ' AS w'
                . ' ON w.product_id = e.entity_id AND w.website_id = ?';
            array_push($bind, $status['id'], $storeId, $visibility['id'], $storeId, $this->websiteId($storeId));
            $statusValue = 'COALESCE(ss.value, sd.value)';
            $visibilityValue = 'COALESCE(vs.value, vd.value)';
        }
        return $sql . " WHERE $statusValue = " . self::STATUS_ENABLED
            . " AND $visibilityValue IN (" . implode(', ', self::VISIBLE) . ')';
    }

    /**
     * Website of a store view
     *
     * @param int $storeId
     * @return int
     */
    private function websiteId(int $storeId): int
    {
        return (int)$this->storeManager->getStore($storeId)->getWebsiteId();
    }

    /**
     * Product EAV attribute id and value table type, cached per instance (static attributes count as missing)
     *
     * @param string $code
     * @return array{id: int, type: string}|null
     */
    private function attribute(string $code): ?array
    {
        if (!array_key_exists($code, $this->attributes)) {
            $row = $this->connection()->fetchRow(
                'SELECT a.attribute_id, a.backend_type FROM ' . $this->table('eav_attribute') . ' AS a'
                . ' INNER JOIN ' . $this->table('eav_entity_type') . ' AS t ON t.entity_type_id = a.entity_type_id'
                . ' WHERE t.entity_type_code = ? AND a.attribute_code = ?',
                [self::ENTITY_TYPE, $code]
            );
            $type = is_array($row) ? (string)($row['backend_type'] ?? '') : '';
            $valid = is_array($row) && (int)$row['attribute_id'] > 0 && in_array($type, self::VALUE_TYPES, true);
            $this->attributes[$code] = $valid
                ? ['id' => (int)$row['attribute_id'], 'type' => $type]
                : null;
        }
        return $this->attributes[$code];
    }

    /**
     * Column that links EAV values to the entity: row_id with staging, else entity_id
     *
     * @return string
     */
    private function linkField(): string
    {
        if ($this->linkField === null) {
            $this->linkField = $this->connection()->tableColumnExists(
                $this->resource->getTableName(self::ENTITY_TABLE),
                'row_id'
            ) ? 'row_id' : 'entity_id';
        }
        return $this->linkField;
    }

    /**
     * Quoted, prefixed table name
     *
     * @param string $name
     * @return string
     */
    private function table(string $name): string
    {
        return $this->connection()->quoteIdentifier($this->resource->getTableName($name));
    }

    /**
     * Default connection
     *
     * @return AdapterInterface
     */
    private function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }
}
