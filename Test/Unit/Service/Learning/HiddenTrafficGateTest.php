<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Panth\AiVisibility\Service\Learning\ExcessEstimator;
use Panth\AiVisibility\Service\Learning\HiddenTrafficModel;
use Panth\AiVisibility\Service\Learning\LagModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit-level M2 gate on synthetic streams (HiddenTrafficFixture), 10 seeds, 25% landing sampling:
 * - planted 30% hidden: estimated share within +/-10 points and the true hidden count inside the range in >= 9;
 * - planted 0%: range reaches 0 (or the estimate is <= 2% of AI visits) in >= 9.
 * Scenarios cover the biases the estimator corrects: busy-hour windows (shared hour profile), a path fetched
 * around the clock (no out-of-window time), low-traffic paths, many overlapping windows, long lags and pages
 * whose direct popularity and AI fetches co-vary from day to day (per-path daily background rate).
 */
class HiddenTrafficGateTest extends TestCase
{
    private const SEEDS = 10;
    private const MIN_PASS = 9;

    /**
     * @return array<string, array{0: array}>
     */
    public static function scenarios(): array
    {
        return [
            'default' => [[]],
            'path fetched around the clock' => [['hot_path_fetch_every' => 120]],
            'low traffic, many paths' => [['background_per_day' => 300.0, 'paths' => 500]],
            'many overlapping windows' => [['extra_fetches' => 6.0]],
            'simulator-like volumes and lags' => [[
                'background_per_day' => 120.0,
                'ai_per_day' => 37.0,
                'extra_fetches' => 5.7,
                'paths' => 400,
                'lag_uniform_max' => 900,
            ]],
            // A page's direct popularity and its AI fetches rise and fall together from day to day
            'popularity swing 0.5' => [['popularity_swing' => 0.5]],
        ];
    }

    /**
     * @dataProvider scenarios
     * @param array $options
     */
    #[DataProvider('scenarios')]
    public function testPlantedThirtyPercentIsFoundWithTheTrueCountInTheRange(array $options): void
    {
        $passed = 0;
        $notes = [];
        foreach ($this->runs($options + ['hidden_share' => 0.3]) as $seed => [$fixture, $estimate]) {
            $share = 100 * $estimate['estimated'] / ($estimate['estimated'] + $fixture['confirmed']);
            $inRange = $fixture['hidden'] >= $estimate['low'] && $fixture['hidden'] <= $estimate['high'];
            $ok = abs($share - 30) <= 10 && $inRange;
            $passed += $ok ? 1 : 0;
            $notes[] = sprintf(
                'seed %d: share %.1f%%, true %d in [%.1f, %.1f]: %s',
                $seed,
                $share,
                $fixture['hidden'],
                $estimate['low'],
                $estimate['high'],
                $ok ? 'pass' : 'FAIL'
            );
        }
        $this->assertGreaterThanOrEqual(self::MIN_PASS, $passed, implode("\n", $notes));
    }

    /**
     * @dataProvider scenarios
     * @param array $options
     */
    #[DataProvider('scenarios')]
    public function testPlantedZeroKeepsZeroInTheRange(array $options): void
    {
        $passed = 0;
        $notes = [];
        foreach ($this->runs($options + ['hidden_share' => 0.0]) as $seed => [$fixture, $estimate]) {
            $this->assertSame(0, $fixture['hidden']);
            $ok = $estimate['low'] <= 0.0 || $estimate['estimated'] <= 0.02 * $fixture['confirmed'];
            $passed += $ok ? 1 : 0;
            $notes[] = sprintf('seed %d: %.1f [%.1f, %.1f]', $seed, $estimate['estimated'], $estimate['low'], $estimate['high']);
        }
        $this->assertGreaterThanOrEqual(self::MIN_PASS, $passed, implode("\n", $notes));
    }

    /**
     * Strong day-to-day popularity swing (log sd 0.8) judged over 40 seeds: with one rate pooled over the period
     * only 31 of 40 runs passed the 30% check and 27 of 40 the 0% check (mean share 7.2% instead of 0); the
     * per-path day rate brings both to at least 90%
     */
    public function testStrongPopularitySwingOverFortySeeds(): void
    {
        $generator = new HiddenTrafficFixture();
        $passed = ['planted' => 0, 'zero' => 0];
        $notes = [];
        for ($seed = 1; $seed <= 40; $seed++) {
            $fixture = $generator->generate($seed, ['popularity_swing' => 0.8, 'hidden_share' => 0.3]);
            $estimate = $this->fit($fixture, $seed)['estimate'];
            $share = 100 * $estimate['estimated'] / ($estimate['estimated'] + $fixture['confirmed']);
            $ok = abs($share - 30) <= 10 && $fixture['hidden'] >= $estimate['low'] && $fixture['hidden'] <= $estimate['high'];
            $passed['planted'] += $ok ? 1 : 0;

            $fixture = $generator->generate($seed, ['popularity_swing' => 0.8, 'hidden_share' => 0.0]);
            $zero = $this->fit($fixture, $seed)['estimate'];
            $okZero = $zero['low'] <= 0.0 || $zero['estimated'] <= 0.02 * $fixture['confirmed'];
            $passed['zero'] += $okZero ? 1 : 0;
            $notes[] = sprintf('seed %d: share %.1f%% %s, zero %.1f %s', $seed, $share, $ok ? 'ok' : 'FAIL', $zero['estimated'], $okZero ? 'ok' : 'FAIL');
        }
        $this->assertGreaterThanOrEqual(36, $passed['planted'], implode("
", $notes));
        $this->assertGreaterThanOrEqual(36, $passed['zero'], implode("
", $notes));
    }

    public function testFewMatchedVisitsKeepTheModelLearning(): void
    {
        $fixture = (new HiddenTrafficFixture())->generate(1, ['ai_per_day' => 1.0, 'days' => 14]);
        $fit = $this->model()->fit(
            $fixture['visits'],
            $fixture['fetches'],
            $fixture['landings'],
            $fixture['cells'],
            $fixture['from'],
            $fixture['days'],
            0.25,
            100,
            1
        );
        $this->assertSame('learning', $fit['status']);
        $this->assertSame(100 - $fit['matched'], $fit['needed']);
        $this->assertNull($fit['estimate']);
    }

    public function testSourcesShareTheStoreTotal(): void
    {
        $fixture = (new HiddenTrafficFixture())->generate(4);
        $fit = $this->fit($fixture, 4);
        $this->assertSame(['chatgpt', 'claude', 'perplexity'], array_keys($fit['sources']));
        $this->assertEqualsWithDelta($fit['estimate']['estimated'], array_sum($fit['sources']), 1e-6);
        $this->assertGreaterThan($fit['sources']['claude'], $fit['sources']['chatgpt'], 'chatgpt plants 4x more');
    }

    /**
     * Ten seeded runs: seed => [fixture, estimate]
     *
     * @param array $options
     * @return array<int, array{0: array, 1: array}>
     */
    private function runs(array $options): array
    {
        $runs = [];
        $generator = new HiddenTrafficFixture();
        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            $fixture = $generator->generate($seed, $options);
            $fit = $this->fit($fixture, $seed);
            $this->assertSame('active', $fit['status'], 'enough matched visits in every seed');
            $runs[$seed] = [$fixture, $fit['estimate']];
        }
        return $runs;
    }

    private function fit(array $fixture, int $seed): array
    {
        return $this->model()->fit(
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

    private function model(): HiddenTrafficModel
    {
        // The gate judges the range of the whole period; sub-period ranges are tested in HiddenTrafficRangeBurstTest
        return new HiddenTrafficModel(new LagModel(), new ExcessEstimator(0));
    }
}
