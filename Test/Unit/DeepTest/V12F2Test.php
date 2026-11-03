<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\DeepTest;

use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Escaper;
use Magento\Framework\ObjectManagerInterface;
use Panth\AiVisibility\Api\SourceClassifierInterface;
use Panth\AiVisibility\Block\Adminhtml\Order\View\Attribution;
use Panth\AiVisibility\Block\Collector;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Learning\ExcessEstimator;
use Panth\AiVisibility\Service\Learning\LagModel;
use Panth\AiVisibility\Service\Learning\ProbableAi;
use Panth\AiVisibility\Service\Learning\ProbableCookie;
use PHPUnit\Framework\TestCase;

/**
 * Deep test F2 (1.2): hidden traffic estimate, probable AI tag, collector snippet.
 */
class V12F2Test extends TestCase
{
    protected function tearDown(): void
    {
        (new \ReflectionProperty(ObjectManager::class, '_instance'))->setValue(null, null);
    }

    public function testSnippetStaysSmallAndDependencyFree(): void
    {
        $this->assertLessThan(2048, strlen(Collector::SCRIPT));
        $this->assertStringNotContainsString('require(', Collector::SCRIPT);
        $this->assertStringNotContainsString('jQuery', Collector::SCRIPT);
        $this->assertStringContainsString('b.s=m', Collector::SCRIPT);
    }

    /**
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function payloads(): array
    {
        return [
            'valid' => [['k' => 'pa', 'p' => 0.9, 't' => 100, 'lp' => '/a'], true],
            'attribution payload' => [['f' => 'chatgpt', 'ft' => 1, 'l' => 'chatgpt', 'lt' => 1, 'lp' => '/'], false],
            'p above 1' => [['k' => 'pa', 'p' => 1.5, 't' => 100, 'lp' => '/a'], false],
            'p negative' => [['k' => 'pa', 'p' => -0.1, 't' => 100, 'lp' => '/a'], false],
            'p string' => [['k' => 'pa', 'p' => '0.9', 't' => 100, 'lp' => '/a'], false],
            't zero' => [['k' => 'pa', 'p' => 0.9, 't' => 0, 'lp' => '/a'], false],
            'long path' => [['k' => 'pa', 'p' => 0.9, 't' => 100, 'lp' => '/' . str_repeat('a', 600)], false],
            'null' => [null, false],
        ];
    }

    /**
     * @dataProvider payloads
     * @param mixed $payload
     * @param bool $valid
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('payloads')]
    public function testProbablePayloadValidation($payload, bool $valid): void
    {
        $this->assertSame($valid, ProbableCookie::validPayload($payload) !== null);
    }

    public function testProbableModelBounds(): void
    {
        $this->assertNull(ProbableAi::fromModel(null));
        $this->assertNull(ProbableAi::fromModel(['params' => ['window' => 10, 'precision' => 0.9]]));
        $this->assertNull(ProbableAi::fromModel(['params' => ['window' => 60, 'precision' => 0.0]]));
        $this->assertSame(1.0, ProbableAi::fromModel(['params' => ['window' => 60, 'precision' => 3]])['p']);
    }

    /**
     * Hand-computed case: one path, flat exposure, 2 days, one 100 s window per day at 00:00.
     * Day 0: 3 in-window landings, day 1: 1 out-of-window landing. capture 0.9, sample rate 0.5.
     * Ein = 200 s, Eout = 172600 s, rho = Ein / Eout; hidden = (3 - 1 x rho) / (0.9 - 0.1 x rho);
     * estimate = hidden / 0.5; precision = 0.9 x hidden / 3.
     */
    public function testExcessMatchesHandComputation(): void
    {
        $from = 1_700_000_000 - (1_700_000_000 % 86400);
        $fetches = ['p' => [$from, $from + 86400]];
        $landings = ['p' => [$from + 10, $from + 20, $from + 30, $from + 86400 + 5000]];
        $result = (new ExcessEstimator())->estimate($fetches, $landings, [], $from, 2, 100, 0.9, 0.5, [], 1, 0);
        $rho = 200 / (2 * 86400 - 200);
        $hidden = (3 - $rho) / (0.9 - 0.1 * $rho);
        $this->assertEqualsWithDelta($hidden / 0.5, $result['estimated'], 1e-9);
        $this->assertEqualsWithDelta(min(1.0, 0.9 * $hidden / 3), $result['precision'], 1e-9);
        $this->assertSame(3, $result['observed']);
        $this->assertEqualsWithDelta($result['estimated'], array_sum($result['days']), 1e-9);
    }

    public function testLagWindowIsClampedNinetiethPercentile(): void
    {
        $model = new LagModel();
        $this->assertSame(30, $model->window([1, 2, 3])['window']);
        $this->assertSame(1800, $model->window([5000, 6000])['window']);
        $window = $model->window(range(10, 100, 10));
        $this->assertSame(91, $window['window']);
        $this->assertEqualsWithDelta(0.9, $window['capture'], 1e-9);
    }

    /**
     * DEFECT: an order tagged only as probable AI (channel probable_ai) is shown on the admin order view as a
     * confirmed "Credited Source" with the raw code "probable_ai" (first / last touch rows too). A probable
     * tag is an estimate and must not be presented as a credited AI source.
     */
    public function testProbableOrderHasNoCreditedSource(): void
    {
        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturnCallback(fn (string $class) => $this->createStub($class));
        ObjectManager::setInstance($objectManager);

        $request = $this->createStub(Http::class);
        $request->method('getParam')->willReturnCallback(
            static fn ($key, $default = null) => $key === 'order_id' ? '309' : $default
        );
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getEscaper')->willReturn($this->createStub(Escaper::class));
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchRow')->willReturn([
            'order_id' => 309, 'channel' => 'probable_ai', 'first_source' => 'probable_ai',
            'first_at' => '2026-11-02 09:03:44', 'last_source' => 'probable_ai', 'last_at' => '2026-11-02 09:03:44',
            'landing_path' => '/aivtest-f2-pa1', 'probability' => '0.9899', 'is_simulated' => 0,
        ]);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $classifier = $this->createStub(SourceClassifierInterface::class);
        $classifier->method('nameFor')->willReturnArgument(0);
        $config = $this->createStub(Config::class);
        $config->method('attributionModel')->willReturn('first');

        $block = new Attribution($context, $resource, $classifier, $config);
        $this->assertNotNull($block->getAttribution());
        $this->assertSame('', $block->getCreditedSource(), 'A probable AI tag is not a credited source');
    }
}
