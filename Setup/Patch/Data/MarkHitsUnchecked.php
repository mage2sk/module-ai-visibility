<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Setup\Patch\Data;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Psr\Log\LoggerInterface;

/**
 * Upgrade to 1.2: panth_aiv_hit.verified became nullable (NULL = IP not checked). Before 1.2 no hit was ever
 * checked, so the 0 values written until then mean "not checked" and are set to NULL; otherwise they would
 * count as "IP not in the published list". Only raw hit rows still inside the hit retention exist.
 * A failure is logged; the patch never stops setup:upgrade.
 */
class MarkHitsUnchecked implements DataPatchInterface
{
    public const TABLE = 'panth_aiv_hit';

    /**
     * @param ResourceConnection $resource
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritdoc
     */
    public function apply()
    {
        try {
            $this->resource->getConnection()->update(
                $this->resource->getTableName(self::TABLE),
                ['verified' => null],
                ['verified = ?' => 0]
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Panth AI Visibility: marking old hits as not IP-checked failed: ' . $e->getMessage());
        }
        return $this;
    }

    /**
     * @inheritdoc
     */
    public static function getDependencies()
    {
        return [];
    }

    /**
     * @inheritdoc
     */
    public function getAliases()
    {
        return [];
    }
}
