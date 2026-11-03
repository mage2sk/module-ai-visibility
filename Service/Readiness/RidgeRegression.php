<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Readiness;

use Panth\AiVisibility\Service\Simulator\Prng;
use Panth\AiVisibility\Service\Verification\Bootstrap;

/**
 * Ridge regression in plain PHP: closed form on standardised features, own linear solvers, deterministic
 * k-fold cross-validation over a fixed lambda grid and a deterministic bootstrap of the coefficients.
 *
 * Model: y = a + Σ beta_j z_j with z_j = (x_j - mean_j) / sd_j (population sd over all rows). With C the
 * covariance matrix of z and c the covariance of z with y (both divided by n), the coefficients solve
 *     (C + (lambda / n) I) beta = c,    a = mean(y) - mean(z) · beta
 * which is the classic (Z'Z + lambda I) beta = Z'y on centred data: lambda is on the sum scale, so the
 * same lambda shrinks less as the catalogue grows (lambda = n halves a lone coefficient).
 * Columns without variance are dropped (they cannot explain anything). Everything is computed from
 * weighted sums ("moments"), so a fold's training set is total - fold and a bootstrap resample is the
 * same sums with integer weights; no matrix of rows is ever copied.
 *
 * The coefficients are Huber M-estimates of that model (robustFit(): iteratively reweighted ridge fits,
 * each one the closed form above with row weights). The target log1p(fetches) has a long lower tail -
 * products the AI bots rarely fetch, whose log counts are mostly count noise - and with plain least
 * squares a handful of them decided the coefficients of rare or binary features (in-stock flag,
 * structured data complete or not). Huber weights keep every row but cap the pull of large residuals,
 * which keeps the coefficients in log1p(fetches) units while their sampling spread drops by about a third
 * on such data. Cross-validation still scores plain ridge fits (squared error) to pick lambda.
 *
 * Randomness comes from the simulator's xoshiro128** generator (identical on every PHP build): the folds
 * are a seeded shuffle of the row positions, the resamples seeded draws of row positions. Same rows and
 * seed, same result.
 */
class RidgeRegression
{
    /**
     * Fixed lambda grid (sum scale, see the class comment)
     */
    public const LAMBDAS = [0.1, 0.3, 1.0, 3.0, 10.0, 30.0, 100.0, 300.0, 1000.0];

    public const FOLDS = 5;
    public const RESAMPLES = 200;
    public const LEVEL = 0.90;

    public const STREAM_FOLDS = 'readiness_cv';
    public const STREAM_BOOTSTRAP = 'readiness_bootstrap';

    /**
     * Huber tuning constant in robust standard deviations (95% efficiency for normal errors)
     */
    public const HUBER_K = 1.345;
    public const HUBER_MAX_ITER = 50;
    public const HUBER_TOL = 1e-8;

    /**
     * Huber reweighting steps per bootstrap resample, started from the full-sample estimate
     */
    public const BOOTSTRAP_STEPS = 3;

    /**
     * MAD / MAD_CONSISTENCY estimates the standard deviation for normal residuals (Φ⁻¹(0.75))
     */
    public const MAD_CONSISTENCY = 0.6744897501960817;

    /**
     * Columns with a smaller standard deviation are treated as constant
     */
    public const MIN_SD = 1e-9;

    /**
     * Pivot magnitude below which a matrix counts as singular
     */
    private const PIVOT_EPS = 1e-12;

    /**
     * Full analysis: standardise, pick lambda by cross-validation, fit, bootstrap intervals
     *
     * Two fits come out of it. The cross-validated lambda gives the predictive model ("beta_cv",
     * "intercept"): its coefficients are shrunk towards 0, which makes them stable enough to drive score
     * weights. Whether a feature matters at all is judged on the least regularised fit of the grid
     * (lambda = min of the grid, "beta" with its bootstrap "low"/"high"/"se"): shrinkage biases every
     * coefficient towards 0, so with correlated features (CV then likes a large lambda) a real effect
     * would fall under an absolute size threshold even when its interval is far from 0. The smallest
     * grid lambda still keeps the system solvable when features are collinear. Both fits are Huber
     * M-estimates (robustFit()); the bootstrap resamples the robust inference fit (k-step, fixed scale).
     *
     * @param float[][] $x Rows of raw feature values (list of lists, same width)
     * @param float[] $y Target per row
     * @param int $seed
     * @param float[] $lambdas
     * @param int $folds
     * @param int $resamples
     * @param float $level Interval level, e.g. 0.90
     * @return array{n: int, columns: int[], means: float[], sds: float[], lambda: float, cv_mse: float[],
     *     null_mse: float, intercept: float, beta_cv: float[], inference_lambda: float, beta: float[],
     *     low: float[], high: float[], se: float[], resamples: int, scale: float, downweighted: int}|null
     *     Null with fewer than 2 * folds rows
     *     or no column with variance; per-column arrays are keyed by the original column index (kept
     *     columns only)
     */
    public function analyse(
        array $x,
        array $y,
        int $seed,
        array $lambdas = self::LAMBDAS,
        int $folds = self::FOLDS,
        int $resamples = self::RESAMPLES,
        float $level = self::LEVEL
    ): ?array {
        $x = array_values($x);
        $y = array_map('floatval', array_values($y));
        $n = count($y);
        if ($n !== count($x) || $n < 2 * max(2, $folds) || $lambdas === []) {
            return null;
        }
        $scaler = self::standardiser($x);
        if ($scaler['columns'] === []) {
            return null;
        }
        $z = self::standardise($x, $scaler);
        $cv = $this->crossValidate($z, $y, $lambdas, $folds, $seed);
        $lambda = self::pickLambda($lambdas, $cv['mse']);
        $inferenceLambda = (float)min($lambdas);
        $fit = self::robustFit($z, $y, $lambda);
        $inference = self::robustFit($z, $y, $inferenceLambda);
        if ($fit === null || $inference === null) {
            return null;
        }
        $draws = $this->bootstrap($z, $y, $inferenceLambda, $resamples, $seed, $inference);
        $sandwich = self::sandwichSe($z, $y, $inference, $inferenceLambda);
        $support = self::support($x, $scaler['columns']);
        $alpha = (1.0 - $level) / 2.0;
        $result = [
            'n' => $n,
            'columns' => $scaler['columns'],
            'means' => [],
            'sds' => [],
            'lambda' => $lambda,
            'cv_mse' => $cv['mse'],
            'null_mse' => $cv['null_mse'],
            'intercept' => $fit['intercept'],
            'beta_cv' => [],
            'inference_lambda' => $inferenceLambda,
            'beta' => [],
            'low' => [],
            'high' => [],
            'se' => [],
            'se_sandwich' => [],
            'support' => [],
            'resamples' => count($draws),
            'scale' => $inference['scale'],
            'downweighted' => $inference['downweighted'],
        ];
        foreach ($scaler['columns'] as $k => $column) {
            $beta = $inference['beta'][$k];
            $values = array_column($draws, $k);
            sort($values, SORT_NUMERIC);
            $result['means'][$column] = $scaler['means'][$k];
            $result['sds'][$column] = $scaler['sds'][$k];
            $result['beta_cv'][$column] = $fit['beta'][$k];
            $result['beta'][$column] = $beta;
            $result['low'][$column] = $values === [] ? $beta : Bootstrap::quantile($values, $alpha);
            $result['high'][$column] = $values === [] ? $beta : Bootstrap::quantile($values, 1.0 - $alpha);
            $result['se'][$column] = self::sampleSd($values);
            $result['se_sandwich'][$column] = $sandwich[$k] ?? 0.0;
            $result['support'][$column] = $support[$k];
        }
        return $result;
    }

    /**
     * Variety of each kept column: how many rows differ from the column's most common value
     *
     * For a yes/no feature this is the size of the smaller group (4 noindex products in 200 give 4); for a
     * continuous feature it is close to n. A coefficient resting on a handful of rows is decided by those rows'
     * own demand noise, which neither the bootstrap nor the sandwich standard error captures reliably.
     *
     * @param float[][] $x Raw rows
     * @param int[] $columns Kept column indexes (standardiser order)
     * @return int[] Aligned with $columns
     */
    public static function support(array $x, array $columns): array
    {
        $n = count($x);
        $result = [];
        foreach ($columns as $column) {
            $counts = [];
            foreach ($x as $row) {
                // Values are compared at 1e-9 resolution (floats from log1p and shares)
                $key = sprintf('%.9F', (float)$row[$column]);
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
            $result[] = $n - ($counts === [] ? 0 : max($counts));
        }
        return $result;
    }

    /**
     * Heteroscedasticity-consistent (HC3) sandwich standard errors of a Huber ridge fit
     *
     * With X_i = (1, z_i), inlier indicator d_i = |r_i| <= HUBER_K * s and psi_i the Huber-clipped residual:
     *     A = Σ d_i X_i X_i' + lambda (slopes only),   h_i = d_i X_i' A⁻¹ X_i,
     *     B = Σ (psi_i / (1 - h_i))² X_i X_i',          Cov = A⁻¹ B A⁻¹.
     * The (1 - h)² leverage correction makes the error of a coefficient that rests on a few high-leverage rows
     * (a rare yes/no flag) honest in small catalogues, where the bootstrap spread is often too narrow: a
     * resample that happens to contain few of those rows cannot show how much they could differ.
     *
     * @param float[][] $z Standardised rows
     * @param float[] $y
     * @param array $fit {intercept, beta, scale}
     * @param float $lambda
     * @return float[] Standard error per slope (fit order); [] when A is singular
     */
    public static function sandwichSe(array $z, array $y, array $fit, float $lambda): array
    {
        $p = count($fit['beta']);
        $d = $p + 1;
        $scale = (float)($fit['scale'] ?? 0.0);
        $limit = $scale > self::MIN_SD ? self::HUBER_K * $scale : INF;
        $a = array_fill(0, $d, array_fill(0, $d, 0.0));
        $rows = [];
        foreach ($z as $i => $row) {
            $xi = array_merge([1.0], array_map('floatval', $row));
            $r = (float)$y[$i] - self::predictRow($fit, $row);
            $inlier = abs($r) <= $limit;
            $rows[] = [$xi, $inlier, $inlier ? $r : ($r > 0 ? $limit : -$limit)];
            if ($inlier) {
                for ($j = 0; $j < $d; $j++) {
                    for ($k = 0; $k < $d; $k++) {
                        $a[$j][$k] += $xi[$j] * $xi[$k];
                    }
                }
            }
        }
        for ($j = 1; $j < $d; $j++) {
            $a[$j][$j] += max(0.0, $lambda);
        }
        $inverse = [];
        for ($j = 0; $j < $d; $j++) {
            $column = self::solveGauss($a, array_map(static fn (int $k): float => $k === $j ? 1.0 : 0.0, range(0, $d - 1)));
            if ($column === null) {
                return [];
            }
            foreach ($column as $k => $value) {
                $inverse[$k][$j] = $value;
            }
        }
        $b = array_fill(0, $d, array_fill(0, $d, 0.0));
        foreach ($rows as [$xi, $inlier, $psi]) {
            $h = 0.0;
            if ($inlier) {
                for ($j = 0; $j < $d; $j++) {
                    $sum = 0.0;
                    for ($k = 0; $k < $d; $k++) {
                        $sum += $inverse[$j][$k] * $xi[$k];
                    }
                    $h += $xi[$j] * $sum;
                }
            }
            $c = $psi / (1.0 - min($h, 0.99));
            $c *= $c;
            for ($j = 0; $j < $d; $j++) {
                for ($k = 0; $k < $d; $k++) {
                    $b[$j][$k] += $c * $xi[$j] * $xi[$k];
                }
            }
        }
        $se = [];
        for ($j = 1; $j < $d; $j++) {
            // Cov[j][j] = Σ_k Σ_l Ainv[j][k] B[k][l] Ainv[l][j]
            $variance = 0.0;
            for ($k = 0; $k < $d; $k++) {
                $inner = 0.0;
                for ($l = 0; $l < $d; $l++) {
                    $inner += $b[$k][$l] * $inverse[$l][$j];
                }
                $variance += $inverse[$j][$k] * $inner;
            }
            $se[] = sqrt(max(0.0, $variance));
        }
        return $se;
    }

    /**
     * Means and population standard deviations of the columns; columns kept = those with variance
     *
     * @param float[][] $x
     * @return array{columns: int[], means: float[], sds: float[]} means/sds aligned with columns
     */
    public static function standardiser(array $x): array
    {
        $n = count($x);
        $width = $n > 0 ? count(reset($x)) : 0;
        $result = ['columns' => [], 'means' => [], 'sds' => []];
        for ($j = 0; $j < $width; $j++) {
            $sum = 0.0;
            foreach ($x as $row) {
                $sum += (float)$row[$j];
            }
            $mean = $sum / $n;
            $ss = 0.0;
            foreach ($x as $row) {
                $d = (float)$row[$j] - $mean;
                $ss += $d * $d;
            }
            $sd = sqrt($ss / $n);
            if ($sd > self::MIN_SD) {
                $result['columns'][] = $j;
                $result['means'][] = $mean;
                $result['sds'][] = $sd;
            }
        }
        return $result;
    }

    /**
     * Standardised rows (kept columns only, in standardiser order)
     *
     * @param float[][] $x
     * @param array $scaler Result of standardiser()
     * @return float[][]
     */
    public static function standardise(array $x, array $scaler): array
    {
        $z = [];
        foreach ($x as $row) {
            $out = [];
            foreach ($scaler['columns'] as $k => $column) {
                $out[] = ((float)$row[$column] - $scaler['means'][$k]) / $scaler['sds'][$k];
            }
            $z[] = $out;
        }
        return $z;
    }

    /**
     * Weighted sums of rows: n = Σw, sz = Σw z, sy = Σw y, szz = Σw z z' (upper triangle only), szy = Σw z y
     *
     * @param float[][] $z
     * @param float[] $y
     * @param array<int, int|float>|null $weights Row weights by position (null = 1 each, missing = 0)
     * @return array{n: float, sz: float[], sy: float, szz: float[][], szy: float[]}
     */
    public static function moments(array $z, array $y, ?array $weights = null): array
    {
        $p = $z === [] ? 0 : count($z[array_key_first($z)]);
        $m = self::emptyMoments($p);
        foreach ($z as $i => $row) {
            $w = $weights === null ? 1.0 : (float)($weights[$i] ?? 0);
            if ($w != 0.0) {
                self::addRow($m, $row, (float)$y[$i], $w);
            }
        }
        return $m;
    }

    /**
     * Ridge fit from moments
     *
     * @param array $m Result of moments()
     * @param float $lambda >= 0
     * @return array{intercept: float, beta: float[]}|null Null when n <= 0 or the system is singular
     */
    public static function fitMoments(array $m, float $lambda): ?array
    {
        $n = (float)$m['n'];
        $p = count($m['sz']);
        if ($n <= 0.0) {
            return null;
        }
        $zbar = [];
        for ($j = 0; $j < $p; $j++) {
            $zbar[$j] = $m['sz'][$j] / $n;
        }
        $ybar = $m['sy'] / $n;
        $a = [];
        $b = [];
        for ($j = 0; $j < $p; $j++) {
            for ($k = 0; $k < $p; $k++) {
                // Only the upper triangle of szz is accumulated
                $a[$j][$k] = $m['szz'][min($j, $k)][max($j, $k)] / $n - $zbar[$j] * $zbar[$k];
            }
            $a[$j][$j] += max(0.0, $lambda) / $n;
            $b[$j] = $m['szy'][$j] / $n - $zbar[$j] * $ybar;
        }
        $beta = $p === 0 ? [] : self::solve($a, $b);
        if ($beta === null) {
            return null;
        }
        $intercept = $ybar;
        for ($j = 0; $j < $p; $j++) {
            $intercept -= $zbar[$j] * $beta[$j];
        }
        return ['intercept' => $intercept, 'beta' => $beta];
    }

    /**
     * Solve A x = b: Cholesky for symmetric positive definite A, Gaussian elimination otherwise
     *
     * @param float[][] $a
     * @param float[] $b
     * @return float[]|null Null when A is singular
     */
    public static function solve(array $a, array $b): ?array
    {
        return self::solveCholesky($a, $b) ?? self::solveGauss($a, $b);
    }

    /**
     * Cholesky solve (A = L L'); null when A is not symmetric positive definite
     *
     * @param float[][] $a
     * @param float[] $b
     * @return float[]|null
     */
    public static function solveCholesky(array $a, array $b): ?array
    {
        $n = count($b);
        $l = [];
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j <= $i; $j++) {
                if (abs((float)$a[$i][$j] - (float)$a[$j][$i]) > 1e-9 * max(1.0, abs((float)$a[$i][$j]))) {
                    return null;
                }
                $sum = (float)$a[$i][$j];
                for ($k = 0; $k < $j; $k++) {
                    $sum -= $l[$i][$k] * $l[$j][$k];
                }
                if ($i === $j) {
                    if ($sum <= self::PIVOT_EPS) {
                        return null;
                    }
                    $l[$i][$i] = sqrt($sum);
                } else {
                    $l[$i][$j] = $sum / $l[$j][$j];
                }
            }
        }
        // Forward substitution L u = b, then back substitution L' x = u
        $u = [];
        for ($i = 0; $i < $n; $i++) {
            $sum = (float)$b[$i];
            for ($k = 0; $k < $i; $k++) {
                $sum -= $l[$i][$k] * $u[$k];
            }
            $u[$i] = $sum / $l[$i][$i];
        }
        $x = array_fill(0, $n, 0.0);
        for ($i = $n - 1; $i >= 0; $i--) {
            $sum = $u[$i];
            for ($k = $i + 1; $k < $n; $k++) {
                $sum -= $l[$k][$i] * $x[$k];
            }
            $x[$i] = $sum / $l[$i][$i];
        }
        return $x;
    }

    /**
     * Gaussian elimination with partial pivoting; null when A is singular
     *
     * @param float[][] $a
     * @param float[] $b
     * @return float[]|null
     */
    public static function solveGauss(array $a, array $b): ?array
    {
        $n = count($b);
        $m = [];
        for ($i = 0; $i < $n; $i++) {
            $m[$i] = array_map('floatval', array_values($a[$i]));
            $m[$i][$n] = (float)$b[$i];
        }
        for ($col = 0; $col < $n; $col++) {
            $pivot = $col;
            for ($r = $col + 1; $r < $n; $r++) {
                if (abs($m[$r][$col]) > abs($m[$pivot][$col])) {
                    $pivot = $r;
                }
            }
            if (abs($m[$pivot][$col]) < self::PIVOT_EPS) {
                return null;
            }
            if ($pivot !== $col) {
                [$m[$col], $m[$pivot]] = [$m[$pivot], $m[$col]];
            }
            for ($r = $col + 1; $r < $n; $r++) {
                $factor = $m[$r][$col] / $m[$col][$col];
                if ($factor == 0.0) {
                    continue;
                }
                for ($k = $col; $k <= $n; $k++) {
                    $m[$r][$k] -= $factor * $m[$col][$k];
                }
            }
        }
        $x = array_fill(0, $n, 0.0);
        for ($i = $n - 1; $i >= 0; $i--) {
            $sum = $m[$i][$n];
            for ($k = $i + 1; $k < $n; $k++) {
                $sum -= $m[$i][$k] * $x[$k];
            }
            $x[$i] = $sum / $m[$i][$i];
        }
        return $x;
    }

    /**
     * Fold number (0 .. k-1) of each row position: a seeded Fisher-Yates shuffle of the positions, dealt
     * round-robin, so fold sizes differ by at most one
     *
     * @param int $n
     * @param int $k
     * @param int $seed
     * @return int[]
     */
    public static function folds(int $n, int $k, int $seed): array
    {
        $order = range(0, max(0, $n - 1));
        if ($n <= 0) {
            return [];
        }
        $prng = new Prng($seed, self::STREAM_FOLDS);
        for ($i = $n - 1; $i > 0; $i--) {
            $j = $prng->int(0, $i);
            [$order[$i], $order[$j]] = [$order[$j], $order[$i]];
        }
        $fold = array_fill(0, $n, 0);
        foreach ($order as $position => $row) {
            $fold[$row] = $position % max(1, $k);
        }
        return $fold;
    }

    /**
     * Mean squared prediction error of each lambda over k folds, plus that of the intercept-only model
     *
     * @param float[][] $z Standardised rows
     * @param float[] $y
     * @param float[] $lambdas
     * @param int $k
     * @param int $seed
     * @return array{mse: float[], null_mse: float} mse aligned with $lambdas (INF when a fit failed)
     */
    public function crossValidate(array $z, array $y, array $lambdas, int $k, int $seed): array
    {
        $n = count($y);
        $p = $n > 0 ? count($z[0]) : 0;
        $fold = self::folds($n, $k, $seed);
        $foldMoments = array_fill(0, $k, self::emptyMoments($p));
        $total = self::emptyMoments($p);
        for ($i = 0; $i < $n; $i++) {
            self::addRow($foldMoments[$fold[$i]], $z[$i], $y[$i], 1.0);
            self::addRow($total, $z[$i], $y[$i], 1.0);
        }
        $sse = array_fill(0, count($lambdas), 0.0);
        $nullSse = 0.0;
        for ($f = 0; $f < $k; $f++) {
            $train = self::subtract($total, $foldMoments[$f]);
            if ($train['n'] <= 0.0) {
                continue;
            }
            $trainMean = $train['sy'] / $train['n'];
            $fits = [];
            foreach (array_values($lambdas) as $l => $lambda) {
                $fits[$l] = self::fitMoments($train, (float)$lambda);
            }
            for ($i = 0; $i < $n; $i++) {
                if ($fold[$i] !== $f) {
                    continue;
                }
                $d = $y[$i] - $trainMean;
                $nullSse += $d * $d;
                foreach ($fits as $l => $fit) {
                    if ($fit === null) {
                        $sse[$l] = INF;
                        continue;
                    }
                    $d = $y[$i] - self::predictRow($fit, $z[$i]);
                    $sse[$l] += $d * $d;
                }
            }
        }
        return [
            'mse' => array_map(static fn (float $s): float => $n > 0 ? $s / $n : INF, $sse),
            'null_mse' => $n > 0 ? $nullSse / $n : INF,
        ];
    }

    /**
     * Lambda with the lowest cross-validated error; on a tie (relative 1e-12) the larger lambda wins
     *
     * @param float[] $lambdas
     * @param float[] $mse Aligned with $lambdas
     * @return float
     */
    public static function pickLambda(array $lambdas, array $mse): float
    {
        $lambdas = array_values($lambdas);
        $mse = array_values($mse);
        $best = 0;
        foreach ($lambdas as $l => $lambda) {
            $current = $mse[$l] ?? INF;
            $bestValue = $mse[$best] ?? INF;
            $tolerance = 1e-12 * max(1.0, abs($bestValue));
            if ($current < $bestValue - $tolerance
                || (abs($current - $bestValue) <= $tolerance && $lambda > $lambdas[$best])
            ) {
                $best = $l;
            }
        }
        return (float)$lambdas[$best];
    }

    /**
     * Coefficients of each bootstrap resample (rows drawn with replacement, same n)
     *
     * Without $start every resample is a plain ridge fit. With the full-sample robust fit as $start every
     * resample is BOOTSTRAP_STEPS Huber reweighting steps from it, with the full-sample scale kept fixed
     * (the k-step bootstrap: close to iterating to convergence at a fraction of the cost).
     *
     * @param float[][] $z
     * @param float[] $y
     * @param float $lambda
     * @param int $resamples
     * @param int $seed
     * @param array|null $start Result of robustFit() on all rows, null for plain ridge resamples
     * @return float[][] One coefficient list per successful resample
     */
    public function bootstrap(
        array $z,
        array $y,
        float $lambda,
        int $resamples,
        int $seed,
        ?array $start = null
    ): array {
        $n = count($y);
        if ($n === 0 || $resamples < 1) {
            return [];
        }
        $prng = new Prng($seed, self::STREAM_BOOTSTRAP);
        $draws = [];
        for ($r = 0; $r < $resamples; $r++) {
            $counts = [];
            for ($i = 0; $i < $n; $i++) {
                $pick = $prng->int(0, $n - 1);
                $counts[$pick] = ($counts[$pick] ?? 0) + 1;
            }
            $fit = $start === null
                ? self::fitMoments(self::moments($z, $y, $counts), $lambda)
                : self::robustFit($z, $y, $lambda, $counts, $start, (float)$start['scale'], self::BOOTSTRAP_STEPS);
            if ($fit !== null) {
                $draws[] = $fit['beta'];
            }
        }
        return $draws;
    }

    /**
     * Huber M-estimate of the ridge model by iteratively reweighted ridge fits
     *
     * Rows whose residual exceeds HUBER_K robust standard deviations get weight HUBER_K * s / |r| instead of
     * 1, so a few products with far fewer fetches than their features predict (the long tail of log1p
     * counts) cannot pull the coefficients around; on well-behaved rows it is the ordinary ridge fit.
     * Scale s = MAD of the residuals / 0.6745 (normal-consistent), re-estimated every iteration unless
     * $scale is given. Starts from the plain ridge fit unless $start is given; stops when no coefficient
     * moves more than HUBER_TOL or after $maxIterations reweightings. With s = 0 (more than half the rows
     * fitted exactly) the plain ridge fit is returned.
     *
     * @param float[][] $z Standardised rows
     * @param float[] $y
     * @param float $lambda >= 0
     * @param array<int, int|float>|null $counts Row multiplicities by position (bootstrap), null = 1 each
     * @param array|null $start Starting fit {intercept, beta}
     * @param float|null $scale Fixed residual scale, null = MAD estimate per iteration
     * @param int $maxIterations
     * @return array{intercept: float, beta: float[], scale: float, iterations: int, downweighted: int}|null
     *         Null when a weighted system is singular
     */
    public static function robustFit(
        array $z,
        array $y,
        float $lambda,
        ?array $counts = null,
        ?array $start = null,
        ?float $scale = null,
        int $maxIterations = self::HUBER_MAX_ITER
    ): ?array {
        $fit = $start ?? self::fitMoments(self::moments($z, $y, $counts), $lambda);
        if ($fit === null) {
            return null;
        }
        $fit = ['intercept' => (float)$fit['intercept'], 'beta' => array_values($fit['beta'])];
        $s = $scale ?? self::madScale(self::residuals($z, $y, $fit));
        $iterations = 0;
        $downweighted = 0;
        while ($s > self::MIN_SD && $iterations < $maxIterations) {
            $iterations++;
            $residuals = self::residuals($z, $y, $fit);
            $weights = self::huberWeights($residuals, $s, $counts);
            $next = self::fitMoments(self::moments($z, $y, $weights), $lambda);
            if ($next === null) {
                return null;
            }
            $change = abs($next['intercept'] - $fit['intercept']);
            foreach ($next['beta'] as $j => $beta) {
                $change = max($change, abs($beta - $fit['beta'][$j]));
            }
            $fit = $next;
            if ($scale === null) {
                $s = self::madScale(self::residuals($z, $y, $fit));
            }
            if ($change < self::HUBER_TOL) {
                break;
            }
        }
        if ($s > self::MIN_SD) {
            foreach (self::residuals($z, $y, $fit) as $i => $residual) {
                if (($counts === null || !empty($counts[$i])) && abs($residual) > self::HUBER_K * $s) {
                    $downweighted++;
                }
            }
        }
        return $fit + ['scale' => $s, 'iterations' => $iterations, 'downweighted' => $downweighted];
    }

    /**
     * Huber weights: count * min(1, HUBER_K * s / |r|); rows with count 0 are left out
     *
     * @param float[] $residuals By row position
     * @param float $scale > 0
     * @param array<int, int|float>|null $counts
     * @return array<int, float>
     */
    public static function huberWeights(array $residuals, float $scale, ?array $counts = null): array
    {
        $limit = self::HUBER_K * $scale;
        $weights = [];
        foreach ($residuals as $i => $residual) {
            $count = $counts === null ? 1.0 : (float)($counts[$i] ?? 0);
            if ($count == 0.0) {
                continue;
            }
            $size = abs($residual);
            $weights[$i] = $count * ($size <= $limit ? 1.0 : $limit / $size);
        }
        return $weights;
    }

    /**
     * Normal-consistent MAD scale: median(|r - median(r)|) / 0.6745
     *
     * @param float[] $residuals
     * @return float 0 for an empty list
     */
    public static function madScale(array $residuals): float
    {
        if ($residuals === []) {
            return 0.0;
        }
        $median = self::median($residuals);
        $deviations = array_map(static fn (float $r): float => abs($r - $median), $residuals);
        return self::median($deviations) / self::MAD_CONSISTENCY;
    }

    /**
     * Residuals y - prediction by row position
     *
     * @param float[][] $z
     * @param float[] $y
     * @param array $fit {intercept, beta}
     * @return float[]
     */
    public static function residuals(array $z, array $y, array $fit): array
    {
        $residuals = [];
        foreach ($z as $i => $row) {
            $residuals[$i] = (float)$y[$i] - self::predictRow($fit, $row);
        }
        return $residuals;
    }

    /**
     * Median of a non-empty list (0 for an empty one)
     *
     * @param float[] $values
     * @return float
     */
    private static function median(array $values): float
    {
        $values = array_values($values);
        sort($values, SORT_NUMERIC);
        $n = count($values);
        if ($n === 0) {
            return 0.0;
        }
        $mid = intdiv($n, 2);
        return $n % 2 === 1 ? (float)$values[$mid] : ((float)$values[$mid - 1] + (float)$values[$mid]) / 2.0;
    }

    /**
     * Prediction for one standardised row
     *
     * @param array $fit {intercept, beta}
     * @param float[] $z
     * @return float
     */
    public static function predictRow(array $fit, array $z): float
    {
        $value = (float)$fit['intercept'];
        foreach ($fit['beta'] as $j => $beta) {
            $value += $beta * (float)$z[$j];
        }
        return $value;
    }

    /**
     * Sample standard deviation (n - 1), 0 for fewer than two values
     *
     * @param float[] $values
     * @return float
     */
    public static function sampleSd(array $values): float
    {
        $n = count($values);
        if ($n < 2) {
            return 0.0;
        }
        $mean = array_sum($values) / $n;
        $ss = 0.0;
        foreach ($values as $value) {
            $ss += ($value - $mean) ** 2;
        }
        return sqrt($ss / ($n - 1));
    }

    /**
     * Zero moments for p columns
     *
     * @param int $p
     * @return array
     */
    private static function emptyMoments(int $p): array
    {
        return [
            'n' => 0.0,
            'sz' => array_fill(0, $p, 0.0),
            'sy' => 0.0,
            'szz' => $p > 0 ? array_fill(0, $p, array_fill(0, $p, 0.0)) : [],
            'szy' => array_fill(0, $p, 0.0),
        ];
    }

    /**
     * Add one weighted row to moments
     *
     * @param array $m
     * @param float[] $row
     * @param float $y
     * @param float $w
     * @return void
     */
    private static function addRow(array &$m, array $row, float $y, float $w): void
    {
        $p = count($row);
        $m['n'] += $w;
        $m['sy'] += $w * $y;
        for ($j = 0; $j < $p; $j++) {
            $wz = $w * $row[$j];
            $m['sz'][$j] += $wz;
            $m['szy'][$j] += $wz * $y;
            for ($k = $j; $k < $p; $k++) {
                $m['szz'][$j][$k] += $wz * $row[$k];
            }
        }
    }

    /**
     * Moments of a minus b
     *
     * @param array $a
     * @param array $b
     * @return array
     */
    private static function subtract(array $a, array $b): array
    {
        $p = count($a['sz']);
        $out = $a;
        $out['n'] -= $b['n'];
        $out['sy'] -= $b['sy'];
        for ($j = 0; $j < $p; $j++) {
            $out['sz'][$j] -= $b['sz'][$j];
            $out['szy'][$j] -= $b['szy'][$j];
            for ($k = 0; $k < $p; $k++) {
                $out['szz'][$j][$k] -= $b['szz'][$j][$k];
            }
        }
        return $out;
    }
}
