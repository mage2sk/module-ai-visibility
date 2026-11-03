<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Agent;

use Magento\Framework\App\ResourceConnection;
use Panth\AiVisibility\Model\Source\WebmcpTools;
use Psr\Log\LoggerInterface;

/**
 * Daily counts of browser agent (WebMCP) tool calls: panth_aiv_agent_daily.
 *
 * One row per (UTC day, store view, tool, is_simulated) with calls, errors (calls that returned an
 * error) and sessions (agent sessions whose FIRST tool call was this tool, so the sum over tools is the
 * number of agent sessions). record() is one INSERT ... ON DUPLICATE KEY UPDATE; it is only reached by
 * the collector's "mcp" beacon, which browsers send only after an agent called a tool (humans never do).
 */
class AgentWriter
{
    public const TABLE = 'panth_aiv_agent_daily';

    /**
     * Longest tool name (column length)
     */
    public const MAX_TOOL = 32;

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
     * Count one real tool call for today (UTC); never throws
     *
     * @param int $storeId
     * @param string $tool one of Model\Source\WebmcpTools::TOOLS
     * @param bool $ok false when the tool returned an error
     * @param bool $newSession true for the first tool call of an agent session
     * @return void
     */
    public function record(int $storeId, string $tool, bool $ok, bool $newSession): void
    {
        if (!WebmcpTools::isTool($tool) || strlen($tool) > self::MAX_TOOL) {
            return;
        }
        try {
            $connection = $this->resource->getConnection();
            $connection->query(
                'INSERT INTO ' . $connection->quoteIdentifier($this->resource->getTableName(self::TABLE))
                . ' (day, store_id, tool, calls, errors, sessions, is_simulated) VALUES (?, ?, ?, 1, ?, ?, 0)'
                . ' ON DUPLICATE KEY UPDATE calls = calls + 1, errors = errors + VALUES(errors),'
                . ' sessions = sessions + VALUES(sessions)',
                [gmdate('Y-m-d'), max(0, $storeId), $tool, $ok ? 0 : 1, $newSession ? 1 : 0]
            );
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] browser agent call could not be counted: ' . $e->getMessage());
        }
    }
}
