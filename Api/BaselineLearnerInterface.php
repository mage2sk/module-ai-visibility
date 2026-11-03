<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Api;

/**
 * Learns the normal level of every hourly series per ISO weekday and UTC hour (panth_aiv_baseline).
 *
 * Median of the same slot over learning/baseline_weeks weeks, spread = 1.4826 x MAD floored at sqrt(median);
 * slots with fewer than 3 samples fall back to the hour-of-day median over all weekdays. Status "learning"
 * until learning/min_weeks of hourly data exist (no alerts fire meanwhile). Model code "baselines".
 */
interface BaselineLearnerInterface extends LearnerInterface
{
    public const TABLE = 'panth_aiv_baseline';
}
