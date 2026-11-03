<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Readiness;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\ProductFeatureExtractorInterface as F;
use Panth\AiVisibility\Service\Readiness\CatalogScope;
use Panth\AiVisibility\Service\Readiness\FeatureExtractor;
use Panth\AiVisibility\Service\Readiness\SimulatedOverlay;
use Panth\AiVisibility\Service\Recommendation\Rule\Support\ProductContentLookup;
use PHPUnit\Framework\TestCase;

/**
 * Feature values computed by hand from stubbed catalogue reads, module detection and llms.txt URL parsing.
 */
class FeatureExtractorTest extends TestCase
{
    private const NOW = '2026-11-02 00:00:00';

    public function testFeaturesWithEveryModuleInstalled(): void
    {
        $extractor = $this->extractor(
            ['Panth_StructuredData', 'Panth_LlmsTxt', 'Panth_AdvancedSEO'],
            ['manufacturer', 'gtin', 'is_featured', 'meta_robots'],
            [
                'panth_structured_data/structured_data/brand' => '1',
                'panth_structured_data/structured_data/brand_attribute' => 'manufacturer',
                'panth_structured_data/structured_data/gtin_attribute' => 'gtin',
                'panth_structured_data/structured_data/mpn_attribute' => '',
                'panth_structured_data/structured_data/default_brand' => '',
                'panth_structured_data/structured_data/brand_use_store_name_fallback' => '0',
                'panth_llms_txt/llms_txt/enabled' => '1',
                'panth_llms_txt/llms_txt/priority_urls' => "Sale | /sale-item.html\nhttps://shop.example/about.html",
                'panth_llms_txt/weighting/pinned_urls' => '/gear/*=0.1',
                'panth_llms_txt/weighting/min_score' => '0.20',
                'panth_llms_txt/llms_txt/featured_attribute' => 'is_featured',
                'panth_seo/robots/default_robots' => 'INDEX,FOLLOW',
            ]
        );

        $this->assertSame(F::FEATURES, $extractor->featureCodes());
        $rows = $extractor->features(1, [5, 7, 9, 0, 'x', 5]);

        $this->assertSame([5, 7], array_keys($rows), 'product 9 is not enabled / visible');
        $this->assertEqualsWithDelta([
            F::FEATURE_DESC_WORDS => log(100),
            F::FEATURE_SD_COMPLETE => 0.75,          // price, stock known, brand; no GTIN
            F::FEATURE_IN_LLMS => 0.0,               // pinned prefix scored below the minimum
            F::FEATURE_IMAGE_ALT => 0.75,
            F::FEATURE_REVIEWS => log1p(3),
            F::FEATURE_IN_STOCK => 1.0,
            F::FEATURE_BOT_MS => log(500),
            F::FEATURE_URL_DEPTH => 2.0,
            F::FEATURE_NOINDEX => 1.0,
            F::FEATURE_DAYS_SINCE_UPDATE => log1p(32),
        ], $rows[5], 1e-12);
        $this->assertSame(F::FEATURES, array_keys($rows[5]));
        $this->assertEqualsWithDelta([
            F::FEATURE_DESC_WORDS => 0.0,
            F::FEATURE_SD_COMPLETE => 0.5,           // stock known and GTIN only
            F::FEATURE_IN_LLMS => 1.0,
            F::FEATURE_IMAGE_ALT => 0.0,
            F::FEATURE_REVIEWS => 0.0,
            F::FEATURE_IN_STOCK => 0.0,
            F::FEATURE_URL_DEPTH => 1.0,
            F::FEATURE_NOINDEX => 0.0,
            F::FEATURE_DAYS_SINCE_UPDATE => 0.0,
        ], $rows[7], 1e-12);
        $this->assertArrayNotHasKey(F::FEATURE_BOT_MS, $rows[7], 'no timed bot hit: left out, never 0');
        $this->assertSame([], $extractor->features(1, []));
    }

    public function testMissingModulesSkipFeaturesAndFallBackForStructuredData(): void
    {
        $extractor = $this->extractor(
            [],
            ['manufacturer', 'ean', 'meta_robots'],
            ['panth_seo/robots/default_robots' => '']
        );

        $codes = $extractor->featureCodes();
        $this->assertNotContains(F::FEATURE_IN_LLMS, $codes);
        $this->assertNotContains(F::FEATURE_NOINDEX, $codes, 'the attribute alone is not enough');
        $rows = $extractor->features(1, [5, 7]);
        $this->assertArrayNotHasKey(F::FEATURE_IN_LLMS, $rows[5]);
        $this->assertArrayNotHasKey(F::FEATURE_NOINDEX, $rows[5]);
        // fallback attribute lists: 5 = price, stock known, manufacturer; 7 = stock known, ean
        $this->assertSame(0.75, $rows[5][F::FEATURE_SD_COMPLETE]);
        $this->assertSame(0.5, $rows[7][F::FEATURE_SD_COMPLETE]);
    }

    public function testStoreNameFallbackMakesTheBrandAlwaysPresent(): void
    {
        $extractor = $this->extractor(
            ['Panth_StructuredData'],
            ['manufacturer'],
            [
                'panth_structured_data/structured_data/brand' => '1',
                'panth_structured_data/structured_data/brand_attribute' => 'manufacturer',
                'panth_structured_data/structured_data/brand_use_store_name_fallback' => '1',
            ]
        );
        $rows = $extractor->features(1, [7]);
        $this->assertSame(0.5, $rows[7][F::FEATURE_SD_COMPLETE], 'stock known + brand fallback');
    }

    public function testRealModeIgnoresTheSimulatedOverlay(): void
    {
        $config = [
            'panth_structured_data/structured_data/brand' => '1',
            'panth_structured_data/structured_data/brand_attribute' => 'manufacturer',
        ];
        $overlay = $this->createMock(SimulatedOverlay::class);
        $overlay->expects($this->never())->method('products');
        $extractor = $this->extractor(['Panth_StructuredData'], ['manufacturer'], $config, $overlay);
        $rows = $extractor->features(1, [5, 7]);
        $this->assertSame(0.75, $rows[5][F::FEATURE_SD_COMPLETE]);
        $this->assertSame(0.25, $rows[7][F::FEATURE_SD_COMPLETE]);
        $this->assertSame($rows, $extractor->features(1, [5, 7], false));
    }

    public function testSimulatedModeAppliesTheOverlayToStructuredDataOnly(): void
    {
        $config = [
            'panth_structured_data/structured_data/brand' => '1',
            'panth_structured_data/structured_data/brand_attribute' => 'manufacturer',
        ];
        $overlay = $this->createStub(SimulatedOverlay::class);
        $overlay->method('products')->willReturnMap([[1, [7 => true, 99 => true]]]);
        $extractor = $this->extractor(['Panth_StructuredData'], ['manufacturer'], $config, $overlay);
        $real = $extractor->features(1, [5, 7]);
        $simulated = $extractor->features(1, [5, 7], true);
        $this->assertSame([5, 7], array_keys($simulated), 'the overlay never adds products');
        $this->assertSame($real[5], $simulated[5]);
        $this->assertSame(1.0, $simulated[7][F::FEATURE_SD_COMPLETE]);
        $expected = $real[7];
        $expected[F::FEATURE_SD_COMPLETE] = 1.0;
        $this->assertSame($expected, $simulated[7], 'other features keep their real values');
    }

    public function testParseLlmsUrls(): void
    {
        $urls = FeatureExtractor::parseLlmsUrls(
            "Sale | /sale.html\n/new.html\n# comment\n\nhttps://shop.example/about-us.html?x=1\nBroken |",
            "/gear/*=1.0\n/bags/tote.html=0.5\n/low.html=0.1\nnot-a-line\n/bad.html=abc",
            0.2
        );
        $this->assertSame(['/sale.html', '/new.html', '/about-us.html', '/bags/tote.html'], array_keys($urls['exact']));
        $this->assertSame(['/gear/'], $urls['prefixes']);

        $context = ['llms_exact' => $urls['exact'], 'llms_prefixes' => $urls['prefixes']];
        $this->assertTrue(FeatureExtractor::listed('gear/yoga/mat.html', $context));
        $this->assertTrue(FeatureExtractor::listed('sale.html', $context));
        $this->assertFalse(FeatureExtractor::listed('low.html', $context));
        $this->assertFalse(FeatureExtractor::listed('gearbox.html', $context));
    }

    public function testDepthAndDays(): void
    {
        $this->assertSame(1, FeatureExtractor::depth('bag.html'));
        $this->assertSame(3, FeatureExtractor::depth('/men/tops/tee.html/'));
        $this->assertSame(1, FeatureExtractor::depth(''));
        $now = (int)strtotime(self::NOW . ' UTC');
        $this->assertSame(1.0, FeatureExtractor::daysSince('2026-10-31 23:59:59', $now));
        $this->assertSame(0.0, FeatureExtractor::daysSince('2027-01-01 00:00:00', $now));
        $this->assertSame(0.0, FeatureExtractor::daysSince('not a date', $now));
    }

    /**
     * Extractor over stubbed catalogue reads for products 5 and 7 (9 is not eligible)
     *
     * @param string[] $modules Enabled modules
     * @param string[] $attributes Existing attributes
     * @param array<string, string> $config Store config values
     * @param SimulatedOverlay|null $overlay
     * @return FeatureExtractor
     */
    private function extractor(
        array $modules,
        array $attributes,
        array $config,
        ?SimulatedOverlay $overlay = null
    ): FeatureExtractor {
        $catalog = $this->createStub(CatalogScope::class);
        $catalog->method('filterEligible')->willReturnCallback(
            static fn (int $store, array $ids): array => array_intersect_key(
                [5 => '2026-10-01 00:00:00', 7 => '2026-11-01 12:00:00'],
                array_flip($ids)
            )
        );
        $catalog->method('hasAttribute')->willReturnCallback(
            static fn (string $code): bool => in_array($code, $attributes, true)
        );
        $values = [
            'manufacturer' => [5 => '12'],
            'gtin' => [7 => '0123456789012'],
            'ean' => [7 => '4006381333931'],
            'is_featured' => [7 => '1'],
            'meta_robots' => [5 => 'NOINDEX,FOLLOW'],
        ];
        $catalog->method('attributeValues')->willReturnCallback(
            static fn (string $code): array => in_array($code, $attributes, true) ? ($values[$code] ?? []) : []
        );
        $catalog->method('inStock')->willReturn([5 => true]);
        $catalog->method('stockKnown')->willReturn([5 => true, 7 => true]);
        $catalog->method('priced')->willReturn([5 => true]);
        $catalog->method('reviewCounts')->willReturn([5 => 3]);
        $catalog->method('productPaths')->willReturn([5 => 'gear/bag.html', 7 => 'sale-item.html']);
        $catalog->method('botMs')->willReturn([5 => 499.0]);

        $content = $this->createStub(ProductContentLookup::class);
        $content->method('descriptionWords')->willReturn([5 => 99, 7 => 0]);
        $content->method('imageLabels')->willReturn([5 => ['images' => 4, 'missing' => 1]]);

        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path): ?string => $config[$path] ?? null
        );
        $scopeConfig->method('isSetFlag')->willReturnCallback(
            static fn (string $path): bool => !empty($config[$path])
        );

        $moduleManager = $this->createStub(ModuleManager::class);
        $moduleManager->method('isEnabled')->willReturnCallback(
            static fn (string $module): bool => in_array($module, $modules, true)
        );
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn((int)strtotime(self::NOW . ' UTC'));

        return new FeatureExtractor(
            $catalog,
            $content,
            $scopeConfig,
            $moduleManager,
            $dateTime,
            $overlay ?? $this->createStub(SimulatedOverlay::class)
        );
    }
}
