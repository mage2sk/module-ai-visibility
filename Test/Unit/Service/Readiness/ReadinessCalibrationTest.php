<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Readiness;

use Panth\AiVisibility\Api\ProductFeatureExtractorInterface as F;
use Panth\AiVisibility\Service\Readiness\FeatureStrength;
use Panth\AiVisibility\Service\Readiness\RidgeRegression;
use Panth\AiVisibility\Service\Simulator\Prng;
use PHPUnit\Framework\TestCase;

/**
 * Family false-strong rate and power of the readiness model's "strong feature" decision, with exactly the
 * analysis ReadinessModel::fit() runs (RidgeRegression::analyse with its defaults, FeatureStrength::classify).
 *
 * Regression for the re-verifier's finding: on no-effect catalogues of 200 products with rare yes/no flags
 * (about 4 noindex and 7 out-of-stock products) the bootstrap-only rule showed a strong feature in 9.0% of
 * 200 seeds ("mid" demand; 7.5% with "low" demand) against the promised family rate of 5%; the noindex and
 * in-stock flags caused a third of them. With the support rule, max(bootstrap, HC3) errors and the Student
 * quantile: 200 products 3.0% / 3.0% (300 seeds each), 400 products 1.7-4.0%, 1000 products 0 of 100; the
 * planted 2x effect is still found first in 90-96% of 1000-product catalogues (same as before) and in all
 * dev-store-like 200-product catalogues.
 */
class ReadinessCalibrationTest extends TestCase
{
    public function testNoEffectCatalogueOf200ProductsKeepsTheFamilyRate(): void
    {
        // 200 seeds; the bootstrap-only rule failed here with 18 of 200 (9.0%)
        [$runs, $report] = $this->falseStrong(200, 'mid', 1, 200);
        $this->assertLessThanOrEqual(10, $runs, 'false strong in ' . $runs . '/200: ' . implode(' | ', $report));
    }

    public function testNoEffectCatalogueOf400ProductsKeepsTheFamilyRate(): void
    {
        [$runs, $report] = $this->falseStrong(400, 'low', 1, 50);
        $this->assertLessThanOrEqual(2, $runs, 'false strong in ' . $runs . '/50: ' . implode(' | ', $report));
    }

    public function testNoEffectCatalogueOf1000ProductsShowsNoStrongFeature(): void
    {
        [$runs, $report] = $this->falseStrong(1000, 'tail', 1, 8);
        $this->assertSame(0, $runs, implode(' | ', $report));
    }

    public function testPlantedEffectIsFoundFirstIn1000ProductCatalogues(): void
    {
        $first = 0;
        $report = [];
        for ($seed = 1; $seed <= 10; $seed++) {
            [$x, $y, $codes] = ReadinessCatalogueFixture::build(1000, $seed, 'mid', 2.0);
            $ranked = FeatureStrength::ranked(
                (new FeatureStrength())->classify((new RidgeRegression())->analyse($x, $y, 1), $codes)
            );
            $report[] = $seed . ':' . implode(',', $ranked);
            if (($ranked[0] ?? '') === F::FEATURE_SD_COMPLETE) {
                $first++;
            }
        }
        $this->assertGreaterThanOrEqual(8, $first, implode(' | ', $report));
    }

    public function testPlantedEffectIsFoundFirstInDevStoreLikeCatalogues(): void
    {
        // The dev-store gate setup: 200 products, about 40% with complete structured data, long-tail demand
        $first = 0;
        $report = [];
        for ($seed = 1; $seed <= 20; $seed++) {
            [$x, , $yPlant, $codes] = ReadinessGateTest::longTailCatalogue($seed);
            $ranked = FeatureStrength::ranked(
                (new FeatureStrength())->classify((new RidgeRegression())->analyse($x, $yPlant, 1), $codes)
            );
            $report[] = $seed . ':' . implode(',', $ranked);
            if (($ranked[0] ?? '') === F::FEATURE_SD_COMPLETE) {
                $first++;
            }
        }
        $this->assertGreaterThanOrEqual(18, $first, implode(' | ', $report));
    }

    public function testRareFlagIsNeverStrongEvenWithAHugeEffect(): void
    {
        // 5 noindex products in 200 get no fetches at all: a huge effect, but too few products to judge
        $prng = new Prng(7, 'readiness_rare_flag');
        $x = [];
        $y = [];
        for ($i = 0; $i < 200; $i++) {
            $noindex = $i % 40 === 0 ? 1.0 : 0.0;
            $x[] = [ReadinessCatalogueFixture::normal($prng), $noindex];
            $y[] = $noindex > 0.0 ? 0.0 : log1p(ReadinessCatalogueFixture::poisson($prng, 20.0));
        }
        $analysis = (new RidgeRegression())->analyse($x, $y, 1);
        // Continuous values are all distinct: 199 rows differ from the (single) most common one
        $this->assertSame([0 => 199, 1 => 5], $analysis['support']);
        $classified = (new FeatureStrength())->classify($analysis, ['desc_words', 'noindex']);
        // Standardised: about -3 in log1p(fetches) times the flag's standard deviation 0.156
        $this->assertLessThan(-0.3, $classified['noindex']['beta']);
        $this->assertFalse($classified['noindex']['judgeable']);
        $this->assertFalse($classified['noindex']['strong']);
        $this->assertTrue($classified['desc_words']['judgeable']);
        $this->assertSame(['noindex'], FeatureStrength::unjudged($classified));
    }

    /**
     * Runs with at least one strong feature on no-effect catalogues
     *
     * @param int $n
     * @param string $demand
     * @param int $from First seed
     * @param int $seeds
     * @return array{0: int, 1: string[]}
     */
    private function falseStrong(int $n, string $demand, int $from, int $seeds): array
    {
        $runs = 0;
        $report = [];
        for ($seed = $from; $seed < $from + $seeds; $seed++) {
            [$x, $y, $codes] = ReadinessCatalogueFixture::build($n, $seed, $demand);
            $analysis = (new RidgeRegression())->analyse($x, $y, 1);
            $this->assertNotNull($analysis);
            $ranked = FeatureStrength::ranked((new FeatureStrength())->classify($analysis, $codes));
            if ($ranked !== []) {
                $runs++;
                $report[] = $seed . ':' . implode(',', $ranked);
            }
        }
        return [$runs, $report];
    }
}
