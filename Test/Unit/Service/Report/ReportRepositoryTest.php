<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Report;

use Panth\AiVisibility\Service\BotClassifier;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\RuleProvider;
use Panth\AiVisibility\Model\Source\Category;
use Panth\AiVisibility\Service\Report\BotDirectory;
use Panth\AiVisibility\Service\Report\DateRange;
use Panth\AiVisibility\Service\Report\ReportRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ReportRepositoryTest extends TestCase
{
    /**
     * Recorded calls per select: list of [method, args]
     *
     * @var array<int, array<int, array{0: string, 1: array}>>
     */
    private array $calls = [];

    /**
     * @var AdapterInterface&MockObject
     */
    private $connection;

    /**
     * @var ReportRepository
     */
    private ReportRepository $repository;

    /**
     * @var DateRange
     */
    private DateRange $range;

    protected function setUp(): void
    {
        $this->connection = $this->createStub(AdapterInterface::class);
        $this->connection->method('select')->willReturnCallback(fn () => $this->recordingSelect());
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnCallback(static fn ($name) => 'pfx_' . $name);

        $rules = $this->createStub(RuleProvider::class);
        $rules->method('botRules')->willReturn([]);
        $config = $this->createStub(Config::class);
        $config->method('customBotPatterns')->willReturn([]);

        $this->repository = new ReportRepository($resource, new BotDirectory(new BotClassifier($config, $rules)));
        $this->range = new DateRange('2026-10-01', '2026-10-03', DateRange::PERIOD_CUSTOM);
    }

    public function testCrawlTotalsFilterDaysStoreSimulationAndCategories(): void
    {
        $this->connection->method('fetchRow')->willReturn(['hits' => '120', 'live' => '7']);
        $this->assertSame(['hits' => 120, 'live' => 7], $this->repository->crawlTotals($this->range, 2, false));

        $wheres = $this->wheres(0);
        $this->assertContains(['d.day >= ?', '2026-10-01'], $wheres);
        $this->assertContains(['d.day <= ?', '2026-10-03'], $wheres);
        $this->assertContains(['d.store_id = ?', 2], $wheres);
        $this->assertContains(['d.is_simulated = ?', 0], $wheres);
        $this->assertContains(['d.category IN (?)', Category::BOT_CATEGORIES], $wheres);
        $this->assertSame('pfx_panth_aiv_crawl_daily', array_values($this->call(0, 'from')[0])[0]);
    }

    public function testAllStoresAndSimulationIncludedDropThoseFilters(): void
    {
        $this->connection->method('fetchOne')->willReturn('5');
        $this->assertSame(5, $this->repository->visitTotal($this->range, 0, true));
        $conditions = array_column($this->wheres(0), 0);
        $this->assertNotContains('v.store_id = ?', $conditions);
        $this->assertNotContains('v.is_simulated = ?', $conditions);
        $this->assertContains('v.day >= ?', $conditions);
    }

    public function testOrderTotalsJoinSalesOrderByOrderDateAndSkipCanceled(): void
    {
        $this->connection->method('fetchRow')->willReturn(['orders' => '3', 'revenue' => '149.90']);
        $this->assertSame(['orders' => 3, 'revenue' => 149.9], $this->repository->orderTotals($this->range, 1, false));

        $join = $this->call(0, 'join');
        $this->assertSame(['so' => 'pfx_sales_order'], $join[0]);
        $this->assertSame('so.entity_id = o.order_id', $join[1]);
        $wheres = $this->wheres(0);
        $this->assertContains(['so.created_at >= ?', '2026-10-01 00:00:00'], $wheres);
        $this->assertContains(['so.created_at < ?', '2026-10-04 00:00:00'], $wheres);
        $this->assertContains(['(so.state IS NULL OR so.state <> ?)', 'canceled'], $wheres);
        $this->assertContains(['so.store_id = ?', 1], $wheres);
        $this->assertContains(['o.is_simulated = ?', 0], $wheres);
        $this->assertContains(['o.channel = ?', 'referral'], $wheres);
    }

    public function testProbableAiAndWebmcpOrdersNeverCountAsConfirmedAiOrders(): void
    {
        $this->connection->method('fetchRow')->willReturn(['orders' => '0', 'revenue' => '0']);
        $this->connection->method('fetchAll')->willReturn([]);
        $this->connection->method('fetchPairs')->willReturn([]);
        $this->repository->orderTotals($this->range, 0, true);
        $this->repository->revenueBySource($this->range, 0, true, 'last');
        $this->repository->ordersByDay($this->range, 0, true);
        $this->assertSame('probable_ai', ReportRepository::CHANNEL_PROBABLE);
        $this->assertSame('webmcp', ReportRepository::CHANNEL_WEBMCP);
        $this->assertSame('referral', ReportRepository::CHANNEL_REFERRAL);
        foreach ([0, 1, 2] as $index) {
            $channels = array_values(array_filter(
                $this->wheres($index),
                static fn (array $where): bool => str_contains($where[0], 'o.channel')
            ));
            // Only referral orders: probable_ai and webmcp are both left out.
            $this->assertSame([['o.channel = ?', ReportRepository::CHANNEL_REFERRAL]], $channels);
        }
    }

    public function testOrderTotalsForChannelUseTheSameFiltersForOneChannel(): void
    {
        $this->connection->method('fetchRow')->willReturn(['orders' => '2', 'revenue' => '90.5']);
        $this->assertSame(
            ['orders' => 2, 'revenue' => 90.5],
            $this->repository->orderTotalsForChannel($this->range, 2, false, ReportRepository::CHANNEL_WEBMCP)
        );
        $join = $this->call(0, 'join');
        $this->assertSame(['so' => 'pfx_sales_order'], $join[0]);
        $this->assertSame('so.entity_id = o.order_id', $join[1]);
        $wheres = $this->wheres(0);
        $this->assertContains(['o.channel = ?', 'webmcp'], $wheres);
        $this->assertNotContains(['o.channel = ?', 'referral'], $wheres);
        $this->assertContains(['so.created_at >= ?', '2026-10-01 00:00:00'], $wheres);
        $this->assertContains(['so.created_at < ?', '2026-10-04 00:00:00'], $wheres);
        $this->assertContains(['(so.state IS NULL OR so.state <> ?)', 'canceled'], $wheres);
        $this->assertContains(['so.store_id = ?', 2], $wheres);
        $this->assertContains(['o.is_simulated = ?', 0], $wheres);
        $this->assertSame('pfx_panth_aiv_order', array_values($this->call(0, 'from')[0])[0]);
    }

    public function testOrderTotalsForChannelAllStoresWithSimulationAndEmptyResult(): void
    {
        $this->connection->method('fetchRow')->willReturn(false);
        $this->assertSame(
            ['orders' => 0, 'revenue' => 0.0],
            $this->repository->orderTotalsForChannel($this->range, 0, true, ReportRepository::CHANNEL_WEBMCP)
        );
        $conditions = array_column($this->wheres(0), 0);
        $this->assertNotContains('so.store_id = ?', $conditions);
        $this->assertNotContains('o.is_simulated = ?', $conditions);
    }

    /**
     * Rendered SQL of the confirmed figures and the browser agent figures (real Magento select)
     */
    public function testRenderedOrderSqlKeepsWebmcpOutOfConfirmedFigures(): void
    {
        $this->connection = $this->createStub(AdapterInterface::class);
        $selects = [];
        $this->connection->method('select')->willReturnCallback(function () use (&$selects) {
            return $selects[] = $this->realSelect();
        });
        $this->connection->method('fetchRow')->willReturn(['orders' => '0', 'revenue' => '0']);
        $this->connection->method('fetchAll')->willReturn([]);
        $this->connection->method('fetchPairs')->willReturn([]);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnCallback(static fn ($name) => 'pfx_' . $name);
        $rules = $this->createStub(RuleProvider::class);
        $rules->method('botRules')->willReturn([]);
        $config = $this->createStub(Config::class);
        $config->method('customBotPatterns')->willReturn([]);
        $repository = new ReportRepository($resource, new BotDirectory(new BotClassifier($config, $rules)));

        $repository->orderTotals($this->range, 1, false);
        $repository->revenueBySource($this->range, 1, false, 'first');
        $repository->ordersByDay($this->range, 1, false);
        $repository->orderTotalsForChannel($this->range, 1, false, ReportRepository::CHANNEL_WEBMCP);
        $this->assertCount(4, $selects);

        $confirmed = array_map(static fn ($select) => self::sql($select), array_slice($selects, 0, 3));
        foreach ($confirmed as $sql) {
            $this->assertStringContainsString('FROM `pfx_panth_aiv_order` AS `o`', $sql);
            $this->assertStringContainsString('INNER JOIN `pfx_sales_order` AS `so` ON so.entity_id = o.order_id', $sql);
            $this->assertStringContainsString("(o.channel = 'referral')", $sql);
            $this->assertStringNotContainsString('webmcp', $sql);
            $this->assertStringNotContainsString('probable_ai', $sql);
            $this->assertStringContainsString("((so.state IS NULL OR so.state <> 'canceled'))", $sql);
            $this->assertStringContainsString('(so.store_id = 1)', $sql);
            $this->assertStringContainsString('(o.is_simulated = 0)', $sql);
        }
        $this->assertStringContainsString('GROUP BY `o`.`first_source`', $confirmed[1]);
        $this->assertStringContainsString('GROUP BY DATE(so.created_at)', $confirmed[2]);

        $webmcp = self::sql($selects[3]);
        $this->assertStringContainsString("(o.channel = 'webmcp')", $webmcp);
        $this->assertStringNotContainsString("'referral'", $webmcp);
        $this->assertStringContainsString('COUNT(*) AS `orders`', $webmcp);
        $this->assertStringContainsString('COALESCE(SUM(so.base_grand_total), 0) AS `revenue`', $webmcp);
        $this->assertStringContainsString("(so.created_at >= '2026-10-01 00:00:00')", $webmcp);
        $this->assertStringContainsString("(so.created_at < '2026-10-04 00:00:00')", $webmcp);
    }

    public function testRevenueBySourceGroupsByTheAttributionModelColumn(): void
    {
        $this->connection->method('fetchAll')->willReturn([['source' => 'chatgpt', 'orders' => '2', 'revenue' => '80']]);
        $rows = $this->repository->revenueBySource($this->range, 0, false, 'last');
        $this->assertSame([['source' => 'chatgpt', 'orders' => 2, 'revenue' => 80.0]], $rows);
        $this->assertSame('o.last_source', $this->call(0, 'group')[0]);

        $this->repository->revenueBySource($this->range, 0, false, 'first');
        $this->assertSame('o.first_source', $this->call(1, 'group')[0]);
    }

    public function testHitsByCompanyKeepsTopFiveAndFoldsTheRestIntoOther(): void
    {
        $this->connection->method('fetchAll')->willReturn([
            ['day' => '2026-10-01', 'bot_code' => 'gptbot', 'hits' => '50'],
            ['day' => '2026-10-01', 'bot_code' => 'chatgpt_user', 'hits' => '10'],
            ['day' => '2026-10-02', 'bot_code' => 'claudebot', 'hits' => '40'],
            ['day' => '2026-10-02', 'bot_code' => 'perplexitybot', 'hits' => '30'],
            ['day' => '2026-10-03', 'bot_code' => 'amazonbot', 'hits' => '20'],
            ['day' => '2026-10-03', 'bot_code' => 'applebot', 'hits' => '15'],
            ['day' => '2026-10-03', 'bot_code' => 'ccbot', 'hits' => '5'],
            ['day' => '2026-10-01', 'bot_code' => 'bytespider', 'hits' => '4'],
            ['day' => '2026-09-01', 'bot_code' => 'gptbot', 'hits' => '999'],
        ]);
        $result = $this->repository->hitsByCompany($this->range, 0, false);

        $this->assertSame(['OpenAI', 'Anthropic', 'Perplexity', 'Amazon', 'Apple', 'Other'], array_keys($result));
        $this->assertSame(['2026-10-01' => 60, '2026-10-02' => 0, '2026-10-03' => 0], $result['OpenAI']);
        $this->assertSame(['2026-10-01' => 4, '2026-10-02' => 0, '2026-10-03' => 5], $result['Other']);
    }

    public function testHitsByCompanyShowsASingleRemainingCompanyByName(): void
    {
        $this->connection->method('fetchAll')->willReturn([
            ['day' => '2026-10-01', 'bot_code' => 'gptbot', 'hits' => '1'],
            ['day' => '2026-10-01', 'bot_code' => 'claudebot', 'hits' => '1'],
        ]);
        $result = $this->repository->hitsByCompany($this->range, 0, false, 1);
        $this->assertSame(['Anthropic', 'OpenAI'], array_keys($result));
    }

    public function testHitsByCompanyEmpty(): void
    {
        $this->connection->method('fetchAll')->willReturn([]);
        $this->assertSame([], $this->repository->hitsByCompany($this->range, 0, false));
    }

    public function testDailySeriesAreFilledForEveryDay(): void
    {
        $this->connection->method('fetchPairs')->willReturn(['2026-10-02' => '9', '2026-12-01' => '4']);
        $this->assertSame(
            ['2026-10-01' => 0, '2026-10-02' => 9, '2026-10-03' => 0],
            $this->repository->visitsByDay($this->range, 0, false)
        );
    }

    public function testTopPathsUsesCategoryFilterAndNormalisesRows(): void
    {
        $this->connection->method('fetchAll')->willReturn([
            ['path' => '/shoe.html', 'entity_type' => 'product', 'entity_id' => '12', 'hits' => '30'],
            ['path' => '/llms.txt', 'entity_type' => null, 'entity_id' => null, 'hits' => '3'],
        ]);
        $rows = $this->repository->topPaths($this->range, 0, false, Category::LIVE, 5);
        $this->assertSame(
            [
                ['path' => '/shoe.html', 'entity_type' => 'product', 'entity_id' => 12, 'hits' => 30],
                ['path' => '/llms.txt', 'entity_type' => null, 'entity_id' => null, 'hits' => 3],
            ],
            $rows
        );
        $this->assertContains(['p.category = ?', 'live'], $this->wheres(0));
        $this->assertSame(5, $this->call(0, 'limit')[0]);
        $this->assertSame('p.path_hash', $this->call(0, 'group')[0]);
    }

    public function testLlmsFetchesFilterOnPageType(): void
    {
        $this->connection->method('fetchPairs')->willReturn(['gptbot' => '4']);
        $this->assertSame(['gptbot' => 4], $this->repository->llmsFetchesByBot($this->range, 0, false));
        $this->assertContains(['d.page_type = ?', 'llms'], $this->wheres(0));
    }

    public function testHasSimulatedDataStopsAtTheFirstHit(): void
    {
        $this->connection->method('fetchOne')->willReturn('1');
        $this->assertTrue($this->repository->hasSimulatedData($this->range, 3));
        $this->assertCount(1, $this->calls);
        $this->assertContains(['t.is_simulated = ?', 1], $this->wheres(0));
        $this->assertContains(['t.store_id = ?', 3], $this->wheres(0));
    }

    public function testHasAnyDataChecksEveryTable(): void
    {
        $this->connection->method('fetchOne')->willReturn(false);
        $this->assertFalse($this->repository->hasAnyData(false));
        $this->assertCount(3, $this->calls);
    }

    public function testNewCandidateCount(): void
    {
        $this->connection->method('fetchOne')->willReturn('4');
        $this->assertSame(4, $this->repository->newCandidateCount(false));
        $this->assertContains(['c.status = ?', 'new'], $this->wheres(0));
        $this->assertContains(['c.is_simulated = ?', 0], $this->wheres(0));
    }

    /**
     * Select mock that records every builder call
     *
     * @return Select
     */
    /**
     * Real Magento select (renderers as in app/etc/di.xml) on a quoting-only adapter stub
     *
     * @return Select
     */
    private function realSelect(): Select
    {
        $quote = static function ($value): string {
            if (is_array($value)) {
                return implode(', ', array_map(static fn ($item) => "'" . addslashes((string)$item) . "'", $value));
            }
            return is_int($value) ? (string)$value : "'" . addslashes((string)$value) . "'";
        };
        $platform = new \Magento\Framework\DB\Platform\Quote();
        $adapter = $this->createStub(\Magento\Framework\DB\Adapter\Pdo\Mysql::class);
        $adapter->method('quote')->willReturnCallback($quote);
        $adapter->method('quoteInto')->willReturnCallback(
            static fn ($text, $value = null) => str_replace('?', $quote($value), (string)$text)
        );
        $adapter->method('quoteIdentifier')->willReturnCallback(
            static fn ($identifier) => $platform->quoteIdentifier($identifier)
        );
        $adapter->method('getQuoteIdentifierSymbol')->willReturn('`');
        $renderers = [];
        $sort = 100;
        foreach ([
            'distinct' => \Magento\Framework\DB\Select\DistinctRenderer::class,
            'columns' => \Magento\Framework\DB\Select\ColumnsRenderer::class,
            'union' => \Magento\Framework\DB\Select\UnionRenderer::class,
            'from' => \Magento\Framework\DB\Select\FromRenderer::class,
            'where' => \Magento\Framework\DB\Select\WhereRenderer::class,
            'group' => \Magento\Framework\DB\Select\GroupRenderer::class,
            'having' => \Magento\Framework\DB\Select\HavingRenderer::class,
            'order' => \Magento\Framework\DB\Select\OrderRenderer::class,
            'limitcount' => \Magento\Framework\DB\Select\LimitRenderer::class,
        ] as $part => $class) {
            $renderers[$part] = ['renderer' => new $class($platform), 'sort' => $sort, 'part' => $part];
            $sort += 100;
        }
        return new Select($adapter, new \Magento\Framework\DB\Select\SelectRenderer($renderers));
    }

    /**
     * Normalise whitespace of rendered SQL
     *
     * @param Select $select
     * @return string
     */
    private static function sql(Select $select): string
    {
        return trim((string)preg_replace('/\s+/', ' ', (string)$select));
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
