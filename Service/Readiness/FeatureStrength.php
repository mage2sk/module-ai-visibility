<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Readiness;

/**
 * Which learned coefficients are "strong" enough to change the readiness weights, and their ranking.
 *
 * A feature can only be judged when enough products differ on it: at least MIN_SUPPORT products and at least
 * MIN_SUPPORT_SHARE of the catalogue must differ from its most common value (RidgeRegression::support()).
 * A yes/no flag carried by a handful of products (4 noindex pages in 200) is decided by those products' own
 * demand noise; such a feature is never strong and the admin says there is not enough variety to judge it.
 *
 * A judgeable feature is strong when all of these hold for its standardised coefficient beta:
 *   1. the 90% percentile bootstrap interval excludes 0,
 *   2. |beta| >= MIN_ABS_BETA (0.10 change of log1p(fetches) per standard deviation of the feature),
 *   3. the Bonferroni interval beta ± t * se excludes 0, with se the larger of the bootstrap standard error and
 *      the HC3 sandwich standard error (RidgeRegression::sandwichSe()), and t the Student quantile of
 *      1 - FAMILY_ALPHA / (2m) for the m features in the model with n - m - 1 degrees of freedom.
 * Rule 3 guards against multiple comparisons: with about ten features, ten separate 90% intervals would
 * call at least one pure-noise feature "strong" on most stores; the Bonferroni interval keeps the chance
 * that ANY noise feature passes at or below FAMILY_ALPHA per run. Taking the larger of two error estimates and
 * the Student quantile matter on small catalogues: there the ratio beta / se has heavier tails than a normal
 * one (the error is itself estimated), and with the bootstrap error alone about 7% of no-effect catalogues of
 * 200 products showed a strong feature; with the support rule, max(se) and t it is about 1-3%
 * (Test/Unit/Service/Readiness/ReadinessCalibrationTest.php).
 * FAMILY_ALPHA is 5%, not 10%: the product requirement is that a store without any real effect shows no
 * "what matters" claim in at least 9 of 10 cases. A per-run family rate of 10% only meets that with
 * probability P(Binomial(10, 0.10) <= 1) = 0.74 even when the intervals are exact; 5% gives 0.91. With the
 * Huber fit (RidgeRegression::robustFit) a real 2x effect stays far above the stricter bar.
 * Strong features are ranked by |beta|, largest first.
 */
class FeatureStrength
{
    public const MIN_ABS_BETA = 0.10;
    public const FAMILY_ALPHA = 0.05;

    /**
     * Minimum variety: products that differ from the feature's most common value (count and share)
     */
    public const MIN_SUPPORT = 20;
    public const MIN_SUPPORT_SHARE = 0.10;

    /**
     * Classify every analysed feature
     *
     * @param array $analysis Result of RidgeRegression::analyse()
     * @param string[] $codes Feature code per original column index
     * @return array<string, array{beta: float, low: float, high: float, se: float, se_sandwich: float, z: float,
     *         support: int|null, judgeable: bool, strong: bool}> Keyed by feature code, in column order
     */
    public function classify(array $analysis, array $codes): array
    {
        $m = count($analysis['beta'] ?? []);
        if ($m === 0) {
            return [];
        }
        $n = (int)($analysis['n'] ?? 0);
        $z = $n > 0 ? self::criticalValue($m, $n - $m - 1) : self::bonferroniZ($m);
        $minSupport = self::minSupport($n);
        $result = [];
        foreach ($analysis['beta'] as $column => $beta) {
            if (!isset($codes[$column])) {
                continue;
            }
            $beta = (float)$beta;
            $low = (float)($analysis['low'][$column] ?? $beta);
            $high = (float)($analysis['high'][$column] ?? $beta);
            $se = (float)($analysis['se'][$column] ?? 0.0);
            $sandwich = (float)($analysis['se_sandwich'][$column] ?? 0.0);
            $support = isset($analysis['support'][$column]) ? (int)$analysis['support'][$column] : null;
            // Analyses without a support count (older callers) are judged as before
            $judgeable = $support === null || $support >= $minSupport;
            $error = max($se, $sandwich);
            $percentileExcludesZero = $low > 0.0 || $high < 0.0;
            $adjustedExcludesZero = $error > 0.0 && abs($beta) - $z * $error > 0.0;
            $result[$codes[$column]] = [
                'beta' => $beta,
                'low' => $low,
                'high' => $high,
                'se' => $se,
                'se_sandwich' => $sandwich,
                'z' => $z,
                'support' => $support,
                'judgeable' => $judgeable,
                'strong' => $judgeable && $percentileExcludesZero && $adjustedExcludesZero
                    && abs($beta) >= self::MIN_ABS_BETA,
            ];
        }
        return $result;
    }

    /**
     * Products that must differ from a feature's most common value before it can be judged
     *
     * @param int $n Products in the fit
     * @return int max(MIN_SUPPORT, ceil(MIN_SUPPORT_SHARE * n))
     */
    public static function minSupport(int $n): int
    {
        return max(self::MIN_SUPPORT, (int)ceil(self::MIN_SUPPORT_SHARE * max(0, $n) - 1e-9));
    }

    /**
     * Codes of the features without enough variety to judge
     *
     * @param array $classified Result of classify()
     * @return string[]
     */
    public static function unjudged(array $classified): array
    {
        return array_keys(array_filter($classified, static fn (array $f): bool => empty($f['judgeable'])));
    }

    /**
     * Strong features only, largest |beta| first (ties: feature code order)
     *
     * @param array $classified Result of classify()
     * @return string[] Feature codes
     */
    public static function ranked(array $classified): array
    {
        $strong = array_filter($classified, static fn (array $f): bool => !empty($f['strong']));
        uksort($strong, static function (string $a, string $b) use ($strong): int {
            return [abs($strong[$b]['beta']), $a] <=> [abs($strong[$a]['beta']), $b];
        });
        return array_keys($strong);
    }

    /**
     * Two-sided Bonferroni critical value for m tests at FAMILY_ALPHA
     *
     * @param int $m
     * @return float
     */
    public static function bonferroniZ(int $m): float
    {
        return self::inverseNormal(1.0 - self::FAMILY_ALPHA / (2.0 * max(1, $m)));
    }

    /**
     * Two-sided Bonferroni critical value for m tests at FAMILY_ALPHA from Student's t with df degrees of freedom
     *
     * Cornish-Fisher expansion of the t quantile around the normal one (Abramowitz and Stegun 26.7.5); its
     * error is below 1e-4 for df >= 10 at these tail levels. Fewer than 3 degrees of freedom -> INF.
     *
     * @param int $m
     * @param int $df
     * @return float
     */
    public static function criticalValue(int $m, int $df): float
    {
        if ($df < 3) {
            return INF;
        }
        $z = self::bonferroniZ($m);
        $z2 = $z * $z;
        $g1 = ($z2 + 1.0) * $z / 4.0;
        $g2 = ((5.0 * $z2 + 16.0) * $z2 + 3.0) * $z / 96.0;
        $g3 = (((3.0 * $z2 + 19.0) * $z2 + 17.0) * $z2 - 15.0) * $z / 384.0;
        $g4 = ((((79.0 * $z2 + 776.0) * $z2 + 1482.0) * $z2 - 1920.0) * $z2 - 945.0) * $z / 92160.0;
        return $z + $g1 / $df + $g2 / $df ** 2 + $g3 / $df ** 3 + $g4 / $df ** 4;
    }

    /**
     * Standard normal quantile Φ⁻¹(p), Acklam's rational approximation (relative error < 1.2e-9)
     *
     * @param float $p 0 < p < 1
     * @return float
     */
    public static function inverseNormal(float $p): float
    {
        if ($p <= 0.0) {
            return -INF;
        }
        if ($p >= 1.0) {
            return INF;
        }
        $a = [-3.969683028665376e+01, 2.209460984245205e+02, -2.759285104469687e+02,
            1.383577518672690e+02, -3.066479806614716e+01, 2.506628277459239e+00];
        $b = [-5.447609879822406e+01, 1.615858368580409e+02, -1.556989798598866e+02,
            6.680131188771972e+01, -1.328068155288572e+01];
        $c = [-7.784894002430293e-03, -3.223964580411365e-01, -2.400758277161838e+00,
            -2.549732539343734e+00, 4.374664141464968e+00, 2.938163982698783e+00];
        $d = [7.784695709041462e-03, 3.224671290700398e-01, 2.445134137142996e+00, 3.754408661907416e+00];
        $low = 0.02425;
        if ($p < $low) {
            $q = sqrt(-2.0 * log($p));
            return ((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5])
                / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1.0);
        }
        if ($p > 1.0 - $low) {
            return -self::inverseNormal(1.0 - $p);
        }
        $q = $p - 0.5;
        $r = $q * $q;
        return ((((($a[0] * $r + $a[1]) * $r + $a[2]) * $r + $a[3]) * $r + $a[4]) * $r + $a[5]) * $q
            / ((((($b[0] * $r + $b[1]) * $r + $b[2]) * $r + $b[3]) * $r + $b[4]) * $r + 1.0);
    }
}
