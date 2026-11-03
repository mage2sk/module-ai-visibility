<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Readiness;

use Panth\AiVisibility\Api\ProductFeatureExtractorInterface as F;

/**
 * How raw features turn into a 0-100 readiness score, the built-in weights and the guarded weight update.
 *
 * Every feature has a "good" scale [from, to] on its raw (already transformed) value and a direction:
 * goodness g = (x - from) / (to - from) clamped to 0..1, or 1 - that when less is better. The score is
 * round(100 × Σ w g / Σ w) over the features a product has (weights renormalised over what is present).
 * Features with g < WEAK_BELOW are the product's "missing" (weak) features, heaviest weight first.
 *
 * Learned weights: a strong feature's effect over its whole good scale (g from 0 to 1) is
 *     e = beta / sd × (to - from) × direction        (change of log1p(fetches))
 * and its learned weight is e / ASSUMED_EFFECT (0 when the effect goes against the "good" direction:
 * the score never rewards removing descriptions or images). Features that are not strong keep their
 * built-in weight. The target is normalised to sum 1 and every weight moves towards it by at most the
 * weekly cap (see capStep()).
 */
class ScoreScale
{
    /**
     * Effect (log1p fetches) the built-in weights assume for a perfect product against an empty one: a
     * weight of 0.20 stands for e = 0.2 × ln 4, so a learned e of ln 2 (fetches double) is weight 0.5
     */
    public const ASSUMED_EFFECT = 1.3862943611198906;

    /**
     * Goodness below this marks a feature as weak ("missing") for the product
     */
    public const WEAK_BELOW = 0.5;

    /**
     * code => [from, to, direction (+1 more is better, -1 less is better), built-in weight]
     */
    public const SCALES = [
        F::FEATURE_DESC_WORDS => [0.0, 5.7071102647, 1, 0.15],          // log1p(words), 0 .. 300 words
        F::FEATURE_SD_COMPLETE => [0.0, 1.0, 1, 0.20],
        F::FEATURE_IN_LLMS => [0.0, 1.0, 1, 0.10],
        F::FEATURE_IMAGE_ALT => [0.0, 1.0, 1, 0.10],
        F::FEATURE_REVIEWS => [0.0, 3.0445224377, 1, 0.10],             // log1p(reviews), 0 .. 20
        F::FEATURE_IN_STOCK => [0.0, 1.0, 1, 0.10],
        F::FEATURE_BOT_MS => [5.3033049081, 8.0067008454, -1, 0.05],    // log1p(ms), 200 .. 3000 ms
        F::FEATURE_URL_DEPTH => [1.0, 5.0, -1, 0.05],                   // path segments
        F::FEATURE_NOINDEX => [0.0, 1.0, -1, 0.10],
        F::FEATURE_DAYS_SINCE_UPDATE => [0.0, 5.9026333334, -1, 0.05],  // log1p(days), 0 .. 365
    ];

    /**
     * Built-in weights of the given features, normalised to sum 1
     *
     * @param string[] $codes
     * @return array<string, float>
     */
    public static function defaultWeights(array $codes): array
    {
        $weights = [];
        foreach ($codes as $code) {
            if (isset(self::SCALES[$code])) {
                $weights[$code] = (float)self::SCALES[$code][3];
            }
        }
        return self::normalise($weights);
    }

    /**
     * Goodness 0..1 of a raw feature value
     *
     * @param string $code
     * @param float $value
     * @return float
     */
    public static function goodness(string $code, float $value): float
    {
        if (!isset(self::SCALES[$code])) {
            return 0.0;
        }
        [$from, $to, $direction] = self::SCALES[$code];
        $share = $to > $from ? max(0.0, min(1.0, ($value - $from) / ($to - $from))) : 0.0;
        return $direction > 0 ? $share : 1.0 - $share;
    }

    /**
     * Score 0-100 and weak features of one product
     *
     * @param array<string, float> $features Raw values (features the product lacks are left out)
     * @param array<string, float> $weights
     * @return array{score: int, missing: string[]}
     */
    public static function score(array $features, array $weights): array
    {
        $sum = 0.0;
        $total = 0.0;
        $weak = [];
        foreach ($weights as $code => $weight) {
            if (!array_key_exists($code, $features) || $weight < 0.0) {
                continue;
            }
            $good = self::goodness($code, (float)$features[$code]);
            $sum += $weight * $good;
            $total += $weight;
            if ($good < self::WEAK_BELOW) {
                $weak[$code] = $weight;
            }
        }
        // Heaviest weak feature first; equal weights keep the feature order
        $order = array_flip(array_keys(self::SCALES));
        uksort(
            $weak,
            static fn (string $a, string $b): int => [$weak[$b], $order[$a] ?? 99] <=> [$weak[$a], $order[$b] ?? 99]
        );
        return [
            'score' => $total > 0.0 ? (int)max(0, min(100, round(100.0 * $sum / $total))) : 0,
            'missing' => array_keys($weak),
        ];
    }

    /**
     * Effect of a feature over its whole good scale, from a standardised coefficient
     *
     * @param string $code
     * @param float $beta Standardised coefficient
     * @param float $sd Standard deviation of the raw feature
     * @return float Change of log1p(fetches) from g = 0 to g = 1 (negative: the "good" end gets fewer)
     */
    public static function effect(string $code, float $beta, float $sd): float
    {
        if (!isset(self::SCALES[$code]) || $sd <= 0.0) {
            return 0.0;
        }
        [$from, $to, $direction] = self::SCALES[$code];
        return $beta / $sd * ($to - $from) * $direction;
    }

    /**
     * Target weights: built-in for features that are not strong, effect-based for strong ones
     *
     * @param string[] $codes Features in the model
     * @param array<string, float> $strongEffects Strong feature => effect()
     * @return array<string, float> Normalised (falls back to the built-in weights when everything is 0)
     */
    public static function targetWeights(array $codes, array $strongEffects): array
    {
        $defaults = self::defaultWeights($codes);
        $target = [];
        foreach ($defaults as $code => $weight) {
            $target[$code] = array_key_exists($code, $strongEffects)
                ? max(0.0, (float)$strongEffects[$code]) / self::ASSUMED_EFFECT
                : (float)self::SCALES[$code][3];
        }
        $target = self::normalise($target);
        return $target === [] ? $defaults : $target;
    }

    /**
     * Move weights towards a target, each by at most $cap, keeping the sum at 1
     *
     * The raw steps (target - previous) sum to 0; after clamping each to ±cap the larger side (gains or
     * losses) is scaled down to match the smaller one, so no weight moves more than the cap and the
     * weights still sum to 1. Features new to the model start from 0, dropped ones head to 0.
     *
     * @param array<string, float> $previous Normalised
     * @param array<string, float> $target Normalised
     * @param float $cap Max change per weight and run
     * @return array<string, float> Keyed like $target
     */
    public static function capStep(array $previous, array $target, float $cap): array
    {
        $cap = max(0.0, $cap);
        $codes = array_unique(array_merge(array_keys($target), array_keys($previous)));
        $steps = [];
        $gain = 0.0;
        $loss = 0.0;
        foreach ($codes as $code) {
            $step = (float)($target[$code] ?? 0.0) - (float)($previous[$code] ?? 0.0);
            $step = max(-$cap, min($cap, $step));
            $steps[$code] = $step;
            if ($step > 0.0) {
                $gain += $step;
            } else {
                $loss -= $step;
            }
        }
        $gainScale = $gain > $loss && $gain > 0.0 ? $loss / $gain : 1.0;
        $lossScale = $loss > $gain && $loss > 0.0 ? $gain / $loss : 1.0;
        $result = [];
        foreach ($codes as $code) {
            $step = $steps[$code] * ($steps[$code] > 0.0 ? $gainScale : $lossScale);
            $value = max(0.0, (float)($previous[$code] ?? 0.0) + $step);
            if (array_key_exists($code, $target) || $value > 1e-12) {
                $result[$code] = $value;
            }
        }
        return $result;
    }

    /**
     * Weights scaled to sum 1 (negative values count as 0; empty when everything is 0)
     *
     * @param array<string, float> $weights
     * @return array<string, float>
     */
    public static function normalise(array $weights): array
    {
        $sum = 0.0;
        foreach ($weights as $code => $weight) {
            $weights[$code] = max(0.0, (float)$weight);
            $sum += $weights[$code];
        }
        if ($sum <= 0.0) {
            return [];
        }
        foreach ($weights as $code => $weight) {
            $weights[$code] = $weight / $sum;
        }
        return $weights;
    }
}
