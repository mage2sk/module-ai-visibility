<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * False alerts and detection under realistic noise (AlertNoiseHarness: weekday/hour pattern, Poisson noise,
 * whole-day shocks of 15-30 %, 8-week levels relearned every night, every hour checked for 28 days, 10 seeds).
 *
 * Regression for hours treated as independent: with day-level shocks the variance of a 24-hour total was
 * understated about 24-fold, which gave about one false "visits_drop" per series and week, and steady growth
 * of 2 % a day gave about two "spike" alerts a week. Limit: at most one false alert per series and week for
 * all alert types together, at sensitivity 1.0.
 */
class AlertNoiseTest extends TestCase
{
    private const SEEDS = 10;

    /**
     * @return array<string, array{0: float, 1: float, 2: float}>
     */
    public static function quietCases(): array
    {
        return [
            'shock 15 %, 200 an hour' => [0.15, 200.0, 0.0],
            'shock 20 %, 50 an hour' => [0.2, 50.0, 0.0],
            'shock 30 %, 10 an hour' => [0.3, 10.0, 0.0],
            'shock 30 %, 200 an hour' => [0.3, 200.0, 0.0],
            'growth 2 % a day, shock 15 %, 200 an hour' => [0.15, 200.0, 0.02],
            'growth 2 % a day, shock 30 %, 10 an hour' => [0.3, 10.0, 0.02],
            'decline 2 % a day, shock 30 %, 200 an hour' => [0.3, 200.0, -0.02],
        ];
    }

    /**
     * @dataProvider quietCases
     * @param float $shock
     * @param float $rate
     * @param float $growth
     */
    #[DataProvider('quietCases')]
    public function testAtMostOneFalseAlertPerSeriesAndWeek(float $shock, float $rate, float $growth): void
    {
        $opened = ['stopped' => 0, 'spike' => 0, 'visits_drop' => 0, 'errors' => 0];
        foreach (range(1, self::SEEDS) as $seed) {
            $harness = new AlertNoiseHarness();
            foreach (AlertNoiseHarness::quietRun($harness->generate($seed, $rate, $shock, $growth)) as $type => $n) {
                $opened[$type] += $n;
            }
        }
        $weeks = self::SEEDS * AlertNoiseHarness::CHECK_DAYS / 7;
        $perWeek = array_sum($opened) / $weeks;
        $this->assertLessThanOrEqual(1.0, $perWeek, sprintf(
            '%.2f false alerts per series and week: %s',
            $perWeek,
            json_encode($opened)
        ));
        if ($growth > 0) {
            $this->assertLessThanOrEqual(0.25, $opened['spike'] / $weeks, 'steady growth is not a spike');
        }
        if ($growth < 0) {
            $this->assertLessThanOrEqual(0.25, $opened['visits_drop'] / $weeks, 'steady decline is not a drop');
        }
    }

    public function testCrawlerStopIsCaughtByThe1605Run(): void
    {
        $start = AlertNoiseHarness::start();
        $stopTs = $start + 81 * 86400 + 14 * 3600;
        foreach ([0.15, 0.2, 0.3] as $shock) {
            $caught = 0;
            foreach (range(1, self::SEEDS) as $seed) {
                $harness = new AlertNoiseHarness();
                $data = $harness->generate(
                    $seed,
                    20.0 / AlertNoiseHarness::pattern($stopTs),
                    $shock,
                    0.0,
                    static fn (int $ts, float $lambda): float => $ts >= $stopTs ? 0.0 : $lambda
                );
                $first = AlertNoiseHarness::firstAlert($data, 'stopped', $stopTs - 6 * 3600, $stopTs + 3600);
                $this->assertTrue($first === null || $first >= $stopTs, 'no alert before the stop');
                $caught += $first !== null ? 1 : 0;
            }
            $this->assertGreaterThanOrEqual(9, $caught, 'crawler at 20 an hour, shock ' . $shock);
        }
    }

    public function testLastingDropAndSpikeAreCaught(): void
    {
        $start = AlertNoiseHarness::start();
        $dropTs = $start + 80 * 86400;
        $spikeTs = $start + 81 * 86400 + 12 * 3600;
        $halved = 0;
        $quartered = 0;
        $spikes = 0;
        foreach (range(1, self::SEEDS) as $seed) {
            $harness = new AlertNoiseHarness();
            $data = $harness->generate(
                $seed,
                50.0,
                0.15,
                0.0,
                static fn (int $ts, float $lambda): float => $ts >= $dropTs ? $lambda * 0.5 : $lambda
            );
            $halved += AlertNoiseHarness::firstAlert($data, 'visits_drop', $dropTs, $dropTs + 23 * 3600) ? 1 : 0;

            $data = $harness->generate(
                $seed,
                50.0,
                0.3,
                0.0,
                static fn (int $ts, float $lambda): float => $ts >= $dropTs ? $lambda * 0.25 : $lambda
            );
            $quartered += AlertNoiseHarness::firstAlert($data, 'visits_drop', $dropTs, $dropTs + 47 * 3600) ? 1 : 0;

            $data = $harness->generate(
                $seed,
                50.0,
                0.15,
                0.0,
                static fn (int $ts, float $lambda): float => $ts >= $spikeTs && $ts < $spikeTs + 3 * 3600
                    ? $lambda * 3
                    : $lambda
            );
            $spikes += AlertNoiseHarness::firstAlert($data, 'spike', $spikeTs, $spikeTs + 2 * 3600) ? 1 : 0;
        }
        $this->assertSame(self::SEEDS, $halved, 'visits halved, 15 % day noise: caught within 24 hours');
        $this->assertGreaterThanOrEqual(8, $quartered, 'visits down 75 %, 30 % day noise: caught within 48 hours');
        $this->assertSame(self::SEEDS, $spikes, '3 x for three hours, 15 % day noise: caught by the 15:05 run');
    }
}
