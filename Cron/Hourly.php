<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Cron;

use Panth\AiVisibility\Api\AlertDetectorInterface;
use Panth\AiVisibility\Api\HourlyRollupInterface;
use Psr\Log\LoggerInterface;

/**
 * Rolls up the previous complete hours, then runs the alert detection (cron job panth_aiv_hourly).
 *
 * A failing rollup does not stop the detection (it then works on the hours rolled up before).
 */
class Hourly
{
    /**
     * @param HourlyRollupInterface $rollup
     * @param AlertDetectorInterface $detector
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly HourlyRollupInterface $rollup,
        private readonly AlertDetectorInterface $detector,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Run the job; never throws
     *
     * @return void
     */
    public function execute(): void
    {
        try {
            $this->rollup->rollHours();
        } catch (\Throwable $e) {
            $this->logger->warning('Panth AI Visibility: hourly rollup failed: ' . $e->getMessage());
        }
        try {
            $this->detector->detect();
        } catch (\Throwable $e) {
            $this->logger->warning('Panth AI Visibility: alert detection failed: ' . $e->getMessage());
        }
    }
}
