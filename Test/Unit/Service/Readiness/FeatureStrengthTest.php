<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Readiness;

use Panth\AiVisibility\Service\Readiness\FeatureStrength;
use PHPUnit\Framework\TestCase;

/**
 * Strong-feature rule (percentile interval, size, Bonferroni interval) and the normal quantile.
 */
class FeatureStrengthTest extends TestCase
{
    /**
     * @return array<string, array{float, float}>
     */
    public static function quantiles(): array
    {
        return [
            'median' => [0.5, 0.0],
            '95% two-sided' => [0.975, 1.959963985],
            '99% two-sided' => [0.995, 2.575829304],
            'lower tail' => [0.01, -2.326347874],
            'deep tail' => [0.0005, -3.290526731],
        ];
    }

    /**
     * @dataProvider quantiles
     * @param float $p
     * @param float $z
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('quantiles')]
    public function testInverseNormalMatchesTables(float $p, float $z): void
    {
        $this->assertEqualsWithDelta($z, FeatureStrength::inverseNormal($p), 1e-8);
    }

    public function testBonferroniCriticalValues(): void
    {
        // Family alpha 5%. One test: two-sided 95% -> 1.960; ten tests: each at 0.5% -> 2.807
        $this->assertEqualsWithDelta(1.959963985, FeatureStrength::bonferroniZ(1), 1e-8);
        $this->assertEqualsWithDelta(2.807033768, FeatureStrength::bonferroniZ(10), 1e-8);
        $this->assertSame(INF, FeatureStrength::inverseNormal(1.0));
        $this->assertSame(-INF, FeatureStrength::inverseNormal(0.0));
    }

    public function testEveryConditionIsNeeded(): void
    {
        // Five features -> z = Φ⁻¹(1 - 0.05 / 10) = 2.57583
        $analysis = [
            'beta' => [0 => 0.30, 1 => 0.08, 2 => -0.25, 3 => 0.20, 4 => 0.20],
            'low' => [0 => 0.10, 1 => 0.02, 2 => -0.40, 3 => -0.01, 4 => 0.05],
            'high' => [0 => 0.50, 1 => 0.14, 2 => -0.11, 3 => 0.40, 4 => 0.35],
            'se' => [0 => 0.10, 1 => 0.02, 2 => 0.08, 3 => 0.05, 4 => 0.11],
        ];
        $codes = ['a', 'small', 'negative', 'touches_zero', 'wide'];
        $classified = (new FeatureStrength())->classify($analysis, $codes);

        $z = FeatureStrength::bonferroniZ(5);
        $this->assertEqualsWithDelta(2.575829304, $z, 1e-8);
        $this->assertEqualsWithDelta($z, $classified['a']['z'], 1e-12);
        $this->assertTrue($classified['a']['strong'], '0.30 - 2.58 x 0.10 > 0');
        $this->assertFalse($classified['small']['strong'], 'below |beta| 0.10');
        $this->assertTrue($classified['negative']['strong'], 'negative effects can be strong too');
        $this->assertFalse($classified['touches_zero']['strong'], 'percentile interval includes 0');
        $this->assertFalse($classified['wide']['strong'], 'Bonferroni interval includes 0: 0.20 - 2.58 x 0.11 < 0');

        $this->assertSame(['a', 'negative'], FeatureStrength::ranked($classified));
        $this->assertSame([], (new FeatureStrength())->classify(['beta' => []], []));
    }

    public function testStudentCriticalValuesMatchTables(): void
    {
        // Ten features, two-sided 0.5% each: t(0.9975) for 20, 60 and 120 degrees of freedom (tables)
        $this->assertEqualsWithDelta(3.1534, FeatureStrength::criticalValue(10, 20), 2e-3);
        $this->assertEqualsWithDelta(2.9146, FeatureStrength::criticalValue(10, 60), 1e-3);
        $this->assertEqualsWithDelta(2.8599, FeatureStrength::criticalValue(10, 120), 1e-3);
        $this->assertGreaterThan(FeatureStrength::bonferroniZ(10), FeatureStrength::criticalValue(10, 10000));
        $this->assertEqualsWithDelta(FeatureStrength::bonferroniZ(10), FeatureStrength::criticalValue(10, 1000000), 1e-5);
        $this->assertSame(INF, FeatureStrength::criticalValue(10, 2));
    }

    public function testMinimumSupportIsTwentyProductsAndTenPercent(): void
    {
        $this->assertSame(20, FeatureStrength::minSupport(0));
        $this->assertSame(20, FeatureStrength::minSupport(200));
        $this->assertSame(21, FeatureStrength::minSupport(201));
        $this->assertSame(40, FeatureStrength::minSupport(400));
        $this->assertSame(100, FeatureStrength::minSupport(1000));
    }

    public function testFeaturesWithoutEnoughVarietyAreNeverStrong(): void
    {
        // n = 200 -> 20 products must differ; Student t with 200 - 3 - 1 = 196 degrees of freedom
        $analysis = [
            'n' => 200,
            'beta' => [0 => 0.40, 1 => 0.40, 2 => 0.40],
            'low' => [0 => 0.20, 1 => 0.20, 2 => 0.20],
            'high' => [0 => 0.60, 1 => 0.60, 2 => 0.60],
            'se' => [0 => 0.05, 1 => 0.05, 2 => 0.05],
            'se_sandwich' => [0 => 0.06, 1 => 0.05, 2 => 0.05],
            'support' => [0 => 200, 1 => 19, 2 => 20],
        ];
        $classified = (new FeatureStrength())->classify($analysis, ['wide', 'rare', 'enough']);
        $this->assertEqualsWithDelta(FeatureStrength::criticalValue(3, 196), $classified['wide']['z'], 1e-12);
        $this->assertTrue($classified['wide']['strong']);
        $this->assertFalse($classified['rare']['judgeable']);
        $this->assertFalse($classified['rare']['strong']);
        $this->assertTrue($classified['enough']['judgeable']);
        $this->assertTrue($classified['enough']['strong']);
        $this->assertSame(['rare'], FeatureStrength::unjudged($classified));
    }

    public function testTheLargerStandardErrorDecides(): void
    {
        // t(196) for 3 tests is about 2.42: 0.40 - 2.42 x 0.10 > 0, but 0.40 - 2.42 x 0.20 < 0
        $analysis = [
            'n' => 200,
            'beta' => [0 => 0.40, 1 => 0.40],
            'low' => [0 => 0.20, 1 => 0.20],
            'high' => [0 => 0.60, 1 => 0.60],
            'se' => [0 => 0.10, 1 => 0.10],
            'se_sandwich' => [0 => 0.10, 1 => 0.20],
            'support' => [0 => 100, 1 => 100],
        ];
        $classified = (new FeatureStrength())->classify($analysis, ['bootstrap', 'sandwich']);
        $this->assertTrue($classified['bootstrap']['strong']);
        $this->assertFalse($classified['sandwich']['strong']);
    }

    public function testRankingIsBySizeThenCode(): void
    {
        $classified = [
            'b' => ['beta' => 0.2, 'strong' => true],
            'a' => ['beta' => -0.2, 'strong' => true],
            'c' => ['beta' => 0.5, 'strong' => true],
            'd' => ['beta' => 0.9, 'strong' => false],
        ];
        $this->assertSame(['c', 'a', 'b'], FeatureStrength::ranked($classified));
    }
}
