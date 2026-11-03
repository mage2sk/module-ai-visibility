<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\HitWriterInterface;
use Panth\AiVisibility\Api\HourlyRollupInterface;
use Panth\AiVisibility\Model\Source\Category;

/**
 * Hourly rollup of raw hits and visits into panth_aiv_hourly (cron panth_aiv_hourly and CLI only).
 *
 * Every series is computed by MySQL with INSERT ... SELECT ... GROUP BY over the raw rows of the hour range,
 * so a busy hour (hundreds of thousands of hits) never passes through PHP. Work is done in chunks of
 * CHUNK_HOURS hours; each chunk deletes and re-inserts its slice in one transaction, so running it again
 * gives the same rows and readers never see a half-written hour. Real and simulated rows are separate
 * slices (is_simulated); a run only touches one.
 *
 * Raw floors: hit series are only rebuilt for hours at or after the oldest raw hit of the slice, visit series
 * only for hours at or after the oldest raw visit (raw hits are kept 14 days, visits 30). Older hourly rows are
 * never deleted by a rebuild, so history outlives the raw rows.
 *
 * Hits above the raw daily cap are not in panth_aiv_hit; HitWriter counts them per hour in
 * panth_aiv_overflow_hourly (bot, category, status class). They are added to the bot, category, bots:all and
 * error series of their hour (the error share keeps its denominator), so a capped day neither reads as a
 * stopped crawler nor hides a spike. They carry no response time, so ms:bots stays raw-only.
 *
 * Every rolled hour also gets a bots:all (and visits:all) row for every known store view, with value 0 when
 * nothing came in. That makes "nothing happened" visible (a site-wide crawl stop) and tells the detector
 * that the hour was rolled up.
 *
 * Without a range, a run continues after the last rolled-up hour and also rolls up the last LOOKBACK_HOURS
 * rolled-up hours again (rows of imported access logs arrive a few minutes late); the first run starts at the
 * oldest raw hour.
 */
class HourlyRollup implements HourlyRollupInterface
{
    public const HIT_TABLE = 'panth_aiv_hit';
    public const VISIT_TABLE = 'panth_aiv_visit';
    public const OVERFLOW_TABLE = 'panth_aiv_overflow_hourly';

    /**
     * Hours per transaction
     */
    public const CHUNK_HOURS = 24;

    /**
     * Hours before the last rolled-up hour that are rolled up again on every run
     */
    public const LOOKBACK_HOURS = 3;

    /**
     * Rows per multi-row INSERT of zero rows
     */
    public const INSERT_CHUNK = 500;

    /**
     * Days back used to find store views that had rows before the rolled range
     */
    private const KNOWN_STORE_DAYS = 14;

    private const KIND_HITS = 'hits';
    private const KIND_VISITS = 'visits';

    /**
     * Columns written by every INSERT ... SELECT
     */
    private const COLUMNS = ['hour', 'store_id', 'series', 'value', 'aux_num', 'aux_den', 'is_simulated'];

    /**
     * Hour bucket of a raw created_at (literal inside SQL; contains no user input)
     */
    private const HOUR_EXPR = "DATE_FORMAT(%s, '%%Y-%%m-%%d %%H:00:00')";

    /**
     * @param ResourceConnection $resource
     * @param StoreManagerInterface $storeManager
     * @param DateTime $dateTime
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $storeManager,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * Unix time of a 'Y-m-d H[:00[:00]]' UTC hour
     *
     * @param string $hour
     * @return int
     * @throws \InvalidArgumentException
     */
    public static function hourTs(string $hour): int
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2})(:00(:00)?)?$/', trim($hour), $m)
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[4] > 23
        ) {
            throw new \InvalidArgumentException(sprintf('Invalid hour "%s", expected Y-m-d H:00:00.', $hour));
        }
        return (int)gmmktime((int)$m[4], 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]);
    }

    /**
     * 'Y-m-d H:00:00' of a Unix time (floored to the hour)
     *
     * @param int $ts
     * @return string
     */
    public static function hourString(int $ts): string
    {
        return gmdate('Y-m-d H:00:00', $ts);
    }

    /**
     * Start of the latest complete UTC hour
     *
     * @param int $now Unix time
     * @return int
     */
    public static function latestCompleteHour(int $now): int
    {
        return intdiv($now, 3600) * 3600 - 3600;
    }

    /**
     * @inheritdoc
     */
    public function rollHours(?string $fromHour = null, ?string $toHour = null, bool $simulated = false): int
    {
        $connection = $this->resource->getConnection();
        $sim = (int)$simulated;
        $floors = [
            self::KIND_HITS => $this->rawHour($connection, self::HIT_TABLE, 'MIN', $sim),
            self::KIND_VISITS => $this->rawHour($connection, self::VISIT_TABLE, 'MIN', $sim),
        ];
        $known = array_filter($floors, static fn (?int $floor): bool => $floor !== null);
        if ($known === []) {
            return 0;
        }

        $to = $this->lastHour($connection, $sim);
        if ($toHour !== null) {
            $to = min($to, self::hourTs($toHour));
        }
        if ($fromHour !== null) {
            $from = self::hourTs($fromHour);
        } else {
            $last = $this->lastRolledHour($connection, $sim);
            $from = $last === null ? min($known) : $last + 3600 - self::LOOKBACK_HOURS * 3600;
        }
        $from = max($from, min($known));
        if ($from > $to) {
            return 0;
        }

        $stores = $this->initialStores($connection, $sim, $from);
        $hours = 0;
        for ($start = $from; $start <= $to; $start += self::CHUNK_HOURS * 3600) {
            $end = min($to, $start + (self::CHUNK_HOURS - 1) * 3600);
            $stores = $this->rollChunk($connection, $start, $end, $sim, $floors, $stores);
            $hours += intdiv($end - $start, 3600) + 1;
        }
        return $hours;
    }

    /**
     * Hourly rows computed from the raw tables without writing anything (simulated dry runs)
     *
     * Rows are [hour, store_id, series, value, aux_num, aux_den]; zero rows are not produced.
     *
     * @param int $fromTs First hour (Unix time)
     * @param int $toTs Last hour, inclusive (Unix time)
     * @param bool $simulated
     * @param int|null $storeId
     * @return array<int, array<string, mixed>>
     */
    public function aggregate(int $fromTs, int $toTs, bool $simulated, ?int $storeId = null): array
    {
        if ($fromTs > $toTs) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $from = gmdate('Y-m-d H:00:00', $fromTs);
        $to = gmdate('Y-m-d H:00:00', $toTs + 3600);
        $rows = [];
        $selects = array_merge(
            $this->hitSelects($connection, $from, $to, (int)$simulated, $storeId),
            $this->visitSelects($connection, $from, $to, (int)$simulated, $storeId)
        );
        foreach ($selects as [$sql, $bind]) {
            foreach ($connection->fetchAll($sql, $bind) as $row) {
                unset($row['is_simulated']);
                $rows[self::rowKey($row)] = $row;
            }
        }
        foreach ($this->overflowSelects($connection, $from, $to, (int)$simulated, $storeId) as [$sql, $bind]) {
            foreach ($connection->fetchAll($sql, $bind) as $row) {
                unset($row['is_simulated']);
                $key = self::rowKey($row);
                $rows[$key] = isset($rows[$key]) ? self::addOverflow($rows[$key], $row) : $row;
            }
        }
        return array_values($rows);
    }

    /**
     * An hourly row with overflow counts added (value and the error denominator; never the timing columns)
     *
     * @param array $row Row from the raw hits
     * @param array $overflow Row of the same hour, store view and series from the overflow counters
     * @return array
     */
    public static function addOverflow(array $row, array $overflow): array
    {
        $row['value'] = (int)$row['value'] + (int)$overflow['value'];
        if ($overflow['aux_den'] !== null) {
            $row['aux_den'] = (int)($row['aux_den'] ?? 0) + (int)$overflow['aux_den'];
        }
        return $row;
    }

    /**
     * "hour|store|series" key of an hourly row
     *
     * @param array $row
     * @return string
     */
    private static function rowKey(array $row): string
    {
        return substr((string)$row['hour'], 0, 13) . '|' . (int)$row['store_id'] . '|' . $row['series'];
    }

    /**
     * Oldest or newest raw hour of a slice (Unix time), optionally of one store view; null without raw rows
     *
     * @param bool $simulated
     * @param bool $newest
     * @param int|null $storeId
     * @return int|null
     */
    public function rawBounds(bool $simulated, bool $newest, ?int $storeId = null): ?int
    {
        $connection = $this->resource->getConnection();
        $fn = $newest ? 'MAX' : 'MIN';
        $values = array_filter([
            $this->rawHour($connection, self::HIT_TABLE, $fn, (int)$simulated, $storeId),
            $this->rawHour($connection, self::VISIT_TABLE, $fn, (int)$simulated, $storeId),
        ], static fn (?int $value): bool => $value !== null);
        if ($values === []) {
            return null;
        }
        return $newest ? max($values) : min($values);
    }

    /**
     * Roll up one chunk in a transaction; returns the known store views (extended by the chunk's rows)
     *
     * @param AdapterInterface $connection
     * @param int $start First hour
     * @param int $end Last hour (inclusive)
     * @param int $sim
     * @param array<string, int|null> $floors
     * @param array<int, int> $stores
     * @return array<int, int>
     */
    private function rollChunk(
        AdapterInterface $connection,
        int $start,
        int $end,
        int $sim,
        array $floors,
        array $stores
    ): array {
        $table = $this->table(self::TABLE);
        $insert = 'INSERT INTO ' . $connection->quoteIdentifier($table) . ' ('
            . implode(', ', array_map([$connection, 'quoteIdentifier'], self::COLUMNS)) . ') ';
        $connection->beginTransaction();
        try {
            foreach ([self::KIND_HITS, self::KIND_VISITS] as $kind) {
                $floor = $floors[$kind];
                if ($floor === null || $floor > $end) {
                    continue;
                }
                $kindStart = max($start, $floor);
                $from = gmdate('Y-m-d H:00:00', $kindStart);
                $last = gmdate('Y-m-d H:00:00', $end);
                $toExclusive = gmdate('Y-m-d H:00:00', $end + 3600);
                $connection->delete($table, [
                    'hour >= ?' => $from,
                    'hour <= ?' => $last,
                    'is_simulated = ?' => $sim,
                    $this->seriesCondition($connection, $kind),
                ]);
                $selects = $kind === self::KIND_HITS
                    ? $this->hitSelects($connection, $from, $toExclusive, $sim, null)
                    : $this->visitSelects($connection, $from, $toExclusive, $sim, null);
                foreach ($selects as [$sql, $bind]) {
                    $connection->query($insert . $sql, $bind);
                }
                if ($kind === self::KIND_HITS && $this->hasOverflow($connection, $from, $toExclusive, $sim)) {
                    $upsert = $this->overflowUpsert($connection, $table);
                    foreach ($this->overflowSelects($connection, $from, $toExclusive, $sim, null) as [$sql, $bind]) {
                        $connection->query($insert . $sql . $upsert, $bind);
                    }
                }
                $total = $kind === self::KIND_HITS ? self::SERIES_BOTS_ALL : self::SERIES_VISITS_ALL;
                $stores = $this->fillZeroRows($connection, $kindStart, $end, $sim, $total, $stores);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        return $stores;
    }

    /**
     * Insert value-0 rows of a total series for known store views that had nothing in an hour
     *
     * @param AdapterInterface $connection
     * @param int $start
     * @param int $end
     * @param int $sim
     * @param string $series
     * @param array<int, int> $stores
     * @return array<int, int> Known store views including those found in the chunk
     */
    private function fillZeroRows(
        AdapterInterface $connection,
        int $start,
        int $end,
        int $sim,
        string $series,
        array $stores
    ): array {
        $table = $this->table(self::TABLE);
        $existing = [];
        $select = $connection->select()
            ->from($table, ['hour', 'store_id'])
            ->where('hour >= ?', gmdate('Y-m-d H:00:00', $start))
            ->where('hour <= ?', gmdate('Y-m-d H:00:00', $end))
            ->where('series = ?', $series)
            ->where('is_simulated = ?', $sim);
        foreach ($connection->fetchAll($select) as $row) {
            $store = (int)$row['store_id'];
            $stores[$store] = $store;
            $existing[self::hourString((int)strtotime($row['hour'] . ' UTC')) . '|' . $store] = true;
        }
        $rows = [];
        for ($ts = $start; $ts <= $end; $ts += 3600) {
            $hour = gmdate('Y-m-d H:00:00', $ts);
            foreach ($stores as $store) {
                if (!isset($existing[$hour . '|' . $store])) {
                    $rows[] = [
                        'hour' => $hour,
                        'store_id' => $store,
                        'series' => $series,
                        'value' => 0,
                        'aux_num' => null,
                        'aux_den' => null,
                        'is_simulated' => $sim,
                    ];
                }
            }
        }
        foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
            $connection->insertMultiple($table, $chunk);
        }
        return $stores;
    }

    /**
     * The three hit SELECTs (bot:CODE, cat:CATEGORY, totals) for [$from, $toExclusive)
     *
     * Every SELECT returns the columns of COLUMNS in that order.
     *
     * @param AdapterInterface $connection
     * @param string $from
     * @param string $toExclusive
     * @param int $sim
     * @param int|null $storeId
     * @return array<int, array{0: string, 1: array}>
     */
    private function hitSelects(
        AdapterInterface $connection,
        string $from,
        string $toExclusive,
        int $sim,
        ?int $storeId
    ): array {
        $hit = $connection->quoteIdentifier($this->table(self::HIT_TABLE));
        $hour = sprintf(self::HOUR_EXPR, 'created_at');
        $where = ' WHERE created_at >= ? AND created_at < ? AND is_simulated = ? AND category <> ?'
            . ' AND bot_code NOT LIKE ?' . ($storeId !== null ? ' AND store_id = ?' : '');
        $bind = [$from, $toExclusive, $sim, Category::UNKNOWN, HitWriterInterface::CANDIDATE_PREFIX . '%'];
        if ($storeId !== null) {
            $bind[] = $storeId;
        }
        $max = self::MAX_SERIES_LENGTH;

        $bots = 'SELECT ' . $hour . ' AS hr, store_id, LEFT(CONCAT(?, bot_code), ' . $max . ') AS s,'
            . ' COUNT(*) AS v, NULL AS an, NULL AS ad, ? AS sim FROM ' . $hit . $where
            . ' GROUP BY hr, store_id, s';
        $categories = 'SELECT ' . $hour . ' AS hr, store_id, LEFT(CONCAT(?, category), ' . $max . ') AS s,'
            . ' COUNT(*) AS v, NULL AS an, NULL AS ad, ? AS sim FROM ' . $hit . $where
            . ' GROUP BY hr, store_id, s';

        $all = $connection->quote(self::SERIES_BOTS_ALL);
        $e4 = $connection->quote(self::SERIES_4XX);
        $e5 = $connection->quote(self::SERIES_5XX);
        $ms = $connection->quote(self::SERIES_MS);
        $totals = 'SELECT t.hr, t.store_id, k.s,'
            . ' CASE k.s WHEN ' . $all . ' THEN t.hits WHEN ' . $e4 . ' THEN t.e4 WHEN ' . $e5 . ' THEN t.e5'
            . ' ELSE t.timed END AS v,'
            . ' CASE WHEN k.s = ' . $ms . ' THEN t.ms ELSE NULL END AS an,'
            . ' CASE k.s WHEN ' . $all . ' THEN NULL WHEN ' . $ms . ' THEN t.timed ELSE t.hits END AS ad,'
            . ' ? AS sim FROM ('
            . 'SELECT ' . $hour . ' AS hr, store_id, COUNT(*) AS hits,'
            . ' SUM(CASE WHEN status >= 400 AND status < 500 THEN 1 ELSE 0 END) AS e4,'
            . ' SUM(CASE WHEN status >= 500 THEN 1 ELSE 0 END) AS e5,'
            . ' SUM(CASE WHEN duration_ms > 0 THEN 1 ELSE 0 END) AS timed,'
            . ' SUM(CASE WHEN duration_ms > 0 THEN duration_ms ELSE 0 END) AS ms'
            . ' FROM ' . $hit . $where . ' GROUP BY hr, store_id) AS t'
            . ' CROSS JOIN (SELECT ' . $all . ' AS s UNION ALL SELECT ' . $e4 . ' UNION ALL SELECT ' . $e5
            . ' UNION ALL SELECT ' . $ms . ') AS k';

        return [
            [$this->columns($bots), array_merge([self::SERIES_BOT_PREFIX, $sim], $bind)],
            [$this->columns($categories), array_merge([self::SERIES_CATEGORY_PREFIX, $sim], $bind)],
            [$this->columns($totals), array_merge([$sim], $bind)],
        ];
    }

    /**
     * Whether the slice has overflow counters in [$from, $toExclusive)
     *
     * @param AdapterInterface $connection
     * @param string $from
     * @param string $toExclusive
     * @param int $sim
     * @return bool
     */
    private function hasOverflow(AdapterInterface $connection, string $from, string $toExclusive, int $sim): bool
    {
        $found = $connection->fetchOne(
            'SELECT 1 FROM ' . $connection->quoteIdentifier($this->table(self::OVERFLOW_TABLE))
            . ' WHERE `hour` >= ? AND `hour` < ? AND is_simulated = ? LIMIT 1',
            [$from, $toExclusive, $sim]
        );
        return $found !== false && $found !== null && $found !== '';
    }

    /**
     * ON DUPLICATE KEY UPDATE clause that adds overflow rows to the rows the raw hits just wrote
     *
     * @param AdapterInterface $connection
     * @param string $table Hourly table name
     * @return string
     */
    private function overflowUpsert(AdapterInterface $connection, string $table): string
    {
        $value = $connection->quoteIdentifier($table) . '.`value`';
        $den = $connection->quoteIdentifier($table) . '.`aux_den`';
        return ' ON DUPLICATE KEY UPDATE `value` = ' . $value . ' + VALUES(`value`),'
            . ' `aux_den` = CASE WHEN VALUES(`aux_den`) IS NULL THEN ' . $den
            . ' ELSE COALESCE(' . $den . ', 0) + VALUES(`aux_den`) END';
    }

    /**
     * The three overflow SELECTs (bot:CODE, cat:CATEGORY, bots:all / e4xx / e5xx) for [$from, $toExclusive)
     *
     * Same filters as hitSelects() (no unknown category, no discovery candidates); every SELECT returns the
     * columns of COLUMNS in that order.
     *
     * @param AdapterInterface $connection
     * @param string $from
     * @param string $toExclusive
     * @param int $sim
     * @param int|null $storeId
     * @return array<int, array{0: string, 1: array}>
     */
    private function overflowSelects(
        AdapterInterface $connection,
        string $from,
        string $toExclusive,
        int $sim,
        ?int $storeId
    ): array {
        $overflow = $connection->quoteIdentifier($this->table(self::OVERFLOW_TABLE));
        $where = ' WHERE `hour` >= ? AND `hour` < ? AND is_simulated = ? AND category <> ?'
            . ' AND bot_code NOT LIKE ?' . ($storeId !== null ? ' AND store_id = ?' : '');
        $bind = [$from, $toExclusive, $sim, Category::UNKNOWN, HitWriterInterface::CANDIDATE_PREFIX . '%'];
        if ($storeId !== null) {
            $bind[] = $storeId;
        }
        $max = self::MAX_SERIES_LENGTH;
        $hour = "DATE_FORMAT(`hour`, '%Y-%m-%d %H:00:00')";

        $bots = 'SELECT ' . $hour . ' AS hr, store_id, LEFT(CONCAT(?, bot_code), ' . $max . ') AS s,'
            . ' SUM(hits) AS v, NULL AS an, NULL AS ad, ? AS sim FROM ' . $overflow . $where
            . ' GROUP BY hr, store_id, s';
        $categories = 'SELECT ' . $hour . ' AS hr, store_id, LEFT(CONCAT(?, category), ' . $max . ') AS s,'
            . ' SUM(hits) AS v, NULL AS an, NULL AS ad, ? AS sim FROM ' . $overflow . $where
            . ' GROUP BY hr, store_id, s';

        $all = $connection->quote(self::SERIES_BOTS_ALL);
        $e4 = $connection->quote(self::SERIES_4XX);
        $e5 = $connection->quote(self::SERIES_5XX);
        $totals = 'SELECT t.hr, t.store_id, k.s,'
            . ' CASE k.s WHEN ' . $all . ' THEN t.hits WHEN ' . $e4 . ' THEN t.e4 ELSE t.e5 END AS v,'
            . ' NULL AS an,'
            . ' CASE WHEN k.s = ' . $all . ' THEN NULL ELSE t.hits END AS ad,'
            . ' ? AS sim FROM ('
            . 'SELECT ' . $hour . ' AS hr, store_id, SUM(hits) AS hits,'
            . ' SUM(CASE WHEN status_class = 4 THEN hits ELSE 0 END) AS e4,'
            . ' SUM(CASE WHEN status_class = 5 THEN hits ELSE 0 END) AS e5'
            . ' FROM ' . $overflow . $where . ' GROUP BY hr, store_id) AS t'
            . ' CROSS JOIN (SELECT ' . $all . ' AS s UNION ALL SELECT ' . $e4 . ' UNION ALL SELECT ' . $e5
            . ') AS k';

        return [
            [$this->columns($bots), array_merge([self::SERIES_BOT_PREFIX, $sim], $bind)],
            [$this->columns($categories), array_merge([self::SERIES_CATEGORY_PREFIX, $sim], $bind)],
            [$this->columns($totals), array_merge([$sim], $bind)],
        ];
    }

    /**
     * The two visit SELECTs (src:SOURCE, visits:all) for [$from, $toExclusive)
     *
     * @param AdapterInterface $connection
     * @param string $from
     * @param string $toExclusive
     * @param int $sim
     * @param int|null $storeId
     * @return array<int, array{0: string, 1: array}>
     */
    private function visitSelects(
        AdapterInterface $connection,
        string $from,
        string $toExclusive,
        int $sim,
        ?int $storeId
    ): array {
        $visit = $connection->quoteIdentifier($this->table(self::VISIT_TABLE));
        $hour = sprintf(self::HOUR_EXPR, 'created_at');
        $where = ' WHERE created_at >= ? AND created_at < ? AND is_simulated = ? AND source_code NOT LIKE ?'
            . ($storeId !== null ? ' AND store_id = ?' : '');
        $bind = [$from, $toExclusive, $sim, HitWriterInterface::CANDIDATE_PREFIX . '%'];
        if ($storeId !== null) {
            $bind[] = $storeId;
        }
        $sources = 'SELECT ' . $hour . ' AS hr, store_id, LEFT(CONCAT(?, source_code), '
            . self::MAX_SERIES_LENGTH . ') AS s, COUNT(*) AS v, NULL AS an, NULL AS ad, ? AS sim FROM '
            . $visit . $where . ' GROUP BY hr, store_id, s';
        $all = 'SELECT ' . $hour . ' AS hr, store_id, ? AS s, COUNT(*) AS v, NULL AS an, NULL AS ad, ? AS sim FROM '
            . $visit . $where . ' GROUP BY hr, store_id';
        return [
            [$this->columns($sources), array_merge([self::SERIES_SOURCE_PREFIX, $sim], $bind)],
            [$this->columns($all), array_merge([self::SERIES_VISITS_ALL, $sim], $bind)],
        ];
    }

    /**
     * Wrap a SELECT so its columns carry the hourly table names (hour, store_id, series, ...)
     *
     * @param string $sql
     * @return string
     */
    private function columns(string $sql): string
    {
        return 'SELECT x.hr AS `hour`, x.store_id AS store_id, x.s AS series, x.v AS value, x.an AS aux_num,'
            . ' x.ad AS aux_den, x.sim AS is_simulated FROM (' . $sql . ') AS x';
    }

    /**
     * WHERE condition matching the series of one raw table
     *
     * @param AdapterInterface $connection
     * @param string $kind
     * @return string
     */
    private function seriesCondition(AdapterInterface $connection, string $kind): string
    {
        if ($kind === self::KIND_HITS) {
            return '(' . $connection->quoteInto('series LIKE ?', self::SERIES_BOT_PREFIX . '%')
                . ' OR ' . $connection->quoteInto('series LIKE ?', self::SERIES_CATEGORY_PREFIX . '%')
                . ' OR ' . $connection->quoteInto('series IN (?)', [
                    self::SERIES_BOTS_ALL,
                    self::SERIES_4XX,
                    self::SERIES_5XX,
                    self::SERIES_MS,
                ]) . ')';
        }
        return '(' . $connection->quoteInto('series LIKE ?', self::SERIES_SOURCE_PREFIX . '%')
            . ' OR ' . $connection->quoteInto('series = ?', self::SERIES_VISITS_ALL) . ')';
    }

    /**
     * Oldest / newest raw hour of one raw table and slice (Unix time), or null
     *
     * @param AdapterInterface $connection
     * @param string $table
     * @param string $fn MIN or MAX
     * @param int $sim
     * @param int|null $storeId
     * @return int|null
     */
    private function rawHour(
        AdapterInterface $connection,
        string $table,
        string $fn,
        int $sim,
        ?int $storeId = null
    ): ?int {
        $fn = $fn === 'MAX' ? 'MAX' : 'MIN';
        // Served by the (is_simulated, created_at) / (store_id, created_at) indexes, no full scan.
        $sql = 'SELECT ' . $fn . '(created_at) FROM ' . $connection->quoteIdentifier($this->table($table))
            . ' WHERE is_simulated = ?';
        $bind = [$sim];
        if ($storeId !== null) {
            $sql .= ' AND store_id = ?';
            $bind[] = $storeId;
        }
        $value = $connection->fetchOne($sql, $bind);
        if ($value === false || $value === null || $value === '') {
            return null;
        }
        $ts = strtotime((string)$value . ' UTC');
        return $ts === false ? null : intdiv($ts, 3600) * 3600;
    }

    /**
     * Last hour a run may roll up: the latest complete hour (real), or the newest raw hour (simulated rows
     * are written all at once, possibly ahead of the clock)
     *
     * @param AdapterInterface $connection
     * @param int $sim
     * @return int
     */
    private function lastHour(AdapterInterface $connection, int $sim): int
    {
        $latest = self::latestCompleteHour((int)$this->dateTime->gmtTimestamp());
        if ($sim === 0) {
            return $latest;
        }
        $newest = array_filter([
            $this->rawHour($connection, self::HIT_TABLE, 'MAX', $sim),
            $this->rawHour($connection, self::VISIT_TABLE, 'MAX', $sim),
        ], static fn (?int $value): bool => $value !== null);
        return $newest === [] ? $latest : max($newest);
    }

    /**
     * Newest hour in panth_aiv_hourly for a slice (Unix time), or null
     *
     * @param AdapterInterface $connection
     * @param int $sim
     * @return int|null
     */
    private function lastRolledHour(AdapterInterface $connection, int $sim): ?int
    {
        $value = $connection->fetchOne(
            'SELECT MAX(`hour`) FROM ' . $connection->quoteIdentifier($this->table(self::TABLE))
            . ' WHERE is_simulated = ?',
            [$sim]
        );
        if ($value === false || $value === null || $value === '') {
            return null;
        }
        $ts = strtotime((string)$value . ' UTC');
        return $ts === false ? null : $ts;
    }

    /**
     * Store views that get zero rows: every store view (real slice) plus those with recent hourly rows
     *
     * @param AdapterInterface $connection
     * @param int $sim
     * @param int $from
     * @return array<int, int>
     */
    private function initialStores(AdapterInterface $connection, int $sim, int $from): array
    {
        $stores = [];
        if ($sim === 0) {
            foreach ($this->storeManager->getStores(false) as $store) {
                $id = (int)$store->getId();
                $stores[$id] = $id;
            }
        }
        $select = $connection->select()
            ->distinct()
            ->from($this->table(self::TABLE), ['store_id'])
            ->where('series IN (?)', [self::SERIES_BOTS_ALL, self::SERIES_VISITS_ALL])
            ->where('hour >= ?', gmdate('Y-m-d H:00:00', $from - self::KNOWN_STORE_DAYS * 86400))
            ->where('is_simulated = ?', $sim);
        foreach ($connection->fetchCol($select) as $id) {
            $stores[(int)$id] = (int)$id;
        }
        return $stores;
    }

    /**
     * Prefixed table name
     *
     * @param string $table
     * @return string
     */
    private function table(string $table): string
    {
        return $this->resource->getTableName($table);
    }
}
