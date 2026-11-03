<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Api;

/**
 * Hourly anomaly detection against the learned normal levels (runs right after the hourly rollup).
 */
interface AlertDetectorInterface
{
    /**
     * Detect anomalies for the latest complete hours up to (and including) $asOfHour
     *
     * No-op (zeros and a reason) when alerts are disabled or the baselines model is still learning.
     * "alerts" lists the alerts opened or updated in this run (rows shaped like AlertRepositoryInterface rows,
     * without alert_id on dry runs); "reason" is '' or why nothing ran.
     *
     * @param string|null $asOfHour 'Y-m-d H:00:00' (UTC) of the last complete hour, null = latest complete hour
     * @param int|null $storeId null = every store view
     * @param bool $dryRun Detect and return, write nothing, send nothing
     * @param bool $simulated Use simulated hourly rows and baselines (tests / CLI previews with --dry-run)
     * @return array{opened: int, updated: int, resolved: int, checked: int, alerts: array[], reason: string}
     */
    public function detect(
        ?string $asOfHour = null,
        ?int $storeId = null,
        bool $dryRun = false,
        bool $simulated = false
    ): array;
}
