<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Readiness;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Api\ProductFeatureExtractorInterface as F;
use Panth\AiVisibility\Api\ReadinessModelInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\Source\Category;
use Panth\AiVisibility\Service\Learning\ModelStore;
use Panth\AiVisibility\Service\Rollup;
use Psr\Log\LoggerInterface;

/**
 * AI readiness score per product with weights learned from this store's own AI fetches.
 *
 * learn() per store view: features of the first MAX_PRODUCTS enabled, visible products (chunks of
 * CatalogScope::CHUNK, stopped by TIME_BUDGET seconds), target y = log1p(AI search + live fetches of the
 * product page in the last TARGET_DAYS complete UTC days, panth_aiv_entity_daily). Below
 * readiness/min_products products or readiness/min_visible fetched products the model is "learning" and the
 * built-in weights apply. Otherwise RidgeRegression (Huber fit, CV lambda, 200-resample bootstrap) and FeatureStrength
 * decide the strong features; ScoreScale turns them into target weights and moves every weight at most
 * readiness/max_weekly_change from the active version's weights. The result is saved as a new active
 * version (rollback restores the previous weights) and panth_aiv_product_score is rewritten.
 * A feature missing from a product's row (bot_ms without timed hits) is imputed with the median for the fit
 * and left out of that product's score. Dry runs write nothing; simulated runs read and write only
 * is_simulated = 1 rows (target and model), catalogue features are always real.
 */
class ReadinessModel implements ReadinessModelInterface
{
    public const MAX_PRODUCTS = 20000;
    public const TIME_BUDGET = 300;
    public const TARGET_DAYS = 90;
    public const TARGET_CATEGORIES = [Category::SEARCH, Category::LIVE];
    public const SCORE_LIMIT = 5000;

    /**
     * @param Config $config
     * @param ModelStoreInterface $models
     * @param F $extractor
     * @param CatalogScope $catalog
     * @param RidgeRegression $regression
     * @param FeatureStrength $strength
     * @param WhatMatters $whatMatters
     * @param ScoreStore $scores
     * @param ResourceConnection $resource
     * @param StoreManagerInterface $storeManager
     * @param DateTime $dateTime
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly ModelStoreInterface $models,
        private readonly F $extractor,
        private readonly CatalogScope $catalog,
        private readonly RidgeRegression $regression,
        private readonly FeatureStrength $strength,
        private readonly WhatMatters $whatMatters,
        private readonly ScoreStore $scores,
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $storeManager,
        private readonly DateTime $dateTime,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritdoc
     */
    public function learn(?int $storeId = null, bool $dryRun = false, bool $simulated = false): array
    {
        $result = [];
        foreach ($this->storeIds($storeId) as $id) {
            try {
                $result[$id] = $this->learnStore($id, $dryRun, $simulated);
            } catch (\Throwable $e) {
                $this->logger->error('Panth AI Visibility: readiness learning failed', [
                    'store_id' => $id,
                    'exception' => $e->getMessage(),
                ]);
                $result[$id] = self::summary($id, self::STATUS_SKIPPED, null, 0, 0, (string)__(
                    'Skipped - the readiness model could not be trained (see the log).'
                ));
            }
        }
        return $result;
    }

    /**
     * @inheritdoc
     */
    public function score(int $storeId, array $productIds): array
    {
        try {
            $weights = $this->currentWeights($storeId, false);
            $result = [];
            $ids = array_slice(array_values($productIds), 0, self::SCORE_LIMIT);
            foreach (array_chunk($ids, CatalogScope::CHUNK) as $chunk) {
                foreach ($this->extractor->features($storeId, $chunk) as $id => $features) {
                    $result[$id] = ScoreScale::score($features, $weights);
                }
            }
            return $result;
        } catch (\Throwable $e) {
            $this->logger->error('Panth AI Visibility: readiness scoring failed', ['exception' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * @inheritdoc
     */
    public function whatMatters(int $storeId): array
    {
        try {
            $active = $this->models->active(ModelStoreInterface::MODEL_READINESS, $storeId, false);
            return $active === null ? [] : $this->whatMatters->describe((array)($active['params'] ?? []));
        } catch (\Throwable $e) {
            $this->logger->error('Panth AI Visibility: what matters failed', ['exception' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * @inheritdoc
     */
    public function lowest(int $storeId, int $limit, int $offset = 0): array
    {
        try {
            return $this->scores->lowest($storeId, max(1, min(ScoreStore::MAX_LIMIT, $limit)), max(0, $offset));
        } catch (\Throwable $e) {
            $this->logger->error('Panth AI Visibility: readiness list failed', ['exception' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Rewrite the stored scores of a store view with the weights now in use, without learning
     *
     * Called right after a Reset or Rollback: the active version's weights (after a reset: the built-in
     * ones) score every eligible product again, so the AI Readiness page and the CSV match what the
     * Learning status says at once. The 7-day hold after a Reset or Rollback only stops re-learning; scoring
     * is not learning. Real data only. Never throws.
     *
     * @param int $storeId
     * @return array{store_id: int, products: int, version: int, message: string}
     */
    public function rescore(int $storeId): array
    {
        $result = ['store_id' => $storeId, 'products' => 0, 'version' => 0, 'message' => ''];
        try {
            $codes = $this->extractor->featureCodes();
            if ($codes === []) {
                $result['message'] = (string)__('Skipped - no readiness feature is available.');
                return $result;
            }
            $started = microtime(true);
            $features = [];
            $ids = $this->catalog->eligibleIds($storeId, self::MAX_PRODUCTS);
            foreach (array_chunk($ids, CatalogScope::CHUNK) as $chunk) {
                $features += $this->extractor->features($storeId, $chunk);
                if (microtime(true) - $started > self::TIME_BUDGET) {
                    $result['message'] = (string)__(
                        'Skipped - reading product features took longer than %1 seconds (%2 products read).',
                        self::TIME_BUDGET,
                        count($features)
                    );
                    return $result;
                }
            }
            $active = $this->models->active(ModelStoreInterface::MODEL_READINESS, $storeId, false);
            $version = $active === null ? 0 : (int)($active['version'] ?? 0);
            $this->writeScores(
                $storeId,
                false,
                $features,
                $this->storedWeights($active, $codes),
                $version,
                $this->dateTime->gmtDate('Y-m-d H:i:s')
            );
            $result['products'] = count($features);
            $result['version'] = $version;
            $result['message'] = (string)__('Readiness scores of %1 products were recalculated.', count($features));
        } catch (\Throwable $e) {
            $this->logger->error('Panth AI Visibility: readiness rescoring failed', [
                'store_id' => $storeId,
                'exception' => $e->getMessage(),
            ]);
            $result['message'] = (string)__('Skipped - the readiness scores could not be recalculated (see the log).');
        }
        return $result;
    }

    /**
     * "Learning - needs ..." in plain words: what is missing, products and/or products AI bots fetched
     *
     * @param int $missingProducts
     * @param int $missingFetched
     * @return string
     */
    public static function neededMessage(int $missingProducts, int $missingFetched): string
    {
        $products = $missingProducts === 1
            ? (string)__('1 more enabled, visible product')
            : (string)__('%1 more enabled, visible products', number_format(max(0, $missingProducts)));
        $fetched = $missingFetched === 1
            ? (string)__('1 more product fetched by AI search or live bots')
            : (string)__('%1 more products fetched by AI search or live bots', number_format(max(0, $missingFetched)));
        if ($missingProducts > 0 && $missingFetched > 0) {
            return (string)__('Learning - needs %1 and %2.', $products, $fetched);
        }
        return (string)__('Learning - needs %1.', $missingProducts > 0 ? $products : $fetched);
    }

    /**
     * Train one store view
     *
     * @param int $storeId
     * @param bool $dryRun
     * @param bool $simulated
     * @return array Summary
     */
    private function learnStore(int $storeId, bool $dryRun, bool $simulated): array
    {
        $held = $dryRun ? null : ModelStore::holdEnd(
            $this->models->list(
                ModelStoreInterface::MODEL_READINESS,
                $storeId,
                $simulated,
                ModelStoreInterface::KEEP_VERSIONS + 1
            ),
            gmdate('Y-m-d H:i:s')
        );
        if ($held !== null) {
            return self::summary($storeId, self::STATUS_SKIPPED, null, 0, 0, (string)__('Kept as set by the reset or rollback until %1 UTC; the nightly run learns again after that.', $held));
        }
        if (!$this->config->readinessEnabled()) {
            return self::summary($storeId, self::STATUS_SKIPPED, null, 0, 0, (string)__(
                'Skipped - AI readiness is switched off.'
            ));
        }
        $codes = $this->extractor->featureCodes();
        if ($codes === []) {
            return self::summary($storeId, self::STATUS_SKIPPED, null, 0, 0, (string)__(
                'Skipped - no readiness feature is available.'
            ));
        }
        $started = microtime(true);
        $ids = $this->catalog->eligibleIds($storeId, self::MAX_PRODUCTS + 1);
        $truncated = count($ids) > self::MAX_PRODUCTS;
        $features = [];
        foreach (array_chunk(array_slice($ids, 0, self::MAX_PRODUCTS), CatalogScope::CHUNK) as $chunk) {
            $features += $this->extractor->features($storeId, $chunk, $simulated);
            if (microtime(true) - $started > self::TIME_BUDGET) {
                return self::summary($storeId, self::STATUS_SKIPPED, null, count($features), 0, (string)__(
                    'Skipped - reading product features took longer than %1 seconds (%2 products read).',
                    self::TIME_BUDGET,
                    count($features)
                ));
            }
        }
        $fetches = $this->fetches($storeId, array_keys($features), $simulated);
        $n = count($features);
        $visible = count(array_filter($fetches, static fn (int $hits): bool => $hits > 0));
        $details = ['products' => $n, 'fetched_products' => $visible, 'truncated' => $truncated];
        $computedAt = $this->dateTime->gmtDate('Y-m-d H:i:s');

        $missingProducts = max(0, $this->config->readinessMinProducts() - $n);
        $missingVisible = max(0, $this->config->readinessMinVisible() - $visible);
        if ($missingProducts > 0 || $missingVisible > 0) {
            $weights = ScoreScale::defaultWeights($codes);
            $needed = max($missingProducts, $missingVisible);
            $message = self::neededMessage($missingProducts, $missingVisible);
            $version = null;
            if (!$dryRun) {
                $version = $this->models->save(
                    ModelStoreInterface::MODEL_READINESS,
                    $storeId,
                    ModelStoreInterface::STATUS_LEARNING,
                    ['weights' => $weights],
                    $details + ['needed_products' => $missingProducts, 'needed_fetched' => $missingVisible],
                    $n,
                    $needed,
                    $simulated
                );
                $this->writeScores($storeId, $simulated, $features, $weights, 0, $computedAt);
            }
            return self::summary($storeId, self::STATUS_LEARNING, $version, $n, $needed, $message, $details);
        }

        $fit = $this->fit($codes, $features, $fetches, $storeId);
        if ($fit === null) {
            return self::summary($storeId, self::STATUS_SKIPPED, null, $n, 0, (string)__(
                'Skipped - the product features do not vary enough to learn from.'
            ), $details);
        }
        $active = $this->models->active(ModelStoreInterface::MODEL_READINESS, $storeId, $simulated);
        $previous = $this->storedWeights($active, $codes);
        $weights = ScoreScale::capStep($previous, $fit['target'], $this->config->readinessMaxWeeklyChange());
        $params = ['weights' => $weights, 'target' => $fit['target']] + $fit['params'];
        $metrics = $details + $fit['metrics'] + ['seconds' => round(microtime(true) - $started, 1)];
        $version = null;
        if (!$dryRun) {
            $version = $this->models->save(
                ModelStoreInterface::MODEL_READINESS,
                $storeId,
                ModelStoreInterface::STATUS_ACTIVE,
                $params,
                $metrics,
                $n,
                0,
                $simulated
            );
            $this->writeScores($storeId, $simulated, $features, $weights, $version, $computedAt);
        }
        $strong = count($params['strong']);
        if ($strong === 0) {
            $message = __('Active - %1 products; no feature clearly matters yet, so the built-in weights apply.', $n);
        } elseif ($strong === 1) {
            $message = __('Active - %1 products, 1 feature clearly matters.', $n);
        } else {
            $message = __('Active - %1 products, %2 features clearly matter.', $n, $strong);
        }
        return self::summary(
            $storeId,
            self::STATUS_ACTIVE,
            $version,
            $n,
            0,
            (string)$message,
            $details + [
                'strong' => $params['strong'],
                'features' => self::featureRows($params['features']),
                'weights' => $weights,
                'lambda' => $params['lambda'],
            ]
        );
    }

    /**
     * Regression, strong features and target weights
     *
     * @param string[] $codes Available features
     * @param array<int, array<string, float>> $features
     * @param array<int, int> $fetches
     * @param int $storeId Seed of the folds and resamples
     * @return array{target: array, params: array, metrics: array}|null
     */
    private function fit(array $codes, array $features, array $fetches, int $storeId): ?array
    {
        // Median imputation for values missing from a row; a feature no product has is left out
        $columns = [];
        $medians = [];
        foreach ($codes as $code) {
            $values = array_column($features, $code);
            if ($values === []) {
                continue;
            }
            $columns[] = $code;
            $medians[$code] = self::median($values);
        }
        if ($columns === []) {
            return null;
        }
        $x = [];
        $y = [];
        foreach ($features as $id => $row) {
            $line = [];
            foreach ($columns as $code) {
                $line[] = (float)($row[$code] ?? $medians[$code]);
            }
            $x[] = $line;
            $y[] = log1p((float)($fetches[$id] ?? 0));
        }
        $analysis = $this->regression->analyse($x, $y, $storeId);
        if ($analysis === null) {
            return null;
        }
        $classified = $this->strength->classify($analysis, $columns);
        $ranked = FeatureStrength::ranked($classified);
        $perFeature = [];
        $effects = [];
        foreach ($columns as $column => $code) {
            if (!isset($classified[$code])) {
                continue;
            }
            $sd = (float)$analysis['sds'][$column];
            $betaCv = (float)$analysis['beta_cv'][$column];
            $perFeature[$code] = [
                'beta' => round($classified[$code]['beta'], 6),
                'low' => round($classified[$code]['low'], 6),
                'high' => round($classified[$code]['high'], 6),
                'se' => round($classified[$code]['se'], 6),
                'se_sandwich' => round($classified[$code]['se_sandwich'], 6),
                'support' => $classified[$code]['support'],
                'judgeable' => $classified[$code]['judgeable'],
                'beta_cv' => round($betaCv, 6),
                'mean' => round((float)$analysis['means'][$column], 6),
                'sd' => round($sd, 6),
                'effect' => round(ScoreScale::effect($code, $classified[$code]['beta'], $sd), 6),
                'strong' => $classified[$code]['strong'],
            ];
            if ($classified[$code]['strong']) {
                // Weights follow the shrunk (cross-validated) coefficient: smaller and steadier
                $effects[$code] = ScoreScale::effect($code, $betaCv, $sd);
            }
        }
        $cvMse = min($analysis['cv_mse']);
        $nullMse = (float)$analysis['null_mse'];
        return [
            'target' => ScoreScale::targetWeights($codes, $effects),
            'params' => [
                'strong' => $ranked,
                'unjudged' => FeatureStrength::unjudged($classified),
                'min_support' => FeatureStrength::minSupport((int)$analysis['n']),
                'features' => $perFeature,
                'lambda' => $analysis['lambda'],
                'inference_lambda' => $analysis['inference_lambda'],
                'intercept' => round((float)$analysis['intercept'], 6),
                'z' => round(FeatureStrength::criticalValue(count($perFeature), (int)$analysis['n'] - count($perFeature) - 1), 4),
                'level' => RidgeRegression::LEVEL,
                'family_alpha' => FeatureStrength::FAMILY_ALPHA,
                'estimator' => 'huber',
                'huber_scale' => round((float)$analysis['scale'], 6),
            ],
            'metrics' => [
                'cv_mse' => round($cvMse, 6),
                'null_mse' => round($nullMse, 6),
                'cv_r2' => $nullMse > 0.0 ? round(1.0 - $cvMse / $nullMse, 4) : 0.0,
                'lambda' => $analysis['lambda'],
                'resamples' => $analysis['resamples'],
                'downweighted' => $analysis['downweighted'],
                'imputed' => array_values(array_filter(
                    $columns,
                    static fn (string $code): bool => count(array_column($features, $code)) < count($features)
                )),
            ],
        ];
    }

    /**
     * AI search + live fetches per product page over the last TARGET_DAYS complete UTC days
     *
     * @param int $storeId
     * @param int[] $ids
     * @param bool $simulated
     * @return array<int, int> Products without fetches are left out
     */
    private function fetches(int $storeId, array $ids, bool $simulated): array
    {
        $connection = $this->resource->getConnection();
        $table = $connection->quoteIdentifier($this->resource->getTableName(Rollup::ENTITY_DAILY_TABLE));
        $today = $this->dateTime->gmtDate('Y-m-d');
        $from = gmdate('Y-m-d', (int)strtotime($today . ' UTC') - self::TARGET_DAYS * 86400);
        $result = [];
        foreach (array_chunk($ids, CatalogScope::CHUNK) as $chunk) {
            $sql = 'SELECT d.entity_id, SUM(d.hits) FROM ' . $table . ' AS d'
                . ' WHERE d.entity_type = ? AND d.store_id = ? AND d.day >= ? AND d.day < ? AND d.is_simulated = ?'
                . ' AND d.category IN (' . CatalogScope::placeholders(count(self::TARGET_CATEGORIES)) . ')'
                . ' AND d.entity_id IN (' . CatalogScope::placeholders(count($chunk)) . ')'
                . ' GROUP BY d.entity_id';
            $bind = array_merge(
                [Rollup::TYPE_PRODUCT, $storeId, $from, $today, $simulated ? 1 : 0],
                self::TARGET_CATEGORIES,
                $chunk
            );
            foreach ($connection->fetchPairs($sql, $bind) as $id => $hits) {
                $result[(int)$id] = (int)$hits;
            }
        }
        return $result;
    }

    /**
     * Score every product and rewrite the store view's stored scores
     *
     * @param int $storeId
     * @param bool $simulated
     * @param array<int, array<string, float>> $features
     * @param array<string, float> $weights
     * @param int $version
     * @param string $computedAt
     * @return void
     */
    private function writeScores(
        int $storeId,
        bool $simulated,
        array $features,
        array $weights,
        int $version,
        string $computedAt
    ): void {
        $rows = [];
        foreach ($features as $id => $row) {
            $rows[$id] = ScoreScale::score($row, $weights) + ['features' => $row];
        }
        $this->scores->replace($storeId, $simulated, $rows, $version, $computedAt);
    }

    /**
     * Weights in use: the active version's, else the built-in ones
     *
     * @param int $storeId
     * @param bool $simulated
     * @return array<string, float>
     */
    private function currentWeights(int $storeId, bool $simulated): array
    {
        $codes = $this->extractor->featureCodes();
        return $this->storedWeights(
            $this->models->active(ModelStoreInterface::MODEL_READINESS, $storeId, $simulated),
            $codes
        );
    }

    /**
     * Normalised weights of a stored version restricted to the available features (built-in without one)
     *
     * @param array|null $model
     * @param string[] $codes
     * @return array<string, float>
     */
    private function storedWeights(?array $model, array $codes): array
    {
        $stored = (array)($model['params']['weights'] ?? []);
        $weights = [];
        foreach ($codes as $code) {
            if (isset($stored[$code]) && is_numeric($stored[$code])) {
                $weights[$code] = (float)$stored[$code];
            }
        }
        $weights = ScoreScale::normalise($weights);
        return $weights === [] ? ScoreScale::defaultWeights($codes) : $weights;
    }

    /**
     * Store views to train: the given one, or every active store view
     *
     * @param int|null $storeId
     * @return int[]
     */
    private function storeIds(?int $storeId): array
    {
        if ($storeId !== null) {
            return [$storeId];
        }
        $ids = [];
        foreach ($this->storeManager->getStores(false) as $store) {
            if ((int)$store->getId() > 0 && (bool)$store->getIsActive()) {
                $ids[] = (int)$store->getId();
            }
        }
        sort($ids);
        return $ids;
    }

    /**
     * Every analysed feature as a list row for CLI output and the gate harness
     *
     * @param array $features Per-feature params (code => beta, low, high, strong, ...)
     * @return array<int, array{feature: string, beta: float, low: float, high: float, strong: bool}>
     */
    public static function featureRows(array $features): array
    {
        $rows = [];
        foreach ($features as $code => $feature) {
            $rows[] = [
                'feature' => (string)$code,
                'beta' => (float)($feature['beta'] ?? 0.0),
                'low' => (float)($feature['low'] ?? 0.0),
                'high' => (float)($feature['high'] ?? 0.0),
                'strong' => !empty($feature['strong']),
            ];
        }
        return $rows;
    }

    /**
     * Median of a non-empty list
     *
     * @param float[] $values
     * @return float
     */
    public static function median(array $values): float
    {
        sort($values, SORT_NUMERIC);
        $n = count($values);
        if ($n === 0) {
            return 0.0;
        }
        $mid = intdiv($n, 2);
        return $n % 2 === 1 ? (float)$values[$mid] : ((float)$values[$mid - 1] + (float)$values[$mid]) / 2.0;
    }

    /**
     * Learner summary row
     *
     * @param int $storeId
     * @param string $status
     * @param int|null $version
     * @param int $dataPoints
     * @param int $needed
     * @param string $message
     * @param array $details
     * @return array
     */
    private static function summary(
        int $storeId,
        string $status,
        ?int $version,
        int $dataPoints,
        int $needed,
        string $message,
        array $details = []
    ): array {
        return [
            'store_id' => $storeId,
            'status' => $status,
            'version' => $version,
            'data_points' => $dataPoints,
            'needed' => $needed,
            'message' => $message,
            'details' => $details,
        ];
    }
}
