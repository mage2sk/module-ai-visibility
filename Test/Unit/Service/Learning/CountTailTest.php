<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Panth\AiVisibility\Service\Learning\CountTail;
use PHPUnit\Framework\TestCase;

/**
 * Tail probabilities against hand-computed values and against plain term-by-term sums (pmf recurrences,
 * independent of the incomplete gamma / beta code).
 */
class CountTailTest extends TestCase
{
    private const DELTA = 1e-9;

    public function testLogGammaKnownValues(): void
    {
        $this->assertEqualsWithDelta(log(24.0), CountTail::logGamma(5.0), 1e-12);
        $this->assertEqualsWithDelta(0.5 * log(M_PI), CountTail::logGamma(0.5), 1e-12);
        $this->assertEqualsWithDelta(0.0, CountTail::logGamma(1.0), 1e-12);
        $this->assertEqualsWithDelta(log(362880.0), CountTail::logGamma(10.0), 1e-10);
    }

    public function testPoissonHandComputed(): void
    {
        // P(X <= 2 | 3) = e^-3 (1 + 3 + 9/2) = 8.5 e^-3
        $this->assertEqualsWithDelta(8.5 * exp(-3), CountTail::poissonCdf(2, 3.0), self::DELTA);
        $this->assertEqualsWithDelta(0.42319008112684353, CountTail::poissonCdf(2, 3.0), self::DELTA);
        // P(X >= 5 | 2) = 1 - e^-2 (1 + 2 + 2 + 4/3 + 2/3) = 1 - 7 e^-2
        $this->assertEqualsWithDelta(1 - 7 * exp(-2), CountTail::poissonSf(5, 2.0), self::DELTA);
        $this->assertEqualsWithDelta(0.052653017343711125, CountTail::poissonSf(5, 2.0), self::DELTA);
        // P(X = 0 | 5) = e^-5
        $this->assertEqualsWithDelta(0.006737946999085467, CountTail::poissonCdf(0, 5.0), self::DELTA);
    }

    public function testPoissonTinyTailKeepsRelativeAccuracy(): void
    {
        // A crawler doing 200 an hour that sends nothing: P(X = 0) = e^-200
        $p = CountTail::poissonCdf(0, 200.0);
        $this->assertEqualsWithDelta(1.0, $p / exp(-200), 1e-9);
    }

    public function testPoissonEdgeCases(): void
    {
        $this->assertSame(0.0, CountTail::poissonCdf(-1, 3.0));
        $this->assertSame(1.0, CountTail::poissonCdf(0, 0.0));
        $this->assertSame(1.0, CountTail::poissonSf(0, 3.0));
        $this->assertSame(0.0, CountTail::poissonSf(1, 0.0));
    }

    public function testNegativeBinomialHandComputed(): void
    {
        // r = 2, p = 0.5: P(X = k) = (k + 1) / 2^(k + 2); P(X <= 2) = 1/4 + 2/8 + 3/16 = 0.6875
        $this->assertEqualsWithDelta(0.6875, CountTail::negBinomialCdf(2, 2.0, 0.5), self::DELTA);
        $this->assertEqualsWithDelta(0.3125, CountTail::negBinomialSf(3, 2.0, 0.5), self::DELTA);
        // r = 1 (geometric), p = 0.25: P(X <= 3) = 1 - 0.75^4
        $this->assertEqualsWithDelta(1 - 0.75 ** 4, CountTail::negBinomialCdf(3, 1.0, 0.25), self::DELTA);
    }

    public function testMeanVarianceParametrisation(): void
    {
        // mean 2, variance 4 -> p = 0.5, r = 2
        $this->assertSame([2.0, 0.5], CountTail::negBinomialParams(2.0, 4.0));
        $this->assertEqualsWithDelta(0.6875, CountTail::lowerTail(2, 2.0, 4.0), self::DELTA);
        $this->assertEqualsWithDelta(0.3125, CountTail::upperTail(3, 2.0, 4.0), self::DELTA);
        // mean 3, variance 12 -> p = 0.25, r = 1
        $this->assertEqualsWithDelta(0.68359375, CountTail::lowerTail(3, 3.0, 12.0), self::DELTA);
        // P(X = 0) = p^r: mean 10, variance 30 -> p = 1/3, r = 5 -> 1/243
        $this->assertEqualsWithDelta(1 / 243, CountTail::lowerTail(0, 10.0, 30.0), self::DELTA);
    }

    public function testVarianceAtOrBelowMeanIsPoisson(): void
    {
        $poisson = CountTail::poissonCdf(2, 3.0);
        $this->assertEqualsWithDelta($poisson, CountTail::lowerTail(2, 3.0, 3.0), 1e-15);
        $this->assertEqualsWithDelta($poisson, CountTail::lowerTail(2, 3.0, 1.0), 1e-15);
        $this->assertEqualsWithDelta(CountTail::poissonSf(5, 2.0), CountTail::upperTail(5, 2.0, 2.0), 1e-15);
        $this->assertSame(1.0, CountTail::lowerTail(0, 0.0, 0.0));
        $this->assertSame(0.0, CountTail::upperTail(4, 0.0, 0.0));
        $this->assertSame(1.0, CountTail::upperTail(0, 5.0, 9.0));
    }

    public function testBinomialHandComputed(): void
    {
        // P(X >= 3 | 10, 0.1) = 1 - (0.9^10 + 10 * 0.1 * 0.9^9 + 45 * 0.01 * 0.9^8)
        $expected = 1 - (0.9 ** 10 + 10 * 0.1 * 0.9 ** 9 + 45 * 0.01 * 0.9 ** 8);
        $this->assertEqualsWithDelta($expected, CountTail::binomialSf(3, 10, 0.1), self::DELTA);
        $this->assertEqualsWithDelta(0.0701908264, CountTail::binomialSf(3, 10, 0.1), 1e-9);
        $this->assertSame(1.0, CountTail::binomialSf(0, 10, 0.1));
        $this->assertSame(0.0, CountTail::binomialSf(11, 10, 0.1));
        $this->assertSame(0.0, CountTail::binomialSf(1, 10, 0.0));
        $this->assertSame(1.0, CountTail::binomialSf(4, 10, 1.0));
    }

    /**
     * @dataProvider poissonCases
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('poissonCases')]
    public function testPoissonMatchesTermByTermSum(int $k, float $mu): void
    {
        $pmf = exp(-$mu);
        $cdf = 0.0;
        for ($i = 0; $i <= $k; $i++) {
            $cdf += $pmf;
            $pmf *= $mu / ($i + 1);
        }
        $this->assertEqualsWithDelta(1.0, CountTail::poissonCdf($k, $mu) / $cdf, 1e-8);
        $this->assertEqualsWithDelta(1.0 - $cdf, CountTail::poissonSf($k + 1, $mu), 1e-10);
    }

    public static function poissonCases(): array
    {
        return [
            'small' => [4, 1.5],
            'centre' => [30, 30.0],
            'low tail of 200' => [150, 200.0],
            'far low tail' => [100, 200.0],
            'high side' => [260, 200.0],
        ];
    }

    /**
     * @dataProvider negBinomialCases
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('negBinomialCases')]
    public function testNegativeBinomialMatchesTermByTermSum(int $k, float $mean, float $variance): void
    {
        [$r, $p] = CountTail::negBinomialParams($mean, $variance);
        $pmf = $p ** $r;
        $cdf = 0.0;
        for ($i = 0; $i <= $k; $i++) {
            $cdf += $pmf;
            $pmf *= ($i + $r) / ($i + 1) * (1 - $p);
        }
        $this->assertEqualsWithDelta(1.0, CountTail::lowerTail($k, $mean, $variance) / $cdf, 1e-8);
        $this->assertEqualsWithDelta(1.0 - $cdf, CountTail::upperTail($k + 1, $mean, $variance), 1e-9);
    }

    public static function negBinomialCases(): array
    {
        return [
            'overdispersed crawler, zero hits' => [0, 200.0, 3600.0],
            'overdispersed crawler, low' => [60, 200.0, 3600.0],
            'mild overdispersion' => [15, 30.0, 45.0],
            'heavy' => [5, 10.0, 100.0],
            'spike side' => [400, 200.0, 2500.0],
        ];
    }

    public function testBinomialMatchesTermByTermSum(): void
    {
        $n = 300;
        $p = 0.02;
        $pmf = (1 - $p) ** $n;
        $cdf = 0.0;
        for ($i = 0; $i < 20; $i++) {
            $cdf += $pmf;
            $pmf *= ($n - $i) / ($i + 1) * $p / (1 - $p);
        }
        $this->assertEqualsWithDelta(1.0 - $cdf, CountTail::binomialSf(20, $n, $p), 1e-10);
    }

    public function testLargeCountsStayFast(): void
    {
        $start = microtime(true);
        $p = CountTail::lowerTail(150000, 200000.0, 250000.0);
        $q = CountTail::upperTail(250000, 200000.0, 250000.0);
        $this->assertLessThan(1e-10, $p);
        $this->assertLessThan(1e-10, $q);
        $this->assertLessThan(1.0, microtime(true) - $start, 'a few hundred iterations, not one per count');
    }
}
