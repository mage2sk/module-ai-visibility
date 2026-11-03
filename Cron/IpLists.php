<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Cron;

use Panth\AiVisibility\Api\IpListUpdaterInterface;
use Panth\AiVisibility\Model\Config;
use Psr\Log\LoggerInterface;

/**
 * Refreshes the published bot IP lists (cron job panth_aiv_ip_lists).
 *
 * No request at all unless bot IP verification is switched on.
 */
class IpLists
{
    /**
     * @param IpListUpdaterInterface $updater
     * @param Config $config
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly IpListUpdaterInterface $updater,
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
            if (!$this->config->ipVerificationEnabled()) {
                return;
            }
            $this->updater->refresh();
        } catch (\Throwable $e) {
            $this->logger->warning('Panth AI Visibility: IP list refresh failed: ' . $e->getMessage());
        }
    }
}
