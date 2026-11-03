<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\State;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Model\ActionValidator\RemoveAction;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\Config\Backend\OriginTrialToken;
use Panth\AiVisibility\Model\Config\Backend\PageCacheValue;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Settings printed into storefront pages clean the full page cache when they change (WebMCP fields, the
 * master switch, "Track Visits from AI Assistants" and the landing sample rate).
 */
class PageCacheValueTest extends TestCase
{
    /**
     * @var array<int, string>
     */
    private array $cleaned = [];

    /**
     * @var array<int, string>
     */
    private array $invalidated = [];

    /**
     * @param string $class
     * @param string $path
     * @param mixed $value
     * @param mixed $old
     * @param bool $cleanFails
     * @return PageCacheValue
     */
    private function value(string $class, string $path, $value, $old, bool $cleanFails = false): PageCacheValue
    {
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(static fn ($asked) => $asked === $path ? $old : null);
        $types = $this->createStub(TypeListInterface::class);
        $types->method('cleanType')->willReturnCallback(function (string $type) use ($cleanFails) {
            if ($cleanFails) {
                throw new \RuntimeException('cache backend down');
            }
            $this->cleaned[] = $type;
        });
        $types->method('invalidate')->willReturnCallback(function ($type) {
            $this->invalidated[] = (string)$type;
        });
        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createStub(ManagerInterface::class));
        $context->method('getCacheManager')->willReturn($this->createStub(CacheInterface::class));
        $context->method('getLogger')->willReturn($this->createStub(LoggerInterface::class));
        $context->method('getActionValidator')->willReturn($this->createStub(RemoveAction::class));
        $context->method('getAppState')->willReturn($this->createStub(State::class));
        return new $class(
            $context,
            $this->createStub(Registry::class),
            $scope,
            $types,
            null,
            null,
            ['path' => $path, 'value' => $value, 'scope' => 'default', 'scope_id' => 0]
        );
    }

    /**
     * @return array<string, array{0: string, 1: mixed, 2: mixed}>
     */
    public static function changedValues(): array
    {
        return [
            'webmcp switched on' => [Config::XML_PATH_WEBMCP_ENABLED, '1', '0'],
            'webmcp switched off' => [Config::XML_PATH_WEBMCP_ENABLED, '0', '1'],
            'add_to_cart deselected' => [
                Config::XML_PATH_WEBMCP_TOOLS,
                'search_products,get_product,get_cart',
                'search_products,get_product,get_cart,add_to_cart',
            ],
            'max results' => [Config::XML_PATH_WEBMCP_MAX_RESULTS, '5', '10'],
            'track calls off' => [Config::XML_PATH_WEBMCP_TRACK_CALLS, '0', '1'],
            'never saved before' => [Config::XML_PATH_WEBMCP_TRACK_CALLS, '0', null],
            'master switch' => [Config::XML_PATH_ENABLED, '0', '1'],
            'track visits' => [Config::XML_PATH_TRACK_VISITS, '0', '1'],
            'landing sample rate' => [Config::XML_PATH_LANDING_SAMPLE_RATE, '50', '25'],
        ];
    }

    /**
     * @dataProvider changedValues
     * @param string $path
     * @param mixed $value
     * @param mixed $old
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('changedValues')]
    public function testAChangedValueCleansTheFullPageCache(string $path, $value, $old): void
    {
        $this->value(PageCacheValue::class, $path, $value, $old)->afterSave();
        $this->assertSame(['full_page'], $this->cleaned);
        $this->assertContains('config', $this->invalidated, 'the parent still invalidates the config cache');
    }

    public function testAnUnchangedValueCleansNothing(): void
    {
        $this->value(PageCacheValue::class, Config::XML_PATH_WEBMCP_ENABLED, '1', '1')->afterSave();
        $this->assertSame([], $this->cleaned);
    }

    public function testACleanFailureIsLoggedAndTheSaveGoesOn(): void
    {
        $model = $this->value(PageCacheValue::class, Config::XML_PATH_WEBMCP_ENABLED, '1', '0', true);
        $this->assertSame($model, $model->afterSave());
        $this->assertSame([], $this->cleaned);
    }

    public function testTheOriginTrialTokenCleansThePageCacheOnChangeToo(): void
    {
        $model = $this->value(OriginTrialToken::class, Config::XML_PATH_WEBMCP_ORIGIN_TRIAL_TOKEN, 'AAAA', '');
        $model->beforeSave();
        $model->afterSave();
        $this->assertSame(['full_page'], $this->cleaned);
    }

    public function testThePastedMetaTagIsStoredAsTheTokenOnly(): void
    {
        $model = $this->value(
            OriginTrialToken::class,
            Config::XML_PATH_WEBMCP_ORIGIN_TRIAL_TOKEN,
            '<meta http-equiv="origin-trial" content="AAAA BBBB==">',
            ''
        );
        $model->beforeSave();
        $this->assertSame('AAAABBBB==', $model->getValue());
    }

    public function testEveryFieldPrintedIntoPagesUsesAPageCacheBackendModel(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 5) . '/etc/adminhtml/system.xml');
        $expected = [
            'general/enabled' => PageCacheValue::class,
            'general/track_visits' => PageCacheValue::class,
            'collector/landing_sample_rate' => PageCacheValue::class,
            'webmcp/enabled' => PageCacheValue::class,
            'webmcp/tools' => PageCacheValue::class,
            'webmcp/max_results' => PageCacheValue::class,
            'webmcp/origin_trial_token' => OriginTrialToken::class,
            'webmcp/track_calls' => PageCacheValue::class,
        ];
        $webmcpFields = [];
        foreach ($xml->xpath('//section[@id="panth_aivisibility"]/group[@id="webmcp"]/field') as $field) {
            $webmcpFields[] = 'webmcp/' . (string)$field['id'];
        }
        $this->assertSame([], array_diff($webmcpFields, array_keys($expected)), 'every webmcp field is covered');
        foreach ($expected as $path => $class) {
            [$group, $field] = explode('/', $path);
            $nodes = $xml->xpath(
                '//section[@id="panth_aivisibility"]/group[@id="' . $group . '"]/field[@id="' . $field . '"]/backend_model'
            );
            $this->assertCount(1, $nodes, $path);
            $this->assertSame($class, trim((string)$nodes[0]), $path);
            $this->assertTrue(is_a($class, PageCacheValue::class, true));
        }
    }
}
