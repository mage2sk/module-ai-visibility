<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Api;

/**
 * Common shape of a model training run (baselines, hidden traffic, readiness, effectiveness).
 *
 * A run returns one summary per store view it looked at, keyed by store ID:
 *   [
 *     'store_id'    => int,
 *     'status'      => STATUS_ACTIVE | STATUS_LEARNING | STATUS_SKIPPED,
 *     'version'     => int|null (model version written, null on dry runs and skips),
 *     'data_points' => int,
 *     'needed'      => int (0 when active),
 *     'message'     => string (one plain-language line, e.g. "Learning - needs 9 more days of data"),
 *     'details'     => array (optional extra numbers for CLI output),
 *   ]
 * A dry run computes everything and writes nothing. Simulated runs read and write only is_simulated = 1 rows
 * and are only allowed together with a dry run from the CLI (the services accept the flag for tests).
 * Implementations never throw for data problems; they return STATUS_SKIPPED with a message.
 */
interface LearnerInterface
{
    public const STATUS_ACTIVE = ModelStoreInterface::STATUS_ACTIVE;
    public const STATUS_LEARNING = ModelStoreInterface::STATUS_LEARNING;
    public const STATUS_SKIPPED = 'skipped';

    /**
     * Train the model for one store view or every store view
     *
     * @param int|null $storeId null = every store view
     * @param bool $dryRun
     * @param bool $simulated
     * @return array<int, array> Summary per store view
     */
    public function learn(?int $storeId = null, bool $dryRun = false, bool $simulated = false): array;
}
