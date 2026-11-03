<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Panth\AiVisibility\Service\Learning\ExcessEstimator;
use Panth\AiVisibility\Service\Learning\HiddenTrafficModel;
use Panth\AiVisibility\Service\Learning\LagModel;
use Panth\AiVisibility\Service\Learning\ProbableAi;
use PHPUnit\Framework\TestCase;

/**
 * Regression tests for the second independent re-verification of 1.2 (deterministic, HiddenTrafficFixture):
 * - H-B1: the range of the last 7 days and of a single day must hold the true hidden count as often as the
 *   range of the whole period (before: the period's range was shrunk in proportion, 85-88 / 32-52 of 100);
 * - H-B2: hour-level bursts that raise a page's direct landings AND its AI fetches must not create hidden
 *   traffic (before: 5 bursts a day -> range held 0 in 9 of 20, 10 a day -> 3 of 20, one large -> 4 of 20);
 * - H-N1: a small store without hidden traffic must never be allowed to tag probable AI orders.
 */
class HiddenTrafficRangeBurstTest extends TestCase
{
    /**
     * Whole period, last 7 days, first and last day: the true count lies inside the stored sub-period range
     * (shown with the estimate, so the range is widened to hold it like the dashboard does) in at least 90% of
     * the runs that have a range; runs of days with too few in-window landings have none (point estimate only)
     */
    public function testSubPeriodRangesHoldTheTrueCount(): void
    {
        $seeds = 30;
        $held = ['0:13' => 0, '7:13' => 0, '13:13' => 0, '0:0' => 0];
        $with = array_fill_keys(array_keys($held), 0);
        $generator = new HiddenTrafficFixture();
        for ($seed = 101; $seed < 101 + $seeds; $seed++) {
            $fixture = $generator->generate($seed, ['hidden_share' => 0.3]);
            $estimate = $this->fit($fixture, $seed, true)['estimate'];
            foreach (array_keys($held) as $key) {
                if (!isset($estimate['sub_ranges'][$key])) {
                    continue;
                }
                [$first, $last] = array_map('intval', explode(':', $key));
                $truth = array_sum(array_slice($fixture['hidden_days'], $first, $last - $first + 1));
                $point = array_sum(array_slice($estimate['days'], $first, $last - $first + 1));
                $range = $estimate['sub_ranges'][$key];
                $low = max(0.0, min($range[0], $point));
                $high = max($range[1], $point);
                $with[$key]++;
                $held[$key] += $truth >= floor($low) && $truth <= ceil($high) ? 1 : 0;
            }
            $this->assertSame([$estimate['low'], $estimate['high']], $estimate['sub_ranges']['0:13'], 'whole period = the range');
            foreach (array_keys($estimate['sub_ranges']) as $key) {
                [$first, $last] = array_map('intval', explode(':', (string)$key));
                $this->assertGreaterThanOrEqual(ExcessEstimator::MIN_RANGE_DAYS, $last - $first + 1, 'no range below 7 days');
            }
        }
        $notes = json_encode(['held' => $held, 'with_range' => $with]);
        $this->assertSame($seeds, $with['0:13'], $notes);
        $this->assertSame($seeds, $with['7:13'], 'a week always has enough landings here: ' . $notes);
        foreach ($held as $key => $count) {
            $this->assertGreaterThanOrEqual((int)floor(0.9 * $with[$key]), $count, $key . ': ' . $notes);
        }
    }

    public function testRunsOfDaysWithFewWindowLandingsHaveNoRange(): void
    {
        $fixture = (new HiddenTrafficFixture())->generate(3, ['hidden_share' => 0.3, 'sample_rate' => 0.02]);
        $estimate = $this->fit($fixture, 3, true)['estimate'];
        $this->assertArrayHasKey('0:13', $estimate['sub_ranges'], 'the whole period always has its range');
        $this->assertArrayNotHasKey('13:13', $estimate['sub_ranges']);
    }

    /**
     * Scenario => [fixture options, runs of 10 whose range must reach 0]. Measured with the neighbourhood rate:
     * 10, 8 and 10 of 10 (the edges of a burst still leave a small upward bias); with the day rate only (before)
     * the re-verifier measured 4, 9 and 3 of 20.
     *
     * @return array<string, array{0: array, 1: int}>
     */
    public static function bursts(): array
    {
        return [
            'one large burst a day' => [['bursts' => 1, 'burst_landings' => 40.0, 'burst_fetches' => 3.0], 9],
            '5 bursts a day' => [['bursts' => 5, 'burst_landings' => 8.0, 'burst_fetches' => 2.0], 8],
            '10 bursts a day' => [['bursts' => 10, 'burst_landings' => 6.0, 'burst_fetches' => 2.0], 9],
        ];
    }

    /**
     * @dataProvider bursts
     * @param array $options
     * @param int $minimum
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('bursts')]
    public function testHourLevelBurstsCreateNoHiddenTraffic(array $options, int $minimum): void
    {
        $passed = 0;
        $notes = [];
        $generator = new HiddenTrafficFixture();
        for ($seed = 1; $seed <= 10; $seed++) {
            $fixture = $generator->generate($seed, $options + ['hidden_share' => 0.0]);
            $estimate = $this->fit($fixture, $seed)['estimate'];
            $ok = $estimate['low'] <= 0.0 || $estimate['estimated'] <= 0.02 * $fixture['confirmed'];
            $passed += $ok ? 1 : 0;
            $this->assertLessThan(0.8, $estimate['precision'], 'never a probable-AI precision');
            $this->assertFalse($this->taggable($estimate));
            $notes[] = sprintf('seed %d: %.1f [%.1f, %.1f] local %s', $seed, $estimate['estimated'], $estimate['low'], $estimate['high'], $estimate['local'] ? 'yes' : 'no');
        }
        $this->assertGreaterThanOrEqual($minimum, $passed, implode("\n", $notes));
    }

    /**
     * 60 bursts a day (15 landings and 6 fetches each): still biased upwards (documented in Known limitations),
     * but the precision stays far below any probable-AI threshold
     */
    public function testSixtyBurstsADayNeverAllowTagging(): void
    {
        $generator = new HiddenTrafficFixture();
        for ($seed = 1; $seed <= 3; $seed++) {
            $fixture = $generator->generate($seed, ['hidden_share' => 0.0, 'bursts' => 60, 'burst_landings' => 15.0,
                'burst_fetches' => 6.0]);
            $estimate = $this->fit($fixture, $seed)['estimate'];
            $this->assertTrue($estimate['local'], 'bunching found');
            $this->assertLessThan(0.5, $estimate['precision']);
            $this->assertFalse($this->taggable($estimate));
        }
    }

    /**
     * Without bursts no bunching is found, so the estimate is exactly the day-rate estimate of before
     */
    public function testNoBunchingWithoutBursts(): void
    {
        $fixture = (new HiddenTrafficFixture())->generate(5);
        $estimate = $this->fit($fixture, 5)['estimate'];
        $this->assertFalse($estimate['local']);
    }

    /**
     * Small store, no hidden traffic, 10% sampling (300 direct landings, 12 AI visits a day): 0 of 60 runs may
     * be allowed to tag, while a busy store with a high hidden share can be
     */
    public function testSmallStoreWithoutHiddenTrafficNeverTags(): void
    {
        $generator = new HiddenTrafficFixture();
        for ($seed = 1; $seed <= 60; $seed++) {
            $fixture = $generator->generate($seed, ['hidden_share' => 0.0, 'background_per_day' => 300.0,
                'ai_per_day' => 12.0, 'sample_rate' => 0.1]);
            $fit = $this->fit($fixture, $seed);
            if ($fit['status'] !== 'active') {
                continue;
            }
            $this->assertFalse($this->taggable($fit['estimate']), sprintf('seed %d: precision %.2f, low %.2f, %d landings', $seed, $fit['estimate']['precision'], $fit['estimate']['precision_low'], $fit['estimate']['observed']));
        }

        $busy = $generator->generate(1, ['hidden_share' => 0.8, 'background_per_day' => 600.0, 'ai_per_day' => 80.0]);
        $estimate = $this->fit($busy, 1)['estimate'];
        $this->assertTrue($this->taggable($estimate, 50), sprintf('precision %.2f, low %.2f', $estimate['precision'], $estimate['precision_low']));
    }

    /**
     * Reliability guard (re-verifier RV3b): bursts of varying size that come with the fetches leave a background
     * that is too low; the estimate must then be marked not reliable (no number, no range, no tagging), while
     * the plain store and README-shaped bursts keep their estimate
     */
    public function testBurstsOfVaryingSizeAreMarkedNotReliable(): void
    {
        $generator = new HiddenTrafficFixture();
        $flagged = 0;
        $notes = [];
        for ($seed = 1; $seed <= 10; $seed++) {
            $fixture = $generator->generate($seed, ['hidden_share' => 0.0, 'bursts' => 10, 'burst_landings' => 12.0,
                'burst_fetches' => 3.0, 'burst_sigma' => 1.0]);
            $estimate = $this->fit($fixture, $seed)['estimate'];
            $flagged += $estimate['reliable'] ? 0 : 1;
            $notes[] = sprintf('seed %d: burst %.1f trend %.1f estimate %.1f', $seed, $estimate['burst_score'], $estimate['trend_score'], $estimate['estimated']);
            if (!$estimate['reliable']) {
                $this->assertFalse($this->taggable($estimate + ['reliable' => false], 50));
            }
        }
        $this->assertGreaterThanOrEqual(8, $flagged, implode(PHP_EOL, $notes));
    }

    public function testCleanStoresAndSmallBurstsStayReliable(): void
    {
        $generator = new HiddenTrafficFixture();
        foreach ([['hidden_share' => 0.3], ['hidden_share' => 0.0, 'popularity_swing' => 0.5],
            ['hidden_share' => 0.0, 'bursts' => 5, 'burst_landings' => 8.0, 'burst_fetches' => 2.0]] as $options) {
            $flagged = 0;
            for ($seed = 1; $seed <= 5; $seed++) {
                $estimate = $this->fit($generator->generate($seed, $options), $seed)['estimate'];
                $flagged += $estimate['reliable'] ? 0 : 1;
            }
            $this->assertLessThanOrEqual(1, $flagged, json_encode($options));
        }
    }

    public function testDiagnosticScoresByHand(): void
    {
        // 25 clusters exactly at background + theta: no scatter beyond Poisson, no trend
        $flat = array_fill(0, 25, [3, 2.0, 1.0, 0.0, 2.0]);
        $this->assertLessThan(0.0, ExcessEstimator::burstScore($flat));
        $this->assertSame(0.0, ExcessEstimator::trendScore($flat), 'no spread of the day-rate background');
        // Busy clusters (day-rate background 10) have far more landings than their background: both scores high
        $trend = [];
        for ($i = 0; $i < 25; $i++) {
            $busy = $i % 5 === 0;
            $trend[] = $busy ? [30, 10.0, 1.0, 0.0, 10.0] : [1, 1.0, 1.0, 0.0, 1.0];
        }
        $this->assertGreaterThan(ExcessEstimator::BURST_Z, ExcessEstimator::burstScore($trend));
        $this->assertGreaterThan(ExcessEstimator::TREND_Z, ExcessEstimator::trendScore($trend));
        $this->assertSame(0.0, ExcessEstimator::burstScore(array_slice($trend, 0, 19)), 'too few clusters');
    }

    private function taggable(array $estimate, int $threshold = 80): bool
    {
        $params = ProbableAi::fromModel(['params' => [
            'reliable' => $estimate['reliable'] ?? true,
            'window' => 120,
            'precision' => max(0.0001, $estimate['precision']),
            'precision_low' => $estimate['precision_low'],
            'observed' => $estimate['observed'],
        ]]);
        return $params['n'] >= ProbableAi::MIN_WINDOW_LANDINGS && $params['pl'] * 100 >= $threshold;
    }

    private function fit(array $fixture, int $seed, bool $subRanges = false): array
    {
        return (new HiddenTrafficModel(new LagModel(), new ExcessEstimator($subRanges ? ExcessEstimator::SUB_RESAMPLES : 0)))->fit(
            $fixture['visits'],
            $fixture['fetches'],
            $fixture['landings'],
            $fixture['cells'],
            $fixture['from'],
            $fixture['days'],
            $fixture['sample_rate'],
            30,
            $seed
        );
    }
}
