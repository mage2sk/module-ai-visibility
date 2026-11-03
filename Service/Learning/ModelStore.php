<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\ModelStoreInterface;

/**
 * Versioned learned models in panth_aiv_model (see ModelStoreInterface for the rules).
 *
 * Every write reads the few rows of one (model, store, is_simulated) group with SELECT ... FOR UPDATE inside
 * a transaction, decides in PHP what changes, and writes by model_id. A group never holds more than
 * KEEP_VERSIONS (+1 while saving) rows, so these reads stay tiny.
 */
class ModelStore implements ModelStoreInterface
{
    /**
     * Max rows returned by list()
     */
    public const MAX_LIST = 500;

    /**
     * Columns returned by list() (params can be large and are left out)
     */
    private const LIST_COLUMNS = [
        'model_id', 'model_code', 'store_id', 'version', 'status', 'metrics', 'data_points', 'needed',
        'trained_at', 'activated_at', 'is_simulated',
    ];

    /**
     * Rows of a group already read in this process: "code|store|sim" => rows (cleared by every write)
     *
     * @var array<string, array[]>
     */
    private array $cache = [];

    /**
     * @param ResourceConnection $resource
     * @param Json $json
     * @param DateTime $dateTime
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Json $json,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * @inheritdoc
     */
    public function active(string $code, int $storeId, bool $simulated = false): ?array
    {
        $current = $this->current($code, $storeId, $simulated);
        return $current !== null && $current['status'] === self::STATUS_ACTIVE ? $current : null;
    }

    /**
     * @inheritdoc
     */
    public function current(string $code, int $storeId, bool $simulated = false): ?array
    {
        if (!in_array($code, self::MODEL_CODES, true)) {
            return null;
        }
        $key = $code . '|' . $storeId . '|' . (int)$simulated;
        if (!isset($this->cache[$key])) {
            $this->cache[$key] = $this->rows($this->resource->getConnection(), $code, $storeId, $simulated, false);
        }
        $current = self::currentRow($this->cache[$key]);
        return $current === null ? null : $this->decode($current);
    }

    /**
     * @inheritdoc
     */
    public function save(
        string $code,
        int $storeId,
        string $status,
        array $params,
        array $metrics,
        int $dataPoints,
        int $needed,
        bool $simulated = false
    ): int {
        self::assertCode($code);
        if (!in_array($status, [self::STATUS_ACTIVE, self::STATUS_LEARNING], true)) {
            throw new \InvalidArgumentException(sprintf('Unknown model status "%s".', $status));
        }
        $paramsJson = (string)$this->json->serialize($params);
        $metricsJson = (string)$this->json->serialize($metrics);
        $now = $this->now();
        $values = [
            'params' => $paramsJson,
            'metrics' => $metricsJson,
            'data_points' => max(0, $dataPoints),
            'needed' => $status === self::STATUS_ACTIVE ? 0 : max(0, $needed),
            'trained_at' => $now,
        ];

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $this->cache = [];
        $connection->beginTransaction();
        try {
            $rows = $this->rows($connection, $code, $storeId, $simulated, true);
            $current = self::currentRow($rows);
            if ($status === self::STATUS_LEARNING && $current !== null
                && $current['status'] === self::STATUS_LEARNING
            ) {
                $connection->update($table, $values, ['model_id = ?' => $current['model_id']]);
                $this->retire($connection, $table, self::nonRetiredIds($rows, $current['model_id']));
                $connection->commit();
                return $current['version'];
            }

            $version = self::nextVersion($rows);
            $this->retire($connection, $table, self::nonRetiredIds($rows));
            $connection->insert($table, $values + [
                'model_code' => $code,
                'store_id' => $storeId,
                'version' => $version,
                'status' => $status,
                'activated_at' => $status === self::STATUS_ACTIVE ? $now : null,
                'is_simulated' => (int)$simulated,
            ]);
            $rows[] = ['model_id' => 0, 'version' => $version, 'status' => $status];
            $prune = self::idsToPrune($rows);
            if ($prune !== []) {
                $connection->delete($table, ['model_id IN (?)' => $prune]);
            }
            $connection->commit();
            return $version;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * @inheritdoc
     */
    public function reset(string $code, int $storeId, bool $simulated = false): int
    {
        self::assertCode($code);
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $this->cache = [];
        $connection->beginTransaction();
        try {
            $rows = $this->rows($connection, $code, $storeId, $simulated, true);
            $ids = self::nonRetiredIds($rows);
            $this->retire($connection, $table, $ids);
            $newest = null;
            foreach ($rows as $row) {
                if ($newest === null || $row['version'] > $newest['version']) {
                    $newest = $row;
                }
            }
            if ($ids !== [] && $newest !== null) {
                // The hold is remembered on the newest row, the one the next training would follow.
                $connection->update(
                    $table,
                    ['metrics' => $this->holdMetrics($newest, self::HOLD_RESET)],
                    ['model_id = ?' => $newest['model_id']]
                );
            }
            $connection->commit();
            return count($ids);
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * @inheritdoc
     */
    public function rollback(string $code, int $storeId, bool $simulated = false): bool
    {
        self::assertCode($code);
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $this->cache = [];
        $connection->beginTransaction();
        try {
            $rows = $this->rows($connection, $code, $storeId, $simulated, true);
            $target = self::rollbackTarget($rows);
            if ($target === null) {
                $connection->commit();
                return false;
            }
            $this->retire($connection, $table, self::nonRetiredIds($rows));
            $connection->update(
                $table,
                [
                    'status' => self::STATUS_ACTIVE,
                    'activated_at' => $this->now(),
                    'metrics' => $this->holdMetrics($target, self::HOLD_ROLLBACK),
                ],
                ['model_id = ?' => $target['model_id']]
            );
            $connection->commit();
            return true;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * End of a running merchant hold (Reset or Rollback) of one group, or null when none runs
     *
     * Pass the rows of list() for one model and store view (metrics decoded); a hold ends HOLD_DAYS after the
     * merchant action.
     *
     * @param array[] $rows Rows of one group with decoded "metrics"
     * @param string $now 'Y-m-d H:i:s' UTC
     * @return string|null 'Y-m-d H:i:s' UTC
     */
    public static function holdEnd(array $rows, string $now): ?string
    {
        $end = null;
        foreach ($rows as $row) {
            $metrics = is_array($row['metrics'] ?? null) ? $row['metrics'] : [];
            $until = $metrics['held_until'] ?? null;
            if (is_string($until) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $until)
                && $until > $now && ($end === null || $until > $end)
            ) {
                $end = $until;
            }
        }
        return $end;
    }

    /**
     * Metrics JSON of a row with a merchant hold of HOLD_DAYS days from now added
     *
     * @param array $row
     * @param string $reason HOLD_RESET or HOLD_ROLLBACK
     * @return string
     */
    private function holdMetrics(array $row, string $reason): string
    {
        $metrics = $this->decodeJson($row['metrics'] ?? null);
        $metrics['held_until'] = gmdate('Y-m-d H:i:s', (int)strtotime($this->now() . ' UTC') + self::HOLD_DAYS * 86400);
        $metrics['hold_reason'] = $reason;
        return (string)$this->json->serialize($metrics);
    }

    /**
     * Decoded JSON object ([] when empty or invalid)
     *
     * @param mixed $value
     * @return array
     */
    private function decodeJson($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || $value === '') {
            return [];
        }
        try {
            $decoded = $this->json->unserialize($value);
        } catch (\Throwable $e) {
            return [];
        }
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @inheritdoc
     */
    public function list(?string $code = null, ?int $storeId = null, bool $simulated = false, int $limit = 50): array
    {
        $connection = $this->resource->getConnection();
        $where = ['is_simulated = ?'];
        $bind = [(int)$simulated];
        if ($code !== null) {
            $where[] = 'model_code = ?';
            $bind[] = $code;
        }
        if ($storeId !== null) {
            $where[] = 'store_id = ?';
            $bind[] = $storeId;
        }
        $limit = max(1, min(self::MAX_LIST, $limit));
        $sql = 'SELECT ' . implode(', ', array_map([$connection, 'quoteIdentifier'], self::LIST_COLUMNS))
            . ' FROM ' . $connection->quoteIdentifier($this->resource->getTableName(self::TABLE))
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY model_code ASC, store_id ASC, version DESC LIMIT ' . $limit;
        return array_map(
            fn (array $row): array => $this->decode(self::normalise($row)),
            $connection->fetchAll($sql, $bind)
        );
    }

    /**
     * @inheritdoc
     */
    public function prune(): int
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $rows = $connection->fetchAll(
            'SELECT model_id, model_code, store_id, is_simulated, version, status FROM '
            . $connection->quoteIdentifier($table)
        );
        $groups = [];
        foreach ($rows as $row) {
            $row = self::normalise($row);
            $groups[$row['model_code'] . '|' . $row['store_id'] . '|' . $row['is_simulated']][] = $row;
        }
        $ids = [];
        foreach ($groups as $group) {
            array_push($ids, ...self::idsToPrune($group));
        }
        $deleted = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $deleted += (int)$connection->delete($table, ['model_id IN (?)' => $chunk]);
        }
        $this->cache = [];
        return $deleted;
    }

    /**
     * The non-retired row of a group (active wins over learning; newest version on ties), or null
     *
     * @param array[] $rows Normalised rows
     * @return array|null
     */
    public static function currentRow(array $rows): ?array
    {
        $best = null;
        foreach ($rows as $row) {
            if ($row['status'] === self::STATUS_RETIRED) {
                continue;
            }
            if ($best === null
                || self::rank($row) > self::rank($best)
                || (self::rank($row) === self::rank($best) && $row['version'] > $best['version'])
            ) {
                $best = $row;
            }
        }
        return $best;
    }

    /**
     * Row a rollback re-activates: the retired row that was activated most recently (newest activated_at,
     * newest version on ties) among the rows older than the current non-retired row (any version when every
     * row is retired, e.g. after a Reset); null when there is none.
     *
     * Choosing by activation time, not by version, keeps a rollback from re-activating a version the
     * merchant already rolled away from: after v3 -> v2 and a Reset, the previous active version is v2.
     *
     * @param array[] $rows Normalised rows
     * @return array|null
     */
    public static function rollbackTarget(array $rows): ?array
    {
        $current = self::currentRow($rows);
        $limit = $current === null ? PHP_INT_MAX : $current['version'];
        $target = null;
        foreach ($rows as $row) {
            if ($row['status'] !== self::STATUS_RETIRED || empty($row['activated_at']) || $row['version'] >= $limit) {
                continue;
            }
            $order = strcmp((string)$row['activated_at'], (string)($target['activated_at'] ?? ''));
            if ($target === null || $order > 0 || ($order === 0 && $row['version'] > $target['version'])) {
                $target = $row;
            }
        }
        return $target;
    }

    /**
     * IDs of retired rows beyond the newest KEEP_VERSIONS versions of a group (rows with model_id 0 are not
     * stored yet and only count towards the limit)
     *
     * @param array[] $rows Rows of one group with model_id, version, status
     * @return int[]
     */
    public static function idsToPrune(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => (int)$b['version'] <=> (int)$a['version']);
        $ids = [];
        foreach (array_slice($rows, self::KEEP_VERSIONS) as $row) {
            if ($row['status'] === self::STATUS_RETIRED && (int)$row['model_id'] > 0) {
                $ids[] = (int)$row['model_id'];
            }
        }
        sort($ids);
        return $ids;
    }

    /**
     * Next version number of a group (1 for an empty group)
     *
     * @param array[] $rows
     * @return int
     */
    public static function nextVersion(array $rows): int
    {
        $max = 0;
        foreach ($rows as $row) {
            $max = max($max, (int)$row['version']);
        }
        return $max + 1;
    }

    /**
     * IDs of the non-retired rows of a group, optionally except one
     *
     * @param array[] $rows
     * @param int $except
     * @return int[]
     */
    private static function nonRetiredIds(array $rows, int $except = 0): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if ($row['status'] !== self::STATUS_RETIRED && $row['model_id'] !== $except) {
                $ids[] = $row['model_id'];
            }
        }
        return $ids;
    }

    /**
     * Sort rank of a status for currentRow()
     *
     * @param array $row
     * @return int
     */
    private static function rank(array $row): int
    {
        return $row['status'] === self::STATUS_ACTIVE ? 2 : 1;
    }

    /**
     * Retire rows by ID
     *
     * @param AdapterInterface $connection
     * @param string $table
     * @param int[] $ids
     * @return void
     */
    private function retire(AdapterInterface $connection, string $table, array $ids): void
    {
        if ($ids !== []) {
            $connection->update($table, ['status' => self::STATUS_RETIRED], ['model_id IN (?)' => $ids]);
        }
    }

    /**
     * Rows of one group, oldest version first
     *
     * @param AdapterInterface $connection
     * @param string $code
     * @param int $storeId
     * @param bool $simulated
     * @param bool $lock SELECT ... FOR UPDATE (inside a transaction)
     * @return array[]
     */
    private function rows(AdapterInterface $connection, string $code, int $storeId, bool $simulated, bool $lock): array
    {
        $sql = 'SELECT * FROM ' . $connection->quoteIdentifier($this->resource->getTableName(self::TABLE))
            . ' WHERE model_code = ? AND store_id = ? AND is_simulated = ? ORDER BY version ASC'
            . ($lock ? ' FOR UPDATE' : '');
        return array_map(
            [self::class, 'normalise'],
            $connection->fetchAll($sql, [$code, $storeId, (int)$simulated])
        );
    }

    /**
     * Cast the numeric columns of a row
     *
     * @param array $row
     * @return array
     */
    private static function normalise(array $row): array
    {
        foreach (['model_id', 'store_id', 'version', 'data_points', 'needed', 'is_simulated'] as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = (int)$row[$column];
            }
        }
        $row['status'] = (string)($row['status'] ?? self::STATUS_RETIRED);
        return $row;
    }

    /**
     * Decode the JSON columns of a row (invalid JSON becomes an empty array)
     *
     * @param array $row
     * @return array
     */
    private function decode(array $row): array
    {
        foreach (['params', 'metrics'] as $column) {
            if (!array_key_exists($column, $row)) {
                continue;
            }
            $value = $row[$column];
            $decoded = [];
            if (is_string($value) && $value !== '') {
                try {
                    $decoded = $this->json->unserialize($value);
                } catch (\Throwable $e) {
                    $decoded = [];
                }
            }
            $row[$column] = is_array($decoded) ? $decoded : [];
        }
        return $row;
    }

    /**
     * Current UTC time 'Y-m-d H:i:s'
     *
     * @return string
     */
    private function now(): string
    {
        return (string)$this->dateTime->gmtDate('Y-m-d H:i:s');
    }

    /**
     * Throw for an unknown model code
     *
     * @param string $code
     * @return void
     */
    private static function assertCode(string $code): void
    {
        if (!in_array($code, self::MODEL_CODES, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown model code "%s".', $code));
        }
    }
}
