<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Report;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Panth\AiVisibility\Model\Source\WebmcpTools;
use Panth\AiVisibility\Observer\AttributeOrder;
use Panth\AiVisibility\Service\Agent\AgentWriter;

/**
 * Read-only browser agent (WebMCP) figures for the dashboard card, the agent_daily CSV and the weekly email.
 *
 * Tool figures come from panth_aiv_agent_daily; orders and revenue from panth_aiv_order rows with channel
 * "webmcp" joined to sales_order (by the order's created_at, canceled orders left out, base_grand_total),
 * kept apart from confirmed referral and probable AI figures. Same filters as ReportRepository: inclusive
 * UTC day range, store view (0 = all), simulated rows only when $includeSim is true.
 */
class AgentReport
{
    public const TABLE = AgentWriter::TABLE;

    /**
     * Most rows dailyRows() returns (400 days x a few store views x 4 tools stays far below it)
     */
    public const MAX_DAILY_ROWS = 50000;

    private const STATE_CANCELED = 'canceled';

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * Calls, errors and sessions per tool (tools without rows are left out)
     *
     * Known tools come first in WebmcpTools::TOOLS order, any other stored tool name after them by name.
     *
     * @param DateRange $range
     * @param int $storeId
     * @param bool $includeSim
     * @return array<string, array{calls: int, errors: int, sessions: int}>
     */
    public function toolStats(DateRange $range, int $storeId, bool $includeSim): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from(['d' => $this->table(self::TABLE)], [
                'tool' => 'd.tool',
                'calls' => new Expression('COALESCE(SUM(d.calls), 0)'),
                'errors' => new Expression('COALESCE(SUM(d.errors), 0)'),
                'sessions' => new Expression('COALESCE(SUM(d.sessions), 0)'),
            ])
            ->group('d.tool');
        $this->applyDailyFilters($select, 'd', $range, $storeId, $includeSim);

        $stats = [];
        foreach ($connection->fetchAll($select) as $row) {
            $tool = (string)($row['tool'] ?? '');
            $calls = max(0, (int)($row['calls'] ?? 0));
            $sessions = max(0, (int)($row['sessions'] ?? 0));
            if ($tool === '' || ($calls === 0 && $sessions === 0)) {
                continue;
            }
            $stats[$tool] = [
                'calls' => $calls,
                'errors' => min($calls, max(0, (int)($row['errors'] ?? 0))),
                'sessions' => $sessions,
            ];
        }
        $rank = array_flip(WebmcpTools::TOOLS);
        uksort($stats, static function ($a, $b) use ($rank): int {
            return [$rank[$a] ?? PHP_INT_MAX, (string)$a] <=> [$rank[$b] ?? PHP_INT_MAX, (string)$b];
        });
        return $stats;
    }

    /**
     * Totals: calls, read-tool errors and error share, agent sessions, add-to-carts added and not added
     *
     * Agent sessions are counted on the row of the first tool of a session, so the sum over tools is the
     * number of sessions. The add_to_cart beacon sends ok = 0 for every add that did not happen (declined,
     * unsupported product, refused by the store, not found), which is not a tool failure: those are reported
     * as "not added" and kept out of errors and the error share, which cover the read tools only
     * (error_share = read-tool errors / read-tool calls). add_to_cart = items actually added.
     *
     * @param DateRange $range
     * @param int $storeId
     * @param bool $includeSim
     * @return array{calls: int, errors: int, error_share: float, sessions: int, add_to_cart: int, not_added: int}
     */
    public function totals(DateRange $range, int $storeId, bool $includeSim): array
    {
        return self::sumStats($this->toolStats($range, $storeId, $includeSim));
    }

    /**
     * Totals of toolStats() rows (see totals())
     *
     * @param array<string, array{calls: int, errors: int, sessions: int}> $stats
     * @return array{calls: int, errors: int, error_share: float, sessions: int, add_to_cart: int, not_added: int}
     */
    public static function sumStats(array $stats): array
    {
        $totals = [
            'calls' => 0,
            'errors' => 0,
            'error_share' => 0.0,
            'sessions' => 0,
            'add_to_cart' => 0,
            'not_added' => 0,
        ];
        $readCalls = 0;
        foreach ($stats as $tool => $row) {
            $calls = max(0, (int)$row['calls']);
            $errors = min($calls, max(0, (int)$row['errors']));
            $totals['calls'] += $calls;
            $totals['sessions'] += (int)$row['sessions'];
            if ((string)$tool === WebmcpTools::TOOL_ADD_TO_CART) {
                $totals['add_to_cart'] += $calls - $errors;
                $totals['not_added'] += $errors;
                continue;
            }
            $readCalls += $calls;
            $totals['errors'] += $errors;
        }
        if ($readCalls > 0) {
            $totals['error_share'] = round($totals['errors'] / $readCalls, 4);
        }
        return $totals;
    }

    /**
     * Orders and revenue with channel webmcp
     *
     * @param DateRange $range
     * @param int $storeId
     * @param bool $includeSim
     * @return array{orders: int, revenue: float}
     */
    public function orderTotals(DateRange $range, int $storeId, bool $includeSim): array
    {
        $select = $this->orderSelect($range, $storeId, $includeSim, [
            'orders' => new Expression('COUNT(*)'),
            'revenue' => new Expression('COALESCE(SUM(so.base_grand_total), 0)'),
        ]);
        $row = $this->connection()->fetchRow($select) ?: [];
        return ['orders' => (int)($row['orders'] ?? 0), 'revenue' => (float)($row['revenue'] ?? 0)];
    }

    /**
     * Daily rows for the agent_daily CSV, oldest first
     *
     * Real and simulated rows of the same day, store view and tool are added up when both are included.
     *
     * @param DateRange $range
     * @param int $storeId
     * @param bool $includeSim
     * @return array<int, array{day: string, store_id: int, tool: string, calls: int, errors: int, sessions: int}>
     */
    public function dailyRows(DateRange $range, int $storeId, bool $includeSim): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from(['d' => $this->table(self::TABLE)], [
                'day' => 'd.day',
                'store_id' => 'd.store_id',
                'tool' => 'd.tool',
                'calls' => new Expression('COALESCE(SUM(d.calls), 0)'),
                'errors' => new Expression('COALESCE(SUM(d.errors), 0)'),
                'sessions' => new Expression('COALESCE(SUM(d.sessions), 0)'),
            ])
            ->group(['d.day', 'd.store_id', 'd.tool'])
            ->order(['d.day ASC', 'd.store_id ASC', 'd.tool ASC'])
            ->limit(self::MAX_DAILY_ROWS);
        $this->applyDailyFilters($select, 'd', $range, $storeId, $includeSim);

        $rows = [];
        foreach ($connection->fetchAll($select) as $row) {
            $calls = max(0, (int)($row['calls'] ?? 0));
            $rows[] = [
                'day' => substr((string)($row['day'] ?? ''), 0, 10),
                'store_id' => (int)($row['store_id'] ?? 0),
                'tool' => (string)($row['tool'] ?? ''),
                'calls' => $calls,
                // Capped at the calls like toolStats(), so the CSV and the card never disagree.
                'errors' => min($calls, max(0, (int)($row['errors'] ?? 0))),
                'sessions' => max(0, (int)($row['sessions'] ?? 0)),
            ];
        }
        return $rows;
    }

    /**
     * Whether there is any tool call or webmcp order in the range (weekly email block, empty state)
     *
     * @param DateRange $range
     * @param int $storeId
     * @param bool $includeSim
     * @return bool
     */
    public function hasActivity(DateRange $range, int $storeId, bool $includeSim): bool
    {
        $connection = $this->connection();
        $calls = $connection->select()
            ->from(['d' => $this->table(self::TABLE)], ['found' => new Expression('1')])
            ->where('d.calls > ?', 0)
            ->limit(1);
        $this->applyDailyFilters($calls, 'd', $range, $storeId, $includeSim);
        if ((bool)$connection->fetchOne($calls)) {
            return true;
        }
        $orders = $this->orderSelect($range, $storeId, $includeSim, ['found' => new Expression('1')])->limit(1);
        return (bool)$connection->fetchOne($orders);
    }

    /**
     * Day range, store and simulation filters on the daily table
     *
     * @param Select $select
     * @param string $alias
     * @param DateRange $range
     * @param int $storeId
     * @param bool $includeSim
     * @return void
     */
    private function applyDailyFilters(Select $select, string $alias, DateRange $range, int $storeId, bool $includeSim): void
    {
        $select->where($alias . '.day >= ?', $range->from())
            ->where($alias . '.day <= ?', $range->to());
        if ($storeId > 0) {
            $select->where($alias . '.store_id = ?', $storeId);
        }
        if (!$includeSim) {
            $select->where($alias . '.is_simulated = ?', 0);
        }
    }

    /**
     * Not canceled webmcp orders whose order date is inside the range
     *
     * @param DateRange $range
     * @param int $storeId
     * @param bool $includeSim
     * @param array $columns
     * @return Select
     */
    private function orderSelect(DateRange $range, int $storeId, bool $includeSim, array $columns): Select
    {
        $select = $this->connection()->select()
            ->from(['o' => $this->table(ReportRepository::ORDER_TABLE)], $columns)
            ->join(['so' => $this->table(ReportRepository::SALES_ORDER_TABLE)], 'so.entity_id = o.order_id', [])
            ->where('o.channel = ?', AttributeOrder::CHANNEL_WEBMCP)
            ->where('so.created_at >= ?', $range->startDateTime())
            ->where('so.created_at < ?', $range->endDateTimeExclusive())
            ->where('(so.state IS NULL OR so.state <> ?)', self::STATE_CANCELED);
        if ($storeId > 0) {
            $select->where('so.store_id = ?', $storeId);
        }
        if (!$includeSim) {
            $select->where('o.is_simulated = ?', 0);
        }
        return $select;
    }

    /**
     * Default connection
     *
     * @return AdapterInterface
     */
    private function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /**
     * Prefixed table name
     *
     * @param string $name
     * @return string
     */
    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }
}
