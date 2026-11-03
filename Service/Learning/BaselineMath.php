<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Panth\AiVisibility\Api\HourlyRollupInterface;

/**
 * Robust normal levels of hourly series (median and scaled MAD) and the series kinds they apply to.
 *
 * Three kinds of hourly series:
 *   count  hits or visits per hour (bot:*, cat:*, bots:all, src:*, visits:all); level = median of the
 *          hourly values, spread = 1.4826 x MAD (or the q90 distance for bursty slots, see countLevel())
 *          floored at sqrt(median) (the Poisson noise of the median)
 *   share  e4xx:bots / e5xx:bots; level = pooled share of bot hits (sum of errors / sum of hits, 0..1),
 *          spread = 1.4826 x MAD of the hourly shares; hours without bot hits are not samples
 *   mean   ms:bots; level = pooled mean response time (sum of ms / sum of timed hits), spread = 1.4826 x MAD
 *          of the hourly means; hours without timed hits are not samples
 *
 * Window profile of a count or share series (see BaselineLearner): real traffic moves in whole days (a day
 * 20 % busier or quieter than usual moves all its hours together), so the hours of a window are not independent
 * and the variance of a window total is far more than the sum of the hourly variances. The profile holds,
 * per window length, the relative overdispersion phi of window totals (variance = expected + phi x expected^2),
 * measured on the learning weeks themselves with leave-one-out expectations, and the recent level ratio
 * ("trend": how far the last days ran above or below their normal levels), which the rules apply to the
 * expected values so steady growth or decline is not reported as a spike or a drop.
 */
class BaselineMath
{
    public const KIND_COUNT = 'count';
    public const KIND_SHARE = 'share';
    public const KIND_MEAN = 'mean';

    /**
     * MAD to standard deviation factor for normal data
     */
    public const MAD_SCALE = 1.4826;

    /**
     * Standard normal 90 % quantile (distance of q90 from the median in standard deviations)
     */
    public const Q90_Z = 1.2816;

    /**
     * Standard normal 99 % quantile
     */
    public const Q99_Z = 2.3263;

    /**
     * Hours needed before the series-wide dispersion is used
     */
    public const MIN_DISPERSION_SAMPLES = 100;

    /**
     * Window lengths (hours) of the alert rules whose overdispersion is learned
     */
    public const PROFILE_WINDOWS = [1, 2, 3, 24];

    /**
     * Days the recent level ratio looks back, and how many of them must have a usable normal level
     */
    public const TREND_DAYS = 7;
    public const TREND_MIN_DAYS = 4;

    /**
     * A day with a smaller normal total says nothing about the level
     */
    public const TREND_MIN_EXPECTED = 1.0;

    /**
     * Bounds of the recent level ratio (a lasting drop to 0 must not erase the normal level)
     */
    public const TREND_MIN = 0.5;
    public const TREND_MAX = 2.0;

    /**
     * Windows with a smaller expected total are left out of the overdispersion estimate (Poisson too coarse)
     */
    public const PHI_MIN_EXPECTED = 5.0;

    /**
     * Windows needed for an overdispersion estimate, and its upper bound
     */
    public const PHI_MIN_WINDOWS = 48;
    public const PHI_MAX = 4.0;

    /**
     * Median of |Z| for a standard normal Z
     */
    public const HALF_NORMAL_MEDIAN = 0.6745;

    /**
     * Kind of a series key
     *
     * @param string $series
     * @return string KIND_*
     */
    public static function kind(string $series): string
    {
        if ($series === HourlyRollupInterface::SERIES_4XX || $series === HourlyRollupInterface::SERIES_5XX) {
            return self::KIND_SHARE;
        }
        if ($series === HourlyRollupInterface::SERIES_MS) {
            return self::KIND_MEAN;
        }
        return self::KIND_COUNT;
    }

    /**
     * Median of a list of numbers (0.0 for an empty list)
     *
     * @param float[]|int[] $values
     * @return float
     */
    public static function median(array $values): float
    {
        $n = count($values);
        if ($n === 0) {
            return 0.0;
        }
        $values = array_map('floatval', array_values($values));
        sort($values);
        $mid = intdiv($n, 2);
        return $n % 2 === 1 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2.0;
    }

    /**
     * Median absolute deviation (unscaled)
     *
     * @param float[]|int[] $values
     * @param float|null $median Pre-computed median
     * @return float
     */
    public static function mad(array $values, ?float $median = null): float
    {
        if ($values === []) {
            return 0.0;
        }
        $median ??= self::median($values);
        $deviations = [];
        foreach ($values as $value) {
            $deviations[] = abs((float)$value - $median);
        }
        return self::median($deviations);
    }

    /**
     * Linear-interpolation quantile (0..1) of a list of numbers (0.0 for an empty list)
     *
     * @param float[]|int[] $values
     * @param float $q
     * @return float
     */
    public static function quantile(array $values, float $q): float
    {
        $n = count($values);
        if ($n === 0) {
            return 0.0;
        }
        $values = array_map('floatval', array_values($values));
        sort($values);
        $pos = ($n - 1) * max(0.0, min(1.0, $q));
        $low = (int)floor($pos);
        $high = (int)ceil($pos);
        return $values[$low] + ($values[$high] - $values[$low]) * ($pos - $low);
    }

    /**
     * Level of a count series: median and spread
     *
     * spread = max(1.4826 x MAD, (q90 - median) / 1.2816, sqrt(median)). For normal-looking data the first two
     * terms estimate the same standard deviation; the q90 term keeps bursty slots (a crawler that is idle most
     * weeks and busy in some, where the MAD is 0) from looking perfectly flat. sqrt(median) is the Poisson floor.
     *
     * @param int[]|float[] $values Hourly counts
     * @return array{median: float, spread: float, samples: int}
     */
    public static function countLevel(array $values): array
    {
        $median = self::median($values);
        $spread = max(
            self::MAD_SCALE * self::mad($values, $median),
            (self::quantile($values, 0.9) - $median) / self::Q90_Z,
            sqrt(max(0.0, $median))
        );
        return ['median' => $median, 'spread' => $spread, 'samples' => count($values)];
    }

    /**
     * Series-wide burstiness of a count series: q99 of the residuals in Poisson units / 2.3263
     *
     * z = (value - slot median) / sqrt(slot median + 1) over every learned hour of the series. A slot's spread
     * is raised to at least scale x sqrt(median + 1), so a crawler that bursts a few times a week (a pattern
     * the 5-8 samples of one weekday/hour slot rarely show) is not reported as a spike on every burst.
     * 0.0 with fewer than MIN_DISPERSION_SAMPLES hours.
     *
     * @param array<int, array{0: float, 1: float}> $pairs [value, slot median] per hour
     * @return float
     */
    public static function dispersionScale(array $pairs): float
    {
        if (count($pairs) < self::MIN_DISPERSION_SAMPLES) {
            return 0.0;
        }
        $z = [];
        foreach ($pairs as [$value, $median]) {
            $z[] = ((float)$value - (float)$median) / sqrt(max(0.0, (float)$median) + 1.0);
        }
        return max(0.0, self::quantile($z, 0.99) / self::Q99_Z);
    }

    /**
     * Leave-one-out medians: for each value the median of all the other values (same order; 0.0 below 2 values)
     *
     * @param float[]|int[] $values
     * @return float[]
     */
    public static function looMedians(array $values): array
    {
        $values = array_map('floatval', array_values($values));
        $n = count($values);
        if ($n < 2) {
            return array_fill(0, $n, 0.0);
        }
        $order = array_keys($values);
        usort($order, static fn (int $a, int $b): int => $values[$a] <=> $values[$b]);
        $sorted = [];
        $rank = [];
        foreach ($order as $position => $index) {
            $sorted[] = $values[$index];
            $rank[$index] = $position;
        }
        $m = $n - 1;
        $out = [];
        foreach ($values as $index => $unused) {
            $k = $rank[$index];
            $at = static fn (int $j): float => $sorted[$j < $k ? $j : $j + 1];
            $out[] = $m % 2 === 1 ? $at(intdiv($m - 1, 2)) : ($at(intdiv($m, 2) - 1) + $at(intdiv($m, 2))) / 2.0;
        }
        return $out;
    }

    /**
     * Leave-one-out pooled shares: for each [num, den] pair the pooled share of all the other pairs
     *
     * Falls back to the pooled share of all pairs when the others have no denominator.
     *
     * @param array<int, array{0: float, 1: float}> $pairs
     * @return float[]
     */
    public static function looShares(array $pairs): array
    {
        $num = 0.0;
        $den = 0.0;
        foreach ($pairs as [$n, $d]) {
            $num += (float)$n;
            $den += (float)$d;
        }
        $all = $den > 0 ? $num / $den : 0.0;
        $out = [];
        foreach ($pairs as [$n, $d]) {
            $rest = $den - (float)$d;
            $out[] = $rest > 0 ? ($num - (float)$n) / $rest : $all;
        }
        return $out;
    }

    /**
     * Recent level ratio: median of observed / expected over days (oldest first), within TREND_MIN..TREND_MAX
     *
     * Only days with an expected total of at least TREND_MIN_EXPECTED count; null with fewer than
     * TREND_MIN_DAYS of them. The median keeps one unusual day (a spike, an outage) from moving the level.
     *
     * @param array<int, array{0: float, 1: float}> $days [observed, expected] per day
     * @return float|null
     */
    public static function trendRatio(array $days): ?float
    {
        $ratios = [];
        foreach ($days as [$observed, $expected]) {
            if ((float)$expected >= self::TREND_MIN_EXPECTED) {
                $ratios[] = (float)$observed / (float)$expected;
            }
        }
        if (count($ratios) < self::TREND_MIN_DAYS) {
            return null;
        }
        return max(self::TREND_MIN, min(self::TREND_MAX, self::median($ratios)));
    }

    /**
     * Relative overdispersion phi of window totals: variance = expected + phi x expected^2
     *
     * Robust and exact for the median: phi is the value at which the median of
     * |observed - expected| / sqrt(expected + phi x expected^2) equals the half-normal median 0.6745, i.e. the
     * median over windows of ((observed - expected)^2 / 0.6745^2 - expected) / expected^2 (|z_i| > 0.6745 exactly
     * when phi is below that window's value). Windows with an expected total below PHI_MIN_EXPECTED are left out;
     * null with fewer than PHI_MIN_WINDOWS windows. 0 when the totals are no noisier than Poisson.
     *
     * @param array<int, array{0: float, 1: float}> $windows [observed, expected] per window
     * @return float|null
     */
    public static function overdispersion(array $windows): ?float
    {
        $values = [];
        $c2 = self::HALF_NORMAL_MEDIAN * self::HALF_NORMAL_MEDIAN;
        foreach ($windows as [$observed, $expected]) {
            $expected = (float)$expected;
            if ($expected < self::PHI_MIN_EXPECTED) {
                continue;
            }
            $residual = (float)$observed - $expected;
            $values[] = ($residual * $residual / $c2 - $expected) / ($expected * $expected);
        }
        if (count($values) < self::PHI_MIN_WINDOWS) {
            return null;
        }
        return max(0.0, min(self::PHI_MAX, self::median($values)));
    }

    /**
     * Window profile of an hourly series: recent level ratio and overdispersion per window length
     *
     * Inputs are aligned lists over consecutive hours (oldest first): observed values, their leave-one-out
     * expectations (the normal level learned without that hour) and the hours (Unix time). Day totals use whole
     * UTC days only. The ratio of the end is taken from the last TREND_DAYS days; a window ending on day d is
     * compared with ratio(days d-7..d-1) x its expected total - the same lag the hourly checks have after the
     * nightly learning run - and windows without a ratio yet are skipped. Without $withTrend (shares) the ratio
     * is 1. A window length without enough windows takes the 24-hour value (day-level variation reaches every
     * window), else 0.
     *
     * @param float[] $observed
     * @param float[] $expected
     * @param int[] $hoursTs
     * @param bool $withTrend
     * @return array{trend: float, disp: array<int, float>}
     */
    public static function windowProfile(
        array $observed,
        array $expected,
        array $hoursTs,
        bool $withTrend = true
    ): array {
        $observed = array_values($observed);
        $expected = array_values($expected);
        $hoursTs = array_values($hoursTs);
        $n = count($hoursTs);
        $sumObserved = [0.0];
        $sumExpected = [0.0];
        $days = [];
        for ($i = 0; $i < $n; $i++) {
            $sumObserved[] = $sumObserved[$i] + (float)$observed[$i];
            $sumExpected[] = $sumExpected[$i] + (float)$expected[$i];
            $day = intdiv((int)$hoursTs[$i], 86400);
            $days[$day] ??= [0.0, 0.0, 0];
            $days[$day][0] += (float)$observed[$i];
            $days[$day][1] += (float)$expected[$i];
            $days[$day][2]++;
        }
        $ratioCache = [];
        $ratioBefore = static function (int $day) use (&$ratioCache, $days, $withTrend): ?float {
            if (!$withTrend) {
                return 1.0;
            }
            if (!array_key_exists($day, $ratioCache)) {
                $window = [];
                for ($d = $day - self::TREND_DAYS; $d < $day; $d++) {
                    if (isset($days[$d]) && $days[$d][2] === 24) {
                        $window[] = [$days[$d][0], $days[$d][1]];
                    }
                }
                $ratioCache[$day] = self::trendRatio($window);
            }
            return $ratioCache[$day];
        };
        $disp = [];
        foreach (self::PROFILE_WINDOWS as $length) {
            $windows = [];
            for ($i = $length - 1; $i < $n; $i++) {
                $ratio = $ratioBefore(intdiv((int)$hoursTs[$i], 86400));
                if ($ratio === null) {
                    continue;
                }
                $windows[] = [
                    $sumObserved[$i + 1] - $sumObserved[$i + 1 - $length],
                    $ratio * ($sumExpected[$i + 1] - $sumExpected[$i + 1 - $length]),
                ];
            }
            $disp[$length] = self::overdispersion($windows);
        }
        $dayPhi = $disp[24] ?? null;
        foreach ($disp as $length => $phi) {
            $disp[$length] = round((float)($phi ?? $dayPhi ?? 0.0), 6);
        }
        $trend = $n === 0 ? null : $ratioBefore(intdiv((int)$hoursTs[$n - 1], 86400) + 1);
        return ['trend' => round($trend ?? 1.0, 6), 'disp' => $disp];
    }

    /**
     * Level of a share or mean series from per-hour numerators and denominators (hours with den <= 0 skipped)
     *
     * @param array<int, array{0: float, 1: float}> $pairs [numerator, denominator] per hour
     * @return array{median: float, spread: float, samples: int}
     */
    public static function ratioLevel(array $pairs): array
    {
        $num = 0.0;
        $den = 0.0;
        $ratios = [];
        foreach ($pairs as [$n, $d]) {
            if ($d <= 0) {
                continue;
            }
            $num += $n;
            $den += $d;
            $ratios[] = $n / $d;
        }
        if ($ratios === []) {
            return ['median' => 0.0, 'spread' => 0.0, 'samples' => 0];
        }
        return [
            'median' => $num / $den,
            'spread' => self::MAD_SCALE * self::mad($ratios),
            'samples' => count($ratios),
        ];
    }
}
