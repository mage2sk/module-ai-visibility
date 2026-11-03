<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Panth\AiVisibility\Service\Learning\ExcessEstimator;
use PHPUnit\Framework\TestCase;

/**
 * Hand-computed checks of the excess estimator (flat weights: one exposure unit per hour).
 */
class ExcessEstimatorTest extends TestCase
{
    private const F = 1790035200; // UTC midnight
    private const D = 86400;

    public function testDayVariationByHand(): void
    {
        // Two days of exposure 10, window exposure 1 per day: Eout = 18, out 2 + 8 -> rate 10 / 18, expected 5 a day.
        // c = ((2 - 5)^2 - 5 + (8 - 5)^2 - 5) / (5^2 + 5^2) = 8 / 50 = 0.16
        $path = ['obs' => [0, 0], 'out' => [2, 8], 'ein' => [1.0, 1.0], 'conf' => [0, 0]];
        $this->assertEqualsWithDelta(0.16, ExcessEstimator::dayVariation(['p' => $path], [10.0, 10.0]), 1e-12);
        // Less spread than Poisson noise -> 0; a path whose windows cover most of its time is ignored
        $even = ['obs' => [0, 0], 'out' => [5, 5], 'ein' => [1.0, 1.0], 'conf' => [0, 0]];
        $this->assertSame(0.0, ExcessEstimator::dayVariation(['p' => $even], [10.0, 10.0]));
        $covered = ['obs' => [0, 0], 'out' => [0, 9], 'ein' => [6.0, 6.0], 'conf' => [0, 0]];
        $this->assertSame(0.0, ExcessEstimator::dayVariation(['p' => $covered], [10.0, 10.0]));
    }

    public function testMergeWindowsMergesOverlapsAndClipsToThePeriod(): void
    {
        $this->assertSame(
            [[100, 250], [300, 500], [950, 1000]],
            ExcessEstimator::mergeWindows([300, 100, 400, 150, 950, -500, 2000], 100, 0, 1000)
        );
        // Touching windows merge; a window ending exactly at the start is kept as a point.
        $this->assertSame([[0, 0], [10, 30]], ExcessEstimator::mergeWindows([-10, 10, 20], 10, 0, 100));
        $this->assertSame([], ExcessEstimator::mergeWindows([], 10, 0, 100));
    }

    public function testHourWeightsAreDayTimesHourFactorsWithSmoothing(): void
    {
        // Day totals [2, 1], hour totals h0 = 2, h1 = 1, others 0; weight = (day + 1) x (hour + 1).
        $weights = ExcessEstimator::hourWeights([0 => 2, 25 => 1, 99 => 50, -1 => 5], 2);
        $this->assertCount(48, $weights);
        $this->assertSame(9.0, $weights[0]);
        $this->assertSame(6.0, $weights[1]);
        $this->assertSame(3.0, $weights[2]);
        $this->assertSame(6.0, $weights[24]);
        $this->assertSame(4.0, $weights[25]);
        $this->assertSame(2.0, $weights[30]);
        $this->assertSame([1.0, 1.0], array_slice(ExcessEstimator::hourWeights([], 1), 0, 2));
    }

    /**
     * Two days, flat weights (total exposure 48), window 600 s, q = 0.9, sample rate 0.25.
     * Path A windows: [3600, 4200] + [3900, 4500] merged = 900 s (0.25) on day 0, [93600, 94200] = 1/6 on day 1:
     * Ein = 5/12, Eout = 571/12, rho = 5/571. Landings inside 3 (one exactly at a window end), outside 4.
     *   hidden = (3 - 4 x 5/571) / (0.9 - 0.1 x 5/571) = 1693 / 513.4 = 3.297624; raw = x4 = 13.190495
     *   day 0 = (2 - 48/571 x 0.25) / den / s = 4520 / 513.4 = 8.804051; day 1 = 2252 / 513.4 = 4.386443
     *   precision = 0.9 x 3.297624 / 3 = 0.989287; expected = 20/571 = 0.035026
     */
    public function testHandComputedSinglePath(): void
    {
        $result = $this->estimator()->estimate(
            $this->pathAFetches(),
            $this->pathALandings(),
            [],
            self::F,
            2,
            600,
            0.9,
            0.25,
            [],
            7,
            0
        );
        $this->assertEqualsWithDelta(4 * 1693 / 513.4, $result['raw'], 1e-9);
        $this->assertEqualsWithDelta(13.190495, $result['estimated'], 1e-6);
        $this->assertSame(3, $result['observed']);
        $this->assertEqualsWithDelta(20 / 571, $result['expected'], 1e-12);
        $this->assertEqualsWithDelta(0.9 * (1693 / 513.4) / 3, $result['precision'], 1e-9);
        $this->assertEqualsWithDelta(4520 / 513.4, $result['day_raw'][0], 1e-9);
        $this->assertEqualsWithDelta(2252 / 513.4, $result['day_raw'][1], 1e-9);
        $this->assertEqualsWithDelta($result['estimated'], array_sum($result['days']), 1e-9);
        $this->assertSame(1, $result['paths']);
        $this->assertSame([], $result['excluded']);
        $this->assertSame($result['raw'], $result['low'], 'no resamples: the range is the point');
    }

    /**
     * Path B is fetched every 10 minutes all period (its windows cover everything) and is left out; 1 of the
     * 4 confirmed visits landed on B, so the rest is scaled by 1 / (1 - 1/4): 13.190495 x 4/3 = 17.587326.
     * B's landings do not count either way.
     */
    public function testPathWithoutOutOfWindowTimeIsLeftOutAndScaledByConfirmedShare(): void
    {
        $fetches = $this->pathAFetches();
        $landings = $this->pathALandings();
        for ($t = self::F - 600; $t < self::F + 2 * self::D; $t += 600) {
            $fetches['b'][] = $t;
        }
        $landings['b'] = [self::F + 10, self::F + 20, self::F + 30, self::F + 100000];
        $confirmed = ['b' => [self::F + 5000], 'c' => [self::F + 6000, self::F + 7000], 'a' => [self::F + 3700]];
        $result = $this->estimator()->estimate($fetches, $landings, $confirmed, self::F, 2, 600, 0.9, 0.25, [], 7, 0);

        $this->assertEqualsWithDelta(4 * 1693 / 513.4 * 4 / 3, $result['raw'], 1e-9);
        $this->assertSame(['b'], $result['excluded']);
        $this->assertEqualsWithDelta(0.25, $result['excluded_share'], 1e-12);
        $this->assertSame(3, $result['observed'], 'only path A counts');
        $this->assertEqualsWithDelta($result['raw'], array_sum($result['day_raw']), 1e-9);
    }

    public function testConfirmedVisitsOnRegularPathsDoNotChangeTheEstimate(): void
    {
        $base = $this->estimator()->estimate(
            $this->pathAFetches(),
            $this->pathALandings(),
            [],
            self::F,
            2,
            600,
            0.9,
            0.25,
            [],
            7,
            0
        );
        // Confirmed visits inside A's windows are not landings: they only matter for left-out paths.
        $withVisits = $this->estimator()->estimate(
            $this->pathAFetches(),
            $this->pathALandings(),
            ['a' => [self::F + 3700, self::F + 3800, self::F + 93650]],
            self::F,
            2,
            600,
            0.9,
            0.25,
            [],
            7,
            0
        );
        $this->assertSame($base['raw'], $withVisits['raw']);
    }

    /**
     * One day, q = 1, s = 1, each path one window [0, 3600] (Ein 1, Eout 23, rho 1/23).
     * P: 2 inside, 0 outside -> +2. Q: 0 inside, 23 outside -> 0 - 23/23 = -1. Sum = 1, not 2: per-path values
     * are never clamped (clamping them would push every estimate up).
     */
    public function testPerPathValuesAreNotClamped(): void
    {
        $outside = [];
        for ($i = 0; $i < 23; $i++) {
            $outside[] = self::F + 3601 + $i * 3600;
        }
        $result = $this->estimator()->estimate(
            ['p' => [self::F], 'q' => [self::F], 'never-landed' => [self::F]],
            ['p' => [self::F + 10, self::F + 3600], 'q' => $outside, 'not-fetched' => [self::F + 5]],
            [],
            self::F,
            1,
            3600,
            1.0,
            1.0,
            [],
            7
        );
        $this->assertEqualsWithDelta(1.0, $result['raw'], 1e-12);
        $this->assertSame(2, $result['paths'], 'paths without landings or without windows are skipped');
        $this->assertSame($result['estimated'], $result['low'], 'one day: no bootstrap');
        $this->assertSame($result['estimated'], $result['high']);
    }

    /**
     * One day, weights: hour 0 = 3, others 1 (total 26). Window [0, 1800] = half of hour 0 -> Ein 1.5,
     * Eout 24.5, rho = 3/49. 1 inside, 7 outside, q = 1, s = 1: hidden = 1 - 7 x 3/49 = 4/7.
     */
    public function testExposureIsWeightedByTheHourProfile(): void
    {
        $landings = [self::F + 900];
        for ($i = 1; $i <= 7; $i++) {
            $landings[] = self::F + $i * 3000;
        }
        $result = $this->estimator()->estimate(
            ['p' => [self::F]],
            ['p' => $landings],
            [],
            self::F,
            1,
            1800,
            1.0,
            1.0,
            [0 => 3.0],
            7
        );
        $this->assertEqualsWithDelta(4 / 7, $result['raw'], 1e-12);
    }

    public function testNegativeTotalIsClampedAndTheRangeAlwaysHoldsTheEstimate(): void
    {
        $outside = [];
        for ($i = 0; $i < 23; $i++) {
            $outside[] = self::F + 3601 + $i * 3600;
        }
        $result = $this->estimator()->estimate(
            ['q' => [self::F]],
            ['q' => $outside],
            [],
            self::F,
            1,
            3600,
            1.0,
            1.0,
            [],
            7
        );
        $this->assertEqualsWithDelta(-1.0, $result['raw'], 1e-12);
        $this->assertSame(0.0, $result['estimated']);
        $this->assertSame(0.0, $result['low']);
        $this->assertSame(0.0, $result['high']);
        $this->assertSame(0.0, $result['precision']);
        $this->assertSame([0.0], $result['days']);
    }

    public function testBootstrapRangeIsDeterministicAndContainsTheEstimate(): void
    {
        $fixture = (new HiddenTrafficFixture())->generate(3);
        $all = [];
        foreach ($fixture['fetches'] as $path => $bySource) {
            $all[$path] = array_merge(...array_values($bySource));
        }
        $run = fn (int $seed) => $this->estimator()->estimate(
            $all,
            $fixture['landings'],
            [],
            $fixture['from'],
            $fixture['days'],
            150,
            0.9,
            0.25,
            ExcessEstimator::hourWeights($fixture['cells'], $fixture['days']),
            $seed
        );
        $first = $run(11);
        $again = $run(11);
        $other = $run(12);
        $this->assertSame([$first['low'], $first['high']], [$again['low'], $again['high']]);
        $this->assertNotSame([$first['low'], $first['high']], [$other['low'], $other['high']]);
        $this->assertSame($first['raw'], $other['raw'], 'the seed only moves the range');
        $this->assertLessThanOrEqual($first['estimated'], $first['low']);
        $this->assertGreaterThanOrEqual($first['estimated'], $first['high']);
        $this->assertGreaterThan($first['low'], $first['high']);
    }

    public function testWideningForTheNumberOfDays(): void
    {
        // 14 days: sqrt(14 / 13) x 2.160 / 1.959964 = 1.143663
        $this->assertEqualsWithDelta(sqrt(14 / 13) * 2.160 / 1.959964, ExcessEstimator::widening(14), 1e-12);
        $this->assertEqualsWithDelta(1.143663, ExcessEstimator::widening(14), 1e-6);
        $this->assertEqualsWithDelta(sqrt(3 / 2) * 4.303 / 1.959964, ExcessEstimator::widening(3), 1e-12);
        $this->assertEqualsWithDelta(sqrt(40 / 39), ExcessEstimator::widening(40), 1e-12);
        $this->assertSame(1.0, ExcessEstimator::widening(1));
    }

    public function testAllocateSpreadsTheTotalOverPositiveDays(): void
    {
        $this->assertSame([0.0, 7.5, 2.5], ExcessEstimator::allocate([-1.0, 3.0, 1.0], 10.0));
        $this->assertSame([0.0, 0.0], ExcessEstimator::allocate([-1.0, 0.0], 10.0));
        $this->assertSame([0.0, 0.0], ExcessEstimator::allocate([1.0, 1.0], 0.0));
    }

    private function estimator(): ExcessEstimator
    {
        return new ExcessEstimator();
    }

    private function pathAFetches(): array
    {
        return ['a' => [self::F + 3900, self::F + 3600, self::F + self::D + 7200]];
    }

    private function pathALandings(): array
    {
        return ['a' => [
            self::F + 3700,
            self::F + 4500,
            self::F + self::D + 7300,
            self::F + 10000,
            self::F + 50000,
            self::F + self::D + 3600,
            self::F + self::D + 13600,
            self::F - 10,
            self::F + 2 * self::D,
        ]];
    }
}
