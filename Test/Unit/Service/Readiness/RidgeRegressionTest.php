<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Readiness;

use Panth\AiVisibility\Service\Readiness\RidgeRegression;
use Panth\AiVisibility\Service\Simulator\Prng;
use PHPUnit\Framework\TestCase;

/**
 * Ridge regression against hand-computed solutions, fold and bootstrap determinism.
 */
class RidgeRegressionTest extends TestCase
{
    private const EPS = 1e-9;

    public function testThreeByThreeRidgeSolvedByHand(): void
    {
        // n = 1, zero means: (C + lambda I) beta = c with C = [[1,.5,0],[.5,1,.5],[0,.5,1]], lambda = 1,
        // c = [1, 0, 1]. By symmetry b1 = b3; 2 b1 + .5 b2 = 1 and b1 + 2 b2 = 0 give b1 = 4/7, b2 = -2/7.
        $moments = [
            'n' => 1.0,
            'sz' => [0.0, 0.0, 0.0],
            'sy' => 0.0,
            'szz' => [[1.0, 0.5, 0.0], [0.0, 1.0, 0.5], [0.0, 0.0, 1.0]], // upper triangle is what counts
            'szy' => [1.0, 0.0, 1.0],
        ];
        $fit = RidgeRegression::fitMoments($moments, 1.0);

        $this->assertNotNull($fit);
        $this->assertEqualsWithDelta([4 / 7, -2 / 7, 4 / 7], $fit['beta'], self::EPS);
        $this->assertEqualsWithDelta(0.0, $fit['intercept'], self::EPS);
    }

    public function testOrthogonalDesignShrinksByOnePlusLambdaOverN(): void
    {
        // Orthogonal columns with mean 0 and population sd 1: beta_j = c_j / (1 + lambda / n).
        // c = (1/n) Σ z y = [0.5, 0, 0.5] for y = [3, 1, 2, 2]; lambda = 4, n = 4 halves it.
        $x = [[1, 1, 1], [-1, 1, -1], [1, -1, -1], [-1, -1, 1]];
        $y = [3.0, 1.0, 2.0, 2.0];
        $scaler = RidgeRegression::standardiser($x);
        $this->assertSame([0, 1, 2], $scaler['columns']);
        $this->assertEqualsWithDelta([0.0, 0.0, 0.0], $scaler['means'], self::EPS);
        $this->assertEqualsWithDelta([1.0, 1.0, 1.0], $scaler['sds'], self::EPS);

        $z = RidgeRegression::standardise($x, $scaler);
        $fit = RidgeRegression::fitMoments(RidgeRegression::moments($z, $y), 4.0);
        $this->assertEqualsWithDelta([0.25, 0.0, 0.25], $fit['beta'], self::EPS);
        $this->assertEqualsWithDelta(2.0, $fit['intercept'], self::EPS);

        $ols = RidgeRegression::fitMoments(RidgeRegression::moments($z, $y), 0.0);
        $this->assertEqualsWithDelta([0.5, 0.0, 0.5], $ols['beta'], self::EPS);
    }

    public function testTinyLambdaRecoversAnExactLinearModel(): void
    {
        $prng = new Prng(7, 'ridge_exact');
        $x = [];
        $y = [];
        for ($i = 0; $i < 60; $i++) {
            $row = [$prng->int(0, 100) / 10, $prng->int(0, 50) / 5, $prng->int(0, 30)];
            $x[] = $row;
            $y[] = 1.0 + 2.0 * $row[0] - 3.0 * $row[1] + 0.5 * $row[2];
        }
        $scaler = RidgeRegression::standardiser($x);
        $fit = RidgeRegression::fitMoments(
            RidgeRegression::moments(RidgeRegression::standardise($x, $scaler), $y),
            1e-9
        );
        $raw = [];
        $intercept = $fit['intercept'];
        foreach ($fit['beta'] as $k => $beta) {
            $raw[$k] = $beta / $scaler['sds'][$k];
            $intercept -= $raw[$k] * $scaler['means'][$k];
        }

        $this->assertEqualsWithDelta([2.0, -3.0, 0.5], $raw, 1e-6);
        $this->assertEqualsWithDelta(1.0, $intercept, 1e-6);
    }

    public function testSolversAgreeAndHandleSpecialMatrices(): void
    {
        $a = [[4.0, 2.0, 0.6], [2.0, 5.0, 1.0], [0.6, 1.0, 3.0]];
        $b = [1.0, 2.0, 3.0];
        $chol = RidgeRegression::solveCholesky($a, $b);
        $gauss = RidgeRegression::solveGauss($a, $b);
        $this->assertNotNull($chol);
        $this->assertEqualsWithDelta($chol, $gauss, 1e-12);
        foreach ($a as $i => $row) {
            $this->assertEqualsWithDelta($b[$i], $row[0] * $chol[0] + $row[1] * $chol[1] + $row[2] * $chol[2], 1e-12);
        }

        // Needs a row swap; not symmetric positive definite, so solve() falls back to elimination
        $swap = [[0.0, 1.0], [1.0, 0.0]];
        $this->assertNull(RidgeRegression::solveCholesky($swap, [2.0, 3.0]));
        $this->assertEqualsWithDelta([3.0, 2.0], RidgeRegression::solve($swap, [2.0, 3.0]), self::EPS);

        // 2x + y = 5, x + 3y = 10 -> x = 1, y = 3 (not symmetric)
        $this->assertEqualsWithDelta([1.0, 3.0], RidgeRegression::solveGauss([[2.0, 1.0], [1.0, 3.0]], [5.0, 10.0]), self::EPS);
        $this->assertEqualsWithDelta([1.0, 3.0], RidgeRegression::solveGauss([[1.0, 3.0], [2.0, 1.0]], [10.0, 5.0]), self::EPS);

        $singular = [[1.0, 2.0], [2.0, 4.0]];
        $this->assertNull(RidgeRegression::solve($singular, [1.0, 2.0]));
    }

    public function testFoldsAreDeterministicBalancedAndSeedDependent(): void
    {
        $folds = RidgeRegression::folds(23, 5, 42);

        $this->assertSame($folds, RidgeRegression::folds(23, 5, 42));
        $this->assertNotSame($folds, RidgeRegression::folds(23, 5, 43));
        $this->assertCount(23, $folds);
        $sizes = array_count_values($folds);
        ksort($sizes);
        $this->assertSame([0 => 5, 1 => 5, 2 => 5, 3 => 4, 4 => 4], $sizes);
        $this->assertNotSame(array_map(static fn (int $i): int => $i % 5, range(0, 22)), $folds, 'rows are shuffled');
        $this->assertSame([], RidgeRegression::folds(0, 5, 1));
    }

    public function testCrossValidationMatchesDirectFitsOnEachTrainingSet(): void
    {
        [$x, $y] = self::noisyData(3, 40);
        $scaler = RidgeRegression::standardiser($x);
        $z = RidgeRegression::standardise($x, $scaler);
        $lambdas = [0.5, 50.0];
        $cv = (new RidgeRegression())->crossValidate($z, $y, $lambdas, 5, 9);

        $folds = RidgeRegression::folds(count($y), 5, 9);
        $sse = [0.0, 0.0];
        $nullSse = 0.0;
        for ($f = 0; $f < 5; $f++) {
            $trainZ = [];
            $trainY = [];
            foreach ($folds as $i => $fold) {
                if ($fold !== $f) {
                    $trainZ[] = $z[$i];
                    $trainY[] = $y[$i];
                }
            }
            $mean = array_sum($trainY) / count($trainY);
            foreach ($lambdas as $l => $lambda) {
                $fit = RidgeRegression::fitMoments(RidgeRegression::moments($trainZ, $trainY), $lambda);
                foreach ($folds as $i => $fold) {
                    if ($fold === $f) {
                        $sse[$l] += ($y[$i] - RidgeRegression::predictRow($fit, $z[$i])) ** 2;
                    }
                }
            }
            foreach ($folds as $i => $fold) {
                if ($fold === $f) {
                    $nullSse += ($y[$i] - $mean) ** 2;
                }
            }
        }

        $this->assertEqualsWithDelta([$sse[0] / 40, $sse[1] / 40], $cv['mse'], 1e-9);
        $this->assertEqualsWithDelta($nullSse / 40, $cv['null_mse'], 1e-9);
        $this->assertLessThan($cv['null_mse'], $cv['mse'][0], 'a real signal predicts better than the mean');
    }

    public function testPickLambdaTakesTheMinimumAndPrefersLargerOnTies(): void
    {
        $this->assertSame(1.0, RidgeRegression::pickLambda([0.1, 1.0, 10.0], [0.5, 0.4, 0.45]));
        $this->assertSame(10.0, RidgeRegression::pickLambda([0.1, 1.0, 10.0], [0.5, 0.4, 0.4]));
        $this->assertSame(0.1, RidgeRegression::pickLambda([0.1, 1.0], [0.3, INF]));
    }

    public function testBootstrapAndAnalysisAreReproducible(): void
    {
        [$x, $y] = self::noisyData(5, 120);
        $ridge = new RidgeRegression();
        $z = RidgeRegression::standardise($x, RidgeRegression::standardiser($x));

        $draws = $ridge->bootstrap($z, $y, 1.0, 50, 11);
        $this->assertCount(50, $draws);
        $this->assertSame($draws, $ridge->bootstrap($z, $y, 1.0, 50, 11));
        $this->assertNotSame($draws, $ridge->bootstrap($z, $y, 1.0, 50, 12));

        $first = $ridge->analyse($x, $y, 4);
        $this->assertSame($first, (new RidgeRegression())->analyse($x, $y, 4));
        $this->assertSame(RidgeRegression::RESAMPLES, $first['resamples']);
        $this->assertSame(0.1, $first['inference_lambda']);
        $this->assertContains($first['lambda'], RidgeRegression::LAMBDAS);
        foreach ($first['beta'] as $column => $beta) {
            $this->assertLessThanOrEqual($first['high'][$column], $first['low'][$column]);
            $this->assertGreaterThan(0.0, $first['se'][$column]);
        }
        // The ridge norm only shrinks as lambda grows (the CV lambda is never below the inference lambda)
        $norm = static fn (array $b): float => sqrt(array_sum(array_map(static fn ($v) => $v * $v, $b)));
        $this->assertLessThanOrEqual($norm($first['beta']) + 1e-12, $norm($first['beta_cv']));
        // Column 0 carries the signal (y = 0.8 x0 + noise): its interval excludes 0
        $this->assertGreaterThan(0.0, $first['low'][0]);
    }

    public function testConstantColumnsAreDroppedAndTooLittleDataGivesNull(): void
    {
        [$x, $y] = self::noisyData(8, 50);
        foreach ($x as $i => $row) {
            $x[$i][1] = 3.0;
        }
        $analysis = (new RidgeRegression())->analyse($x, $y, 1);
        $this->assertSame([0, 2], $analysis['columns']);
        $this->assertArrayNotHasKey(1, $analysis['beta']);

        $this->assertNull((new RidgeRegression())->analyse(array_slice($x, 0, 9), array_slice($y, 0, 9), 1));
        $constant = array_map(static fn (): array => [1.0, 2.0], range(1, 20));
        $this->assertNull((new RidgeRegression())->analyse($constant, array_fill(0, 20, 1.0), 1));
        $this->assertNull((new RidgeRegression())->analyse([[1.0]], [1.0, 2.0], 1));
    }

    public function testHuberFitWithFixedScaleSolvedByHand(): void
    {
        // z = ±1 in two groups of three: the fit is a + b z with a ± b the Huber locations of the groups.
        // Group -1: y = 0, 0, 0 -> location 0. Group +1: y = 1, 1, 7 with s = 1, k = 1.345: the 7 is clipped,
        // 2 (1 - mu) + 1.345 = 0 -> mu = 1.6725 (|1 - mu| = 0.6725 <= k, 7 - mu = 5.3275 > k).
        // a = b = 1.6725 / 2 = 0.83625; plain least squares gives mu = 3, a = b = 1.5.
        $z = [[-1.0], [-1.0], [-1.0], [1.0], [1.0], [1.0]];
        $y = [0.0, 0.0, 0.0, 1.0, 1.0, 7.0];
        $plain = RidgeRegression::fitMoments(RidgeRegression::moments($z, $y), 0.0);
        $this->assertEqualsWithDelta([1.5], $plain['beta'], self::EPS);

        $fit = RidgeRegression::robustFit($z, $y, 0.0, null, null, 1.0);
        $this->assertNotNull($fit);
        $this->assertEqualsWithDelta([0.83625], $fit['beta'], 1e-7);
        $this->assertEqualsWithDelta(0.83625, $fit['intercept'], 1e-7);
        $this->assertSame(1.0, $fit['scale']);
        $this->assertSame(1, $fit['downweighted'], 'only the 7 is beyond k * s');
        $this->assertGreaterThan(1, $fit['iterations']);
        $this->assertLessThan(RidgeRegression::HUBER_MAX_ITER, $fit['iterations']);

        // Row multiplicities act like repeated rows (bootstrap counts)
        $counts = [0 => 1, 1 => 2, 3 => 2, 5 => 1];
        $repeated = RidgeRegression::robustFit(
            [[-1.0], [-1.0], [-1.0], [1.0], [1.0], [1.0]],
            [0.0, 0.0, 0.0, 1.0, 1.0, 7.0],
            0.0,
            null,
            null,
            1.0
        );
        $weighted = RidgeRegression::robustFit($z, $y, 0.0, $counts, null, 1.0);
        // Group +1 holds 1, 1, 7 again (rows 3, 3, 5): same location as above
        $this->assertEqualsWithDelta($repeated['beta'], $weighted['beta'], 1e-7);
    }

    public function testMadScaleAndHuberWeightsByHand(): void
    {
        // residuals 1, -2, 3, 0, -1: median 0, absolute deviations 1, 2, 3, 0, 1 -> MAD 1 -> 1 / 0.67449
        $this->assertEqualsWithDelta(1.4826022185056, RidgeRegression::madScale([1.0, -2.0, 3.0, 0.0, -1.0]), 1e-9);
        // even count: median of 1, 2, 4, 8 = 3; deviations 2, 1, 1, 5 -> MAD 1.5
        $this->assertEqualsWithDelta(1.5 / 0.6744897501960817, RidgeRegression::madScale([1.0, 2.0, 4.0, 8.0]), 1e-9);
        $this->assertSame(0.0, RidgeRegression::madScale([]));

        // k * s = 1.345: 0.5 keeps 1; -3 gets 1.345 / 3 per copy (2 copies); count 0 is left out
        $weights = RidgeRegression::huberWeights([0.5, -3.0, 2.0], 1.0, [0 => 1, 1 => 2]);
        $this->assertEqualsWithDelta([0 => 1.0, 1 => 2 * 1.345 / 3], $weights, 1e-12);
    }

    public function testRobustFitEqualsTheRidgeFitWithoutOutliers(): void
    {
        // An exact linear model: every residual is 0, MAD = 0, so no reweighting happens
        $z = [[-1.0, 0.5], [0.0, -1.0], [1.0, 0.5], [2.0, 1.0], [-2.0, -1.0]];
        $y = [];
        foreach ($z as $row) {
            $y[] = 3.0 + 0.7 * $row[0] - 0.2 * $row[1];
        }
        $fit = RidgeRegression::robustFit($z, $y, 0.0);
        $this->assertSame(0, $fit['iterations']);
        $this->assertSame(0, $fit['downweighted']);
        $this->assertEqualsWithDelta([0.7, -0.2], $fit['beta'], 1e-9);
        $this->assertEqualsWithDelta(3.0, $fit['intercept'], 1e-9);
    }

    public function testRobustBootstrapStartsEachResampleFromTheFullFit(): void
    {
        [$x, $y] = self::noisyData(5, 60);
        $z = RidgeRegression::standardise($x, RidgeRegression::standardiser($x));
        $ridge = new RidgeRegression();
        $start = RidgeRegression::robustFit($z, $y, 0.1);
        $draws = $ridge->bootstrap($z, $y, 0.1, 3, 9, $start);
        $this->assertCount(3, $draws);

        // The first resample redone by hand: same counts, BOOTSTRAP_STEPS steps, full-sample scale
        $prng = new Prng(9, RidgeRegression::STREAM_BOOTSTRAP);
        $counts = [];
        for ($i = 0; $i < 60; $i++) {
            $pick = $prng->int(0, 59);
            $counts[$pick] = ($counts[$pick] ?? 0) + 1;
        }
        $expected = RidgeRegression::robustFit(
            $z,
            $y,
            0.1,
            $counts,
            $start,
            $start['scale'],
            RidgeRegression::BOOTSTRAP_STEPS
        );
        $this->assertSame($expected['beta'], $draws[0]);
        $this->assertNotSame(
            RidgeRegression::fitMoments(RidgeRegression::moments($z, $y, $counts), 0.1)['beta'],
            $draws[0],
            'robust resamples are not plain ridge resamples'
        );
    }

    public function testSandwichStandardErrorMatchesTheHc3FormulaByHand(): void
    {
        // y = 0, 1, 5 at z = -1, 0, 1: OLS intercept 2, slope 2.5, residuals 0.5, -1, 0.5.
        // A = X'X = diag(3, 2), leverages h = 1/3 + z^2/2 = 5/6, 1/3, 5/6, HC3 weights (r / (1 - h))^2 = 9, 2.25, 9
        // Var(slope) = (1/2)^2 x (9 + 9) = 4.5 -> se 2.1213; with scale 0 every row is an inlier (plain OLS)
        $fit = ['intercept' => 2.0, 'beta' => [2.5], 'scale' => 0.0];
        $se = RidgeRegression::sandwichSe([[-1.0], [0.0], [1.0]], [0.0, 1.0, 5.0], $fit, 0.0);
        $this->assertCount(1, $se);
        $this->assertEqualsWithDelta(sqrt(4.5), $se[0], 1e-12);
    }

    public function testSupportCountsRowsAwayFromTheMostCommonValue(): void
    {
        $x = [[1.0, 0.0, 0.25], [1.0, 1.0, 0.5], [1.0, 0.0, 0.75], [1.0, 0.0, 0.75], [2.0, 0.0, 1.0]];
        $this->assertSame([1, 1, 3], RidgeRegression::support($x, [0, 1, 2]));
        $this->assertSame([3], RidgeRegression::support($x, [2]));
    }

    public function testAnalyseReportsSandwichErrorsAndSupport(): void
    {
        [$x, $y] = self::noisyData(3, 120);
        $result = (new RidgeRegression())->analyse($x, $y, 3);
        $this->assertNotNull($result);
        foreach ($result['columns'] as $column) {
            $this->assertGreaterThan(0.0, $result['se_sandwich'][$column]);
            // Bootstrap and sandwich errors estimate the same spread: same order of magnitude
            $this->assertLessThan(2.0, $result['se_sandwich'][$column] / $result['se'][$column]);
            $this->assertGreaterThan(0.5, $result['se_sandwich'][$column] / $result['se'][$column]);
            // Values on a 0.01 grid repeat a little: almost every row differs from the most common value
            $this->assertGreaterThanOrEqual(110, $result['support'][$column]);
        }
    }

    public function testSampleSd(): void
    {
        $this->assertEqualsWithDelta(sqrt(2.5), RidgeRegression::sampleSd([1.0, 2.0, 3.0, 4.0, 5.0]), self::EPS);
        $this->assertSame(0.0, RidgeRegression::sampleSd([4.0]));
    }

    /**
     * Three features, y = 0.8 x0 + noise (x1 correlated with x0, x2 independent)
     *
     * @param int $seed
     * @param int $n
     * @return array{0: float[][], 1: float[]}
     */
    private static function noisyData(int $seed, int $n): array
    {
        $prng = new Prng($seed, 'ridge_noise');
        $x = [];
        $y = [];
        for ($i = 0; $i < $n; $i++) {
            $a = $prng->int(0, 1000) / 100;
            $x[] = [$a, $a + $prng->int(0, 500) / 100, $prng->int(0, 1000) / 100];
            $y[] = 0.8 * $a + $prng->int(-300, 300) / 100;
        }
        return [$x, $y];
    }
}
