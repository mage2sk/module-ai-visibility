<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Panth\AiVisibility\Service\Learning\BaselineMath;
use PHPUnit\Framework\TestCase;

class BaselineMathTest extends TestCase
{
    public function testMedian(): void
    {
        $this->assertSame(3.0, BaselineMath::median([5, 1, 3]));
        $this->assertSame(2.5, BaselineMath::median([4, 1, 3, 2]));
        $this->assertSame(0.0, BaselineMath::median([]));
        $this->assertSame(7.0, BaselineMath::median([7]));
    }

    public function testMad(): void
    {
        // median 2, deviations 1 1 0 0 2 4 7 -> median 1
        $this->assertSame(1.0, BaselineMath::mad([1, 1, 2, 2, 4, 6, 9]));
        $this->assertSame(0.0, BaselineMath::mad([]));
        $this->assertSame(0.0, BaselineMath::mad([5, 5, 5]));
    }

    public function testQuantileInterpolatesLinearly(): void
    {
        // position (5 - 1) * 0.9 = 3.6 -> 4 + 0.6 * (5 - 4)
        $this->assertEqualsWithDelta(4.6, BaselineMath::quantile([5, 1, 4, 2, 3], 0.9), 1e-12);
        $this->assertSame(1.0, BaselineMath::quantile([3, 1, 2], 0.0));
        $this->assertSame(3.0, BaselineMath::quantile([3, 1, 2], 1.0));
        $this->assertSame(0.0, BaselineMath::quantile([], 0.5));
    }

    public function testCountLevelUsesScaledMad(): void
    {
        // median 100; deviations 100 50 0 50 100 -> MAD 50 -> 74.13; q90 term (180 - 100) / 1.2816 = 62.42;
        // sqrt(100) = 10
        $level = BaselineMath::countLevel([0, 50, 100, 150, 200]);
        $this->assertSame(100.0, $level['median']);
        $this->assertEqualsWithDelta(1.4826 * 50, $level['spread'], 1e-9);
        $this->assertSame(5, $level['samples']);
    }

    public function testCountLevelSpreadIsFlooredAtSqrtMedian(): void
    {
        $level = BaselineMath::countLevel([100, 100, 100, 100]);
        $this->assertSame(100.0, $level['median']);
        $this->assertEqualsWithDelta(10.0, $level['spread'], 1e-12);
        // MAD 2 -> 2.97, q90 (17.2 - 14) / 1.2816 = 2.50, sqrt(14) = 3.74
        $this->assertEqualsWithDelta(sqrt(14), BaselineMath::countLevel([10, 12, 14, 16, 18])['spread'], 1e-12);
    }

    public function testBurstySlotKeepsASpread(): void
    {
        // Idle in 6 of 8 weeks, busy in 2: median 0 and MAD 0, but q90 = 120 + 0.3 * 30 = 129
        $level = BaselineMath::countLevel([0, 0, 0, 0, 0, 0, 120, 150]);
        $this->assertSame(0.0, $level['median']);
        $this->assertEqualsWithDelta(129 / 1.2816, $level['spread'], 1e-9);
    }

    public function testDispersionScaleIsTheQ99Residual(): void
    {
        // 98 hours at their median 0 and 2 bursts of 10: q99 position 99 x 0.99 = 98.01 -> 10; 10 / 2.3263
        $pairs = array_merge(array_fill(0, 98, [0, 0]), [[10, 0], [10, 0]]);
        $this->assertEqualsWithDelta(10 / 2.3263, BaselineMath::dispersionScale($pairs), 1e-9);
        // one burst: 0 + 0.01 x 10 = 0.1
        $pairs = array_merge(array_fill(0, 99, [0, 0]), [[10, 0]]);
        $this->assertEqualsWithDelta(0.1 / 2.3263, BaselineMath::dispersionScale($pairs), 1e-9);
        // residuals in Poisson units: (13 - 8) / sqrt(9) for every hour
        $this->assertEqualsWithDelta(5 / 3 / 2.3263, BaselineMath::dispersionScale(array_fill(0, 120, [13, 8])), 1e-9);
        $this->assertSame(0.0, BaselineMath::dispersionScale(array_fill(0, 99, [50, 0])), 'too few hours');
        $this->assertSame(0.0, BaselineMath::dispersionScale(array_fill(0, 120, [0, 4])), 'never above the median');
    }

    public function testRatioLevelPoolsAndSkipsEmptyHours(): void
    {
        // pooled 15 / 300; hourly shares 0.02 0.03 0.10 -> median 0.03, deviations 0.01 0 0.07 -> MAD 0.01
        $level = BaselineMath::ratioLevel([[2, 100], [3, 100], [0, 0], [10, 100]]);
        $this->assertEqualsWithDelta(0.05, $level['median'], 1e-12);
        $this->assertEqualsWithDelta(1.4826 * 0.01, $level['spread'], 1e-12);
        $this->assertSame(3, $level['samples']);
        $this->assertSame(['median' => 0.0, 'spread' => 0.0, 'samples' => 0], BaselineMath::ratioLevel([[1, 0]]));
    }

    public function testSeriesKinds(): void
    {
        $this->assertSame(BaselineMath::KIND_SHARE, BaselineMath::kind('e4xx:bots'));
        $this->assertSame(BaselineMath::KIND_SHARE, BaselineMath::kind('e5xx:bots'));
        $this->assertSame(BaselineMath::KIND_MEAN, BaselineMath::kind('ms:bots'));
        $this->assertSame(BaselineMath::KIND_COUNT, BaselineMath::kind('bot:gptbot'));
        $this->assertSame(BaselineMath::KIND_COUNT, BaselineMath::kind('visits:all'));
    }

    public function testLeaveOneOutMedians(): void
    {
        // without 1: 3 5 9 -> 5; without 5: 1 3 9 -> 3; without 3: 1 5 9 -> 5; without 9: 1 3 5 -> 3
        $this->assertSame([5.0, 3.0, 5.0, 3.0], BaselineMath::looMedians([1, 5, 3, 9]));
        // without 2: (4 + 6) / 2; without 4: (2 + 6) / 2; without 6: (2 + 4) / 2
        $this->assertSame([5.0, 4.0, 3.0], BaselineMath::looMedians([2, 4, 6]));
        $this->assertSame([4.0, 4.0, 4.0], BaselineMath::looMedians([4, 4, 4]));
        $this->assertSame([0.0], BaselineMath::looMedians([7]));
        $this->assertSame([], BaselineMath::looMedians([]));
    }

    public function testLeaveOneOutShares(): void
    {
        // all 4 / 40; without [1, 10]: 3 / 30; without [3, 10]: 1 / 30; without [0, 20]: 4 / 20
        $shares = BaselineMath::looShares([[1, 10], [3, 10], [0, 20]]);
        $this->assertEqualsWithDelta([0.1, 1 / 30, 0.2], $shares, 1e-12);
        $this->assertSame([0.5], BaselineMath::looShares([[1, 2]]), 'no other hits: the pooled share');
    }

    public function testTrendRatioIsTheMedianDailyRatioWithinBounds(): void
    {
        // ratios 1.2 0.9 1.1 3.0 1.0 (the day with expected 0.5 does not count) -> median 1.1
        $this->assertEqualsWithDelta(
            1.1,
            BaselineMath::trendRatio([[12, 10], [9, 10], [11, 10], [30, 10], [10, 10], [0, 0.5]]),
            1e-12
        );
        $this->assertNull(BaselineMath::trendRatio([[12, 10], [9, 10], [11, 10], [0, 0.5]]), 'three usable days');
        $this->assertSame(0.5, BaselineMath::trendRatio(array_fill(0, 4, [0, 10])), 'a stop keeps half the level');
        $this->assertSame(2.0, BaselineMath::trendRatio(array_fill(0, 4, [90, 10])));
    }

    public function testOverdispersionOfWindowTotals(): void
    {
        // 24 windows 120 vs 100 and 24 windows 80 vs 100: |z| = 0.6745 when
        // 20^2 / (100 + phi x 100^2) = 0.6745^2 -> phi = (400 / 0.6745^2 - 100) / 100^2 = 0.0779217
        $windows = array_merge(array_fill(0, 24, [120, 100]), array_fill(0, 24, [80, 100]), [[0, 4.9]]);
        $this->assertEqualsWithDelta((400 / 0.6745 ** 2 - 100) / 10000, BaselineMath::overdispersion($windows), 1e-12);
        $this->assertEqualsWithDelta(0.0779217, BaselineMath::overdispersion($windows), 1e-6);
        // Poisson-like residuals (sd 10 = sqrt(100)): nothing extra
        $poisson = array_merge(array_fill(0, 24, [106, 100]), array_fill(0, 24, [94, 100]));
        $this->assertSame(0.0, BaselineMath::overdispersion($poisson));
        $this->assertNull(BaselineMath::overdispersion(array_fill(0, 47, [120, 100])), 'too few windows');
        $this->assertNull(BaselineMath::overdispersion(array_fill(0, 60, [9, 4])), 'expected below 5 is left out');
    }

    public function testWindowProfileTakesSteadyGrowthAsTheLevel(): void
    {
        // Ten whole days 50 % above the normal level of 10 an hour: the level ratio is 1.5 and, compared with
        // 1.5 x expected, no window varies more than Poisson.
        [$observed, $expected, $hours] = $this->steady(10, 10.0, 15.0);
        $profile = BaselineMath::windowProfile($observed, $expected, $hours);
        $this->assertSame(['trend' => 1.5, 'disp' => [1 => 0.0, 2 => 0.0, 3 => 0.0, 24 => 0.0]], $profile);
    }

    public function testWindowProfileWithoutTrendMeasuresTheOffsetAsVariance(): void
    {
        // Every window is 50 % above its expected total E: phi = ((0.5 E)^2 / 0.6745^2 - E) / E^2
        //   = 0.25 / 0.6745^2 - 1 / E with E = 10, 20, 30, 240.
        [$observed, $expected, $hours] = $this->steady(10, 10.0, 15.0);
        $profile = BaselineMath::windowProfile($observed, $expected, $hours, false);
        $this->assertSame(1.0, $profile['trend']);
        foreach ([1 => 10, 2 => 20, 3 => 30, 24 => 240] as $length => $total) {
            $this->assertEqualsWithDelta(0.25 / 0.6745 ** 2 - 1 / $total, $profile['disp'][$length], 1e-6);
        }
    }

    public function testWindowProfileFallsBackToTheDayValue(): void
    {
        // 1 an hour: windows of 1-3 hours expect less than 5 and are not measured, so they take the 24-hour value
        [$observed, $expected, $hours] = $this->steady(10, 1.0, 1.5);
        $profile = BaselineMath::windowProfile($observed, $expected, $hours, false);
        $this->assertEqualsWithDelta(0.25 / 0.6745 ** 2 - 1 / 24, $profile['disp'][24], 1e-6);
        $this->assertSame($profile['disp'][24], $profile['disp'][1]);
        $this->assertSame($profile['disp'][24], $profile['disp'][3]);

        // Three days are not enough for a level ratio: trend 1, no window measured
        [$observed, $expected, $hours] = $this->steady(3, 10.0, 15.0);
        $this->assertSame(
            ['trend' => 1.0, 'disp' => [1 => 0.0, 2 => 0.0, 3 => 0.0, 24 => 0.0]],
            BaselineMath::windowProfile($observed, $expected, $hours)
        );
    }

    /**
     * Whole UTC days of constant observed and expected hourly values
     *
     * @param int $days
     * @param float $expected
     * @param float $observed
     * @return array{0: float[], 1: float[], 2: int[]}
     */
    private function steady(int $days, float $expected, float $observed): array
    {
        $start = (int)strtotime('2026-10-05 00:00:00 UTC');
        $hours = range($start, $start + ($days * 24 - 1) * 3600, 3600);
        return [array_fill(0, count($hours), $observed), array_fill(0, count($hours), $expected), $hours];
    }
}
