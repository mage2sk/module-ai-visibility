<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\HourlyRollupInterface;

/**
 * Reads hourly series for the baseline learner and the alert detector.
 *
 * Normally from panth_aiv_hourly. With $fromRaw (simulated dry runs, where nothing may be written) the same
 * series are computed from the raw rows by HourlyRollup::aggregate(), once per store view and process.
 * Series rows: series => ['Y-m-d H:00:00' => ['value' => int, 'num' => float, 'den' => float]] where num / den
 * are aux_num / aux_den (0 when NULL); missing hours mean "nothing in that hour".
 */
class HourlySource
{
    /**
     * Raw series per "store|sim" (simulated dry runs)
     *
     * @var array<string, array>
     */
    private array $rawCache = [];

    /**
     * @param ResourceConnection $resource
     * @param HourlyRollup $rollup
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly HourlyRollup $rollup,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Store views to look at: real slice = every store view plus store IDs with hourly rows; simulated = store
     * IDs with rows in the slice
     *
     * @param bool $simulated
     * @param bool $fromRaw
     * @return int[]
     */
    public function storeIds(bool $simulated, bool $fromRaw): array
    {
        $ids = [];
        if (!$simulated) {
            foreach ($this->storeManager->getStores(false) as $store) {
                $ids[(int)$store->getId()] = true;
            }
        }
        $connection = $this->resource->getConnection();
        if ($fromRaw) {
            foreach ([HourlyRollup::HIT_TABLE, HourlyRollup::VISIT_TABLE] as $table) {
                $select = $connection->select()->distinct()
                    ->from($this->resource->getTableName($table), ['store_id'])
                    ->where('is_simulated = ?', (int)$simulated);
                foreach ($connection->fetchCol($select) as $id) {
                    $ids[(int)$id] = true;
                }
            }
        } else {
            $select = $connection->select()->distinct()
                ->from($this->resource->getTableName(HourlyRollupInterface::TABLE), ['store_id'])
                ->where('series IN (?)', [
                    HourlyRollupInterface::SERIES_BOTS_ALL,
                    HourlyRollupInterface::SERIES_VISITS_ALL,
                ])
                ->where('is_simulated = ?', (int)$simulated);
            foreach ($connection->fetchCol($select) as $id) {
                $ids[(int)$id] = true;
            }
        }
        $ids = array_map('intval', array_keys($ids));
        sort($ids);
        return $ids;
    }

    /**
     * Series of one store view between two hours (inclusive)
     *
     * @param int $storeId
     * @param int $fromTs
     * @param int $toTs
     * @param bool $simulated
     * @param bool $fromRaw
     * @param string[]|null $only Limit to these series keys (null = all)
     * @return array<string, array<string, array{value: int, num: float, den: float}>>
     */
    public function series(
        int $storeId,
        int $fromTs,
        int $toTs,
        bool $simulated,
        bool $fromRaw,
        ?array $only = null
    ): array {
        $from = gmdate('Y-m-d H:00:00', $fromTs);
        $to = gmdate('Y-m-d H:00:00', $toTs);
        if ($fromRaw) {
            $out = [];
            foreach ($this->raw($storeId, $simulated) as $series => $hours) {
                if ($only !== null && !in_array($series, $only, true)) {
                    continue;
                }
                foreach ($hours as $hour => $row) {
                    if ($hour >= $from && $hour <= $to) {
                        $out[$series][$hour] = $row;
                    }
                }
            }
            return $out;
        }
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(
                $this->resource->getTableName(HourlyRollupInterface::TABLE),
                ['hour', 'series', 'value', 'aux_num', 'aux_den']
            )
            ->where('hour >= ?', $from)
            ->where('hour <= ?', $to)
            ->where('store_id = ?', $storeId)
            ->where('is_simulated = ?', (int)$simulated);
        if ($only !== null) {
            if ($only === []) {
                return [];
            }
            $select->where('series IN (?)', $only);
        }
        $out = [];
        $statement = $connection->query($select);
        while ($row = $statement->fetch(\PDO::FETCH_ASSOC)) {
            $out[(string)$row['series']][self::hourKey((string)$row['hour'])] = self::point($row);
        }
        return $out;
    }

    /**
     * First hour each series of a store view has a row (Unix time)
     *
     * @param int $storeId
     * @param bool $simulated
     * @param bool $fromRaw
     * @return array<string, int>
     */
    public function firstSeen(int $storeId, bool $simulated, bool $fromRaw): array
    {
        $first = [];
        if ($fromRaw) {
            foreach ($this->raw($storeId, $simulated) as $series => $hours) {
                if ($hours !== []) {
                    $first[$series] = (int)strtotime((string)min(array_keys($hours)) . ' UTC');
                }
            }
            return $first;
        }
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(
                $this->resource->getTableName(HourlyRollupInterface::TABLE),
                ['series', 'first' => new Expression('MIN(`hour`)')]
            )
            ->where('store_id = ?', $storeId)
            ->where('is_simulated = ?', (int)$simulated)
            ->group('series');
        foreach ($connection->fetchPairs($select) as $series => $hour) {
            $first[(string)$series] = (int)strtotime((string)$hour . ' UTC');
        }
        return $first;
    }

    /**
     * Whether the hourly rollup has written the given hour for a store view (its bots:all or visits:all row)
     *
     * @param int $storeId
     * @param int $hourTs
     * @param bool $simulated
     * @return bool
     */
    public function isRolledUp(int $storeId, int $hourTs, bool $simulated): bool
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName(HourlyRollupInterface::TABLE), ['n' => new Expression('1')])
            ->where('hour = ?', gmdate('Y-m-d H:00:00', $hourTs))
            ->where('store_id = ?', $storeId)
            ->where('series IN (?)', [
                HourlyRollupInterface::SERIES_BOTS_ALL,
                HourlyRollupInterface::SERIES_VISITS_ALL,
            ])
            ->where('is_simulated = ?', (int)$simulated)
            ->limit(1);
        return $connection->fetchOne($select) !== false;
    }

    /**
     * Newest hour of the raw slice (Unix time), optionally of one store view, or null without raw rows
     *
     * @param bool $simulated
     * @param int|null $storeId
     * @return int|null
     */
    public function newestRawHour(bool $simulated, ?int $storeId = null): ?int
    {
        return $this->rollup->rawBounds($simulated, true, $storeId);
    }

    /**
     * Every raw-derived series of a store view (cached)
     *
     * @param int $storeId
     * @param bool $simulated
     * @return array<string, array<string, array{value: int, num: float, den: float}>>
     */
    private function raw(int $storeId, bool $simulated): array
    {
        $key = $storeId . '|' . (int)$simulated;
        if (isset($this->rawCache[$key])) {
            return $this->rawCache[$key];
        }
        $from = $this->rollup->rawBounds($simulated, false);
        $to = $this->rollup->rawBounds($simulated, true);
        $out = [];
        if ($from !== null && $to !== null) {
            foreach ($this->rollup->aggregate($from, $to, $simulated, $storeId) as $row) {
                $out[(string)$row['series']][self::hourKey((string)$row['hour'])] = self::point($row);
            }
            foreach ($out as &$hours) {
                ksort($hours);
            }
            unset($hours);
        }
        return $this->rawCache[$key] = $out;
    }

    /**
     * Normalised 'Y-m-d H:00:00' key of a stored hour
     *
     * @param string $hour
     * @return string
     */
    private static function hourKey(string $hour): string
    {
        return substr($hour, 0, 13) . ':00:00';
    }

    /**
     * Point of a row
     *
     * @param array $row
     * @return array{value: int, num: float, den: float}
     */
    private static function point(array $row): array
    {
        return [
            'value' => (int)$row['value'],
            'num' => (float)($row['aux_num'] ?? 0),
            'den' => (float)($row['aux_den'] ?? 0),
        ];
    }
}
