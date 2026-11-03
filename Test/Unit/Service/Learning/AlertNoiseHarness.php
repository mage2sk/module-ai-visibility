<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Panth\AiVisibility\Service\Learning\AlertLifecycle;
use Panth\AiVisibility\Service\Learning\AlertRules;
use Panth\AiVisibility\Service\Learning\BaselineLearner;
use Panth\AiVisibility\Service\Simulator\Prng;

/**
 * Realistic noise for the alert statistics: hourly counts with a weekday/hour pattern, Poisson noise and a
 * whole-day multiplicative shock (the whole day 15-30 % up or down), optionally a steady daily growth.
 *
 * Runs the module's own pipeline like production: 8-week normal levels relearned every night
 * (BaselineLearner::buildLevels, with its profiles), every hour of the next day checked with AlertRules::evaluate
 * and grouped with AlertLifecycle::apply. Used by AlertNoiseTest and for the numbers in the release notes.
 */
class AlertNoiseHarness
{
    public const START = '2026-06-01 00:00:00';
    public const BASE_DAYS = 56;
    public const CHECK_DAYS = 28;
    public const BOT = 'bot:testbot';
    public const ERRORS = 'e4xx:bots';
    public const ERROR_SHARE = 0.03;

    /**
     * Random stream of the current series
     *
     * @var Prng|null
     */
    private ?Prng $prng = null;

    /**
     * Hourly rate multiplier: daily cycle peaking at 14:00 UTC (0.3 at night, 1.7 at the peak), weekends x 0.75
     *
     * @param int $ts
     * @return float
     */
    public static function pattern(int $ts): float
    {
        $hour = (int)gmdate('G', $ts);
        $cycle = 0.5 + 0.5 * cos(2 * M_PI * ($hour - 14) / 24);
        return (0.3 + 1.4 * $cycle) * ((int)gmdate('N', $ts) >= 6 ? 0.75 : 1.0);
    }

    /**
     * Synthetic series of one seed: bot hits and the 4xx share of those hits
     *
     * @param int $seed
     * @param float $rate Mean hourly rate (pattern multiplier 1)
     * @param float $shock Standard deviation of the day factor (1 + shock x N(0,1), at least 0.05)
     * @param float $growth Daily growth (0.02 = +2 % a day)
     * @param callable|null $modify fn(int $ts, float $lambda): float applied to the hourly rate
     * @return array
     */
    public function generate(int $seed, float $rate, float $shock, float $growth = 0.0, ?callable $modify = null): array
    {
        $this->prng = new Prng($seed, sprintf('alert-noise-%s-%s-%s', $rate, $shock, $growth));
        $start = self::start();
        $days = self::BASE_DAYS + self::CHECK_DAYS;
        $out = [];
        for ($day = 0; $day < $days; $day++) {
            $factor = max(0.05, 1.0 + $shock * $this->gauss()) * (1.0 + $growth) ** $day;
            $errorFactor = max(0.05, 1.0 + $shock * $this->gauss());
            for ($h = 0; $h < 24; $h++) {
                $ts = $start + ($day * 24 + $h) * 3600;
                $lambda = $rate * self::pattern($ts) * $factor;
                if ($modify !== null) {
                    $lambda = $modify($ts, $lambda);
                }
                $hits = $this->poisson($lambda);
                $errors = min($hits, $this->poisson($hits * self::ERROR_SHARE * $errorFactor));
                $key = gmdate('Y-m-d H:00:00', $ts);
                $out[self::BOT][$key] = ['value' => $hits, 'num' => 0.0, 'den' => 0.0];
                $out[self::ERRORS][$key] = ['value' => $errors, 'num' => 0.0, 'den' => (float)$hits];
            }
        }
        return $out;
    }

    /**
     * Alerts opened over the check days on a series without anomalies, per type
     *
     * The bot series is checked as every count type (stopped, spike, visits_drop), so the sum is the false
     * alert count of a series for all alert types combined; errors on the 4xx series.
     *
     * @param array $data
     * @return array<string, int>
     */
    public static function quietRun(array $data): array
    {
        $checks = [
            self::BOT => ['stopped', 'spike', 'visits_drop'],
            self::ERRORS => ['errors'],
        ];
        $opened = ['stopped' => 0, 'spike' => 0, 'visits_drop' => 0, 'errors' => 0];
        $open = [];
        $start = self::start();
        for ($day = self::BASE_DAYS; $day < self::BASE_DAYS + self::CHECK_DAYS; $day++) {
            $model = self::learn($data, $start + $day * 86400 - 3600);
            for ($h = 0; $h < 24; $h++) {
                $ts = $start + ($day * 24 + $h) * 3600;
                foreach ($checks as $series => $types) {
                    foreach ($types as $type) {
                        $id = $series . '|' . $type;
                        $change = AlertLifecycle::apply(
                            $open[$id] ?? null,
                            self::evaluate($data, $model, $series, $type, $ts),
                            gmdate('Y-m-d H:00:00', $ts),
                            ['store_id' => 1, 'series' => $series, 'alert_type' => $type, 'is_simulated' => 1]
                        );
                        if ($change['action'] === AlertLifecycle::ACTION_OPEN) {
                            $opened[$type]++;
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
        return $opened;
    }

    /**
     * First hour (Unix time) at which a type fires on the bot series, checking hourly from $fromTs to $toTs with
     * the levels relearned at the end of every day; null when it never fires
     *
     * @param array $data
     * @param string $type
     * @param int $fromTs
     * @param int $toTs
     * @return int|null
     */
    public static function firstAlert(array $data, string $type, int $fromTs, int $toTs): ?int
    {
        $model = null;
        $learnedFor = null;
        for ($ts = $fromTs; $ts <= $toTs; $ts += 3600) {
            $dayStart = intdiv($ts, 86400) * 86400;
            if ($learnedFor !== $dayStart) {
                $model = self::learn($data, $dayStart - 3600);
                $learnedFor = $dayStart;
            }
            if (self::evaluate($data, $model, self::BOT, $type, $ts)['anomaly'] !== null) {
                return $ts;
            }
        }
        return null;
    }

    /**
     * Levels and profiles as of an hour from the 8 weeks up to it
     *
     * @param array $data
     * @param int $endTs
     * @return array
     */
    public static function learn(array $data, int $endTs): array
    {
        $start = self::start();
        $first = array_fill_keys(array_keys($data), $start);
        $windowStart = max($start, $endTs - self::BASE_DAYS * 86400 + 3600);
        return BaselineLearner::buildLevels($data, $first, $windowStart, $endTs);
    }

    /**
     * One rule on the 24 hours up to $ts
     *
     * @param array $data
     * @param array $model buildLevels() result
     * @param string $series
     * @param string $type
     * @param int $ts
     * @return array
     */
    public static function evaluate(array $data, array $model, string $series, string $type, int $ts): array
    {
        $hours = [];
        $levels = [];
        for ($t = $ts - 23 * 3600; $t <= $ts; $t += 3600) {
            $hours[] = $data[$series][gmdate('Y-m-d H:00:00', $t)] ?? ['value' => 0, 'num' => 0.0, 'den' => 0.0];
            $levels[] = $model['levels'][$series][(int)gmdate('N', $t)][(int)gmdate('G', $t)] ?? null;
        }
        return AlertRules::evaluate($type, $hours, $levels, 1.0, 1.0, $model['profiles'][$series] ?? null);
    }

    /**
     * First hour of the data
     *
     * @return int
     */
    public static function start(): int
    {
        return (int)strtotime(self::START . ' UTC');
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
