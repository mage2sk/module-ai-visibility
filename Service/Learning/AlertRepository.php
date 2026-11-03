<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\AlertRepositoryInterface;

/**
 * Alerts (panth_aiv_alert) and the sensitivity learned from merchant feedback (panth_aiv_series_tuning).
 *
 * The interface methods read and change real rows only (is_simulated = 0). The detector and the mailer use
 * the extra public methods below, which take the slice explicitly (simulated rows only exist in tests).
 * Feedback: "Not useful" multiplies the (store, series, type) sensitivity by 0.7, "Useful" by 1.25, kept
 * within 0.5..2.0. The alert remembers the sensitivity before its first answer and after its latest one
 * (details.sensitivity_before / sensitivity_after): changing the answer starts again from the value before,
 * so an answer that hit a bound is undone exactly. When other feedback changed the sensitivity in between,
 * the earlier factor is taken back out instead. Feedback runs in a transaction that locks the alert row and
 * the tuning row, so two clicks at the same time apply it once.
 */
class AlertRepository implements AlertRepositoryInterface
{
    public const NOT_USEFUL_FACTOR = 0.7;
    public const USEFUL_FACTOR = 1.25;
    public const DEFAULT_SENSITIVITY = 1.0;

    /**
     * Max rows per list
     */
    public const MAX_LIMIT = 500;

    /**
     * Emailed rows of a key looked at for the last email time (newest first; only rows with emailed_at match)
     */
    private const EMAIL_LOOKBACK_ROWS = 20;

    /**
     * Two sensitivities closer than this are the same value (the column keeps 3 decimals)
     */
    private const SENSITIVITY_EPSILON = 0.0005;

    /**
     * Decimal columns returned as floats
     */
    private const FLOAT_COLUMNS = ['observed', 'expected', 'expected_low', 'expected_high', 'p_value'];

    /**
     * Integer columns
     */
    private const INT_COLUMNS = [
        'alert_id', 'store_id', 'window_hours', 'occurrences', 'normal_streak', 'is_simulated',
    ];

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
     * New sensitivity after feedback (pure function)
     *
     * A changed answer ($previous set) with the sensitivity from before the earlier answer ($before) starts
     * from $before, which is exact even when the earlier answer was cut off at 0.5 or 2.0. Without $before the
     * earlier factor is divided back out of $current.
     *
     * @param float $current
     * @param int $feedback FEEDBACK_USEFUL or FEEDBACK_NOT_USEFUL
     * @param int|null $previous Feedback given earlier on the same alert (taken back out first)
     * @param float|null $before Sensitivity just before the earlier answer on the same alert
     * @return float
     */
    public static function tuneSensitivity(
        float $current,
        int $feedback,
        ?int $previous = null,
        ?float $before = null
    ): float {
        $factor = self::factor($feedback);
        if ($previous !== null && $previous !== 0) {
            if ($before !== null) {
                return round(AlertRules::clampSensitivity(AlertRules::clampSensitivity($before) * $factor), 3);
            }
            $factor /= self::factor($previous);
        }
        return round(AlertRules::clampSensitivity($current * $factor), 3);
    }

    /**
     * @inheritdoc
     */
    public function listOpen(?int $storeId, int $limit): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE))
            ->where('status IN (?)', [self::STATUS_OPEN, self::STATUS_ACKNOWLEDGED])
            ->where('is_simulated = ?', 0)
            ->order(['last_at DESC', 'alert_id DESC'])
            ->limit(self::limit($limit));
        if ($storeId !== null) {
            $select->where('store_id = ?', $storeId);
        }
        return array_map([$this, 'decode'], $connection->fetchAll($select));
    }

    /**
     * @inheritdoc
     */
    public function listRecent(int $limit): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE))
            ->where('is_simulated = ?', 0)
            ->order(['first_at DESC', 'alert_id DESC'])
            ->limit(self::limit($limit));
        return array_map([$this, 'decode'], $connection->fetchAll($select));
    }

    /**
     * @inheritdoc
     */
    public function get(int $alertId): ?array
    {
        $connection = $this->connection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from($this->table(self::TABLE))
                ->where('alert_id = ?', $alertId)
                ->where('is_simulated = ?', 0)
        );
        return is_array($row) && $row !== [] ? $this->decode($row) : null;
    }

    /**
     * @inheritdoc
     */
    public function acknowledge(int $alertId): void
    {
        if ($this->get($alertId) === null) {
            throw new LocalizedException(__('This alert no longer exists.'));
        }
        $this->connection()->update(
            $this->table(self::TABLE),
            ['status' => self::STATUS_ACKNOWLEDGED],
            ['alert_id = ?' => $alertId, 'status = ?' => self::STATUS_OPEN, 'is_simulated = ?' => 0]
        );
    }

    /**
     * @inheritdoc
     */
    public function setFeedback(int $alertId, int $value): void
    {
        if ($value !== self::FEEDBACK_USEFUL && $value !== self::FEEDBACK_NOT_USEFUL) {
            throw new LocalizedException(__('Feedback must be "Useful" or "Not useful".'));
        }
        $alert = $this->get($alertId);
        if ($alert === null) {
            throw new LocalizedException(__('This alert no longer exists.'));
        }
        if ($alert['feedback'] !== null && (int)$alert['feedback'] === $value) {
            return;
        }
        $connection = $this->connection();
        $now = $this->now();
        $connection->beginTransaction();
        try {
            // Read the alert again under a row lock: a second click running at the same time waits here and
            // then sees this answer, so the tuning factor is never applied twice.
            $alert = $this->lockedAlert($alertId) ?? $alert;
            $previous = $alert['feedback'] === null ? null : (int)$alert['feedback'];
            if ($previous === $value) {
                $connection->commit();
                return;
            }
            $store = (int)$alert['store_id'];
            $series = (string)$alert['series'];
            $type = (string)$alert['alert_type'];
            $current = $this->lockedSensitivity($store, $series, $type);
            $details = is_array($alert['details'] ?? null) ? $alert['details'] : [];
            $before = null;
            if ($previous === null) {
                $details['sensitivity_before'] = $current;
            } elseif (is_numeric($details['sensitivity_before'] ?? null)
                && is_numeric($details['sensitivity_after'] ?? null)
                && abs((float)$details['sensitivity_after'] - $current) < self::SENSITIVITY_EPSILON
            ) {
                // Nothing else changed the sensitivity since the earlier answer: start again from before it.
                $before = (float)$details['sensitivity_before'];
            } else {
                $details['sensitivity_before'] = round($current / self::factor($previous), 3);
            }
            $sensitivity = self::tuneSensitivity($current, $value, $previous, $before);
            $details['sensitivity_after'] = $sensitivity;
            $connection->update(
                $this->table(self::TABLE),
                ['feedback' => $value, 'feedback_at' => $now, 'details' => (string)$this->json->serialize($details)],
                ['alert_id = ?' => $alertId]
            );
            $connection->insertOnDuplicate(
                $this->table(self::TUNING_TABLE),
                [
                    'store_id' => $store,
                    'series' => $series,
                    'alert_type' => $type,
                    'sensitivity' => $sensitivity,
                    'updated_at' => $now,
                    'is_simulated' => 0,
                ],
                ['sensitivity', 'updated_at']
            );
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * Real alert row read with SELECT ... FOR UPDATE (inside a transaction), or null
     *
     * @param int $alertId
     * @return array|null
     */
    private function lockedAlert(int $alertId): ?array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE))
            ->where('alert_id = ?', $alertId)
            ->where('is_simulated = ?', 0);
        $select->forUpdate(true);
        $row = $connection->fetchRow($select);
        return is_array($row) && $row !== [] ? $this->decode($row) : null;
    }

    /**
     * Real sensitivity of a key read with SELECT ... FOR UPDATE (inside a transaction); 1.0 when never tuned
     *
     * @param int $storeId
     * @param string $series
     * @param string $type
     * @return float
     */
    private function lockedSensitivity(int $storeId, string $series, string $type): float
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TUNING_TABLE), ['sensitivity'])
            ->where('store_id = ?', $storeId)
            ->where('series = ?', $series)
            ->where('alert_type = ?', $type)
            ->where('is_simulated = ?', 0);
        $select->forUpdate(true);
        $value = $connection->fetchOne($select);
        return $value === false || $value === null ? self::DEFAULT_SENSITIVITY
            : AlertRules::clampSensitivity((float)$value);
    }

    /**
     * @inheritdoc
     */
    public function counts(?int $storeId = null): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE), ['status', 'n' => new Expression('COUNT(*)')])
            ->where('is_simulated = ?', 0)
            ->group('status');
        if ($storeId !== null) {
            $select->where('store_id = ?', $storeId);
        }
        foreach ($connection->fetchPairs($select) as $status => $n) {
            if (isset($counts[$status])) {
                $counts[$status] = (int)$n;
            }
        }
        return $counts;
    }

    /**
     * Sensitivity of one (store, series, type); 1.0 when never tuned
     *
     * @param int $storeId
     * @param string $series
     * @param string $type
     * @param bool $simulated
     * @return float
     */
    public function sensitivity(int $storeId, string $series, string $type, bool $simulated): float
    {
        $connection = $this->connection();
        $value = $connection->fetchOne(
            $connection->select()
                ->from($this->table(self::TUNING_TABLE), ['sensitivity'])
                ->where('store_id = ?', $storeId)
                ->where('series = ?', $series)
                ->where('alert_type = ?', $type)
                ->where('is_simulated = ?', (int)$simulated)
        );
        return $value === false || $value === null ? self::DEFAULT_SENSITIVITY : AlertRules::clampSensitivity(
            (float)$value
        );
    }

    /**
     * Every tuned sensitivity of a store view: "series|type" => sensitivity
     *
     * @param int $storeId
     * @param bool $simulated
     * @return array<string, float>
     */
    public function sensitivities(int $storeId, bool $simulated): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TUNING_TABLE), ['series', 'alert_type', 'sensitivity'])
            ->where('store_id = ?', $storeId)
            ->where('is_simulated = ?', (int)$simulated);
        $out = [];
        foreach ($connection->fetchAll($select) as $row) {
            $out[$row['series'] . '|' . $row['alert_type']] = AlertRules::clampSensitivity((float)$row['sensitivity']);
        }
        return $out;
    }

    /**
     * Open and acknowledged alerts of a store view: "series|type" => row (newest per key)
     *
     * @param int $storeId
     * @param bool $simulated
     * @return array<string, array>
     */
    public function openByKey(int $storeId, bool $simulated): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE))
            ->where('store_id = ?', $storeId)
            ->where('status IN (?)', [self::STATUS_OPEN, self::STATUS_ACKNOWLEDGED])
            ->where('is_simulated = ?', (int)$simulated)
            ->order('alert_id ASC');
        $out = [];
        foreach ($connection->fetchAll($select) as $row) {
            $row = $this->decode($row);
            $out[$row['series'] . '|' . $row['alert_type']] = $row;
        }
        return $out;
    }

    /**
     * Last checked hour of the newest alert of every key of a store view, any status: "series|type" => hour
     *
     * @param int $storeId
     * @param bool $simulated
     * @return array<string, string>
     */
    public function lastCheckedByKey(int $storeId, bool $simulated): array
    {
        $connection = $this->connection();
        $table = $this->table(self::TABLE);
        $newest = $connection->select()
            ->from($table, ['id' => new Expression('MAX(alert_id)')])
            ->where('store_id = ?', $storeId)
            ->where('is_simulated = ?', (int)$simulated)
            ->group(['series', 'alert_type']);
        $select = $connection->select()
            ->from(['a' => $table], ['series', 'alert_type', 'last_at', 'details'])
            ->join(['n' => $newest], 'n.id = a.alert_id', []);
        $out = [];
        foreach ($connection->fetchAll($select) as $row) {
            $details = $this->decodeDetails($row['details'] ?? null);
            $checked = (string)($details['checked_at'] ?? $row['last_at'] ?? '');
            if ($checked !== '') {
                $out[$row['series'] . '|' . $row['alert_type']] = $checked;
            }
        }
        return $out;
    }

    /**
     * Insert an alert row; returns its ID
     *
     * @param array $fields Columns (details as array)
     * @return int
     */
    public function insert(array $fields): int
    {
        $connection = $this->connection();
        $connection->insert($this->table(self::TABLE), $this->encode($fields));
        return (int)$connection->lastInsertId($this->table(self::TABLE));
    }

    /**
     * Update an alert row
     *
     * @param int $alertId
     * @param array $fields Columns (details as array)
     * @return void
     */
    public function update(int $alertId, array $fields): void
    {
        if ($fields === []) {
            return;
        }
        $this->connection()->update($this->table(self::TABLE), $this->encode($fields), ['alert_id = ?' => $alertId]);
    }

    /**
     * Latest email time (Unix) of a (store, series, type), or null
     *
     * Only rows that were emailed are read, so any number of later throttled alerts of the key cannot hide
     * the last email.
     *
     * @param int $storeId
     * @param string $series
     * @param string $type
     * @return int|null
     */
    public function lastEmailedAt(int $storeId, string $series, string $type): ?int
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE), ['details'])
            ->where('store_id = ?', $storeId)
            ->where('series = ?', $series)
            ->where('alert_type = ?', $type)
            ->where('is_simulated = ?', 0)
            ->where('details LIKE ?', '%"emailed_at"%')
            ->order('alert_id DESC')
            ->limit(self::EMAIL_LOOKBACK_ROWS);
        $latest = null;
        foreach ($connection->fetchCol($select) as $details) {
            $decoded = $this->decodeDetails($details);
            $ts = isset($decoded['emailed_at']) ? strtotime((string)$decoded['emailed_at'] . ' UTC') : false;
            if ($ts !== false && ($latest === null || $ts > $latest)) {
                $latest = $ts;
            }
        }
        return $latest;
    }

    /**
     * Remember that an alert was emailed
     *
     * @param int $alertId
     * @param string $at 'Y-m-d H:i:s' (UTC)
     * @return void
     */
    public function markEmailed(int $alertId, string $at): void
    {
        $alert = $this->get($alertId);
        if ($alert === null) {
            return;
        }
        $details = $alert['details'];
        $details['emailed_at'] = $at;
        $this->update($alertId, ['details' => $details]);
    }

    /**
     * Typed row with decoded details
     *
     * @param array $row
     * @return array
     */
    public function decode(array $row): array
    {
        foreach (self::INT_COLUMNS as $column) {
            if (array_key_exists($column, $row) && $row[$column] !== null) {
                $row[$column] = (int)$row[$column];
            }
        }
        foreach (self::FLOAT_COLUMNS as $column) {
            if (array_key_exists($column, $row) && $row[$column] !== null) {
                $row[$column] = (float)$row[$column];
            }
        }
        if (array_key_exists('feedback', $row) && $row['feedback'] !== null) {
            $row['feedback'] = (int)$row['feedback'];
        }
        $row['details'] = $this->decodeDetails($row['details'] ?? null);
        return $row;
    }

    /**
     * Details JSON to array ([] when empty or invalid)
     *
     * @param mixed $details
     * @return array
     */
    private function decodeDetails($details): array
    {
        if (is_array($details)) {
            return $details;
        }
        if (!is_string($details) || $details === '') {
            return [];
        }
        try {
            $decoded = $this->json->unserialize($details);
        } catch (\Throwable $e) {
            return [];
        }
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Row for writing: details encoded
     *
     * @param array $fields
     * @return array
     */
    private function encode(array $fields): array
    {
        if (array_key_exists('details', $fields)) {
            $fields['details'] = is_array($fields['details']) ? (string)$this->json->serialize($fields['details'])
                : $fields['details'];
        }
        return $fields;
    }

    /**
     * Factor of one feedback value
     *
     * @param int $feedback
     * @return float
     */
    private static function factor(int $feedback): float
    {
        return $feedback === self::FEEDBACK_USEFUL ? self::USEFUL_FACTOR : self::NOT_USEFUL_FACTOR;
    }

    /**
     * Limit within 1..MAX_LIMIT
     *
     * @param int $limit
     * @return int
     */
    private static function limit(int $limit): int
    {
        return max(1, min(self::MAX_LIMIT, $limit));
    }

    /**
     * Current UTC time
     *
     * @return string
     */
    private function now(): string
    {
        return (string)$this->dateTime->gmtDate('Y-m-d H:i:s');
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
