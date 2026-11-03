<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Block;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Asset\Repository as AssetRepository;
use Magento\Framework\View\Element\Template\Context;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\SourceClassifierInterface;
use Panth\AiVisibility\Block\Collector;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\Source\WebmcpTools;
use Panth\AiVisibility\Service\Learning\ProbableAi;
use PHPUnit\Framework\TestCase;

class CollectorTest extends TestCase
{
    /**
     * Size of the 1.2.0 snippet (before the WebMCP loader)
     */
    private const SNIPPET_BYTES_1_2 = 1572;

    /**
     * Bytes the WebMCP loader may add to the snippet
     */
    private const LOADER_BUDGET = 220;

    /**
     * @var array<int, array>
     */
    private array $rendered = [];

    private function block(
        bool $enabled = true,
        bool $trackVisits = true,
        bool $discovery = true,
        bool $canTag = false,
        array $webmcp = []
    ): Collector {
        $webmcp += [
            'enabled' => false,
            'tools' => WebmcpTools::DEFAULT_TOOLS,
            'graphql' => true,
            'max' => 10,
            'track' => true,
            'secure' => true,
        ];
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(2);
        $store->method('getCode')->willReturn('luma');
        $store->method('getBaseUrl')->willReturnCallback(
            fn ($type = UrlInterface::URL_TYPE_LINK, $secure = null)
                => ($secure ? 'https' : 'http') . '://shop.test/'
                    . ($type === UrlInterface::URL_TYPE_LINK ? 'luma/' : '')
        );
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(
            fn (string $route, array $params) => ($params['_secure'] ? 'https' : 'http') . '://shop.test/' . $route . '/'
        );
        $request = $this->createStub(RequestInterface::class);
        $request->method('isSecure')->willReturn($webmcp['secure']);
        $assets = $this->createStub(AssetRepository::class);
        $assets->method('getUrlWithParams')->willReturnCallback(
            fn (string $fileId, array $params) => ($params['_secure'] ? 'https' : 'http')
                . '://shop.test/static/version1/frontend/V/t/en_US/'
                . str_replace('::', '/', $fileId)
        );
        $context = $this->createStub(Context::class);
        $context->method('getAssetRepository')->willReturn($assets);
        $context->method('getStoreManager')->willReturn($storeManager);
        $context->method('getUrlBuilder')->willReturn($url);
        $context->method('getRequest')->willReturn($request);

        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturnCallback(fn ($storeId = null) => $storeId === 2 && $enabled);
        $config->method('trackVisits')->willReturn($trackVisits);
        $config->method('discoveryEnabled')->willReturn($discovery);
        $config->method('landingSampleRate')->willReturn(25);
        $config->method('webmcpEnabled')->willReturn($webmcp['enabled']);
        $config->method('webmcpTools')->willReturn($webmcp['tools']);
        $config->method('webmcpMaxResults')->willReturn($webmcp['max']);
        $config->method('webmcpTrackCalls')->willReturn($webmcp['track']);

        $classifier = $this->createStub(SourceClassifierInterface::class);
        $classifier->method('clientConfig')->willReturn([
            'hosts' => ['chatgpt.com' => 'chatgpt', 'evil</script>.example.invalid' => 'x'],
            'utm' => ['chatgpt' => 'chatgpt'],
            'candidateRegex' => '(^|[.-])(ai|gpt)([.-]|$)',
            'nonAiHosts' => ['google.*'],
        ]);

        $renderer = $this->createStub(SecureHtmlRenderer::class);
        $renderer->method('renderTag')->willReturnCallback(
            function (string $tag, array $attributes, ?string $content, bool $textContent) {
                $this->rendered[] = [$tag, $attributes, $content, $textContent];
                return '<script data-test="1">' . $content . '</script>';
            }
        );
        $probableAi = $this->createStub(ProbableAi::class);
        $probableAi->method('canTag')->willReturnCallback(fn (int $storeId) => $storeId === 2 && $canTag);
        $modules = $this->createStub(ModuleManager::class);
        $modules->method('isEnabled')->willReturnCallback(
            fn (string $name) => $name !== 'Magento_CatalogGraphQl' || $webmcp['graphql']
        );
        return new Collector($context, $config, $classifier, $renderer, $probableAi, $modules);
    }

    public function testEnabledFlags(): void
    {
        $this->assertTrue($this->block()->isEnabled());
        $this->assertFalse($this->block(false)->isEnabled());
        $this->assertFalse($this->block(true, false)->isEnabled());
    }

    public function testConfigJson(): void
    {
        $json = $this->block()->getConfigJson();
        $this->assertStringNotContainsString('</script>', $json);
        $config = json_decode($json, true);
        $this->assertSame('https://shop.test/panth_aiv/collect/index/', $config['u']);
        $this->assertSame('chatgpt', $config['h']['chatgpt.com']);
        $this->assertSame(['chatgpt' => 'chatgpt'], $config['s']);
        $this->assertSame('(^|[.-])(ai|gpt)([.-]|$)', $config['c']);
        $this->assertSame(['google.*'], $config['n']);
        $this->assertSame(25, $config['r']);
        $this->assertSame(0, $config['q']);
    }

    public function testProbableFlagFollowsTheModel(): void
    {
        $config = json_decode($this->block(true, true, true, true)->getConfigJson(), true);
        $this->assertSame(1, $config['q']);
    }

    public function testSnippetSendsUnsampledDirectLandingsOnlyForTheProbableCheck(): void
    {
        $script = Collector::SCRIPT;
        // Direct = no referrer host and no utm_source; the sample flag travels as s (1 sampled, 0 not).
        $this->assertStringContainsString("else if(!h&&!u&&!v&&p!=='/'){m=Math.random()*100<c.r?1:0;if(m||c.q)t='land'}", $script);
        $this->assertStringContainsString('if(t===\'land\')b.s=m;', $script);
        $this->assertStringContainsString('body:JSON.stringify(b)', $script);
        $this->assertStringContainsString("s.setItem(k,t==='land'?'1':'2')", $script);
    }

    public function testDiscoveryOffClearsCandidateRegex(): void
    {
        $config = json_decode($this->block(true, true, false)->getConfigJson(), true);
        $this->assertSame('', $config['c']);
    }

    public function testEmptyMapsEncodeAsObjects(): void
    {
        $block = $this->block();
        $this->assertStringContainsString('"s":{"chatgpt":"chatgpt"}', $block->getConfigJson());
    }

    public function testScriptIsRenderedThroughSecureRendererAsInlineCode(): void
    {
        $html = $this->block()->renderScript();
        $this->assertSame([['script', [], Collector::SCRIPT, false]], $this->rendered);
        $this->assertStringContainsString(Collector::SCRIPT, $html);
    }

    public function testSnippetIsSmallVanillaAndPrivacySafe(): void
    {
        $script = Collector::SCRIPT;
        $this->assertLessThan(2048, strlen($script));
        $this->assertLessThanOrEqual(self::SNIPPET_BYTES_1_2 + self::LOADER_BUDGET, strlen($script));
        $this->assertStringContainsString(Collector::CONFIG_ELEMENT_ID, $script);
        $this->assertStringContainsString('sessionStorage', $script);
        $this->assertStringContainsString("keepalive:true", $script);
        $this->assertStringContainsString("credentials:'same-origin'", $script);
        $this->assertStringContainsString("'Content-Type':'text/plain'", $script);
        $this->assertStringContainsString('requestIdleCallback', $script);
        // Only host name, utm value and path are sent: never the referrer URL or the query string.
        $this->assertStringContainsString('{t:t,h:h,u:u,p:p}', $script);
        $this->assertStringContainsString('{t:t,p:p}', $script);
        $this->assertStringContainsString('x.hostname', $script);
        $this->assertStringNotContainsString('l.href', $script);
        $this->assertStringNotContainsString('document.cookie', $script);
        foreach (['require(', 'define(', 'jQuery', '$(', 'Alpine', 'ko.'] as $dependency) {
            $this->assertStringNotContainsString($dependency, $script);
        }
    }

    public function testNoWebmcpKeyWhileShopToolsAreOff(): void
    {
        $config = json_decode($this->block()->getConfigJson(), true);
        $this->assertArrayNotHasKey('wm', $config);
        $this->assertSame(['u', 'h', 's', 'c', 'n', 'r', 'q'], array_keys($config), '1.2 keys unchanged');
    }

    public function testWebmcpConfigWhenEnabled(): void
    {
        $json = $this->block(true, true, true, false, ['enabled' => true, 'max' => 7])->getConfigJson();
        $this->assertStringNotContainsString('</script>', $json);
        $wm = json_decode($json, true)['wm'];
        $this->assertSame([
            'u' => 'https://shop.test/static/version1/frontend/V/t/en_US/Panth_AiVisibility/js/webmcp.js',
            't' => ['search_products', 'get_product', 'get_cart'],
            'n' => 7,
            'g' => 'https://shop.test/graphql',
            'sc' => 'luma',
            'b' => 'https://shop.test/luma/',
            'k' => 1,
        ], $wm);
    }

    public function testWebmcpUrlsFollowTheRequestScheme(): void
    {
        $wm = json_decode(
            $this->block(true, true, true, false, ['enabled' => true, 'secure' => false, 'track' => false])
                ->getConfigJson(),
            true
        )['wm'];
        $this->assertSame('http://shop.test/graphql', $wm['g']);
        $this->assertSame('http://shop.test/luma/', $wm['b']);
        $this->assertStringStartsWith('http://shop.test/static/', $wm['u']);
        $this->assertSame(0, $wm['k']);
    }

    /**
     * @return array<string, array{0: string[], 1: bool, 2: string[]|null}>
     */
    public static function toolFilterProvider(): array
    {
        return [
            'graphql on, all tools' => [WebmcpTools::TOOLS, true, WebmcpTools::TOOLS],
            'graphql off keeps the cart' => [WebmcpTools::TOOLS, false, ['get_cart']],
            'graphql off, only graphql tools' => [['search_products', 'add_to_cart'], false, null],
            'empty selection' => [[], true, null],
            'add to cart only' => [['add_to_cart'], true, ['add_to_cart']],
        ];
    }

    /**
     * @dataProvider toolFilterProvider
     * @param string[] $tools
     * @param bool $graphql
     * @param string[]|null $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('toolFilterProvider')]
    public function testToolFiltering(array $tools, bool $graphql, ?array $expected): void
    {
        $config = json_decode(
            $this->block(true, true, true, false, ['enabled' => true, 'tools' => $tools, 'graphql' => $graphql])
                ->getConfigJson(),
            true
        );
        if ($expected === null) {
            $this->assertArrayNotHasKey('wm', $config);
            return;
        }
        $this->assertSame($expected, $config['wm']['t']);
    }

    public function testWebmcpNeedsTheModuleEnabledForTheStore(): void
    {
        $config = json_decode(
            $this->block(false, true, true, false, ['enabled' => true])->getConfigJson(),
            true
        );
        $this->assertArrayNotHasKey('wm', $config);
    }

    public function testWebmcpConfigIsTheSameForEveryVisitor(): void
    {
        $a = $this->block(true, true, true, false, ['enabled' => true])->getConfigJson();
        $b = $this->block(true, true, true, false, ['enabled' => true])->getConfigJson();
        $this->assertSame($a, $b);
        foreach (['session', 'customer', 'form_key', 'SID', 'quote'] as $private) {
            $this->assertStringNotContainsString($private, $a);
        }
    }

    public function testLoaderRunsBeforeTheSessionGateAndOnlyWithModelContext(): void
    {
        $script = Collector::SCRIPT;
        $loader = strpos($script, 'd.modelContext||navigator.modelContext');
        $this->assertNotFalse($loader);
        $this->assertLessThan(strpos($script, 'function run()'), $loader, 'loader is outside the session-gated run()');
        $this->assertStringContainsString("d.createElement('script')", $script);
        $this->assertStringContainsString('.wm;if(W)', $script);
        $this->assertStringContainsString('M.src=W.u', $script);
        $this->assertStringNotContainsString('innerHTML', $script);
        $this->assertStringNotContainsString('document.write', $script);
        $this->assertStringNotContainsString('eval(', $script);
    }
}
