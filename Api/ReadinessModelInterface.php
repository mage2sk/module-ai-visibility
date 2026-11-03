<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Api;

/**
 * AI readiness score per product with learned weights, model code "readiness".
 *
 * learn() fits the ridge regression, updates the weights (strong features only, at most
 * readiness/max_weekly_change per run) and rewrites panth_aiv_product_score for the store view.
 */
interface ReadinessModelInterface extends LearnerInterface
{
    public const TABLE = 'panth_aiv_product_score';

    /**
     * Scores computed now with the current weights (learned when active, else built-in)
     *
     * @param int $storeId
     * @param int[] $productIds
     * @return array<int, array{score: int, missing: string[]}> product_id => score 0-100 and weak feature codes
     */
    public function score(int $storeId, array $productIds): array;

    /**
     * "What matters on your store": strong features, most important first
     *
     * Empty while learning or when no feature is strong.
     *
     * @param int $storeId
     * @return array<int, array{feature: string, beta: float, low: float, high: float, text: string}>
     */
    public function whatMatters(int $storeId): array;

    /**
     * Lowest stored scores of a store view (real rows), lowest first
     *
     * @param int $storeId
     * @param int $limit 1-1000
     * @param int $offset
     * @return array<int, array{product_id: int, score: int, missing: string[], features: array, computed_at: string}>
     */
    public function lowest(int $storeId, int $limit, int $offset = 0): array;
}
