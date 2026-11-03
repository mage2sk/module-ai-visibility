<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

/**
 * Tail probabilities of count distributions (Poisson, negative binomial, binomial) in plain PHP.
 *
 * Every tail is computed through the regularised incomplete gamma / beta functions, so large counts
 * (hundreds of thousands of hits in a window) cost a few hundred iterations, not one term per count.
 * The algorithms are the classic series / continued fraction forms (Lanczos log-gamma, modified Lentz).
 *
 * Parametrisation used by lowerTail() / upperTail(): a count with mean mu and variance var. When
 * var <= mu the count is treated as Poisson(mu); otherwise as negative binomial with success
 * probability p = mu / var and size r = mu^2 / (var - mu) (same mean and variance).
 */
class CountTail
{
    /**
     * Relative accuracy of the series and continued fractions
     */
    private const EPS = 1.0e-15;

    /**
     * Guard against division by zero in the continued fractions
     */
    private const TINY = 1.0e-300;

    /**
     * Iteration cap (never reached for counts below a few million)
     */
    private const MAX_ITERATIONS = 100000;

    /**
     * Variance within this relative margin of the mean is treated as Poisson
     */
    private const POISSON_MARGIN = 1.0e-9;

    /**
     * Lanczos coefficients (g = 7, n = 9)
     */
    private const LANCZOS = [
        0.99999999999980993,
        676.5203681218851,
        -1259.1392167224028,
        771.32342877765313,
        -176.61502916214059,
        12.507343278686905,
        -0.13857109526572012,
        9.9843695780195716e-6,
        1.5056327351493116e-7,
    ];

    /**
     * Natural log of the gamma function for x > 0
     *
     * @param float $x
     * @return float
     */
    public static function logGamma(float $x): float
    {
        if ($x < 0.5) {
            // Reflection: Gamma(x) Gamma(1 - x) = pi / sin(pi x)
            return log(M_PI / abs(sin(M_PI * $x))) - self::logGamma(1.0 - $x);
        }
        $x -= 1.0;
        $sum = self::LANCZOS[0];
        $t = $x + 7.5;
        for ($i = 1; $i < 9; $i++) {
            $sum += self::LANCZOS[$i] / ($x + $i);
        }
        return 0.5 * log(2 * M_PI) + ($x + 0.5) * log($t) - $t + log($sum);
    }

    /**
     * Regularised lower incomplete gamma P(a, x)
     *
     * @param float $a > 0
     * @param float $x >= 0
     * @return float
     */
    public static function gammaP(float $a, float $x): float
    {
        if ($x <= 0.0) {
            return 0.0;
        }
        if ($x < $a + 1.0) {
            return self::gammaSeries($a, $x);
        }
        return 1.0 - self::gammaFraction($a, $x);
    }

    /**
     * Regularised upper incomplete gamma Q(a, x) = 1 - P(a, x)
     *
     * @param float $a > 0
     * @param float $x >= 0
     * @return float
     */
    public static function gammaQ(float $a, float $x): float
    {
        if ($x <= 0.0) {
            return 1.0;
        }
        if ($x < $a + 1.0) {
            return 1.0 - self::gammaSeries($a, $x);
        }
        return self::gammaFraction($a, $x);
    }

    /**
     * Regularised incomplete beta I_x(a, b)
     *
     * @param float $a > 0
     * @param float $b > 0
     * @param float $x 0..1
     * @return float
     */
    public static function betaI(float $a, float $b, float $x): float
    {
        if ($x <= 0.0) {
            return 0.0;
        }
        if ($x >= 1.0) {
            return 1.0;
        }
        $front = exp(
            self::logGamma($a + $b) - self::logGamma($a) - self::logGamma($b)
            + $a * log($x) + $b * log(1.0 - $x)
        );
        if ($x < ($a + 1.0) / ($a + $b + 2.0)) {
            return $front * self::betaFraction($a, $b, $x) / $a;
        }
        return 1.0 - $front * self::betaFraction($b, $a, 1.0 - $x) / $b;
    }

    /**
     * Poisson P(X <= k)
     *
     * @param int $k
     * @param float $mu
     * @return float
     */
    public static function poissonCdf(int $k, float $mu): float
    {
        if ($k < 0) {
            return 0.0;
        }
        if ($mu <= 0.0) {
            return 1.0;
        }
        return self::clamp(self::gammaQ($k + 1.0, $mu));
    }

    /**
     * Poisson P(X >= k)
     *
     * @param int $k
     * @param float $mu
     * @return float
     */
    public static function poissonSf(int $k, float $mu): float
    {
        if ($k <= 0) {
            return 1.0;
        }
        if ($mu <= 0.0) {
            return 0.0;
        }
        return self::clamp(self::gammaP((float)$k, $mu));
    }

    /**
     * Negative binomial P(X <= k): failures before the r-th success, success probability p (mean r(1-p)/p)
     *
     * @param int $k
     * @param float $r > 0
     * @param float $p 0..1
     * @return float
     */
    public static function negBinomialCdf(int $k, float $r, float $p): float
    {
        if ($k < 0) {
            return 0.0;
        }
        return self::clamp(self::betaI($r, $k + 1.0, $p));
    }

    /**
     * Negative binomial P(X >= k)
     *
     * @param int $k
     * @param float $r > 0
     * @param float $p 0..1
     * @return float
     */
    public static function negBinomialSf(int $k, float $r, float $p): float
    {
        if ($k <= 0) {
            return 1.0;
        }
        return self::clamp(self::betaI((float)$k, $r, 1.0 - $p));
    }

    /**
     * Binomial P(X >= k) for n trials with success probability p
     *
     * @param int $k
     * @param int $n
     * @param float $p
     * @return float
     */
    public static function binomialSf(int $k, int $n, float $p): float
    {
        if ($k <= 0) {
            return 1.0;
        }
        if ($k > $n || $p <= 0.0) {
            return 0.0;
        }
        if ($p >= 1.0) {
            return 1.0;
        }
        return self::clamp(self::betaI((float)$k, (float)($n - $k + 1), $p));
    }

    /**
     * P(X <= observed) for a count with the given mean and variance (Poisson or negative binomial)
     *
     * @param int $observed
     * @param float $mean
     * @param float $variance
     * @return float
     */
    public static function lowerTail(int $observed, float $mean, float $variance): float
    {
        if ($mean <= 0.0) {
            return 1.0;
        }
        if ($variance <= $mean * (1.0 + self::POISSON_MARGIN)) {
            return self::poissonCdf($observed, $mean);
        }
        [$r, $p] = self::negBinomialParams($mean, $variance);
        return self::negBinomialCdf($observed, $r, $p);
    }

    /**
     * P(X >= observed) for a count with the given mean and variance (Poisson or negative binomial)
     *
     * @param int $observed
     * @param float $mean
     * @param float $variance
     * @return float
     */
    public static function upperTail(int $observed, float $mean, float $variance): float
    {
        if ($observed <= 0) {
            return 1.0;
        }
        if ($mean <= 0.0) {
            return 0.0;
        }
        if ($variance <= $mean * (1.0 + self::POISSON_MARGIN)) {
            return self::poissonSf($observed, $mean);
        }
        [$r, $p] = self::negBinomialParams($mean, $variance);
        return self::negBinomialSf($observed, $r, $p);
    }

    /**
     * Negative binomial size r and success probability p with the given mean and variance (variance > mean)
     *
     * @param float $mean
     * @param float $variance
     * @return array{0: float, 1: float}
     */
    public static function negBinomialParams(float $mean, float $variance): array
    {
        return [$mean * $mean / ($variance - $mean), $mean / $variance];
    }

    /**
     * Series for P(a, x), used when x < a + 1
     *
     * @param float $a
     * @param float $x
     * @return float
     */
    private static function gammaSeries(float $a, float $x): float
    {
        $ap = $a;
        $sum = 1.0 / $a;
        $term = $sum;
        for ($n = 0; $n < self::MAX_ITERATIONS; $n++) {
            $ap += 1.0;
            $term *= $x / $ap;
            $sum += $term;
            if (abs($term) < abs($sum) * self::EPS) {
                break;
            }
        }
        return $sum * exp(-$x + $a * log($x) - self::logGamma($a));
    }

    /**
     * Continued fraction for Q(a, x), used when x >= a + 1 (modified Lentz)
     *
     * @param float $a
     * @param float $x
     * @return float
     */
    private static function gammaFraction(float $a, float $x): float
    {
        $b = $x + 1.0 - $a;
        $c = 1.0 / self::TINY;
        $d = 1.0 / $b;
        $h = $d;
        for ($i = 1; $i < self::MAX_ITERATIONS; $i++) {
            $an = -$i * ($i - $a);
            $b += 2.0;
            $d = $an * $d + $b;
            if (abs($d) < self::TINY) {
                $d = self::TINY;
            }
            $c = $b + $an / $c;
            if (abs($c) < self::TINY) {
                $c = self::TINY;
            }
            $d = 1.0 / $d;
            $delta = $d * $c;
            $h *= $delta;
            if (abs($delta - 1.0) < self::EPS) {
                break;
            }
        }
        return exp(-$x + $a * log($x) - self::logGamma($a)) * $h;
    }

    /**
     * Continued fraction of the incomplete beta function (modified Lentz)
     *
     * @param float $a
     * @param float $b
     * @param float $x
     * @return float
     */
    private static function betaFraction(float $a, float $b, float $x): float
    {
        $qab = $a + $b;
        $qap = $a + 1.0;
        $qam = $a - 1.0;
        $c = 1.0;
        $d = 1.0 - $qab * $x / $qap;
        if (abs($d) < self::TINY) {
            $d = self::TINY;
        }
        $d = 1.0 / $d;
        $h = $d;
        for ($m = 1; $m < self::MAX_ITERATIONS; $m++) {
            $m2 = 2 * $m;
            $aa = $m * ($b - $m) * $x / (($qam + $m2) * ($a + $m2));
            $d = 1.0 + $aa * $d;
            if (abs($d) < self::TINY) {
                $d = self::TINY;
            }
            $c = 1.0 + $aa / $c;
            if (abs($c) < self::TINY) {
                $c = self::TINY;
            }
            $d = 1.0 / $d;
            $h *= $d * $c;
            $aa = -($a + $m) * ($qab + $m) * $x / (($a + $m2) * ($qap + $m2));
            $d = 1.0 + $aa * $d;
            if (abs($d) < self::TINY) {
                $d = self::TINY;
            }
            $c = 1.0 + $aa / $c;
            if (abs($c) < self::TINY) {
                $c = self::TINY;
            }
            $d = 1.0 / $d;
            $delta = $d * $c;
            $h *= $delta;
            if (abs($delta - 1.0) < self::EPS) {
                break;
            }
        }
        return $h;
    }

    /**
     * Keep a probability inside 0..1 (rounding of the complements)
     *
     * @param float $value
     * @return float
     */
    private static function clamp(float $value): float
    {
        return max(0.0, min(1.0, $value));
    }
}
