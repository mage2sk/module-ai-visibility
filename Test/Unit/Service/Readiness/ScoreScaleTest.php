<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Readiness;

use Panth\AiVisibility\Api\ProductFeatureExtractorInterface as F;
use Panth\AiVisibility\Service\Readiness\ScoreScale;
use Panth\AiVisibility\Service\Simulator\Prng;
use PHPUnit\Framework\TestCase;

/**
 * Goodness scales, scores, effects and the capped weekly weight update.
 */
class ScoreScaleTest extends TestCase
{
    public function testBuiltInWeightsCoverEveryFeatureAndSumToOne(): void
    {
        $this->assertSame(F::FEATURES, array_keys(ScoreScale::SCALES));
        $weights = ScoreScale::defaultWeights(F::FEATURES);
        $this->assertEqualsWithDelta(1.0, array_sum($weights), 1e-12);
        $this->assertEqualsWithDelta(0.20, $weights[F::FEATURE_SD_COMPLETE], 1e-12);

        // Renormalised over what is available: without in_llms (0.10) and noindex (0.10)
        $partial = ScoreScale::defaultWeights(array_diff(F::FEATURES, [F::FEATURE_IN_LLMS, F::FEATURE_NOINDEX]));
        $this->assertEqualsWithDelta(0.25, $partial[F::FEATURE_SD_COMPLETE], 1e-12);
        $this->assertArrayNotHasKey(F::FEATURE_IN_LLMS, $partial);
        $this->assertSame([], ScoreScale::defaultWeights(['unknown']));
    }

    public function testScaleConstantsAreTheDocumentedLogs(): void
    {
        $this->assertEqualsWithDelta(log1p(300), ScoreScale::SCALES[F::FEATURE_DESC_WORDS][1], 1e-9);
        $this->assertEqualsWithDelta(log1p(20), ScoreScale::SCALES[F::FEATURE_REVIEWS][1], 1e-9);
        $this->assertEqualsWithDelta(log1p(200), ScoreScale::SCALES[F::FEATURE_BOT_MS][0], 1e-9);
        $this->assertEqualsWithDelta(log1p(3000), ScoreScale::SCALES[F::FEATURE_BOT_MS][1], 1e-9);
        $this->assertEqualsWithDelta(log1p(365), ScoreScale::SCALES[F::FEATURE_DAYS_SINCE_UPDATE][1], 1e-9);
        $this->assertEqualsWithDelta(log(4), ScoreScale::ASSUMED_EFFECT, 1e-15);
    }

    public function testGoodness(): void
    {
        $this->assertEqualsWithDelta(0.5, ScoreScale::goodness(F::FEATURE_SD_COMPLETE, 0.5), 1e-12);
        $this->assertSame(1.0, ScoreScale::goodness(F::FEATURE_DESC_WORDS, log1p(900)));
        $this->assertSame(0.0, ScoreScale::goodness(F::FEATURE_DESC_WORDS, -1.0));
        $this->assertEqualsWithDelta(0.75, ScoreScale::goodness(F::FEATURE_URL_DEPTH, 2.0), 1e-12);
        $this->assertSame(1.0, ScoreScale::goodness(F::FEATURE_BOT_MS, log1p(100)));
        $this->assertSame(0.0, ScoreScale::goodness(F::FEATURE_NOINDEX, 1.0));
        $this->assertSame(0.0, ScoreScale::goodness('unknown', 1.0));
    }

    public function testScoreByHand(): void
    {
        $weights = [F::FEATURE_SD_COMPLETE => 0.5, F::FEATURE_IN_STOCK => 0.25, F::FEATURE_URL_DEPTH => 0.25];
        // 0.5 x 0.25 + 0.25 x 1 + 0.25 x 0.75 = 0.5625 -> 56; sd_complete (0.25) is weak
        $result = ScoreScale::score(
            [F::FEATURE_SD_COMPLETE => 0.25, F::FEATURE_IN_STOCK => 1.0, F::FEATURE_URL_DEPTH => 2.0],
            $weights
        );
        $this->assertSame(['score' => 56, 'missing' => [F::FEATURE_SD_COMPLETE]], $result);

        // A feature the product lacks is left out and the rest renormalised: (0.5 x 0.25) / 0.75 = 0.1667
        $this->assertSame(
            ['score' => 17, 'missing' => [F::FEATURE_SD_COMPLETE, F::FEATURE_URL_DEPTH]],
            ScoreScale::score([F::FEATURE_SD_COMPLETE => 0.25, F::FEATURE_URL_DEPTH => 5.0], $weights)
        );
        $this->assertSame(['score' => 0, 'missing' => []], ScoreScale::score([], $weights));
    }

    public function testWeakFeaturesAreOrderedByWeightThenFeatureOrder(): void
    {
        $weights = ScoreScale::defaultWeights(F::FEATURES);
        $result = ScoreScale::score(array_fill_keys(
            [F::FEATURE_DESC_WORDS, F::FEATURE_SD_COMPLETE, F::FEATURE_IN_LLMS, F::FEATURE_IMAGE_ALT],
            0.0
        ), $weights);
        $this->assertSame(
            [F::FEATURE_SD_COMPLETE, F::FEATURE_DESC_WORDS, F::FEATURE_IN_LLMS, F::FEATURE_IMAGE_ALT],
            $result['missing']
        );
    }

    public function testEffectOverTheGoodScale(): void
    {
        // beta 0.3 per sd 0.4 of a 0..1 share: 0.75 per unit
        $this->assertEqualsWithDelta(0.75, ScoreScale::effect(F::FEATURE_SD_COMPLETE, 0.3, 0.4), 1e-12);
        // less is better: url depth 1..5, beta -0.2 per sd 1 -> good end gains 0.8
        $this->assertEqualsWithDelta(0.8, ScoreScale::effect(F::FEATURE_URL_DEPTH, -0.2, 1.0), 1e-12);
        $this->assertSame(0.0, ScoreScale::effect(F::FEATURE_URL_DEPTH, -0.2, 0.0));
    }

    public function testTargetWeightsReplaceOnlyStrongFeatures(): void
    {
        $codes = [F::FEATURE_SD_COMPLETE, F::FEATURE_IN_STOCK, F::FEATURE_DESC_WORDS];
        // sd_complete doubles fetches: e = ln 2 -> raw weight 0.5; in_stock 0.10 and desc_words 0.15 stay
        $target = ScoreScale::targetWeights($codes, [F::FEATURE_SD_COMPLETE => log(2), F::FEATURE_DESC_WORDS => -0.3]);
        $this->assertEqualsWithDelta(0.5 / 0.6, $target[F::FEATURE_SD_COMPLETE], 1e-12);
        $this->assertEqualsWithDelta(0.1 / 0.6, $target[F::FEATURE_IN_STOCK], 1e-12);
        $this->assertSame(0.0, $target[F::FEATURE_DESC_WORDS], 'effects against the good direction get no weight');

        $this->assertEquals(ScoreScale::defaultWeights($codes), ScoreScale::targetWeights($codes, []));
        $this->assertEquals(
            ScoreScale::defaultWeights([F::FEATURE_SD_COMPLETE]),
            ScoreScale::targetWeights([F::FEATURE_SD_COMPLETE], [F::FEATURE_SD_COMPLETE => -1.0]),
            'all zero falls back to the built-in weights'
        );
    }

    public function testCapStepNeverMovesAWeightMoreThanTheCapAndKeepsTheSum(): void
    {
        $previous = ['a' => 0.2, 'b' => 0.3, 'c' => 0.5];
        $target = ['a' => 0.6, 'b' => 0.3, 'c' => 0.1];
        $next = ScoreScale::capStep($previous, $target, 0.05);
        $this->assertEqualsWithDelta(['a' => 0.25, 'b' => 0.3, 'c' => 0.45], $next, 1e-12);

        // Unbalanced clamps: gains +0.05 +0.05, loss -0.05 -> gains scaled to +0.025 each
        $next = ScoreScale::capStep(['a' => 0.2, 'b' => 0.2, 'c' => 0.6], ['a' => 0.4, 'b' => 0.4, 'c' => 0.2], 0.05);
        $this->assertEqualsWithDelta(['a' => 0.225, 'b' => 0.225, 'c' => 0.55], $next, 1e-12);

        // Small steps reach the target exactly
        $this->assertEqualsWithDelta($target, ScoreScale::capStep(['a' => 0.58, 'b' => 0.31, 'c' => 0.11], $target, 0.05), 1e-12);

        // New feature starts at 0 (+0.05), a dropped one heads to 0; losses -0.05 -0.05 scaled to match the gain
        $next = ScoreScale::capStep(['a' => 0.9, 'old' => 0.1], ['a' => 0.5, 'new' => 0.5], 0.05);
        $this->assertEqualsWithDelta(['a' => 0.875, 'new' => 0.05, 'old' => 0.075], $next, 1e-12);
        $this->assertEqualsWithDelta(1.0, array_sum($next), 1e-12);
    }

    public function testCapStepPropertiesOverManyRandomCases(): void
    {
        $prng = new Prng(5, 'cap_step');
        for ($case = 0; $case < 200; $case++) {
            $previous = ScoreScale::normalise(
                ['a' => $prng->int(0, 100), 'b' => $prng->int(0, 100), 'c' => $prng->int(1, 100)]
            );
            $target = ScoreScale::normalise(
                ['a' => $prng->int(0, 100), 'b' => $prng->int(0, 100), 'c' => $prng->int(1, 100)]
            );
            $cap = $prng->int(1, 50) / 100;
            $next = ScoreScale::capStep($previous, $target, $cap);
            $this->assertEqualsWithDelta(1.0, array_sum($next), 1e-9);
            foreach ($next as $code => $weight) {
                $this->assertLessThanOrEqual($cap + 1e-12, abs($weight - $previous[$code]));
                $this->assertGreaterThanOrEqual(0.0, $weight);
            }
        }
    }

    public function testNormalise(): void
    {
        $this->assertEqualsWithDelta(['a' => 0.25, 'b' => 0.75, 'c' => 0.0], ScoreScale::normalise(['a' => 1, 'b' => 3, 'c' => -2]), 1e-12);
        $this->assertSame([], ScoreScale::normalise(['a' => 0.0]));
    }
}
