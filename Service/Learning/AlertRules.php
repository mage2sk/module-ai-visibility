<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Panth\AiVisibility\Api\AlertRepositoryInterface;
use Panth\AiVisibility\Api\HourlyRollupInterface;

/**
 * The alert rules: pure functions from the latest hourly values and their normal levels to a finding.
 *
 * Input of evaluate(): the hours of one series ending at the checked hour (oldest first, up to 24), each
 * ['value' => int, 'num' => float, 'den' => float], and the normal level of each of those hours (same order),
 * ['median' => float, 'spread' => float, 'samples' => int] or null. A level with fewer than MIN_SAMPLES samples
 * is not used. Count windows: expected = trend x sum of the hourly medians; variance = the larger of the sum of
 * the hourly variances (as if hours were independent) and the learned window variance expected + phi x expected^2
 * (whole days run busier or quieter together, so window totals vary far more than independent hours would);
 * tails from CountTail (Poisson when variance <= mean, else negative binomial). trend and phi come from the
 * series' window profile (BaselineMath::windowProfile(), learned with the levels); without a profile trend = 1
 * and phi = 0. Error shares: the binomial test is widened the same way with that series' phi.
 *
 * alpha = BASE_ALPHA x series/type sensitivity x global sensitivity (both 0.5-2.0; higher = more alerts).
 *   stopped      windows of 1, 2, 3 hours: observed 0, expected >= 5, P(X <= 0) < alpha (smallest window wins)
 *   spike        3 hours: observed >= 2 x expected, >= 20 and above the normal range, P(X >= observed) < alpha
 *   errors       3 hours: >= 30 bot hits, share >= normal share + 10 points, binomial P(X >= errors) < alpha
 *   slow         3 hours: >= 30 timed hits, mean > max(2 x normal, normal + 500 ms) / sensitivity
 *                (never below max(1.5 x normal, normal + 250 ms))
 *   visits_drop  24 hours: expected >= 10, P(X <= observed) < alpha
 *
 * The result also says whether the hour counts as "normal" for closing an open alert of that type: no finding,
 * and for "stopped" additionally the series is back (the latest hour is above 0, or its normal level fell
 * below 1 per 3 hours because the baselines learned the new level).
 */
class AlertRules
{
    public const BASE_ALPHA = 0.0005;
    public const MIN_SAMPLES = 3;
    public const STOPPED_WINDOWS = [1, 2, 3];
    public const STOPPED_MIN_EXPECTED = 5.0;
    public const STOPPED_BACK_BELOW = 1.0;
    public const SPIKE_WINDOW = 3;
    public const SPIKE_FACTOR = 2.0;
    public const SPIKE_MIN_OBSERVED = 20;
    public const SPIKE_RANGE_SD = 3.0;
    public const ERRORS_WINDOW = 3;
    public const ERRORS_MIN_HITS = 30;
    public const ERRORS_MIN_POINTS = 0.10;
    public const SLOW_WINDOW = 3;
    public const SLOW_MIN_TIMED = 30;
    public const SLOW_FACTOR = 2.0;
    public const SLOW_EXTRA_MS = 500.0;
    public const SLOW_FLOOR_FACTOR = 1.5;
    public const SLOW_FLOOR_EXTRA_MS = 250.0;
    public const VISITS_WINDOW = 24;
    public const VISITS_MIN_EXPECTED = 10.0;

    /**
     * Normal range shown with an alert: expected +/- RANGE_SD standard deviations
     */
    public const RANGE_SD = 2.0;

    /**
     * Hours of history the rules need (the longest window)
     */
    public const HISTORY_HOURS = self::VISITS_WINDOW;

    /**
     * Sensitivity bounds (feedback tuning and the global setting)
     */
    public const MIN_SENSITIVITY = 0.5;
    public const MAX_SENSITIVITY = 2.0;

    /**
     * Alert types checked for a series key
     *
     * @param string $series
     * @return string[]
     */
    public static function typesFor(string $series): array
    {
        if ($series === HourlyRollupInterface::SERIES_4XX || $series === HourlyRollupInterface::SERIES_5XX) {
            return [AlertRepositoryInterface::TYPE_ERRORS];
        }
        if ($series === HourlyRollupInterface::SERIES_MS) {
            return [AlertRepositoryInterface::TYPE_SLOW];
        }
        if ($series === HourlyRollupInterface::SERIES_VISITS_ALL
            || str_starts_with($series, HourlyRollupInterface::SERIES_SOURCE_PREFIX)
        ) {
            return [AlertRepositoryInterface::TYPE_VISITS_DROP];
        }
        if ($series === HourlyRollupInterface::SERIES_BOTS_ALL
            || str_starts_with($series, HourlyRollupInterface::SERIES_BOT_PREFIX)
            || str_starts_with($series, HourlyRollupInterface::SERIES_CATEGORY_PREFIX)
        ) {
            return [AlertRepositoryInterface::TYPE_STOPPED, AlertRepositoryInterface::TYPE_SPIKE];
        }
        return [];
    }

    /**
     * Effective significance level
     *
     * @param float $sensitivity Series / type sensitivity
     * @param float $global Global sensitivity setting
     * @return float
     */
    public static function alpha(float $sensitivity, float $global): float
    {
        return self::BASE_ALPHA * self::clampSensitivity($sensitivity) * self::clampSensitivity($global);
    }

    /**
     * Keep a sensitivity inside 0.5..2.0
     *
     * @param float $value
     * @return float
     */
    public static function clampSensitivity(float $value): float
    {
        return max(self::MIN_SENSITIVITY, min(self::MAX_SENSITIVITY, $value));
    }

    /**
     * Evaluate one alert type on the latest hours of a series
     *
     * @param string $type AlertRepositoryInterface::TYPE_*
     * @param array<int, array{value: int|float, num?: float, den?: float}> $hours Oldest first, last = checked hour
     * @param array<int, array{median: float, spread: float, samples: int}|null> $levels Same order as $hours
     * @param float $sensitivity Series / type sensitivity
     * @param float $global Global sensitivity
     * @param array{trend?: float, disp?: array<int, float>}|null $profile Window profile of the series
     * @return array{anomaly: array|null, normal: bool}
     */
    public static function evaluate(
        string $type,
        array $hours,
        array $levels,
        float $sensitivity = 1.0,
        float $global = 1.0,
        ?array $profile = null
    ): array {
        $hours = array_values($hours);
        $levels = array_values($levels);
        $alpha = self::alpha($sensitivity, $global);
        $profile ??= [];
        switch ($type) {
            case AlertRepositoryInterface::TYPE_STOPPED:
                return self::stopped($hours, $levels, $alpha, $profile);
            case AlertRepositoryInterface::TYPE_SPIKE:
                return self::verdict(self::spike($hours, $levels, $alpha, $profile));
            case AlertRepositoryInterface::TYPE_ERRORS:
                return self::verdict(self::errors($hours, $levels, $alpha, self::phi($profile, self::ERRORS_WINDOW)));
            case AlertRepositoryInterface::TYPE_SLOW:
                return self::verdict(self::slow(
                    $hours,
                    $levels,
                    self::clampSensitivity($sensitivity) * self::clampSensitivity($global)
                ));
            case AlertRepositoryInterface::TYPE_VISITS_DROP:
                return self::verdict(self::visitsDrop($hours, $levels, $alpha, $profile));
            default:
                return ['anomaly' => null, 'normal' => true];
        }
    }

    /**
     * Expected value and variance of a count over the last $window hours, or null when a level is missing
     *
     * Per hour: mean = trend x median, variance = trend x median + trend^2 x (max(median, spread^2) - median)
     * (Poisson part scales with the level, the extra spread with its square). Window: the larger of the summed
     * hourly variances and mean + phi x mean^2.
     *
     * @param array $levels
     * @param int $window
     * @param array{trend?: float, disp?: array<int, float>} $profile
     * @return array{0: float, 1: float}|null
     */
    public static function countWindow(array $levels, int $window, array $profile = []): ?array
    {
        $slice = self::lastLevels($levels, $window);
        if ($slice === null) {
            return null;
        }
        $trend = self::trend($profile);
        $mean = 0.0;
        $variance = 0.0;
        foreach ($slice as $level) {
            $median = max(0.0, (float)$level['median']);
            $spread = max(0.0, (float)$level['spread']);
            $mean += $trend * $median;
            $variance += $trend * $median + $trend * $trend * max(0.0, $spread * $spread - $median);
        }
        return [$mean, max($variance, $mean + self::phi($profile, $window) * $mean * $mean)];
    }

    /**
     * Recent level ratio of a profile (1 without one), within BaselineMath::TREND_MIN..TREND_MAX
     *
     * @param array $profile
     * @return float
     */
    public static function trend(array $profile): float
    {
        $trend = (float)($profile['trend'] ?? 1.0);
        return $trend > 0 ? max(BaselineMath::TREND_MIN, min(BaselineMath::TREND_MAX, $trend)) : 1.0;
    }

    /**
     * Learned relative overdispersion of a window length (0 without a profile)
     *
     * @param array $profile
     * @param int $window
     * @return float
     */
    public static function phi(array $profile, int $window): float
    {
        $disp = is_array($profile['disp'] ?? null) ? $profile['disp'] : [];
        return max(0.0, min(BaselineMath::PHI_MAX, (float)($disp[$window] ?? 0.0)));
    }

    /**
     * "stopped" rule
     *
     * @param array $hours
     * @param array $levels
     * @param float $alpha
     * @param array $profile
     * @return array{anomaly: array|null, normal: bool}
     */
    private static function stopped(array $hours, array $levels, float $alpha, array $profile): array
    {
        $anomaly = null;
        foreach (self::STOPPED_WINDOWS as $window) {
            $observed = self::sumValues($hours, $window);
            if ($observed === null || $observed > 0) {
                break;
            }
            $stats = self::countWindow($levels, $window, $profile);
            if ($stats === null) {
                continue;
            }
            [$mean, $variance] = $stats;
            if ($mean < self::STOPPED_MIN_EXPECTED) {
                continue;
            }
            $p = CountTail::lowerTail(0, $mean, $variance);
            if ($p < $alpha) {
                $anomaly = self::countFinding(0, $mean, $variance, $p, $window);
                break;
            }
        }
        $last = $hours === [] ? 0 : (float)$hours[count($hours) - 1]['value'];
        $back = $last > 0;
        if (!$back) {
            $stats = self::countWindow($levels, self::SPIKE_WINDOW, $profile);
            $back = $stats !== null && $stats[0] < self::STOPPED_BACK_BELOW;
        }
        return ['anomaly' => $anomaly, 'normal' => $anomaly === null && $back];
    }

    /**
     * "spike" rule
     *
     * @param array $hours
     * @param array $levels
     * @param float $alpha
     * @param array $profile
     * @return array|null
     */
    private static function spike(array $hours, array $levels, float $alpha, array $profile): ?array
    {
        $observed = self::sumValues($hours, self::SPIKE_WINDOW);
        $stats = self::countWindow($levels, self::SPIKE_WINDOW, $profile);
        if ($observed === null || $stats === null) {
            return null;
        }
        [$mean, $variance] = $stats;
        if ($observed < self::SPIKE_MIN_OBSERVED || $observed < self::SPIKE_FACTOR * $mean
            || $observed <= $mean + self::SPIKE_RANGE_SD * sqrt($variance)
        ) {
            return null;
        }
        // A normal level of 0 has no Poisson noise of its own: test against at least 1 per window.
        $p = CountTail::upperTail((int)$observed, max(1.0, $mean), max(1.0, $variance));
        return $p < $alpha ? self::countFinding((int)$observed, $mean, $variance, $p, self::SPIKE_WINDOW) : null;
    }

    /**
     * "errors" rule (value = error answers, den = bot hits; level median = normal share 0..1)
     *
     * With a learned overdispersion phi > 0 the p-value is the larger of the binomial one and the count tail
     * with mean hits x share and variance hits x share x (1 - share) + phi x (hits x share)^2 (the share itself
     * moves from day to day).
     *
     * @param array $hours
     * @param array $levels
     * @param float $alpha
     * @param float $phi
     * @return array|null
     */
    private static function errors(array $hours, array $levels, float $alpha, float $phi = 0.0): ?array
    {
        $slice = self::lastLevels($levels, self::ERRORS_WINDOW);
        if ($slice === null || count($hours) < self::ERRORS_WINDOW) {
            return null;
        }
        $errors = 0;
        $hits = 0;
        foreach (array_slice($hours, -self::ERRORS_WINDOW) as $hour) {
            $errors += (int)$hour['value'];
            $hits += (int)($hour['den'] ?? 0);
        }
        if ($hits < self::ERRORS_MIN_HITS) {
            return null;
        }
        $normal = 0.0;
        foreach ($slice as $level) {
            $normal += (float)$level['median'];
        }
        $normal = max(0.0, min(1.0, $normal / count($slice)));
        $share = $errors / $hits;
        if ($share < $normal + self::ERRORS_MIN_POINTS) {
            return null;
        }
        $p = CountTail::binomialSf($errors, $hits, $normal);
        $expected = $hits * $normal;
        $variance = $expected * (1.0 - $normal) + $phi * $expected * $expected;
        if ($phi > 0.0 && $expected > 0.0) {
            $p = max($p, CountTail::upperTail($errors, $expected, $variance));
        }
        if ($p >= $alpha) {
            return null;
        }
        $sd = sqrt($variance) / $hits;
        return [
            'observed' => round($share * 100, 4),
            'expected' => round($normal * 100, 4),
            'expected_low' => round(max(0.0, $normal - self::RANGE_SD * $sd) * 100, 4),
            'expected_high' => round(min(1.0, $normal + self::RANGE_SD * $sd) * 100, 4),
            'p_value' => $p,
            'window_hours' => self::ERRORS_WINDOW,
            'details' => ['unit' => 'percent', 'errors' => $errors, 'hits' => $hits],
        ];
    }

    /**
     * "slow" rule (num = total ms, den = timed hits; level median = normal mean ms)
     *
     * @param array $hours
     * @param array $levels
     * @param float $sensitivity Combined sensitivity
     * @return array|null
     */
    private static function slow(array $hours, array $levels, float $sensitivity): ?array
    {
        $slice = self::lastLevels($levels, self::SLOW_WINDOW);
        if ($slice === null || count($hours) < self::SLOW_WINDOW) {
            return null;
        }
        $ms = 0.0;
        $timed = 0;
        foreach (array_slice($hours, -self::SLOW_WINDOW) as $hour) {
            $ms += (float)($hour['num'] ?? 0);
            $timed += (int)($hour['den'] ?? 0);
        }
        if ($timed < self::SLOW_MIN_TIMED) {
            return null;
        }
        $normal = 0.0;
        foreach ($slice as $level) {
            $normal += (float)$level['median'];
        }
        $normal = max(0.0, $normal / count($slice));
        $threshold = self::slowThreshold($normal, $sensitivity);
        $mean = $ms / $timed;
        if ($mean <= $threshold) {
            return null;
        }
        return [
            'observed' => round($mean, 4),
            'expected' => round($normal, 4),
            'expected_low' => 0.0,
            'expected_high' => round($threshold, 4),
            'p_value' => null,
            'window_hours' => self::SLOW_WINDOW,
            'details' => ['unit' => 'ms', 'timed_hits' => $timed],
        ];
    }

    /**
     * Mean response time above which "slow" fires
     *
     * @param float $normal Normal mean ms
     * @param float $sensitivity Combined sensitivity (higher = lower threshold)
     * @return float
     */
    public static function slowThreshold(float $normal, float $sensitivity): float
    {
        $base = max(self::SLOW_FACTOR * $normal, $normal + self::SLOW_EXTRA_MS);
        $floor = max(self::SLOW_FLOOR_FACTOR * $normal, $normal + self::SLOW_FLOOR_EXTRA_MS);
        return max($floor, $base / max(0.01, $sensitivity));
    }

    /**
     * "visits_drop" rule
     *
     * @param array $hours
     * @param array $levels
     * @param float $alpha
     * @param array $profile
     * @return array|null
     */
    private static function visitsDrop(array $hours, array $levels, float $alpha, array $profile): ?array
    {
        $observed = self::sumValues($hours, self::VISITS_WINDOW);
        $stats = self::countWindow($levels, self::VISITS_WINDOW, $profile);
        if ($observed === null || $stats === null) {
            return null;
        }
        [$mean, $variance] = $stats;
        if ($mean < self::VISITS_MIN_EXPECTED || $observed >= $mean) {
            return null;
        }
        $p = CountTail::lowerTail((int)$observed, $mean, $variance);
        return $p < $alpha ? self::countFinding((int)$observed, $mean, $variance, $p, self::VISITS_WINDOW) : null;
    }

    /**
     * Finding of a count rule
     *
     * @param int $observed
     * @param float $mean
     * @param float $variance
     * @param float $p
     * @param int $window
     * @return array
     */
    private static function countFinding(int $observed, float $mean, float $variance, float $p, int $window): array
    {
        $sd = sqrt($variance);
        return [
            'observed' => (float)$observed,
            'expected' => round($mean, 4),
            'expected_low' => round(max(0.0, $mean - self::RANGE_SD * $sd), 4),
            'expected_high' => round($mean + self::RANGE_SD * $sd, 4),
            'p_value' => $p,
            'window_hours' => $window,
            'details' => ['unit' => 'count'],
        ];
    }

    /**
     * Result of a rule without a special "normal" condition
     *
     * @param array|null $anomaly
     * @return array{anomaly: array|null, normal: bool}
     */
    private static function verdict(?array $anomaly): array
    {
        return ['anomaly' => $anomaly, 'normal' => $anomaly === null];
    }

    /**
     * Sum of the last $window hourly values, or null when there are fewer hours
     *
     * @param array $hours
     * @param int $window
     * @return float|null
     */
    private static function sumValues(array $hours, int $window): ?float
    {
        if (count($hours) < $window) {
            return null;
        }
        $sum = 0.0;
        foreach (array_slice($hours, -$window) as $hour) {
            $sum += (float)$hour['value'];
        }
        return $sum;
    }

    /**
     * The last $window levels when all are usable (enough samples), else null
     *
     * @param array $levels
     * @param int $window
     * @return array|null
     */
    private static function lastLevels(array $levels, int $window): ?array
    {
        if (count($levels) < $window) {
            return null;
        }
        $slice = array_slice($levels, -$window);
        foreach ($slice as $level) {
            if (!is_array($level) || (int)($level['samples'] ?? 0) < self::MIN_SAMPLES) {
                return null;
            }
        }
        return $slice;
    }
}
