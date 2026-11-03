<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\Source\WebmcpTools;
use PHPUnit\Framework\TestCase;

/**
 * Config getters of the 1.3 group webmcp (browser AI agents, experimental).
 */
class ConfigWebmcpTest extends TestCase
{
    private const TOKEN_PATH = 'panth_aivisibility/webmcp/origin_trial_token';

    /**
     * @var array<string, mixed>
     */
    private array $values = [];

    /**
     * @var array<int, array{0: string, 1: string, 2: mixed}>
     */
    private array $reads = [];

    protected function setUp(): void
    {
        $this->values = [];
        $this->reads = [];
    }

    public function testDefaultsWithEmptyConfiguration(): void
    {
        $config = $this->config();

        $this->assertFalse($config->webmcpEnabled());
        $this->assertFalse($config->webmcpTrackCalls());
        $this->assertSame([], $config->webmcpTools());
        $this->assertSame(10, $config->webmcpMaxResults());
        $this->assertSame('', $config->webmcpOriginTrialToken());
        $this->assertFalse($config->webmcpToolEnabled(WebmcpTools::TOOL_SEARCH_PRODUCTS));
    }

    public function testConfigXmlDefaults(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/etc/config.xml');
        $read = static fn (string $field): string
            => (string)($xml->xpath('//panth_aivisibility/webmcp/' . $field)[0] ?? 'missing');

        $this->assertSame('0', $read('enabled'));
        $this->assertSame('1', $read('track_calls'));
        $this->assertSame('10', $read('max_results'));
        $this->assertSame('', $read('origin_trial_token'));
        $this->values['panth_aivisibility/webmcp/tools'] = $read('tools');
        $this->assertSame(WebmcpTools::DEFAULT_TOOLS, $this->config()->webmcpTools());
        $this->assertNotContains(WebmcpTools::TOOL_ADD_TO_CART, $this->config()->webmcpTools());
    }

    public function testFlagsAreRead(): void
    {
        $this->values['panth_aivisibility/webmcp/enabled'] = '1';
        $this->values['panth_aivisibility/webmcp/track_calls'] = '1';
        $config = $this->config();

        $this->assertTrue($config->webmcpEnabled());
        $this->assertTrue($config->webmcpTrackCalls());
    }

    /**
     * @dataProvider toolsProvider
     * @param mixed $raw
     * @param string[] $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('toolsProvider')]
    public function testToolsAreFilteredAndOrdered($raw, array $expected): void
    {
        $this->values['panth_aivisibility/webmcp/tools'] = $raw;

        $this->assertSame($expected, $this->config()->webmcpTools());
    }

    /**
     * @return array<string, array{0: mixed, 1: string[]}>
     */
    public static function toolsProvider(): array
    {
        return [
            'null' => [null, []],
            'empty' => ['', []],
            'blank' => ['  ', []],
            'one' => ['get_cart', ['get_cart']],
            'registration order, not input order' => [
                'add_to_cart,get_cart,search_products',
                ['search_products', 'get_cart', 'add_to_cart'],
            ],
            'case and spaces' => [' Get_Product , SEARCH_PRODUCTS ', ['search_products', 'get_product']],
            'unknown and duplicates skipped' => [
                'checkout,get_cart,get_cart,<script>,place_order',
                ['get_cart'],
            ],
            'array value' => [['get_product', 5, 'add_to_cart'], ['get_product', 'add_to_cart']],
            'not a string' => [42, []],
        ];
    }

    public function testToolEnabledNeedsTheSwitchAndTheSelection(): void
    {
        $this->values['panth_aivisibility/webmcp/tools'] = 'search_products,add_to_cart';
        $this->assertFalse($this->config()->webmcpToolEnabled('search_products'));

        $this->values['panth_aivisibility/webmcp/enabled'] = '1';
        $config = $this->config();
        $this->assertTrue($config->webmcpToolEnabled('search_products'));
        $this->assertTrue($config->webmcpToolEnabled('add_to_cart'));
        $this->assertFalse($config->webmcpToolEnabled('get_cart'));
        $this->assertFalse($config->webmcpToolEnabled('unknown'));
    }

    /**
     * @dataProvider maxResultsProvider
     * @param mixed $raw
     * @param int $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('maxResultsProvider')]
    public function testMaxResultsIsClamped($raw, int $expected): void
    {
        $this->values['panth_aivisibility/webmcp/max_results'] = $raw;

        $this->assertSame($expected, $this->config()->webmcpMaxResults());
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function maxResultsProvider(): array
    {
        return [
            'default' => [null, 10],
            'in range' => ['7', 7],
            'lower bound' => ['1', 1],
            'upper bound' => ['25', 25],
            'below' => ['0', 1],
            'negative' => ['-3', 1],
            'above' => ['26', 25],
            'huge' => ['999999', 25],
            'decimal' => ['5.5', 10],
            'text' => ['ten', 10],
            'int' => [12, 12],
        ];
    }

    /**
     * @dataProvider tokenProvider
     * @param mixed $raw
     * @param string $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('tokenProvider')]
    public function testOriginTrialTokenAcceptsOnlyBase64($raw, string $expected): void
    {
        $this->values[self::TOKEN_PATH] = $raw;

        $this->assertSame($expected, $this->config()->webmcpOriginTrialToken(1));
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function tokenProvider(): array
    {
        $long = str_repeat('A', Config::WEBMCP_TOKEN_MAX_LENGTH);
        return [
            'empty' => ['', ''],
            'null' => [null, ''],
            'plain base64' => ['AbC+/09xyz==', 'AbC+/09xyz=='],
            'trimmed' => ["  QUJD\n", 'QUJD'],
            'max length' => [$long, $long],
            'too long' => [$long . 'A', ''],
            'quote' => ['abc" onload="x', ''],
            'angle bracket' => ['abc><script>', ''],
            'space inside' => ['abc def', ''],
            'padding in the middle' => ['ab=cd', ''],
            'three padding characters' => ['abc===', ''],
            'not a string' => [123, ''],
        ];
    }

    public function testOriginTrialTokenIsReadPerStoreView(): void
    {
        $this->values[self::TOKEN_PATH] = 'QUJD';
        $this->config()->webmcpOriginTrialToken(3);

        $this->assertContains([self::TOKEN_PATH, ScopeInterface::SCOPE_STORE, 3], $this->reads);
    }

    public function testToolCodesAreValidColumnValues(): void
    {
        foreach (WebmcpTools::TOOLS as $tool) {
            $this->assertMatchesRegularExpression('/^[a-z_]{1,32}$/', $tool);
            $this->assertTrue(WebmcpTools::isTool($tool));
        }
        $this->assertFalse(WebmcpTools::isTool('checkout'));
        $this->assertSame([], array_diff(WebmcpTools::DEFAULT_TOOLS, WebmcpTools::TOOLS));
        $this->assertSame([], array_diff(WebmcpTools::GRAPHQL_TOOLS, WebmcpTools::TOOLS));
        $this->assertNotContains(WebmcpTools::TOOL_ADD_TO_CART, WebmcpTools::READ_ONLY_TOOLS);
    }

    /**
     * Config over the in-memory values
     *
     * @return Config
     */
    private function config(): Config
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            function (string $path, string $scope = 'default', $scopeCode = null) {
                $this->reads[] = [$path, $scope, $scopeCode];
                return $this->values[$path] ?? null;
            }
        );
        $scopeConfig->method('isSetFlag')->willReturnCallback(
            fn (string $path): bool => (bool)($this->values[$path] ?? false)
        );
        return new Config($scopeConfig, $this->createStub(StoreManagerInterface::class));
    }
}
