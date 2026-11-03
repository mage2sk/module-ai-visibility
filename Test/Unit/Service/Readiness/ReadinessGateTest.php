<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Readiness;

use Panth\AiVisibility\Api\ProductFeatureExtractorInterface as F;
use Panth\AiVisibility\Service\Readiness\FeatureStrength;
use Panth\AiVisibility\Service\Readiness\RidgeRegression;
use Panth\AiVisibility\Service\Simulator\Prng;
use PHPUnit\Framework\TestCase;

/**
 * M3 gate at unit level: synthetic catalogues of 400 products with correlated features (one latent
 * "content quality" drives description length, structured data, alt texts and reviews) and over-dispersed
 * fetch counts, 10 seeds each.
 *   - planted: products with complete structured data get 2x the AI search + live fetches
 *     -> sd_complete is ranked first and strong in >= 9 of 10 seeds;
 *   - no plant: fetches do not depend on any feature -> no feature is strong in >= 9 of 10 seeds.
 * Uses exactly the analysis the readiness model runs (RidgeRegression::analyse + FeatureStrength).
 */
class ReadinessGateTest extends TestCase
{
    private const PRODUCTS = 400;
    private const SEEDS = 10;

    public function testPlantedStructuredDataEffectIsFoundFirstAndStrong(): void
    {
        $passed = 0;
        $report = [];
        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            $ranked = $this->rankedStrong($seed, 2.0);
            $report[] = $seed . ':' . implode(',', $ranked);
            if (($ranked[0] ?? null) === F::FEATURE_SD_COMPLETE) {
                $passed++;
            }
        }
        $this->assertGreaterThanOrEqual(9, $passed, implode(' | ', $report));
    }

    public function testWithoutPlantNoFeatureIsStrong(): void
    {
        $passed = 0;
        $report = [];
        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            $ranked = $this->rankedStrong($seed, 1.0);
            $report[] = $seed . ':' . implode(',', $ranked);
            if ($ranked === []) {
                $passed++;
            }
        }
        $this->assertGreaterThanOrEqual(9, $passed, implode(' | ', $report));
    }

    /**
     * Demand like the dev-store simulator (see longTailCatalogue()): both gate checks on 10 seeds, the
     * planted run judged like the release gate (largest |beta| first, and strong)
     */
    public function testLongTailDemandKeepsBothGateChecks(): void
    {
        $planted = 0;
        $clean = 0;
        $report = [];
        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            [$x, $yNull, $yPlant, $codes] = self::longTailCatalogue($seed);
            $strength = new FeatureStrength();
            $plant = $strength->classify((new RidgeRegression())->analyse($x, $yPlant, 1), $codes);
            uasort($plant, static fn (array $a, array $b): int => abs($b['beta']) <=> abs($a['beta']));
            $first = (string)array_key_first($plant);
            if ($first === F::FEATURE_SD_COMPLETE && $plant[$first]['strong']) {
                $planted++;
            }
            $null = $strength->classify((new RidgeRegression())->analyse($x, $yNull, 1), $codes);
            $strong = array_keys(array_filter($null, static fn (array $f): bool => $f['strong']));
            if ($strong === []) {
                $clean++;
            }
            $report[] = sprintf(
                '%d: first %s %.3f, null strong [%s]',
                $seed,
                $first,
                $plant[$first]['beta'],
                implode(',', $strong)
            );
        }
        $this->assertGreaterThanOrEqual(9, $planted, implode(' | ', $report));
        $this->assertGreaterThanOrEqual(9, $clean, implode(' | ', $report));
    }

    /**
     * The root cause of the failed dev-store gate: under long-tail demand the least-squares coefficients
     * of binary features spread far more than their noise level suggests; the Huber fit narrows them
     */
    public function testHuberNarrowsBinaryCoefficientsUnderLongTailDemand(): void
    {
        $plain = [];
        $robust = [];
        for ($seed = 1; $seed <= 30; $seed++) {
            [$x, $y, , $codes] = self::longTailCatalogue($seed);
            $scaler = RidgeRegression::standardiser($x);
            $z = RidgeRegression::standardise($x, $scaler);
            $ls = RidgeRegression::fitMoments(RidgeRegression::moments($z, $y), 0.1);
            $huber = RidgeRegression::robustFit($z, $y, 0.1);
            foreach ([F::FEATURE_SD_COMPLETE, F::FEATURE_IN_STOCK] as $code) {
                $k = array_search(array_search($code, $codes, true), $scaler['columns'], true);
                $plain[$code][] = $ls['beta'][$k];
                $robust[$code][] = $huber['beta'][$k];
            }
        }
        // About 40% vs 60% split: clearly narrower; the rare out-of-stock flag (about 8 products): narrower
        foreach ([F::FEATURE_SD_COMPLETE => 0.85, F::FEATURE_IN_STOCK => 1.0] as $code => $ratio) {
            $this->assertLessThan(
                $ratio * RidgeRegression::sampleSd($plain[$code]),
                RidgeRegression::sampleSd($robust[$code]),
                $code
            );
        }
    }

    /**
     * Small catalogue with simulator-like demand: 200 products, each at a random place of the popularity order
     * (a permutation, as the simulator shuffles its product paths) with mean fetches 290 (1 - place / n), so
     * log1p(fetches) has a long lower tail. Features: complete structured data for about 40% (1.0, else 0.75),
     * about 4% out of stock, plus description length, image alt, reviews and update age, none related to
     * demand. The planted target doubles the fetches of products with complete structured data (the extra
     * fetches are independent draws, like the simulator's).
     *
     * @param int $seed
     * @return array{0: float[][], 1: float[], 2: float[], 3: string[]} rows, y without plant, y with plant, codes
     */
    public static function longTailCatalogue(int $seed): array
    {
        $codes = [
            F::FEATURE_DESC_WORDS, F::FEATURE_SD_COMPLETE, F::FEATURE_IMAGE_ALT, F::FEATURE_REVIEWS,
            F::FEATURE_IN_STOCK, F::FEATURE_DAYS_SINCE_UPDATE,
        ];
        $n = 200;
        $prng = new Prng($seed, 'readiness_long_tail');
        $places = range(0, $n - 1);
        for ($i = $n - 1; $i > 0; $i--) {
            $j = $prng->int(0, $i);
            [$places[$i], $places[$j]] = [$places[$j], $places[$i]];
        }
        $x = [];
        $yNull = [];
        $yPlant = [];
        for ($i = 0; $i < $n; $i++) {
            $complete = self::uniform($prng) < 0.4;
            $x[] = [
                log1p((int)round(60 * exp(0.3 * self::normal($prng)))),
                $complete ? 1.0 : 0.75,
                self::uniform($prng) < 0.13 ? 1.0 : 0.0,
                log1p(self::poisson($prng, 1.0)),
                self::uniform($prng) < 0.04 ? 0.0 : 1.0,
                self::uniform($prng) < 0.12 ? 3.5 : 4.0,
            ];
            $mean = 290.0 * (1.0 - $places[$i] / $n);
            $hits = self::counts($prng, $mean);
            $yNull[] = log1p($hits);
            $yPlant[] = log1p($hits + ($complete ? self::counts($prng, $mean) : 0));
        }
        return [$x, $yNull, $yPlant, $codes];
    }

    /**
     * Poisson-like count: Knuth for small means, rounded normal approximation above 30
     *
     * @param Prng $prng
     * @param float $mean
     * @return int
     */
    private static function counts(Prng $prng, float $mean): int
    {
        return $mean <= 30.0
            ? self::poisson($prng, $mean)
            : max(0, (int)round($mean + sqrt($mean) * self::normal($prng)));
    }

    /**
     * Strong features of one synthetic catalogue, ranked
     *
     * @param int $seed
     * @param float $plant Fetch multiplier for products with complete structured data
     * @return string[]
     */
    private function rankedStrong(int $seed, float $plant): array
    {
        [$x, $y, $codes] = self::catalogue($seed, $plant);
        $analysis = (new RidgeRegression())->analyse($x, $y, $seed);
        $this->assertNotNull($analysis);
        return FeatureStrength::ranked((new FeatureStrength())->classify($analysis, $codes));
    }

    /**
     * Synthetic catalogue: rows of the ten features in FEATURES order and y = log1p(fetches in 90 days)
     *
     * @param int $seed
     * @param float $plant
     * @return array{0: float[][], 1: float[], 2: string[]}
     */
    public static function catalogue(int $seed, float $plant): array
    {
        $prng = new Prng($seed, 'readiness_gate');
        $x = [];
        $y = [];
        for ($i = 0; $i < self::PRODUCTS; $i++) {
            $quality = self::normal($prng);
            $components = 0;
            for ($c = 0; $c < 4; $c++) {
                $components += self::uniform($prng) < self::sigmoid(0.9 * $quality + 1.0) ? 1 : 0;
            }
            $sd = $components / 4;
            $words = (int)round(90 * exp(0.6 * $quality + 0.5 * self::normal($prng)));
            $alt = max(0.0, min(1.0, round((0.5 + 0.25 * $quality + 0.2 * self::normal($prng)) * 4) / 4));
            $reviews = self::poisson($prng, exp(0.5 * $quality));
            $row = [
                log1p(max(0, $words)),
                $sd,
                self::uniform($prng) < ($quality > 1.0 ? 0.25 : 0.08) ? 1.0 : 0.0,
                $alt,
                log1p($reviews),
                self::uniform($prng) < 0.85 ? 1.0 : 0.0,
                log1p(400 * exp(0.3 * self::normal($prng))),
                self::uniform($prng) < 0.3 ? 2.0 : 1.0,
                self::uniform($prng) < 0.03 ? 1.0 : 0.0,
                log1p(1 + $prng->int(0, 400)),
            ];
            // Demand independent of every feature: a popular head like the simulator's path picks (rank r = the
            // minimum of two uniform draws, weight 2(1 - r)) times log-normal noise; about 5 fetches in 90 days
            $rank = min(self::uniform($prng), self::uniform($prng));
            $mean = 3.0 * 2.0 * (1.0 - $rank) * exp(0.6 * self::normal($prng));
            if ($components === 4) {
                $mean *= $plant;
            }
            $x[] = $row;
            $y[] = log1p(self::poisson($prng, $mean));
        }
        return [$x, $y, F::FEATURES];
    }

    /**
     * Uniform in (0, 1)
     *
     * @param Prng $prng
     * @return float
     */
    private static function uniform(Prng $prng): float
    {
        return ($prng->nextInt32() + 0.5) / 4294967296.0;
    }

    /**
     * Standard normal (Box-Muller)
     *
     * @param Prng $prng
     * @return float
     */
    private static function normal(Prng $prng): float
    {
        return sqrt(-2.0 * log(self::uniform($prng))) * cos(2.0 * M_PI * self::uniform($prng));
    }

    /**
     * Poisson draw (Knuth; means here stay small)
     *
     * @param Prng $prng
     * @param float $mean
     * @return int
     */
    private static function poisson(Prng $prng, float $mean): int
    {
        $limit = exp(-min($mean, 500.0));
        $k = 0;
        $p = 1.0;
        do {
            $k++;
            $p *= self::uniform($prng);
        } while ($p > $limit);
        return $k - 1;
    }

    /**
     * Logistic function
     *
     * @param float $v
     * @return float
     */
    private static function sigmoid(float $v): float
    {
        return 1.0 / (1.0 + exp(-$v));
    }
}
