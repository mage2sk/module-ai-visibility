<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Api;

/**
 * Effectiveness of each recommendation rule on a store view, from impact verdicts; model code "effectiveness".
 *
 * p = (helped + 2) / (helped + no_effect + worse + 4), multiplier = clamp(2p, 0.5, 1.5), 1.0 without verdicts.
 * "insufficient" verdicts are ignored. learn() recomputes and stores the multipliers.
 */
interface EffectivenessInterface extends LearnerInterface
{
    public const MIN_MULTIPLIER = 0.5;
    public const MAX_MULTIPLIER = 1.5;

    /**
     * Ranking multiplier 0.5-1.5 for a rule on a store view (1.0 without verdicts or when the setting is off)
     *
     * @param string $ruleCode
     * @param int $storeId
     * @return float
     */
    public function multiplier(string $ruleCode, int $storeId): float;

    /**
     * Verdict counts behind the multiplier
     *
     * @param string $ruleCode
     * @param int $storeId
     * @return array{helped: int, no_effect: int, worse: int, verified: int, multiplier: float}
     */
    public function stats(string $ruleCode, int $storeId): array;
}
