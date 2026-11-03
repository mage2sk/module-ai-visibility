<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Panth\AiVisibility\Api\LearnerInterface;

/**
 * Fits the hidden traffic model from loaded event streams (pure, no I/O).
 *
 * 1. Lag model on the confirmed visits of the period (LagModel): window L and capture share; fewer matched
 *    visits than the minimum = learning.
 * 2. Excess of sampled direct landings inside the merged windows of every linked live bot (ExcessEstimator),
 *    with the 95% range of the whole period and of every run of consecutive days (sub_ranges).
 * 3. Per source: the same estimator on that source's bots' windows only; the store total is split over the
 *    sources in proportion to their positive point estimates (overlapping windows of two sources would
 *    otherwise count a landing twice).
 */
class HiddenTrafficModel
{
    /**
     * @param LagModel $lagModel
     * @param ExcessEstimator $excessEstimator
     */
    public function __construct(
        private readonly LagModel $lagModel,
        private readonly ExcessEstimator $excessEstimator
    ) {
    }

    /**
     * Fit the model of one store view and period
     *
     * @param array $visits Confirmed visits [time, path hash, source]
     *        of sources that have linked live bots
     * @param array $fetches path hash => source => live fetch times (from the
     *        period start minus LagModel::MAX_LOOKBACK)
     * @param array $landings path hash => sampled direct landing times
     * @param array $cells Sampled landings of the whole store per hour cell (day x 24 + hour)
     * @param int $from Period start (UTC midnight)
     * @param int $days
     * @param float $sampleRate 0-1
     * @param int $minMatched
     * @param int $seed
     * @param float|null $deadline microtime(true) limit of the fit (RuntimeException when used up)
     * @return array{status: string, matched: int, needed: int, window: int, capture: float, p90: float|null,
     *               estimate: array|null, sources: array<string, float>}
     */
    public function fit(
        array $visits,
        array $fetches,
        array $landings,
        array $cells,
        int $from,
        int $days,
        float $sampleRate,
        int $minMatched,
        int $seed,
        ?float $deadline = null
    ): array {
        $lag = $this->lagModel->window($this->lagModel->lags($visits, $fetches));
        $result = [
            'status' => LearnerInterface::STATUS_LEARNING,
            'matched' => $lag['matched'],
            'needed' => max(0, $minMatched - $lag['matched']),
            'window' => $lag['window'],
            'capture' => $lag['capture'],
            'p90' => $lag['p90'],
            'estimate' => null,
            'sources' => [],
        ];
        if ($lag['matched'] < $minMatched || $sampleRate <= 0.0) {
            return $result;
        }
        $weights = ExcessEstimator::hourWeights($cells, $days);
        $confirmed = [];
        foreach ($visits as [$at, $pathHash]) {
            $confirmed[$pathHash][] = (int)$at;
        }
        $all = [];
        $bySource = [];
        foreach ($fetches as $pathHash => $sources) {
            foreach ($sources as $source => $times) {
                foreach ($times as $time) {
                    $all[$pathHash][] = (int)$time;
                }
                $bySource[(string)$source][$pathHash] = $times;
            }
        }
        $estimate = $this->excessEstimator->estimate(
            $all,
            $landings,
            $confirmed,
            $from,
            $days,
            $lag['window'],
            $lag['capture'],
            $sampleRate,
            $weights,
            $seed,
            ExcessEstimator::RESAMPLES,
            $deadline
        );
        $points = [];
        foreach ($bySource as $source => $sourceFetches) {
            $points[$source] = max(0.0, $this->excessEstimator->pointEstimate(
                $sourceFetches,
                $landings,
                $confirmed,
                $from,
                $days,
                $lag['window'],
                $lag['capture'],
                $sampleRate,
                $weights
            ));
        }
        ksort($points);
        $sum = array_sum($points);
        foreach ($points as $source => $point) {
            $result['sources'][$source] = $sum > 0.0 ? $estimate['estimated'] * $point / $sum : 0.0;
        }
        $result['status'] = LearnerInterface::STATUS_ACTIVE;
        $result['needed'] = 0;
        $result['estimate'] = $estimate;
        return $result;
    }
}
