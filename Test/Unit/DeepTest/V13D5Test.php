<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\DeepTest;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Escaper;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Block\Adminhtml\WebmcpCard;
use Panth\AiVisibility\Controller\Adminhtml\Dashboard\Export;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Email\WeeklySummaryFormatter;
use Panth\AiVisibility\Service\Export\CsvWriter;
use Panth\AiVisibility\Service\Report\AgentReport;
use Panth\AiVisibility\Service\Report\DateRange;
use PHPUnit\Framework\TestCase;

/**
 * Deep test D5 (1.3 WebMCP): admin card, agent_daily CSV, weekly email block, config getters.
 */
class V13D5Test extends TestCase
{
    /**
     * @param array $values
     * @return Config
     */
    private function config(array $values): Config
    {
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(
            static fn ($path) => $values[$path] ?? null
        );
        $scope->method('isSetFlag')->willReturnCallback(
            static fn ($path) => (bool)($values[$path] ?? false)
        );
        return new Config($scope, $this->createMock(StoreManagerInterface::class));
    }

    /**
     * @return array
     */
    public static function tokenProvider(): array
    {
        return [
            'empty' => ['', ''],
            'trimmed' => ["  AAAAtest==\n", 'AAAAtest=='],
            'three pads' => ['AAAA===', ''],
            'inner space (wrapped paste)' => ["AAAA BBBB", ''],
            'inner newline' => ["AAAA\nBBBB", ''],
            'whole meta tag pasted' => ['<meta http-equiv="origin-trial" content="AAAA">', ''],
            'attribute breakout' => ['AAAA"><script>x</script>', ''],
            'base64url chars' => ['AAAA-_BB', ''],
            'max length' => [str_repeat('A', 2048), str_repeat('A', 2048)],
            'too long' => [str_repeat('A', 2049), ''],
            'array' => [['AAAA'], ''],
        ];
    }

    /**
     * @dataProvider tokenProvider
     * @param mixed $raw
     * @param string $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('tokenProvider')]
    public function testOriginTrialTokenGetter($raw, string $expected): void
    {
        $config = $this->config([Config::XML_PATH_WEBMCP_ORIGIN_TRIAL_TOKEN => $raw]);
        $this->assertSame($expected, $config->webmcpOriginTrialToken(1));
    }

    /**
     * @return array
     */
    public static function maxResultsProvider(): array
    {
        return [
            ['0', 1], ['26', 25], ['-5', 1], ['abc', 10], ['10.5', 10], [' 7 ', 7], ['1e3', 10], [null, 10], ['999999', 25],
        ];
    }

    /**
     * @dataProvider maxResultsProvider
     * @param mixed $raw
     * @param int $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('maxResultsProvider')]
    public function testMaxResultsIsClampedWhateverWasSaved($raw, int $expected): void
    {
        $this->assertSame($expected, $this->config([Config::XML_PATH_WEBMCP_MAX_RESULTS => $raw])->webmcpMaxResults());
    }

    public function testToolsMultiselectDropsUnknownValues(): void
    {
        $config = $this->config([
            Config::XML_PATH_WEBMCP_ENABLED => '1',
            Config::XML_PATH_WEBMCP_TOOLS => 'ADD_TO_CART , <b>x</b>,search_products,checkout,search_products',
        ]);
        $this->assertSame(['search_products', 'add_to_cart'], $config->webmcpTools());
        $this->assertTrue($config->webmcpToolEnabled('add_to_cart'));
        $this->assertFalse($config->webmcpToolEnabled('checkout'));
        $this->assertSame([], $this->config([Config::XML_PATH_WEBMCP_TOOLS => 'a,b'])->webmcpTools());
    }

    /**
     * @return array
     */
    public static function cellProvider(): array
    {
        return [
            ['=HYPERLINK("http://x")', "'=HYPERLINK(\"http://x\")"],
            ['@SUM(1)', "'@SUM(1)"],
            ['+1', "'+1"],
            ['-1', "'-1"],
            ["\tx", "'\tx"],
            ["\rx", "'\rx"],
            ['search_products', 'search_products'],
        ];
    }

    /**
     * @dataProvider cellProvider
     * @param string $tool
     * @param string $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('cellProvider')]
    public function testAgentDailyToolCellsAreFormulaSafe(string $tool, string $expected): void
    {
        $this->assertSame($expected, (new CsvWriter())->cell($tool));
    }

    public function testSumStatsCountsSuccessfulAddToCartsOnly(): void
    {
        $totals = AgentReport::sumStats([
            'search_products' => ['calls' => 10, 'errors' => 2, 'sessions' => 4],
            'add_to_cart' => ['calls' => 5, 'errors' => 1, 'sessions' => 0],
            '<b>old</b>' => ['calls' => 1, 'errors' => 0, 'sessions' => 1],
        ]);
        // Coordinator decision (fix round): add_to_cart ok = 0 means "not added", kept out of the read-tool error share.
        $this->assertSame(
            ['calls' => 16, 'errors' => 2, 'error_share' => 0.1818, 'sessions' => 5, 'add_to_cart' => 4, 'not_added' => 1],
            $totals
        );
    }

    public function testEmailBlockEscapesAndClampsHostileValues(): void
    {
        $formatter = new WeeklySummaryFormatter(new Escaper());
        $summary = ['from' => 'a', 'to' => 'b', 'webmcp' => [
            'active' => true, 'calls' => '<b>1</b>', 'error_share' => 7, 'sessions' => -5,
            'add_to_cart' => 2, 'orders' => 1, 'money' => '<img src=http://evil/x.png>$5.00',
        ]];
        $html = $formatter->templateVars($summary, 'Shop', '')['webmcp_html'];
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('(100.0% read-tool errors), 0 agent sessions', $html);
    }

    public function testExportFileNameAndAgentDailyNeedsNoExtraPermission(): void
    {
        $range = new DateRange('2025-10-05', '2025-10-10', DateRange::PERIOD_CUSTOM);
        $this->assertSame(
            'panth-ai-visibility-agent_daily-2025-10-05-2025-10-10.csv',
            Export::fileName('agent_daily', $range)
        );
        $this->assertArrayNotHasKey('agent_daily', Export::REPORT_RESOURCES);
    }

    /**
     * DEFECT (minor): the agent_daily CSV prints raw errors while the card clamps errors to calls,
     * so the same day can show "1 call, 5 errors" in the CSV and "1 call, 1 error" on the card.
     */
    public function testCsvDailyRowsNeverShowMoreErrorsThanCalls(): void
    {
        $select = $this->createMock(Select::class);
        foreach (['from', 'group', 'order', 'limit', 'where'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([
            ['day' => '2025-10-10', 'store_id' => '1', 'tool' => 'get_product', 'calls' => '1', 'errors' => '5', 'sessions' => '0'],
        ]);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $rows = (new AgentReport($resource))->dailyRows(
            new DateRange('2025-10-05', '2025-10-10', DateRange::PERIOD_CUSTOM),
            0,
            false
        );
        $this->assertLessThanOrEqual($rows[0]['calls'], $rows[0]['errors']);
    }

    /**
     * DEFECT (minor): the card says "On" and lists "Tools offered" while the storefront never loads
     * webmcp.js because the master switch or "Track AI Visits" is off (Block\Collector prints no "wm").
     */
    public function testCardIsNotOnWhileTheCollectorSnippetIsOff(): void
    {
        $config = $this->config([
            Config::XML_PATH_WEBMCP_ENABLED => '1',
            Config::XML_PATH_WEBMCP_TOOLS => 'search_products,get_product,get_cart',
            Config::XML_PATH_ENABLED => '1',
            Config::XML_PATH_TRACK_VISITS => '0',
        ]);
        $helper = new ObjectManager($this);
        $helper->prepareObjectManager([
            [\Magento\Framework\Json\Helper\Data::class, $this->createMock(\Magento\Framework\Json\Helper\Data::class)],
            [\Magento\Directory\Helper\Data::class, $this->createMock(\Magento\Directory\Helper\Data::class)],
        ]);
        $card = $helper->getObject(WebmcpCard::class, ['config' => $config]);
        $this->assertSame(WebmcpCard::STATUS_OFF, $card->getStatus());
    }
}
