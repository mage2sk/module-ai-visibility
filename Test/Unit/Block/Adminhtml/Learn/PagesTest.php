<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Block\Adminhtml\Learn;

use Panth\AiVisibility\Api\ReadinessModelInterface;
use Panth\AiVisibility\Block\Adminhtml\Alerts;
use Panth\AiVisibility\Block\Adminhtml\Readiness;
use Panth\AiVisibility\Service\Report\CatalogLookup;
use PHPUnit\Framework\TestCase;

/**
 * Alerts page and AI Readiness page blocks and templates.
 */
class PagesTest extends TestCase
{
    use LearnFixtureTrait;

    /** @var array<int, array[]> store id => stored scores, lowest first */
    private array $scores = [];

    /** @var array<int, array{0: int, 1: int, 2: int}> lowest() calls */
    private array $lowestCalls = [];

    private function alertsPage(): Alerts
    {
        return new Alerts(
            $this->blockContext(),
            $this->learnPresenter(),
            $this->alertRepository(),
            $this->modelStore(),
            $this->learnConfig()
        );
    }

    private function readinessPage(): Readiness
    {
        $readiness = $this->createStub(ReadinessModelInterface::class);
        $readiness->method('lowest')->willReturnCallback(function (int $storeId, int $limit, int $offset = 0): array {
            $this->lowestCalls[] = [$storeId, $limit, $offset];
            return array_slice($this->scores[$storeId] ?? [], $offset, $limit);
        });
        $catalog = $this->createStub(CatalogLookup::class);
        $catalog->method('entityNames')->willReturnCallback(static function (array $refs): array {
            $names = [];
            foreach ($refs as $ref) {
                if ($ref['entity_id'] !== 99) {
                    $names['product:' . $ref['entity_id']] = 'Shirt <b>' . $ref['entity_id'] . '</b>';
                }
            }
            return $names;
        });
        return new Readiness(
            $this->blockContext(),
            $this->learnPresenter(),
            $readiness,
            $this->modelStore(),
            $catalog,
            $this->learnConfig()
        );
    }

    // ------------------------------------------------------------------ alerts page

    public function testOpenAlertsHaveAcknowledgeAndFeedbackForms(): void
    {
        $this->alertCounts = ['open' => 1, 'acknowledged' => 1, 'resolved' => 1];
        $this->alertRows = [
            self::alert(5),
            self::alert(6, ['status' => 'acknowledged', 'alert_type' => 'errors', 'series' => 'e5xx:bots',
                'observed' => '18', 'expected' => '2', 'window_hours' => 3, 'feedback' => '1']),
            self::alert(7, ['status' => 'resolved', 'resolved_at' => '2026-11-01 19:00:00', 'feedback' => '-1']),
        ];
        $html = $this->renderTemplate($this->alertsPage(), 'alert/index.phtml');

        $this->assertSame(1, substr_count($html, 'panth_aivisibility/alert/acknowledge'), 'only the open alert');
        $this->assertSame(2, substr_count($html, 'panth_aivisibility/alert/feedback'));
        $this->assertSame(3, substr_count($html, 'name="form_key" value="fk&quot;&lt;x&gt;"'));
        $this->assertStringContainsString('name="alert_id" value="5"', $html);
        $this->assertStringContainsString('AI bot server errors (5xx): More errors', $html);
        $this->assertStringContainsString('Error share 18.0% in the last 3 hours; normally about 2.0%.', $html);
        $this->assertStringContainsString('aria-pressed="true"', $html);
        $this->assertStringContainsString('First seen 2026-11-01 14:00 UTC, last seen 2026-11-01 16:00 UTC, detected 3 time(s).', $html);
        $this->assertStringContainsString('Recently resolved', $html);
        $this->assertStringContainsString('2026-11-01 19:00 UTC', $html);
        $this->assertStringContainsString('Marked not useful', $html);
    }

    public function testHostileSeriesNamesAreEscaped(): void
    {
        $this->alertRows = [self::alert(5, ['series' => 'src:"><script>alert(1)</script>'])];
        $html = $this->renderTemplate($this->alertsPage(), 'alert/index.phtml');
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('AI visits from &quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function testStoreFilterKeepsTheStoreInFormsAndFiltersResolved(): void
    {
        $this->requestParams['store'] = '2';
        $this->alertRows = [
            self::alert(5, ['store_id' => 2]),
            self::alert(8, ['store_id' => 1, 'status' => 'resolved']),
            self::alert(9, ['store_id' => 2, 'status' => 'resolved']),
        ];
        $page = $this->alertsPage();
        $html = $this->renderTemplate($page, 'alert/index.phtml');

        $this->assertSame([2], $this->listOpenStores);
        $this->assertSame([9], array_map(static fn (array $r): int => $r['alert_id'], $page->getResolvedAlerts()));
        $this->assertStringContainsString('<input type="hidden" name="store" value="2"/>', $html);
        $this->assertStringContainsString('<option value="2" selected>', $html);
    }

    /**
     * Regression (deep test F5-6): the status counts use the same store filter as the list.
     */
    public function testCountsFollowTheStoreFilter(): void
    {
        $this->requestParams['store'] = '2';
        $this->alertsPage()->getCounts();
        $this->assertSame([2], $this->countStores);

        $this->countStores = [];
        unset($this->requestParams['store']);
        $this->alertsPage()->getCounts();
        $this->assertSame([null], $this->countStores, 'all store views');
    }

    public function testEmptyPageSaysWhatIsNeeded(): void
    {
        $this->currentModels['baselines:1'] = self::modelRow('baselines', 1, 'learning', ['needed' => 1]);
        $html = $this->renderTemplate($this->alertsPage(), 'alert/index.phtml');
        $this->assertStringContainsString('Alerts start once normal levels are learned. Learning - needs 1 more day of data.', $html);
        $this->assertStringContainsString('No resolved alerts yet.', $html);
        $this->assertStringNotContainsString('<form method="post"', $html);
    }

    // ------------------------------------------------------------------ readiness page

    public function testLowestProductsWithNamesMissingFeaturesAndEditLinks(): void
    {
        $this->scores[1] = [
            ['product_id' => 11, 'score' => 12, 'missing' => ['sd_complete', 'image_alt', 'x<y'], 'features' => [],
                'computed_at' => '2026-11-02 04:50:00'],
            ['product_id' => 99, 'score' => 140, 'missing' => [], 'features' => [], 'computed_at' => ''],
        ];
        $page = $this->readinessPage();
        $rows = $page->getPageRows();
        $html = $this->renderTemplate($page, 'readiness/index.phtml');

        $this->assertSame([[1, 51, 0]], $this->lowestCalls);
        $this->assertSame(['Complete structured data (price, availability, brand, GTIN)', 'Image alt texts', 'x<y'], $rows[0]['missing']);
        $this->assertSame('Product #99', $rows[1]['name']);
        $this->assertSame(100, $rows[1]['score'], 'clamped');
        $this->assertStringContainsString('catalog/product/edit/id/11', $html);
        $this->assertStringContainsString('Shirt &lt;b&gt;11&lt;/b&gt;', $html);
        $this->assertStringContainsString('x&lt;y', $html);
        $this->assertStringContainsString('Nothing missing', $html);
        $this->assertStringContainsString('panth_aivisibility/readiness/export', $html);
        $this->assertStringNotContainsString('<b>11</b>', $html);
        $this->assertFalse($page->hasNextPage());
    }

    /**
     * Regression (deep test F5-4): without admin URL secret keys the CSV link carries the form key the export
     * controller then requires; with secret keys it does not.
     */
    public function testExportLinkCarriesTheFormKeyOnlyWithoutSecretKeys(): void
    {
        foreach ([false, true] as $secretKeys) {
            $page = $this->readinessPage();
            $params = [];
            $url = $this->createStub(\Magento\Backend\Model\UrlInterface::class);
            $url->method('useSecretKey')->willReturn($secretKeys);
            $url->method('getUrl')->willReturnCallback(static function ($route, $routeParams = []) use (&$params): string {
                $params = $routeParams['_query'] ?? [];
                return 'https://shop.test/admin/' . $route;
            });
            \Closure::bind(function () use ($url): void {
                $this->_urlBuilder = $url;
            }, $page, Readiness::class)();
            $page->getExportUrl();
            $expected = $secretKeys ? ['store' => 1] : ['store' => 1, 'form_key' => 'fk"<x>'];
            $this->assertSame($expected, $params, $secretKeys ? 'secret keys on' : 'secret keys off');
        }
    }

    public function testNoEditLinkWithoutCatalogPermission(): void
    {
        $this->scores[1] = [['product_id' => 11, 'score' => 50, 'missing' => [], 'features' => [], 'computed_at' => '']];
        $this->aclAllowed = false;
        $page = $this->readinessPage();
        $this->assertSame('', $page->getPageRows()[0]['edit_url']);
        $this->assertContains('Magento_Catalog::products', $this->aclAsked);
        $this->assertStringNotContainsString('catalog/product/edit', $this->renderTemplate($page, 'readiness/index.phtml'));
    }

    public function testPagingUsesOffsetsAndANextLink(): void
    {
        $this->requestParams = ['store' => '2', 'p' => '2'];
        for ($i = 1; $i <= 120; $i++) {
            $this->scores[2][] = ['product_id' => $i, 'score' => 1, 'missing' => [], 'features' => [], 'computed_at' => ''];
        }
        $page = $this->readinessPage();
        $html = $this->renderTemplate($page, 'readiness/index.phtml');

        $this->assertSame([[2, 51, 50]], $this->lowestCalls);
        $this->assertCount(50, $page->getPageRows());
        $this->assertSame(51, $page->getPageRows()[0]['product_id']);
        $this->assertTrue($page->hasNextPage());
        $this->assertStringContainsString('Previous', $html);
        $this->assertStringContainsString('Next', $html);
    }

    /**
     * @dataProvider badPages
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('badPages')]
    public function testBadPageParamsFallBack($value, int $expected): void
    {
        $this->requestParams['p'] = $value;
        $this->assertSame($expected, $this->readinessPage()->getPage());
    }

    public static function badPages(): array
    {
        return [
            'text' => ['abc', 1],
            'negative' => ['-2', 1],
            'zero' => ['0', 1],
            'array' => [['3'], 1],
            'huge' => ['99999', 200],
            'ok' => ['3', 3],
        ];
    }

    public function testEmptyListAndModelStatus(): void
    {
        $this->currentModels['readiness:1'] = self::modelRow('readiness', 1, 'learning', ['needed' => 40]);
        $page = $this->readinessPage();
        $html = $this->renderTemplate($page, 'readiness/index.phtml');

        $this->assertStringContainsString('No product scores yet.', $html);
        $this->assertStringContainsString('Scores use built-in weights. Learning - needs 40 more data points', $html);
        $this->assertStringNotContainsString('readiness/export', $html, 'no CSV link without rows');

        $this->currentModels['readiness:1'] = self::modelRow('readiness', 2, 'active');
        $this->assertSame('Scores use weights learned on this store.', $this->readinessPage()->getModelStatus()['text']);
    }
}
