<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Report;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Panth\AiVisibility\Service\Report\AgentReport;
use Panth\AiVisibility\Service\Report\DateRange;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Browser agent (WebMCP) read model: filters, sums and the separate webmcp order channel.
 */
class AgentReportTest extends TestCase
{
    /**
     * Recorded builder calls per select: list of [method, args]
     *
     * @var array<int, array<int, array{0: string, 1: array}>>
     */
    private array $calls = [];

    /**
     * @var AdapterInterface&Stub
     */
    private $connection;

    private AgentReport $report;

    private DateRange $range;

    protected function setUp(): void
    {
        $this->calls = [];
        $this->connection = $this->createStub(AdapterInterface::class);
        $this->connection->method('select')->willReturnCallback(fn () => $this->recordingSelect());
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnCallback(static fn ($name) => 'pfx_' . $name);
        $this->report = new AgentReport($resource);
        $this->range = new DateRange('2026-10-01', '2026-10-07', DateRange::PERIOD_CUSTOM);
    }

    public function testToolStatsFilterDayRangeStoreAndRealRowsAndSortKnownToolsFirst(): void
    {
        $this->connection->method('fetchAll')->willReturn([
            ['tool' => 'zz_unknown', 'calls' => '1', 'errors' => '1', 'sessions' => '0'],
            ['tool' => 'add_to_cart', 'calls' => '5', 'errors' => '1', 'sessions' => '0'],
            ['tool' => 'search_products', 'calls' => '20', 'errors' => '2', 'sessions' => '6'],
            ['tool' => 'get_cart', 'calls' => '0', 'errors' => '0', 'sessions' => '0'],
            ['tool' => 'get_product', 'calls' => '3', 'errors' => '9', 'sessions' => '1'],
        ]);

        $stats = $this->report->toolStats($this->range, 2, false);

        $this->assertSame(['search_products', 'get_product', 'add_to_cart', 'zz_unknown'], array_keys($stats));
        $this->assertSame(['calls' => 20, 'errors' => 2, 'sessions' => 6], $stats['search_products']);
        $this->assertSame(3, $stats['get_product']['errors'], 'errors never exceed calls');
        $this->assertSame('pfx_panth_aiv_agent_daily', array_values($this->call(0, 'from')[0])[0]);
        $this->assertSame('d.tool', $this->call(0, 'group')[0]);
        $wheres = $this->wheres(0);
        $this->assertContains(['d.day >= ?', '2026-10-01'], $wheres);
        $this->assertContains(['d.day <= ?', '2026-10-07'], $wheres);
        $this->assertContains(['d.store_id = ?', 2], $wheres);
        $this->assertContains(['d.is_simulated = ?', 0], $wheres);
    }

    public function testAllStoresWithSimulatedRowsDropThoseFilters(): void
    {
        $this->connection->method('fetchAll')->willReturn([]);
        $this->assertSame([], $this->report->toolStats($this->range, 0, true));
        $conditions = array_column($this->wheres(0), 0);
        $this->assertNotContains('d.store_id = ?', $conditions);
        $this->assertNotContains('d.is_simulated = ?', $conditions);
        $this->assertContains('d.day >= ?', $conditions);
    }

    public function testTotalsSumSessionsErrorShareAndSuccessfulAddToCarts(): void
    {
        $this->connection->method('fetchAll')->willReturn([
            ['tool' => 'search_products', 'calls' => '30', 'errors' => '3', 'sessions' => '8'],
            ['tool' => 'add_to_cart', 'calls' => '10', 'errors' => '4', 'sessions' => '2'],
        ]);

        $this->assertSame(
            ['calls' => 40, 'errors' => 3, 'error_share' => 0.1, 'sessions' => 10, 'add_to_cart' => 6, 'not_added' => 4],
            $this->report->totals($this->range, 1, false)
        );
        $this->assertSame(
            ['calls' => 0, 'errors' => 0, 'error_share' => 0.0, 'sessions' => 0, 'add_to_cart' => 0, 'not_added' => 0],
            AgentReport::sumStats([])
        );
    }

    public function testOrderTotalsReadOnlyWebmcpOrdersJoinedToSalesOrder(): void
    {
        $this->connection->method('fetchRow')->willReturn(['orders' => '3', 'revenue' => '149.90']);

        $this->assertSame(['orders' => 3, 'revenue' => 149.9], $this->report->orderTotals($this->range, 1, false));

        $this->assertSame('pfx_panth_aiv_order', array_values($this->call(0, 'from')[0])[0]);
        $join = $this->call(0, 'join');
        $this->assertSame(['so' => 'pfx_sales_order'], $join[0]);
        $this->assertSame('so.entity_id = o.order_id', $join[1]);
        $wheres = $this->wheres(0);
        $this->assertContains(['o.channel = ?', 'webmcp'], $wheres);
        $this->assertContains(['so.created_at >= ?', '2026-10-01 00:00:00'], $wheres);
        $this->assertContains(['so.created_at < ?', '2026-10-08 00:00:00'], $wheres);
        $this->assertContains(['(so.state IS NULL OR so.state <> ?)', 'canceled'], $wheres);
        $this->assertContains(['so.store_id = ?', 1], $wheres);
        $this->assertContains(['o.is_simulated = ?', 0], $wheres);
    }

    public function testOrderTotalsWithSimulatedRowsForAllStores(): void
    {
        $this->connection->method('fetchRow')->willReturn(false);
        $this->assertSame(['orders' => 0, 'revenue' => 0.0], $this->report->orderTotals($this->range, 0, true));
        $conditions = array_column($this->wheres(0), 0);
        $this->assertNotContains('so.store_id = ?', $conditions);
        $this->assertNotContains('o.is_simulated = ?', $conditions);
        $this->assertContains('o.channel = ?', $conditions);
    }

    public function testDailyRowsAreGroupedOldestFirstAndTyped(): void
    {
        $this->connection->method('fetchAll')->willReturn([
            ['day' => '2026-10-01', 'store_id' => '1', 'tool' => 'get_cart', 'calls' => '4', 'errors' => '0', 'sessions' => '2'],
        ]);

        $this->assertSame(
            [['day' => '2026-10-01', 'store_id' => 1, 'tool' => 'get_cart', 'calls' => 4, 'errors' => 0, 'sessions' => 2]],
            $this->report->dailyRows($this->range, 1, false)
        );
        $this->assertSame(['d.day', 'd.store_id', 'd.tool'], $this->call(0, 'group')[0]);
        $this->assertSame(['d.day ASC', 'd.store_id ASC', 'd.tool ASC'], $this->call(0, 'order')[0]);
        $this->assertSame(AgentReport::MAX_DAILY_ROWS, $this->call(0, 'limit')[0]);
        $this->assertContains(['d.is_simulated = ?', 0], $this->wheres(0));
        $this->assertContains(['d.store_id = ?', 1], $this->wheres(0));
    }

    public function testHasActivityFromToolCalls(): void
    {
        $this->connection->method('fetchOne')->willReturn('1');
        $this->assertTrue($this->report->hasActivity($this->range, 0, false));
        $this->assertCount(1, $this->calls, 'orders are not read when tool calls exist');
        $this->assertContains(['d.calls > ?', 0], $this->wheres(0));
        $this->assertContains(['d.is_simulated = ?', 0], $this->wheres(0));
    }

    public function testHasActivityFromWebmcpOrdersOnly(): void
    {
        $answers = [false, '1'];
        $this->connection->method('fetchOne')->willReturnCallback(function () use (&$answers) {
            return array_shift($answers);
        });
        $this->assertTrue($this->report->hasActivity($this->range, 2, false));
        $this->assertContains(['o.channel = ?', 'webmcp'], $this->wheres(1));
        $this->assertContains(['so.store_id = ?', 2], $this->wheres(1));
    }

    public function testNoActivity(): void
    {
        $this->connection->method('fetchOne')->willReturn(false);
        $this->assertFalse($this->report->hasActivity($this->range, 0, true));
    }

    private function recordingSelect(): Select
    {
        $index = count($this->calls);
        $this->calls[$index] = [];
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'group', 'order', 'limit', 'join', 'joinLeft', 'columns'] as $method) {
            $select->method($method)->willReturnCallback(
                function (...$args) use ($select, $index, $method) {
                    $this->calls[$index][] = [$method, $args];
                    return $select;
                }
            );
        }
        return $select;
    }

    /**
     * Where conditions of a select as [condition, value]
     *
     * @param int $index
     * @return array
     */
    private function wheres(int $index): array
    {
        $result = [];
        foreach ($this->calls[$index] ?? [] as [$method, $args]) {
            if ($method === 'where') {
                $result[] = [$args[0], $args[1] ?? null];
            }
        }
        return $result;
    }

    /**
     * Arguments of the first call of a builder method on a select
     *
     * @param int $index
     * @param string $method
     * @return array
     */
    private function call(int $index, string $method): array
    {
        foreach ($this->calls[$index] ?? [] as [$name, $args]) {
            if ($name === $method) {
                return $args;
            }
        }
        $this->fail('No ' . $method . ' call on select ' . $index);
    }
}
