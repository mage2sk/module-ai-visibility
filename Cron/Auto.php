<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Cron;

use Panth\AiVisibility\Api\AutoActionRunnerInterface;
use Panth\AiVisibility\Model\Config;
use Psr\Log\LoggerInterface;

/**
 * Runs the selected auto-actions after the nightly recommendation engine (cron job panth_aiv_auto).
 *
 * Nothing happens unless the global kill switch auto_actions/enabled is on.
 */
class Auto
{
    /**
     * @param AutoActionRunnerInterface $runner
     * @param Config $config
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly AutoActionRunnerInterface $runner,
        private readonly Config $config,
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
            if (!$this->config->autoActionsEnabled()) {
                return;
            }
            $this->runner->run();
        } catch (\Throwable $e) {
            $this->logger->warning('Panth AI Visibility: auto-actions cron failed: ' . $e->getMessage());
        }
    }
}
