<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Readiness;

use Panth\AiVisibility\Api\ProductFeatureExtractorInterface as F;
use Panth\AiVisibility\Service\Simulator\Prng;

/**
 * Synthetic catalogues for the readiness calibration tests: the ten features in FEATURES order, correlated
 * through one latent "content quality", with rare binary flags like real stores have them (about 2% noindex,
 * about 3.5% out of stock, about 10% pinned in llms.txt), and three demand shapes:
 *   - low:  about 5 AI fetches per product in 90 days, popular head (rank weight 2(1 - r)), log-normal noise;
 *   - mid:  about 30 fetches, same shape;
 *   - tail: the simulator's shuffled popularity order, mean 290 (1 - place / n), so log1p has a long lower tail.
 * Without a plant demand does not depend on any feature. With a plant, products whose four structured-data
 * parts are all present (sd_complete = 1) get plant x the fetches.
 */
class ReadinessCatalogueFixture
{
    public const DEMANDS = ['low', 'mid', 'tail'];

    /**
     * One catalogue
     *
     * @param int $n Products
     * @param int $seed
     * @param string $demand low|mid|tail
     * @param float $plant Fetch multiplier for sd_complete = 1
     * @return array{0: float[][], 1: float[], 2: string[]} rows, y = log1p(fetches), codes
     */
    public static function build(int $n, int $seed, string $demand, float $plant = 1.0): array
    {
        $prng = new Prng($seed, 'readiness_calibration_' . $demand . '_' . $n);
        $places = range(0, $n - 1);
        for ($i = $n - 1; $i > 0; $i--) {
            $j = $prng->int(0, $i);
            [$places[$i], $places[$j]] = [$places[$j], $places[$i]];
        }
        $x = [];
        $y = [];
        for ($i = 0; $i < $n; $i++) {
            $quality = self::normal($prng);
            $components = 0;
            for ($c = 0; $c < 4; $c++) {
                $components += self::uniform($prng) < self::sigmoid(0.9 * $quality + 0.2) ? 1 : 0;
            }
            $words = (int)round(90 * exp(0.6 * $quality + 0.5 * self::normal($prng)));
            $alt = max(0.0, min(1.0, round((0.5 + 0.25 * $quality + 0.2 * self::normal($prng)) * 4) / 4));
            $x[] = [
                log1p(max(0, $words)),
                $components / 4,
                self::uniform($prng) < ($quality > 1.0 ? 0.25 : 0.07) ? 1.0 : 0.0,
                $alt,
                log1p(self::poisson($prng, exp(0.5 * $quality))),
                self::uniform($prng) < 0.035 ? 0.0 : 1.0,
                log1p(400 * exp(0.3 * self::normal($prng))),
                self::uniform($prng) < 0.3 ? 2.0 : 1.0,
                self::uniform($prng) < 0.02 ? 1.0 : 0.0,
                log1p(1 + $prng->int(0, 400)),
            ];
            if ($demand === 'tail') {
                $mean = 290.0 * (1.0 - $places[$i] / $n);
            } else {
                $rank = min(self::uniform($prng), self::uniform($prng));
                $mean = ($demand === 'mid' ? 30.0 : 5.0) * (1.0 - $rank) * exp(0.6 * self::normal($prng));
            }
            if ($components === 4) {
                $mean *= $plant;
            }
            $y[] = log1p(self::counts($prng, $mean));
        }
        return [$x, $y, F::FEATURES];
    }

    /**
     * Poisson-like count: Knuth for small means, rounded normal approximation above 30
     *
     * @param Prng $prng
     * @param float $mean
     * @return int
     */
    public static function counts(Prng $prng, float $mean): int
    {
        return $mean <= 30.0
            ? self::poisson($prng, $mean)
            : max(0, (int)round($mean + sqrt($mean) * self::normal($prng)));
    }

    /**
     * Uniform in (0, 1)
     *
     * @param Prng $prng
     * @return float
     */
    public static function uniform(Prng $prng): float
    {
        return ($prng->nextInt32() + 0.5) / 4294967296.0;
    }

    /**
     * Standard normal (Box-Muller)
     *
     * @param Prng $prng
     * @return float
     */
    public static function normal(Prng $prng): float
    {
        return sqrt(-2.0 * log(self::uniform($prng))) * cos(2.0 * M_PI * self::uniform($prng));
    }

    /**
     * Poisson draw (Knuth)
     *
     * @param Prng $prng
     * @param float $mean
     * @return int
     */
    public static function poisson(Prng $prng, float $mean): int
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
