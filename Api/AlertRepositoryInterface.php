<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Api;

/**
 * Read / feedback access to panth_aiv_alert (real rows only: is_simulated = 0).
 *
 * Rows are arrays with the table columns; "details" is decoded from JSON to an array.
 * Feedback also tunes panth_aiv_series_tuning: "Not useful" multiplies the sensitivity of that
 * (store, series, type) by 0.7 (floor 0.5), "Useful" by 1.25 (cap 2.0).
 */
interface AlertRepositoryInterface
{
    public const TABLE = 'panth_aiv_alert';
    public const TUNING_TABLE = 'panth_aiv_series_tuning';

    public const TYPE_STOPPED = 'stopped';
    public const TYPE_SPIKE = 'spike';
    public const TYPE_ERRORS = 'errors';
    public const TYPE_SLOW = 'slow';
    public const TYPE_VISITS_DROP = 'visits_drop';

    public const TYPES = [
        self::TYPE_STOPPED,
        self::TYPE_SPIKE,
        self::TYPE_ERRORS,
        self::TYPE_SLOW,
        self::TYPE_VISITS_DROP,
    ];

    public const STATUS_OPEN = 'open';
    public const STATUS_ACKNOWLEDGED = 'acknowledged';
    public const STATUS_RESOLVED = 'resolved';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_ACKNOWLEDGED,
        self::STATUS_RESOLVED,
    ];

    public const FEEDBACK_USEFUL = 1;
    public const FEEDBACK_NOT_USEFUL = -1;

    /**
     * Days resolved alerts are kept by the retention cron
     */
    public const RESOLVED_RETENTION_DAYS = 180;

    /**
     * Open and acknowledged alerts, newest last_at first
     *
     * @param int|null $storeId null = every store view
     * @param int $limit 1-500
     * @return array[]
     */
    public function listOpen(?int $storeId, int $limit): array;

    /**
     * Latest alerts of any status, newest first_at first
     *
     * @param int $limit 1-500
     * @return array[]
     */
    public function listRecent(int $limit): array;

    /**
     * One alert, or null when it does not exist
     *
     * @param int $alertId
     * @return array|null
     */
    public function get(int $alertId): ?array;

    /**
     * Mark an open alert as acknowledged (it still resolves by itself after normal hours)
     *
     * @param int $alertId
     * @return void
     * @throws \Magento\Framework\Exception\LocalizedException unknown alert
     */
    public function acknowledge(int $alertId): void;

    /**
     * Store merchant feedback (FEEDBACK_USEFUL or FEEDBACK_NOT_USEFUL) and tune the series sensitivity
     *
     * @param int $alertId
     * @param int $value
     * @return void
     * @throws \Magento\Framework\Exception\LocalizedException invalid value or unknown alert
     */
    public function setFeedback(int $alertId, int $value): void;

    /**
     * Number of alerts per status: status => count (every status present, 0 when none)
     *
     * @param int|null $storeId Store view; null = all store views
     * @return array<string, int>
     */
    public function counts(?int $storeId = null): array;
}
