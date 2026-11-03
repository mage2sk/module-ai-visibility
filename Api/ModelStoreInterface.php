<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Api;

/**
 * Versioned learned models (panth_aiv_model).
 *
 * Per (model_code, store_id, is_simulated) at most one row is not retired: either the "active" version
 * (its params are used) or the newest "learning" version (built-in defaults are used and the row says what
 * is still needed). Saving a new version retires the previous one; saving "learning" while the newest row
 * is already "learning" updates that row in place, so daily runs during the learning phase do not use up
 * the version history. Reset retires every version (defaults apply again, history kept); Rollback
 * re-activates the newest retired version that was active before. At most KEEP_VERSIONS rows are kept per
 * model and store; the oldest retired ones are pruned.
 *
 * A Reset or Rollback is a merchant decision and holds for HOLD_DAYS days (metrics.held_until and
 * metrics.hold_reason on the re-activated row, or on the newest row after a Reset): until then the learning
 * runs of that model and store view (nightly and weekly, CLI included; dry runs still preview) keep the
 * version in use (or the built-in defaults after a Reset) and store nothing new; afterwards they learn and
 * activate new versions again.
 * ModelStore::holdEnd() over the rows of list() tells whether a hold is running.
 *
 * Rows are arrays with the table columns; "params" and "metrics" are decoded to arrays, numbers are ints.
 */
interface ModelStoreInterface
{
    public const TABLE = 'panth_aiv_model';

    public const MODEL_BASELINES = 'baselines';
    public const MODEL_HIDDEN = 'hidden';
    public const MODEL_READINESS = 'readiness';
    public const MODEL_EFFECTIVENESS = 'effectiveness';

    public const MODEL_CODES = [
        self::MODEL_BASELINES,
        self::MODEL_HIDDEN,
        self::MODEL_READINESS,
        self::MODEL_EFFECTIVENESS,
    ];

    public const STATUS_LEARNING = 'learning';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_RETIRED = 'retired';

    /**
     * Versions kept per model, store and is_simulated (the current one is never pruned)
     */
    public const KEEP_VERSIONS = 10;

    /**
     * Days a merchant Reset or Rollback is kept before the nightly learning run replaces it
     */
    public const HOLD_DAYS = 7;

    public const HOLD_RESET = 'reset';
    public const HOLD_ROLLBACK = 'rollback';

    /**
     * Active version, or null when the model is learning, was reset or never trained (use built-in defaults)
     *
     * @param string $code One of MODEL_CODES
     * @param int $storeId
     * @param bool $simulated
     * @return array|null
     */
    public function active(string $code, int $storeId, bool $simulated = false): ?array;

    /**
     * The one non-retired version (active, or the newest learning row), or null (never trained / reset)
     *
     * Use it for status texts such as "Learning - needs N more ...".
     *
     * @param string $code
     * @param int $storeId
     * @param bool $simulated
     * @return array|null
     */
    public function current(string $code, int $storeId, bool $simulated = false): ?array;

    /**
     * Store a training result; returns its version number
     *
     * STATUS_ACTIVE always creates a new version and retires the previous non-retired row. STATUS_LEARNING
     * updates the current learning row in place (same version) or creates a new version that retires an
     * active one (the model no longer has enough data, so defaults apply again).
     *
     * @param string $code One of MODEL_CODES
     * @param int $storeId
     * @param string $status STATUS_ACTIVE or STATUS_LEARNING
     * @param array $params Learned parameters (JSON-serialisable)
     * @param array $metrics Fit quality, data points, what is still needed (JSON-serialisable)
     * @param int $dataPoints
     * @param int $needed Data points still needed (0 when active)
     * @param bool $simulated
     * @return int Version
     * @throws \InvalidArgumentException unknown code or status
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
    ): int;

    /**
     * Retire every version (built-in defaults apply again; history is kept)
     *
     * @param string $code
     * @param int $storeId
     * @param bool $simulated
     * @return int Rows retired
     * @throws \InvalidArgumentException unknown code
     */
    public function reset(string $code, int $storeId, bool $simulated = false): int;

    /**
     * Re-activate the newest retired version that was active before the current one
     *
     * The current non-retired row (if any) is retired. False when there is no earlier active version.
     *
     * @param string $code
     * @param int $storeId
     * @param bool $simulated
     * @return bool
     * @throws \InvalidArgumentException unknown code
     */
    public function rollback(string $code, int $storeId, bool $simulated = false): bool;

    /**
     * Versions, newest first (params not decoded to keep lists light: "params" is omitted)
     *
     * @param string|null $code null for every model
     * @param int|null $storeId null for every store
     * @param bool $simulated
     * @param int $limit 1-500
     * @return array[]
     */
    public function list(?string $code = null, ?int $storeId = null, bool $simulated = false, int $limit = 50): array;

    /**
     * Remove retired versions beyond KEEP_VERSIONS per (model, store, is_simulated); used by the retention cron
     *
     * @return int Rows deleted
     */
    public function prune(): int;
}
