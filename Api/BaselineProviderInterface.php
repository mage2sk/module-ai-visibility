<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Api;

/**
 * Read access to the learned normal levels.
 */
interface BaselineProviderInterface
{
    /**
     * Normal level of a series for the ISO weekday and hour of a UTC hour
     *
     * Null while the baselines model is learning (or was reset) or when the series has no baseline.
     *
     * @param int $storeId
     * @param string $series Series key (see HourlyRollupInterface)
     * @param string $hourUtc 'Y-m-d H:00:00' (UTC)
     * @param bool $simulated
     * @return array{median: float, spread: float, samples: int}|null
     */
    public function expected(int $storeId, string $series, string $hourUtc, bool $simulated = false): ?array;
}
