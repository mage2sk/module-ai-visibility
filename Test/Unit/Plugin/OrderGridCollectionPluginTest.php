<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Plugin;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\DB\Select;
use Magento\Framework\View\Element\UiComponent\DataProvider\CollectionFactory;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Plugin\OrderGridCollectionPlugin;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class OrderGridCollectionPluginTest extends TestCase
{
    /**
     * @var array<int, array>
     */
    private array $joins = [];

    /**
     * @var array<string, string>
     */
    private array $map = [];

    /**
     * @var array<int, string>
     */
    private array $warnings = [];

    /**
     * @var array
     */
    private array $fromPart = ['main_table' => ['tableName' => 'sales_order_grid']];

    /**
     * @var \Throwable|null
     */
    private ?\Throwable $joinError = null;

    private function plugin(string $model = 'first'): OrderGridCollectionPlugin
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name) => 'pfx_' . $name);
        $connection = $this->createStub(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $connection->method('isTableExists')->willReturn(true);
        $connection->method('quote')->willReturnCallback(static fn ($value) => "'" . $value . "'");
        $resource->method('getConnection')->willReturn($connection);

        $config = $this->createStub(Config::class);
        $config->method('attributionModel')->willReturn($model);

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function ($message): void {
            $this->warnings[] = (string)$message;
        });

        return new OrderGridCollectionPlugin($resource, $config, $logger);
    }

    private function collection(): AbstractDb
    {
        $select = $this->createStub(Select::class);
        $select->method('getPart')->willReturnCallback(fn ($part) => $part === Select::FROM ? $this->fromPart : []);
        $select->method('joinLeft')->willReturnCallback(function ($name, $cond, $cols = '*') use ($select) {
            if ($this->joinError !== null) {
                throw $this->joinError;
            }
            $this->joins[] = [$name, $cond, $cols];
            return $select;
        });

        $collection = $this->createStub(AbstractDb::class);
        $collection->method('getSelect')->willReturn($select);
        $collection->method('addFilterToMap')->willReturnCallback(
            function ($filter, $alias, $group = 'fields') use ($collection) {
                $this->map[$filter] = $alias;
                return $collection;
            }
        );
        return $collection;
    }

    private function factory(): CollectionFactory
    {
        return $this->createStub(CollectionFactory::class);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function modelProvider(): array
    {
        return [
            'first touch' => ['first', 'panth_aiv_ord.first_source'],
            'last touch' => ['last', 'panth_aiv_ord.last_source'],
        ];
    }

    /**
     * @dataProvider modelProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('modelProvider')]
    public function testJoinAndFilterMapFollowTheAttributionModel(string $model, string $column): void
    {
        $collection = $this->collection();
        $result = $this->plugin($model)->afterGetReport(
            $this->factory(),
            $collection,
            'sales_order_grid_data_source'
        );

        $this->assertSame($collection, $result);
        $this->assertCount(2, $this->joins);
        [$name, $condition, $columns] = $this->joins[0];
        $this->assertSame(['panth_aiv_ord' => 'pfx_panth_aiv_order'], $name);
        $this->assertSame(
            'panth_aiv_ord.order_id = main_table.entity_id AND panth_aiv_ord.is_simulated = 0'
            . " AND panth_aiv_ord.channel <> 'probable_ai'",
            $condition
        );
        $this->assertSame(['ai_source' => $column], $columns);
        [$name, $condition, $columns] = $this->joins[1];
        $this->assertSame(['panth_aiv_prob' => 'pfx_panth_aiv_order'], $name);
        $this->assertSame(
            'panth_aiv_prob.order_id = main_table.entity_id AND panth_aiv_prob.is_simulated = 0'
            . " AND panth_aiv_prob.channel = 'probable_ai'",
            $condition
        );
        $this->assertSame(['probable_ai' => 'panth_aiv_prob.probability'], $columns);
        $this->assertSame($column, $this->map['ai_source']);
        // The Probable AI filter is a range in whole percent, the unit the grid cell shows.
        $this->assertSame('ROUND(panth_aiv_prob.probability * 100)', (string)$this->map['probable_ai']);
        $this->assertSame([], $this->warnings);
    }

    public function testOtherDataSourcesAreUntouched(): void
    {
        $collection = $this->collection();
        $result = $this->plugin()->afterGetReport(
            $this->factory(),
            $collection,
            'sales_order_invoice_grid_data_source'
        );
        $this->assertSame($collection, $result);
        $this->assertSame([], $this->joins);
        $this->assertSame([], $this->map);
    }

    public function testNonDbResultIsReturnedAsIs(): void
    {
        $result = new \stdClass();
        $this->assertSame(
            $result,
            $this->plugin()->afterGetReport($this->factory(), $result, 'sales_order_grid_data_source')
        );
    }

    public function testAliasIsNotJoinedTwice(): void
    {
        $this->fromPart['panth_aiv_ord'] = ['tableName' => 'pfx_panth_aiv_order'];
        $this->plugin()->afterGetReport($this->factory(), $this->collection(), 'sales_order_grid_data_source');
        $this->assertSame([], $this->joins);
    }

    public function testAliasDoesNotCollideWithOtherGridJoins(): void
    {
        // Other order grid extensions join under short aliases (e.g. ppo / ppr / ppu); ours is module-specific.
        $this->fromPart += ['ppo' => [], 'ppr' => [], 'ppu' => [], 'so' => []];
        $this->plugin()->afterGetReport($this->factory(), $this->collection(), 'sales_order_grid_data_source');
        $this->assertCount(2, $this->joins);
        $this->assertSame('panth_aiv_ord', OrderGridCollectionPlugin::ALIAS);
        $this->assertSame('panth_aiv_prob', OrderGridCollectionPlugin::PROBABLE_ALIAS);
    }

    public function testErrorsNeverEscape(): void
    {
        $this->joinError = new \RuntimeException('duplicate alias');
        $collection = $this->collection();
        $result = $this->plugin()->afterGetReport($this->factory(), $collection, 'sales_order_grid_data_source');
        $this->assertSame($collection, $result);
        $this->assertSame([], $this->map);
        $this->assertCount(1, $this->warnings);
        $this->assertStringContainsString('duplicate alias', $this->warnings[0]);
    }

    // ------------------------------------------------------------------ rendered SQL (browser agent rows)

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
     * Grid collection stub around a real select; the filter map is recorded
     *
     * @param Select $select
     * @return AbstractDb
     */
    private function realCollection(Select $select): AbstractDb
    {
        $collection = $this->createStub(AbstractDb::class);
        $collection->method('getSelect')->willReturn($select);
        $collection->method('addFilterToMap')->willReturnCallback(
            function ($filter, $alias, $group = 'fields') use ($collection) {
                $this->map[$filter] = $alias;
                return $collection;
            }
        );
        return $collection;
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

    /**
     * @dataProvider modelProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('modelProvider')]
    public function testRenderedGridSqlKeepsWebmcpRowsInAiSourceAndOutOfProbableAi(string $model, string $column): void
    {
        $select = $this->realSelect()->from(['main_table' => 'sales_order_grid']);
        $this->plugin($model)->afterGetReport(
            $this->factory(),
            $this->realCollection($select),
            'sales_order_grid_data_source'
        );
        $sql = self::sql($select);

        // AI Source join: every non-probable channel (referral and webmcp); webmcp rows store source "webmcp".
        $this->assertStringContainsString(
            'LEFT JOIN `pfx_panth_aiv_order` AS `panth_aiv_ord` ON panth_aiv_ord.order_id = main_table.entity_id'
            . " AND panth_aiv_ord.is_simulated = 0 AND panth_aiv_ord.channel <> 'probable_ai'",
            $sql
        );
        // Probable AI join: probable_ai rows only, so a webmcp order never gets a probability.
        $this->assertStringContainsString(
            "AND panth_aiv_prob.is_simulated = 0 AND panth_aiv_prob.channel = 'probable_ai'",
            $sql
        );
        $this->assertStringContainsString('`' . str_replace('.', '`.`', $column) . '` AS `ai_source`', $sql);
        $this->assertStringContainsString('`panth_aiv_prob`.`probability` AS `probable_ai`', $sql);
        $this->assertStringNotContainsString('webmcp', $sql, 'no channel-specific branch needed in the join');
        $this->assertSame(1, substr_count($sql, 'LEFT JOIN `pfx_panth_aiv_order` AS `panth_aiv_ord`'));
        $this->assertSame([], $this->warnings);
    }

    /**
     * The grid applies a select filter as "<mapped field> = value" (AbstractDb::_translateCondition)
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function filterProvider(): array
    {
        return [
            'browser agent, first touch' => ['first', 'webmcp', "(panth_aiv_ord.first_source = 'webmcp')"],
            'browser agent, last touch' => ['last', 'webmcp', "(panth_aiv_ord.last_source = 'webmcp')"],
            'assistant source' => ['first', 'chatgpt', "(panth_aiv_ord.first_source = 'chatgpt')"],
        ];
    }

    /**
     * @dataProvider filterProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('filterProvider')]
    public function testAiSourceFilterSqlSelectsBrowserAgentRows(string $model, string $value, string $where): void
    {
        $select = $this->realSelect()->from(['main_table' => 'sales_order_grid']);
        $this->plugin($model)->afterGetReport(
            $this->factory(),
            $this->realCollection($select),
            'sales_order_grid_data_source'
        );
        $select->where($this->map['ai_source'] . ' = ?', $value);
        $sql = self::sql($select);
        $this->assertStringEndsWith('WHERE ' . $where, $sql);
        // The filter value of the browser agent option is the source code the observer stores.
        $this->assertSame(
            \Panth\AiVisibility\Observer\AttributeOrder::SOURCE_WEBMCP,
            \Panth\AiVisibility\Model\Source\AiSourceOptions::WEBMCP_VALUE
        );
    }

    public function testProbableAiRangeFilterSqlIsUnchanged(): void
    {
        $select = $this->realSelect()->from(['main_table' => 'sales_order_grid']);
        $this->plugin()->afterGetReport($this->factory(), $this->realCollection($select), 'sales_order_grid_data_source');
        $select->where($this->map['probable_ai'] . ' >= ?', 80)->where($this->map['probable_ai'] . ' <= ?', 100);
        $this->assertStringEndsWith(
            'WHERE (ROUND(panth_aiv_prob.probability * 100) >= 80) AND (ROUND(panth_aiv_prob.probability * 100) <= 100)',
            self::sql($select)
        );
    }
}
