<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Panth\AiVisibility\Service\Learning\AlertDetector;
use Panth\AiVisibility\Service\Learning\AlertLifecycle;
use Panth\AiVisibility\Service\Learning\AlertRules;
use Panth\AiVisibility\Service\Learning\BaselineLearner;
use Panth\AiVisibility\Service\Simulator\Prng;
use PHPUnit\Framework\TestCase;

/**
 * M1 gate at unit level: learner (levels and window profiles) + rules + grouping on synthetic hourly series,
 * 10 deterministic seeds.
 *
 * Six weeks of hourly data per seed (simulator Prng, starting on a Monday): a high-volume crawler with a daily
 * cycle, a weekend dip and day-to-day variation (negative-binomial-like), an overdispersed medium bot, a
 * low-volume bot, a bursty bot (rare bursts of ~60 requests), the bots:all / cat:training totals, AI visits (all + one source), 4xx / 5xx
 * answers and response times.
 * - Stop: the crawler stops at 14:00 UTC on the last day. Normal levels are learned up to the end of the day
 *   before (like the nightly run). The "stopped" alert must fire at the 15:05 run (checked hour 14:00, 1-hour
 *   window) or at the latest at the 16:05 run (checked hour 15:00).
 * - Quiet: levels learned from the first five weeks, then every hour of week six is checked like the hourly cron
 *   (with grouping and auto-resolve); every stable series must average at most one opened alert per week.
 */
class AlertGateTest extends TestCase
{
    private const SEEDS = 10;
    private const START = '2026-09-21 00:00:00';
    private const DAYS = 42;
    private const WEEKS = 8;
    private const CRAWLER = 'bot:gptbot';

    private ?Prng $prng = null;

    public function testCrawlerStopIsCaughtByTheNextOrSecondRun(): void
    {
        $start = (int)strtotime(self::START . ' UTC');
        $lastDay = $start + (self::DAYS - 1) * 86400;
        $stopTs = $lastDay + 14 * 3600;
        $firstRun = [];
        foreach (range(1, self::SEEDS) as $seed) {
            $data = $this->generate($seed);
            for ($ts = $stopTs; $ts < $start + self::DAYS * 86400; $ts += 3600) {
                $data[self::CRAWLER][gmdate('Y-m-d H:00:00', $ts)]['value'] = 0;
            }
            $levels = $this->learn($data, $start, AlertDetector::baselineEnd($stopTs));
            $at14 = $this->evaluate($data, $levels, self::CRAWLER, 'stopped', $stopTs);
            $at15 = $this->evaluate($data, $levels, self::CRAWLER, 'stopped', $stopTs + 3600);
            if ($at14['anomaly'] !== null) {
                $this->assertSame(1, $at14['anomaly']['window_hours'], 'seed ' . $seed);
                $firstRun[$seed] = '15:05';
            } else {
                $this->assertNotNull($at15['anomaly'], 'seed ' . $seed . ': not caught by the 16:05 run');
                $firstRun[$seed] = '16:05';
            }
            // Earlier hours of the day are normal for this crawler.
            $this->assertNull(
                $this->evaluate($data, $levels, self::CRAWLER, 'stopped', $stopTs - 3600)['anomaly'],
                'seed ' . $seed . ': alert before the stop'
            );
        }
        $this->assertCount(self::SEEDS, $firstRun);
        $this->assertGreaterThanOrEqual(
            9,
            count(array_filter($firstRun, static fn (string $run): bool => $run === '15:05')),
            'a crawler at ~100 an hour is caught in the first hour: ' . json_encode($firstRun)
        );
    }

    public function testRealSpikeAndVisitDropAreStillCaught(): void
    {
        $start = (int)strtotime(self::START . ' UTC');
        $at = $start + (self::DAYS - 1) * 86400 + 14 * 3600;
        foreach (range(1, self::SEEDS) as $seed) {
            $data = $this->generate($seed);
            for ($ts = $at - 2 * 3600; $ts <= $at; $ts += 3600) {
                $data['bot:claudebot'][gmdate('Y-m-d H:00:00', $ts)]['value'] = 200;
            }
            for ($ts = $at - 23 * 3600; $ts <= $at; $ts += 3600) {
                $data['visits:all'][gmdate('Y-m-d H:00:00', $ts)]['value'] = 0;
            }
            $levels = $this->learn($data, $start, AlertDetector::baselineEnd($at));
            $this->assertNotNull(
                $this->evaluate($data, $levels, 'bot:claudebot', 'spike', $at)['anomaly'],
                'seed ' . $seed . ': 600 requests in 3 hours from a bot doing ~12 an hour'
            );
            $this->assertNotNull(
                $this->evaluate($data, $levels, 'visits:all', 'visits_drop', $at)['anomaly'],
                'seed ' . $seed . ': no AI visits for a day'
            );
        }
    }

    public function testStableSeriesAverageAtMostOneFalseAlertPerWeek(): void
    {
        $start = (int)strtotime(self::START . ' UTC');
        $learnEnd = $start + 35 * 86400 - 3600;
        $opened = [];
        $series = [];
        foreach (range(1, self::SEEDS) as $seed) {
            $data = $this->generate($seed);
            $series = array_keys($data);
            $levels = $this->learn($data, $start, $learnEnd);
            $open = [];
            for ($ts = $learnEnd + 3600; $ts < $start + self::DAYS * 86400; $ts += 3600) {
                foreach ($series as $key) {
                    foreach (AlertRules::typesFor($key) as $type) {
                        $evaluation = $this->evaluate($data, $levels, $key, $type, $ts);
                        $id = $key . '|' . $type;
                        $change = AlertLifecycle::apply(
                            $open[$id] ?? null,
                            $evaluation,
                            gmdate('Y-m-d H:00:00', $ts),
                            ['store_id' => 1, 'series' => $key, 'alert_type' => $type, 'is_simulated' => 1]
                        );
                        if ($change['action'] === AlertLifecycle::ACTION_OPEN) {
                            $opened[$key] = ($opened[$key] ?? 0) + 1;
                            $open[$id] = $change['fields'];
                        } elseif ($change['action'] === AlertLifecycle::ACTION_RESOLVE) {
                            unset($open[$id]);
                        } elseif ($change['action'] !== AlertLifecycle::ACTION_NONE) {
                            $open[$id] = array_merge($open[$id], $change['fields']);
                        }
                    }
                }
            }
        }
        $this->assertCount(12, $series);
        foreach ($series as $key) {
            $perWeek = ($opened[$key] ?? 0) / self::SEEDS;
            $this->assertLessThanOrEqual(1.0, $perWeek, sprintf('%s: %.1f false alerts per week', $key, $perWeek));
        }
        $total = array_sum($opened) / (self::SEEDS * count($series));
        $this->assertLessThanOrEqual(0.2, $total, 'false alerts per series-week overall: ' . json_encode($opened));
    }

    /**
     * Learn levels and window profiles as of $endTs from all data up to it
     *
     * @param array $data
     * @param int $start
     * @param int $endTs
     * @return array buildLevels() result
     */
    private function learn(array $data, int $start, int $endTs): array
    {
        $first = array_fill_keys(array_keys($data), $start);
        $windowStart = max($start, $endTs - self::WEEKS * 7 * 86400 + 3600);
        return BaselineLearner::buildLevels($data, $first, $windowStart, $endTs);
    }

    /**
     * Run one rule on the 24 hours up to $asOfTs
     *
     * @param array $data
     * @param array $model buildLevels() result
     * @param string $series
     * @param string $type
     * @param int $asOfTs
     * @return array
     */
    private function evaluate(array $data, array $model, string $series, string $type, int $asOfTs): array
    {
        $hoursTs = range($asOfTs - 23 * 3600, $asOfTs, 3600);
        $byHour = AlertDetector::levelsForHours(
            [$series => $model['levels'][$series] ?? []],
            $hoursTs
        )[$series] ?? [];
        $hours = [];
        $hourLevels = [];
        foreach ($hoursTs as $ts) {
            $key = gmdate('Y-m-d H:00:00', $ts);
            $hours[] = $data[$series][$key] ?? ['value' => 0, 'num' => 0.0, 'den' => 0.0];
            $hourLevels[] = $byHour[$key] ?? null;
        }
        return AlertRules::evaluate($type, $hours, $hourLevels, 1.0, 1.0, $model['profiles'][$series] ?? null);
    }

    /**
     * Synthetic hourly series of one seed
     *
     * @param int $seed
     * @return array<string, array<string, array{value: int, num: float, den: float}>>
     */
    private function generate(int $seed): array
    {
        $this->prng = new Prng($seed, 'alert-gate');
        $start = (int)strtotime(self::START . ' UTC');
        $out = [];
        $dayFactor = [];
        $visitFactor = [];
        for ($day = 0; $day < self::DAYS; $day++) {
            $dayFactor[$day] = exp(0.15 * $this->gauss() - 0.01125);
            $visitFactor[$day] = exp(0.1 * $this->gauss() - 0.005);
        }
        for ($i = 0; $i < self::DAYS * 24; $i++) {
            $ts = $start + $i * 3600;
            $hour = gmdate('Y-m-d H:00:00', $ts);
            $day = intdiv($i, 24);
            $hourOfDay = $i % 24;
            $weekend = (int)gmdate('N', $ts) >= 6;
            $cycle = 0.5 + 0.5 * sin(2 * M_PI * ($hourOfDay - 14) / 24);

            $crawler = $this->poisson((30 + 170 * $cycle) * ($weekend ? 0.8 : 1.0) * $dayFactor[$day]);
            $medium = $this->poisson(12 * exp(0.4 * $this->gauss() - 0.08));
            $low = $this->poisson(0.8);
            $bursty = $this->uniform() < 0.04 ? $this->poisson(60) : $this->poisson(0.3);
            $all = $crawler + $medium + $low + $bursty;
            $visits = $this->poisson((0.5 + 4 * $cycle) * $visitFactor[$day]);
            $chatgpt = 0;
            for ($v = 0; $v < $visits; $v++) {
                $chatgpt += $this->uniform() < 0.6 ? 1 : 0;
            }
            $timed = (int)round(0.8 * $all);

            $out[self::CRAWLER][$hour] = $this->point($crawler);
            $out['bot:claudebot'][$hour] = $this->point($medium);
            $out['bot:rarebot'][$hour] = $this->point($low);
            $out['bot:ccbot'][$hour] = $this->point($bursty);
            $out['bots:all'][$hour] = $this->point($all);
            $out['cat:training'][$hour] = $this->point($crawler + $medium + $bursty);
            $out['cat:other'][$hour] = $this->point($low);
            $out['visits:all'][$hour] = $this->point($visits);
            $out['src:chatgpt'][$hour] = $this->point($chatgpt);
            $out['e4xx:bots'][$hour] = $this->point(min($all, $this->poisson(0.03 * $all)), 0.0, $all);
            $out['e5xx:bots'][$hour] = $this->point(min($all, $this->poisson(0.004 * $all)), 0.0, $all);
            $out['ms:bots'][$hour] = $this->point($timed, $timed * 350 * exp(0.15 * $this->gauss()), $timed);
        }
        return $out;
    }

    /**
     * Hourly point
     *
     * @param int $value
     * @param float $num
     * @param float $den
     * @return array
     */
    private function point(int $value, float $num = 0.0, float $den = 0.0): array
    {
        return ['value' => $value, 'num' => $num, 'den' => $den];
    }

    /**
     * Uniform 0..1 (exclusive of 0)
     *
     * @return float
     */
    private function uniform(): float
    {
        return ($this->prng->nextInt32() + 1) / 4294967297;
    }

    /**
     * Standard normal (Box-Muller)
     *
     * @return float
     */
    private function gauss(): float
    {
        return sqrt(-2 * log($this->uniform())) * cos(2 * M_PI * $this->uniform());
    }

    /**
     * Poisson sample (Knuth below 30, rounded normal above)
     *
     * @param float $lambda
     * @return int
     */
    private function poisson(float $lambda): int
    {
        if ($lambda <= 0) {
            return 0;
        }
        if ($lambda >= 30) {
            return max(0, (int)round($lambda + sqrt($lambda) * $this->gauss()));
        }
        $limit = exp(-$lambda);
        $k = 0;
        $p = $this->uniform();
        while ($p > $limit) {
            $k++;
            $p *= $this->uniform();
        }
        return $k;
    }
}
