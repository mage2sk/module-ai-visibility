<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Controller\Adminhtml\Readiness;

use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\DataObject;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\ReadinessModelInterface;
use Panth\AiVisibility\Api\SourceClassifierInterface;
use Panth\AiVisibility\Controller\Adminhtml\Readiness\Export;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Export\CsvWriter;
use Panth\AiVisibility\Service\Export\ReportExporter;
use Panth\AiVisibility\Service\Report\AgentReport;
use Panth\AiVisibility\Service\Report\BotDirectory;
use Panth\AiVisibility\Service\Report\CatalogLookup;
use Panth\AiVisibility\Service\Report\ReportRepository;
use Panth\AiVisibility\Test\Unit\Controller\Adminhtml\BackendContextTrait;
use Panth\AiVisibility\ViewModel\Learn\LearnPresenter;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * readiness/export controller over the real ReportExporter::readiness() and CsvWriter.
 */
class ExportTest extends TestCase
{
    use BackendContextTrait;

    /** @var array<int, array[]> store id => scores lowest first */
    private array $scores = [];

    private array $lowestCalls = [];

    private array $headers = [];

    private ?string $contents = null;

    private bool $secretKeys = false;

    private ?\Throwable $failure = null;

    private function exporter(): ReportExporter
    {
        $readiness = $this->createStub(ReadinessModelInterface::class);
        $readiness->method('lowest')->willReturnCallback(function (int $storeId, int $limit, int $offset = 0): array {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->lowestCalls[] = [$storeId, $limit, $offset];
            return array_slice($this->scores[$storeId] ?? [], $offset, $limit);
        });
        $catalog = $this->createStub(CatalogLookup::class);
        $catalog->method('entityNames')->willReturn(['product:11' => '=HYPERLINK("http://x.invalid")', 'product:12' => 'Blue, "big" shirt']);
        $bots = $this->createStub(BotDirectory::class);
        $sources = $this->createStub(SourceClassifierInterface::class);
        return new ReportExporter(
            $this->createStub(ResourceConnection::class),
            $this->createStub(ReportRepository::class),
            $catalog,
            $bots,
            $sources,
            $this->createStub(Config::class),
            $readiness,
            new LearnPresenter($bots, $sources),
            $this->createStub(AgentReport::class)
        );
    }

    private function controller(): Export
    {
        $context = $this->backendContext();
        $backendUrl = $this->createStub(BackendUrl::class);
        $backendUrl->method('useSecretKey')->willReturnCallback(fn () => $this->secretKeys);
        $context->method('getBackendUrl')->willReturn($backendUrl);

        $raw = $this->createStub(Raw::class);
        $raw->method('setHeader')->willReturnCallback(function ($name, $value) use ($raw) {
            $this->headers[$name] = $value;
            return $raw;
        });
        $raw->method('setContents')->willReturnCallback(function ($contents) use ($raw) {
            $this->contents = $contents;
            return $raw;
        });
        $rawFactory = $this->createStub(RawFactory::class);
        $rawFactory->method('create')->willReturn($raw);

        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([new DataObject(['id' => 1]), new DataObject(['id' => 2])]);
        $stores->method('getDefaultStoreView')->willReturn(new DataObject(['id' => 1]));

        return new Export($context, $rawFactory, $this->exporter(), new CsvWriter(), $stores, $this->createStub(LoggerInterface::class));
    }

    public function testAclAndGetOnly(): void
    {
        $controller = $this->controller();
        $this->assertSame('Panth_AiVisibility::readiness', Export::ADMIN_RESOURCE);
        $this->assertInstanceOf(HttpGetActionInterface::class, $controller);
        $this->assertNotInstanceOf(HttpPostActionInterface::class, $controller);
        $this->assertAclResource($controller, 'Panth_AiVisibility::readiness');
    }

    public function testCsvOfTheStoreViewWithFormulaProtection(): void
    {
        $this->scores[2] = [
            ['product_id' => 11, 'score' => 12, 'missing' => ['sd_complete', 'reviews'], 'computed_at' => '2026-11-02 04:50:00'],
            ['product_id' => 12, 'score' => 300, 'missing' => [], 'computed_at' => '2026-11-02 04:50:00'],
            ['product_id' => 0, 'score' => 1, 'missing' => []],
        ];
        $this->params = ['store' => '2', 'bom' => '0'];
        $this->controller()->execute();

        $lines = explode("\r\n", trim((string)$this->contents));
        $this->assertSame('product_id,product_name,score,missing_features,missing_codes,computed_at_utc', $lines[0]);
        $this->assertSame("11,\"'=HYPERLINK(\"\"http://x.invalid\"\")\",12,\"Complete structured data (price, availability, brand, GTIN), Customer reviews\",\"sd_complete,reviews\",2026-11-02 04:50:00", $lines[1]);
        $this->assertSame('12,"Blue, ""big"" shirt",100,,,2026-11-02 04:50:00', $lines[2]);
        $this->assertCount(3, $lines, 'invalid product ids are dropped');
        $this->assertSame([[2, 1000, 0]], $this->lowestCalls);
        $this->assertSame('attachment; filename="panth-ai-readiness-store-2-' . gmdate('Y-m-d') . '.csv"', $this->headers['Content-Disposition']);
        $this->assertSame('text/csv; charset=UTF-8', $this->headers['Content-Type']);
        $this->assertSame('nosniff', $this->headers['X-Content-Type-Options']);
    }

    public function testDefaultStoreViewAndPagingUpToTheCap(): void
    {
        for ($i = 1; $i <= 2500; $i++) {
            $this->scores[1][] = ['product_id' => $i, 'score' => 50, 'missing' => [], 'computed_at' => ''];
        }
        $this->controller()->execute();

        $this->assertSame([[1, 1000, 0], [1, 1000, 1000], [1, 1000, 2000]], $this->lowestCalls);
        $this->assertSame(2501, substr_count((string)$this->contents, "\r\n"));
        $this->assertStringStartsWith("\xEF\xBB\xBF", (string)$this->contents);
    }

    /**
     * @dataProvider badStores
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('badStores')]
    public function testUnknownOrHostileStoreIsRefused($store): void
    {
        $this->params = ['store' => $store];
        $this->controller()->execute();
        $this->assertNull($this->contents);
        $this->assertSame(['Choose an existing store view.'], $this->messagesOfType('error'));
        $this->assertSame('panth_aivisibility/readiness/index', $this->redirectPath);
    }

    public static function badStores(): array
    {
        return [['9'], ['1 OR 1=1'], ['-1'], [['1']], ['']];
    }

    public function testFormKeyRequiredWithoutSecretKeys(): void
    {
        $this->formKeyValid = false;
        $this->controller()->execute();
        $this->assertNull($this->contents);
        $this->assertSame([], $this->lowestCalls);

        $this->secretKeys = true;
        $this->controller()->execute();
        $this->assertNotNull($this->contents);
    }

    public function testExportFailureRedirectsWithMessage(): void
    {
        $this->failure = new \RuntimeException('db');
        $this->controller()->execute();
        $this->assertNull($this->contents);
        $this->assertStringContainsString('could not be created', $this->messagesOfType('error')[0]);
    }
}
