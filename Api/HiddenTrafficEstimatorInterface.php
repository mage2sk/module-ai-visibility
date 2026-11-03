<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Api;

/**
 * Hidden (referrer-less) AI traffic estimate, model code "hidden".
 *
 * learn() fits the lag model (window L from confirmed visits that follow a live fetch of a linked bot on
 * the same path), computes the excess of direct landings inside fetch windows and writes daily rows to
 * panth_aiv_estimate_daily (source "all" plus attributable sources). Estimates are never added to the
 * confirmed visit numbers anywhere.
 */
interface HiddenTrafficEstimatorInterface extends LearnerInterface
{
    public const TABLE = 'panth_aiv_estimate_daily';

    /**
     * Source code of the store-wide row
     */
    public const SOURCE_ALL = 'all';

    /**
     * Summary of the last N days of a store view (real rows only)
     *
     * status = LearnerInterface::STATUS_ACTIVE or STATUS_LEARNING; "days" = daily "all" rows
     * (day, confirmed, estimated, est_low, est_high), "sources" = per-source totals.
     *
     * @param int $storeId
     * @param int $days 1-90
     * @return array{status: string, needed: int, confirmed: int, estimated: float, low: float, high: float,
     *               days: array[], sources: array[]}
     */
    public function latest(int $storeId, int $days): array;
}
