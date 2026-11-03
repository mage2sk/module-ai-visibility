<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Readiness;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Api\ProductFeatureExtractorInterface as F;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Readiness\CatalogScope;
use Panth\AiVisibility\Service\Readiness\FeatureStrength;
use Panth\AiVisibility\Service\Readiness\ReadinessModel;
use Panth\AiVisibility\Service\Readiness\RidgeRegression;
use Panth\AiVisibility\Service\Readiness\ScoreScale;
use Panth\AiVisibility\Service\Readiness\ScoreStore;
use Panth\AiVisibility\Service\Readiness\WhatMatters;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Readiness learning flow over a synthetic catalogue (the gate's generator): learning threshold, active
 * model with capped weights, dry runs, versions, scoring and the "what matters" panel.
 */
class ReadinessModelTest extends TestCase
{
    /**
     * @var array<int, array<string, float>>
     */
    private array $features = [];

    /**
     * @var array<int, int>
     */
    private array $fetches = [];

    /**
     * @var array<int, array>
     */
    private array $saved = [];

    private ?array $active = null;

    /**
     * @var array<int, array>
     */
    private array $written = [];

    /**
     * @var array<int, string>
     */
    private array $errors = [];

    private bool $enabled = true;

    private ?\Throwable $extractorFailure = null;

    /**
     * @var array<int, array>
     */
    private array $fetchBinds = [];

    protected function setUp(): void
    {
        $this->features = [];
        $this->fetches = [];
        $this->saved = [];
        $this->active = null;
        $this->written = [];
        $this->errors = [];
        $this->enabled = true;
        $this->extractorFailure = null;
        $this->fetchBinds = [];
    }

    public function testTooFewProductsMeansLearningWithBuiltInWeights(): void
    {
        $this->catalogue(1, 2.0, 100);

        $summary = $this->model()->learn(1)[1];

        $this->assertSame('learning', $summary['status']);
        $this->assertSame(100, $summary['data_points']);
        $this->assertSame(100, $summary['needed']);
        $this->assertSame('Learning - needs 100 more enabled, visible products.', $summary['message']);
        $this->assertSame(7, $summary['version']);
        $this->assertCount(1, $this->saved);
        $this->assertSame('learning', $this->saved[0]['status']);
        $this->assertSame(ScoreScale::defaultWeights(F::FEATURES), $this->saved[0]['params']['weights']);
        $this->assertCount(1, $this->written);
        $this->assertSame(0, $this->written[0]['version'], 'scores carry version 0 (built-in weights)');
        $this->assertCount(100, $this->written[0]['rows']);
    }

    public function testTooFewFetchedProductsMeansLearning(): void
    {
        $this->catalogue(1, 2.0, 400);
        $this->fetches = array_slice($this->fetches, 0, 10, true);

        $summary = $this->model()->learn(1)[1];

        $this->assertSame('learning', $summary['status']);
        $this->assertSame(20, $summary['needed']);
        $this->assertSame('Learning - needs 20 more products fetched by AI search or live bots.', $summary['message']);
    }

    public function testPlantedEffectActivatesAModelWithCappedWeights(): void
    {
        $this->catalogue(1, 2.0, 400);

        $summary = $this->model()->learn(1)[1];

        $this->assertSame('active', $summary['status'], $summary['message']);
        $this->assertSame(F::FEATURE_SD_COMPLETE, $summary['details']['strong'][0]);
        $rows = array_column($summary['details']['features'], null, 'feature');
        $this->assertSame(F::FEATURES, array_keys($rows), 'every analysed feature, not only strong ones');
        $this->assertTrue($rows[F::FEATURE_SD_COMPLETE]['strong']);
        $this->assertSame(['feature', 'beta', 'low', 'high', 'strong'], array_keys($rows[F::FEATURE_IN_STOCK]));
        $this->assertCount(1, $this->saved);
        $saved = $this->saved[0];
        $this->assertSame('active', $saved['status']);
        $this->assertSame(400, $saved['data_points']);
        $this->assertSame(0, $saved['needed']);
        $defaults = ScoreScale::defaultWeights(F::FEATURES);
        $weights = $saved['params']['weights'];
        $this->assertEqualsWithDelta(1.0, array_sum($weights), 1e-9);
        foreach ($weights as $code => $weight) {
            $this->assertLessThanOrEqual(0.05 + 1e-9, abs($weight - $defaults[$code]), $code);
        }
        $this->assertGreaterThan($defaults[F::FEATURE_SD_COMPLETE] + 0.03, $weights[F::FEATURE_SD_COMPLETE], 'moved up');
        $target = $saved['params']['target'];
        $this->assertGreaterThan($weights[F::FEATURE_SD_COMPLETE] - 1e-9, $target[F::FEATURE_SD_COMPLETE]);
        $this->assertTrue($saved['params']['features'][F::FEATURE_SD_COMPLETE]['strong']);
        $this->assertGreaterThan(0.0, $saved['params']['features'][F::FEATURE_SD_COMPLETE]['low']);
        $this->assertArrayHasKey('cv_r2', $saved['metrics']);
        $this->assertSame(RidgeRegression::RESAMPLES, $saved['metrics']['resamples']);
        $this->assertSame([F::FEATURE_BOT_MS], $saved['metrics']['imputed']);

        $this->assertCount(1, $this->written);
        $this->assertSame(7, $this->written[0]['version']);
        $this->assertCount(400, $this->written[0]['rows']);
        $this->assertArrayHasKey('features', $this->written[0]['rows'][1]);
        $this->assertSame([1, 0], [$this->fetchBinds[0][1], $this->fetchBinds[0][4]], 'store 1, real rows');
        $this->assertSame(['2026-08-04', '2026-11-02'], [$this->fetchBinds[0][2], $this->fetchBinds[0][3]]);
        $this->assertSame(['search', 'live'], array_slice($this->fetchBinds[0], 5, 2));
    }

    public function testWeightsStartFromTheActiveVersion(): void
    {
        $this->catalogue(1, 2.0, 400);
        $previous = ScoreScale::defaultWeights(F::FEATURES);
        $previous[F::FEATURE_SD_COMPLETE] -= 0.10;
        $previous[F::FEATURE_DESC_WORDS] += 0.10;
        $this->active = ['version' => 6, 'params' => ['weights' => $previous]];

        $this->model()->learn(1);

        $weights = $this->saved[0]['params']['weights'];
        $this->assertEqualsWithDelta($previous[F::FEATURE_SD_COMPLETE] + 0.05, $weights[F::FEATURE_SD_COMPLETE], 1e-9, 'full cap');
        // desc_words is not strong: it heads back to its built-in weight, at most 0.05 per run
        $this->assertLessThanOrEqual(0.05 + 1e-9, abs($weights[F::FEATURE_DESC_WORDS] - $previous[F::FEATURE_DESC_WORDS]));
    }

    public function testNoPlantKeepsTheBuiltInWeights(): void
    {
        $this->catalogue(2, 1.0, 400);

        $summary = $this->model()->learn(1)[1];

        $this->assertSame('active', $summary['status']);
        $this->assertSame([], $summary['details']['strong']);
        $this->assertStringContainsString('no feature clearly matters yet', $summary['message']);
        $this->assertEqualsWithDelta(ScoreScale::defaultWeights(F::FEATURES), $this->saved[0]['params']['weights'], 1e-12);
    }

    public function testDryRunWritesNothingAndSimulatedReadsSimulatedRows(): void
    {
        $this->catalogue(1, 2.0, 400);

        $summary = $this->model()->learn(1, true, true)[1];

        $this->assertSame('active', $summary['status']);
        $this->assertNull($summary['version']);
        $this->assertSame([], $this->saved);
        $this->assertSame([], $this->written);
        $this->assertSame(1, $this->fetchBinds[0][4], 'is_simulated = 1');
    }

    public function testSwitchedOffAndFailuresAreSkippedNotThrown(): void
    {
        $this->catalogue(1, 2.0, 400);
        $this->enabled = false;
        $summary = $this->model()->learn(1)[1];
        $this->assertSame('skipped', $summary['status']);
        $this->assertSame('Skipped - AI readiness is switched off.', $summary['message']);

        $this->enabled = true;
        $this->extractorFailure = new \RuntimeException('database gone');
        $summary = $this->model()->learn(1)[1];
        $this->assertSame('skipped', $summary['status']);
        $this->assertCount(1, $this->errors);
        $this->assertSame([], $this->saved);
        $this->assertSame([], $this->model()->score(1, [1, 2]));
    }

    public function testEveryActiveStoreViewIsTrained(): void
    {
        $this->catalogue(1, 2.0, 50);

        $result = $this->model()->learn();

        $this->assertSame([1, 3], array_keys($result), 'store 2 is inactive, admin store 0 skipped');
    }

    public function testScoreUsesActiveWeightsAndWhatMattersReadsTheActiveModel(): void
    {
        $this->catalogue(1, 2.0, 5);
        $model = $this->model();
        $this->assertSame([], $model->whatMatters(1));

        $expected = ScoreScale::score($this->features[1], ScoreScale::defaultWeights(F::FEATURES));
        $this->assertSame($expected, $model->score(1, [1, 2])[1]);

        $this->active = ['version' => 3, 'params' => [
            'weights' => [F::FEATURE_IN_STOCK => 1.0],
            'strong' => [F::FEATURE_SD_COMPLETE],
            'features' => [F::FEATURE_SD_COMPLETE => ['beta' => 0.2, 'low' => 0.1, 'high' => 0.3, 'sd' => 0.2 / log(2)]],
        ]];
        $scores = $model->score(1, [1, 2, 3]);
        foreach ($scores as $id => $score) {
            $this->assertSame($this->features[$id][F::FEATURE_IN_STOCK] > 0 ? 100 : 0, $score['score']);
        }
        $panel = $model->whatMatters(1);
        $this->assertSame(F::FEATURE_SD_COMPLETE, $panel[0]['feature']);
        $this->assertStringContainsString('about 2x more AI fetches', $panel[0]['text']);
    }

    public function testRescoreAfterResetOrRollbackUsesTheWeightsNowInUseWithoutLearning(): void
    {
        $this->catalogue(1, 2.0, 50);
        $model = $this->model();

        // After a reset there is no active version: built-in weights, version 0
        $result = $model->rescore(1);
        $this->assertSame(['store_id' => 1, 'products' => 50, 'version' => 0], array_slice($result, 0, 3, true));
        $this->assertSame('Readiness scores of 50 products were recalculated.', $result['message']);
        $this->assertSame([], $this->saved, 'scoring is not learning: no model version is written');
        $this->assertFalse($this->written[0]['sim']);
        $this->assertSame(0, $this->written[0]['version']);
        $expected = ScoreScale::score($this->features[1], ScoreScale::defaultWeights(F::FEATURES));
        $this->assertSame($expected['score'], $this->written[0]['rows'][1]['score']);

        // After a rollback the restored version's weights apply at once
        $this->active = ['version' => 5, 'params' => ['weights' => [F::FEATURE_IN_STOCK => 1.0]]];
        $this->assertSame(5, $model->rescore(1)['version']);
        $this->assertSame(5, $this->written[1]['version']);
        foreach ($this->written[1]['rows'] as $id => $row) {
            $this->assertSame($this->features[$id][F::FEATURE_IN_STOCK] > 0 ? 100 : 0, $row['score']);
        }

        $this->extractorFailure = new \RuntimeException('db gone');
        $this->assertStringContainsString('could not be recalculated', $model->rescore(1)['message']);
        $this->assertCount(2, $this->written);
    }

    public function testNeededMessageNamesWhatIsMissing(): void
    {
        $this->assertSame(
            'Learning - needs 3 more enabled, visible products and 30 more products fetched by AI search or live bots.',
            ReadinessModel::neededMessage(3, 30)
        );
        $this->assertSame('Learning - needs 1 more enabled, visible product.', ReadinessModel::neededMessage(1, 0));
        $this->assertSame(
            'Learning - needs 1,200 more products fetched by AI search or live bots.',
            ReadinessModel::neededMessage(0, 1200)
        );
    }

    public function testMedian(): void
    {
        $this->assertSame(2.0, ReadinessModel::median([3.0, 1.0, 2.0]));
        $this->assertSame(2.5, ReadinessModel::median([4.0, 1.0, 2.0, 3.0]));
        $this->assertSame(0.0, ReadinessModel::median([]));
    }

    /**
     * Synthetic catalogue of the gate as features + fetch counts (bot_ms left out of every 4th product)
     *
     * @param int $seed
     * @param float $plant
     * @param int $count
     * @return void
     */
    private function catalogue(int $seed, float $plant, int $count): void
    {
        [$x, $y] = ReadinessGateTest::catalogue($seed, $plant);
        $this->features = [];
        $this->fetches = [];
        foreach (array_slice($x, 0, $count) as $i => $row) {
            $id = $i + 1;
            $features = array_combine(F::FEATURES, $row);
            if ($id % 4 === 0) {
                unset($features[F::FEATURE_BOT_MS]);
            }
            $this->features[$id] = $features;
            $hits = (int)round(expm1($y[$i]));
            if ($hits > 0) {
                $this->fetches[$id] = $hits;
            }
        }
    }

    /**
     * Model wired to in-memory fakes
     *
     * @return ReadinessModel
     */
    private function model(): ReadinessModel
    {
        $config = $this->createStub(Config::class);
        $config->method('readinessEnabled')->willReturnCallback(fn (): bool => $this->enabled);
        $config->method('readinessMinProducts')->willReturn(200);
        $config->method('readinessMinVisible')->willReturn(30);
        $config->method('readinessMaxWeeklyChange')->willReturn(0.05);

        $models = $this->createStub(ModelStoreInterface::class);
        $models->method('active')->willReturnCallback(fn (): ?array => $this->active);
        $models->method('save')->willReturnCallback(
            function (string $code, int $store, string $status, array $params, array $metrics, int $points, int $needed): int {
                $this->saved[] = compact('code', 'store', 'status', 'params', 'metrics') + [
                    'data_points' => $points,
                    'needed' => $needed,
                ];
                return 7;
            }
        );

        $extractor = $this->createStub(F::class);
        $extractor->method('featureCodes')->willReturn(F::FEATURES);
        $extractor->method('features')->willReturnCallback(function (int $store, array $ids): array {
            if ($this->extractorFailure !== null) {
                throw $this->extractorFailure;
            }
            return array_intersect_key($this->features, array_flip($ids));
        });

        $catalog = $this->createStub(CatalogScope::class);
        $catalog->method('eligibleIds')->willReturnCallback(fn (): array => array_keys($this->features));

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('quoteIdentifier')->willReturnArgument(0);
        $connection->method('fetchPairs')->willReturnCallback(function (string $sql, array $bind): array {
            $this->fetchBinds[] = $bind;
            return array_intersect_key($this->fetches, array_flip(array_slice($bind, 7)));
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $scores = $this->createStub(ScoreStore::class);
        $scores->method('replace')->willReturnCallback(
            function (int $store, bool $sim, array $rows, int $version, string $at): int {
                $this->written[] = compact('store', 'sim', 'rows', 'version', 'at');
                return count($rows);
            }
        );

        $stores = [];
        foreach ([[0, true], [1, true], [2, false], [3, true]] as [$id, $active]) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn($id);
            $store->method('getIsActive')->willReturn($active ? 1 : 0);
            $stores[] = $store;
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);

        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtDate')->willReturnCallback(
            static fn (?string $format = null): string => $format === 'Y-m-d' ? '2026-11-02' : '2026-11-02 04:50:00'
        );

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(function (string $message): void {
            $this->errors[] = $message;
        });

        return new ReadinessModel(
            $config,
            $models,
            $extractor,
            $catalog,
            new RidgeRegression(),
            new FeatureStrength(),
            new WhatMatters(),
            $scores,
            $resource,
            $storeManager,
            $dateTime,
            $logger
        );
    }
}
