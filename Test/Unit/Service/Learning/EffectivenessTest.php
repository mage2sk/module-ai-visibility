<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\EffectivenessInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Learning\Effectiveness;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EffectivenessTest extends TestCase
{
    /**
     * Verdict rows returned for the counts query: [rule_code, verdict, n]
     *
     * @var array<int, array>
     */
    private array $verdictRows = [];

    /**
     * Store IDs with verified actions
     *
     * @var int[]
     */
    private array $verdictStores = [];

    /**
     * Recorded where() calls of the counts query
     *
     * @var array<int, array>
     */
    private array $wheres = [];

    private int $countQueries = 0;

    /**
     * Active model row returned by the model store
     *
     * @var array|null
     */
    private ?array $active = null;

    /**
     * Current (non-retired) model row returned by the model store
     *
     * @var array|null
     */
    private ?array $current = null;

    /**
     * Recorded save() calls
     *
     * @var array<int, array>
     */
    private array $saves = [];

    private bool $learnFromVerdicts = true;

    private bool $failQuery = false;

    /**
     * Rows returned by the model store's list()
     *
     * @var array<int, array>
     */
    private array $history = [];

    protected function setUp(): void
    {
        $this->verdictRows = [];
        $this->verdictStores = [];
        $this->wheres = [];
        $this->countQueries = 0;
        $this->active = null;
        $this->current = null;
        $this->saves = [];
        $this->learnFromVerdicts = true;
        $this->failQuery = false;
        $this->history = [];
    }

    public function testMerchantRollbackIsNotReplacedWhileItsHoldRuns(): void
    {
        $this->verdictRows = [['rule_code' => 'bot_404', 'verdict' => 'helped', 'n' => '9']];
        $this->current = ['version' => 3, 'status' => 'active', 'params' => ['rules' => []]];
        $this->history = [['version' => 3, 'status' => 'active',
            'metrics' => ['held_until' => '2999-01-01 00:00:00', 'hold_reason' => 'rollback']]];

        $summary = $this->service()->learn(1);

        $this->assertSame([], $this->saves, 'the rolled-back version stays active');
        $this->assertSame(3, $summary[1]['version']);
        $this->assertStringContainsString('until 2999-01-01 00:00:00 UTC', $summary[1]['message']);

        $this->history[0]['metrics']['held_until'] = '2001-01-01 00:00:00';
        $this->service()->learn(1);
        $this->assertCount(1, $this->saves, 'after the hold the nightly run learns again');
    }

    /**
     * @dataProvider multiplierProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('multiplierProvider')]
    public function testMultiplierMatchesHandComputedValues(int $helped, int $noEffect, int $worse, float $expected): void
    {
        $this->assertEqualsWithDelta($expected, Effectiveness::multiplierFor($helped, $noEffect, $worse), 1e-12);
    }

    /**
     * p = (helped + 2) / (helped + no_effect + worse + 4); multiplier = clamp(2p, 0.5, 1.5)
     *
     * @return array
     */
    public static function multiplierProvider(): array
    {
        return [
            'no verdicts' => [0, 0, 0, 1.0],
            'one helped: 2 x 3/5' => [1, 0, 0, 1.2],
            'one no effect: 2 x 2/5' => [0, 1, 0, 0.8],
            'one worse: 2 x 2/5' => [0, 0, 1, 0.8],
            '3 helped 1 no effect: 2 x 5/8' => [3, 1, 0, 1.25],
            'one of each: 2 x 3/7' => [1, 1, 1, 6 / 7],
            'two helped: 2 x 4/6' => [2, 0, 0, 4 / 3],
            'even split: 2 x 7/14' => [5, 5, 0, 1.0],
            'worse counts against: 2 x 6/10' => [4, 0, 2, 1.2],
            'same without the worse ones: 2 x 6/8' => [4, 0, 0, 1.5],
            'four that did not help hit the floor: 2 x 2/8' => [0, 2, 2, 0.5],
            'ten no effect clamps to 0.5 (2 x 2/14 = 0.286)' => [0, 10, 0, 0.5],
            'ten helped clamps to 1.5 (2 x 12/14 = 1.714)' => [10, 0, 0, 1.5],
            'negative counts are treated as 0' => [-3, 0, 0, 1.0],
        ];
    }

    public function testMultiplierReadsTheActiveModelOnly(): void
    {
        $this->active = $this->model(['bot_404' => ['helped' => 3, 'no_effect' => 1, 'worse' => 0]]);
        $service = $this->service();

        $this->assertSame(1.25, $service->multiplier('bot_404', 1));
        $this->assertSame(1.0, $service->multiplier('never_crawled_products', 1), 'rule without verdicts');
        $this->assertSame(0, $this->countQueries, 'the ranking never queries the verdict tables');
    }

    public function testMultiplierIsRecomputedFromTheCountsNotTrustedFromTheStoredValue(): void
    {
        $this->active = $this->model(['bot_404' => ['helped' => 0, 'no_effect' => 4, 'worse' => 0, 'multiplier' => 9.0]]);
        $this->assertSame(0.5, $this->service()->multiplier('bot_404', 1));
    }

    public function testNeutralWithoutActiveModelOrWhenTheSettingIsOff(): void
    {
        $this->assertSame(1.0, $this->service()->multiplier('bot_404', 1), 'never trained or reset');

        $this->active = $this->model(['bot_404' => ['helped' => 5, 'no_effect' => 0, 'worse' => 0]]);
        $this->learnFromVerdicts = false;
        $service = $this->service();
        $this->assertSame(1.0, $service->multiplier('bot_404', 1));
        $this->assertSame(1.0, $service->stats('bot_404', 1)['multiplier']);
    }

    public function testBrokenModelStoreGivesNeutralMultiplier(): void
    {
        $models = $this->createStub(ModelStoreInterface::class);
        $models->method('active')->willThrowException(new \RuntimeException('db down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');
        $service = new Effectiveness($this->resource(), $models, $this->config(), $this->stores([1]), $logger);

        $this->assertSame(1.0, $service->multiplier('bot_404', 1));
    }

    public function testStatsShowCurrentVerdictCountsNextToTheMultiplierInUse(): void
    {
        $this->verdictRows = [
            ['rule_code' => 'bot_404', 'verdict' => 'helped', 'n' => '3'],
            ['rule_code' => 'bot_404', 'verdict' => 'no_effect', 'n' => '1'],
            ['rule_code' => 'bot_404', 'verdict' => 'worse', 'n' => '2'],
            ['rule_code' => 'llms_not_served', 'verdict' => 'helped', 'n' => '1'],
            ['rule_code' => 'bot_404', 'verdict' => 'insufficient', 'n' => '7'],
        ];
        // The active model is older (only 3 helped / 1 no effect so far).
        $this->active = $this->model(['bot_404' => ['helped' => 3, 'no_effect' => 1, 'worse' => 0]]);
        $service = $this->service();

        $this->assertSame(
            ['helped' => 3, 'no_effect' => 1, 'worse' => 2, 'verified' => 6, 'multiplier' => 1.25],
            $service->stats('bot_404', 1)
        );
        $this->assertSame(
            ['helped' => 0, 'no_effect' => 0, 'worse' => 0, 'verified' => 0, 'multiplier' => 1.0],
            $service->stats('robots_blocks_ai_search', 1)
        );
        $service->stats('llms_not_served', 1);
        $this->assertSame(1, $this->countQueries, 'one grouped query per store view');
    }

    public function testCountsQueryReadsVerifiedRealActionsOfTheStoreWithCountedVerdictsOnly(): void
    {
        $this->service()->stats('bot_404', 4);

        $this->assertSame(4, $this->where('a.store_id = ?'));
        $this->assertSame('verified', $this->where('a.status = ?'));
        $this->assertTrue($this->hasWhere('a.undone_at IS NULL'));
        $this->assertSame(0, $this->where('a.is_simulated = ?'));
        $this->assertSame(['helped', 'no_effect', 'worse'], $this->where('i.verdict IN (?)'));
    }

    public function testLearnStoresCountsAsANewActiveVersion(): void
    {
        $this->verdictRows = [
            ['rule_code' => 'never_crawled_products', 'verdict' => 'helped', 'n' => '3'],
            ['rule_code' => 'never_crawled_products', 'verdict' => 'no_effect', 'n' => '1'],
            ['rule_code' => 'bot_404', 'verdict' => 'worse', 'n' => '1'],
        ];

        $summary = $this->service()->learn(2);

        $this->assertSame([2], array_keys($summary));
        $this->assertSame('active', $summary[2]['status']);
        $this->assertSame(5, $summary[2]['data_points']);
        $this->assertSame(0, $summary[2]['needed']);
        $this->assertSame(7, $summary[2]['version']);
        $this->assertStringStartsWith('Active - 5 verified fix(es) across 2 rule(s)', $summary[2]['message']);
        $this->assertCount(1, $this->saves);
        [$code, $store, $status, $params, , $points, $needed, $sim] = $this->saves[0];
        $this->assertSame([ModelStoreInterface::MODEL_EFFECTIVENESS, 2, 'active', 5, 0, false], [$code, $store, $status, $points, $needed, $sim]);
        $this->assertSame([2, 2], $params['prior']);
        $this->assertSame(['bot_404', 'never_crawled_products'], array_keys($params['rules']));
        $this->assertSame(
            ['helped' => 3, 'no_effect' => 1, 'worse' => 0, 'verified' => 4, 'multiplier' => 1.25],
            $params['rules']['never_crawled_products']
        );
        $this->assertSame(0.8, $params['rules']['bot_404']['multiplier']);
    }

    public function testLearnWithoutVerdictsIsLearningAndNeedsOneFix(): void
    {
        $summary = $this->service()->learn(1);

        $this->assertSame('learning', $summary[1]['status']);
        $this->assertSame(1, $summary[1]['needed']);
        $this->assertStringStartsWith('Learning - needs 1 more verified fix(es)', $summary[1]['message']);
        $this->assertSame('learning', $this->saves[0][2]);
    }

    public function testUnchangedCountsKeepTheCurrentVersion(): void
    {
        $this->verdictRows = [['rule_code' => 'bot_404', 'verdict' => 'helped', 'n' => '2']];
        $this->current = [
            'version' => 4,
            'status' => 'active',
            'params' => ['rules' => ['bot_404' => [
                'helped' => 2, 'no_effect' => 0, 'worse' => 0, 'verified' => 2, 'multiplier' => 1.3333,
            ]]],
        ];

        $summary = $this->service()->learn(1);

        $this->assertSame([], $this->saves, 'no new version, rollback history kept');
        $this->assertSame(4, $summary[1]['version']);
        $this->assertStringEndsWith('(no new verdicts)', $summary[1]['message']);
    }

    public function testNewVerdictsCreateANewVersionEvenWhenOneIsActive(): void
    {
        $this->verdictRows = [['rule_code' => 'bot_404', 'verdict' => 'helped', 'n' => '3']];
        $this->current = [
            'version' => 4,
            'status' => 'active',
            'params' => ['rules' => ['bot_404' => [
                'helped' => 2, 'no_effect' => 0, 'worse' => 0, 'verified' => 2, 'multiplier' => 1.3333,
            ]]],
        ];

        $this->service()->learn(1);

        $this->assertCount(1, $this->saves);
    }

    public function testDryRunWritesNothing(): void
    {
        $this->verdictRows = [['rule_code' => 'bot_404', 'verdict' => 'helped', 'n' => '1']];

        $summary = $this->service()->learn(1, true);

        $this->assertSame([], $this->saves);
        $this->assertNull($summary[1]['version']);
        $this->assertSame('active', $summary[1]['status']);
    }

    public function testSimulatedLearnReadsAndWritesTheSimulatedSlice(): void
    {
        $this->verdictRows = [['rule_code' => 'bot_404', 'verdict' => 'helped', 'n' => '1']];

        $this->service()->learn(1, false, true);

        $this->assertSame(1, $this->where('a.is_simulated = ?'));
        $this->assertTrue($this->saves[0][7]);
    }

    public function testLearnAllStoresCoversActiveEnabledStoresAndStoresWithVerdicts(): void
    {
        $this->verdictStores = [5, 1];

        $summary = $this->service([1, 2, 3])->learn();

        // store 2 has the module disabled; store 5 is not active but has verified actions
        $this->assertSame([1, 3, 5], array_keys($summary));
    }

    public function testAFailingStoreIsSkippedWithAMessage(): void
    {
        $this->failQuery = true;
        $summary = $this->service()->learn(1);

        $this->assertSame('skipped', $summary[1]['status']);
        $this->assertSame([], $this->saves);
    }

    public function testContractConstants(): void
    {
        $this->assertSame(0.5, EffectivenessInterface::MIN_MULTIPLIER);
        $this->assertSame(1.5, EffectivenessInterface::MAX_MULTIPLIER);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Service on the fakes
     *
     * @param int[] $stores Active store views
     * @return Effectiveness
     */
    private function service(array $stores = [1]): Effectiveness
    {
        $models = $this->createStub(ModelStoreInterface::class);
        $models->method('active')->willReturnCallback(fn () => $this->active);
        $models->method('current')->willReturnCallback(fn () => $this->current);
        $models->method('list')->willReturnCallback(fn (): array => $this->history);
        $models->method('save')->willReturnCallback(function (...$args): int {
            $this->saves[] = $args;
            return 7;
        });
        return new Effectiveness(
            $this->resource(),
            $models,
            $this->config(),
            $this->stores($stores),
            $this->createStub(LoggerInterface::class)
        );
    }

    /**
     * Resource whose selects record where() calls; fetchAll answers the counts, fetchCol the store IDs
     *
     * @return ResourceConnection
     */
    private function resource(): ResourceConnection
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(function () {
            $select = $this->createStub(Select::class);
            foreach (['from', 'join', 'group', 'distinct'] as $method) {
                $select->method($method)->willReturn($select);
            }
            $select->method('where')->willReturnCallback(function (...$args) use ($select) {
                $this->wheres[] = $args;
                return $select;
            });
            return $select;
        });
        $connection->method('fetchAll')->willReturnCallback(function (): array {
            if ($this->failQuery) {
                throw new \RuntimeException('db');
            }
            $this->countQueries++;
            return $this->verdictRows;
        });
        $connection->method('fetchCol')->willReturnCallback(fn (): array => array_map('strval', $this->verdictStores));
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        return $resource;
    }

    /**
     * Config: the ranking setting, every store view enabled except 2
     *
     * @return Config
     */
    private function config(): Config
    {
        $config = $this->createStub(Config::class);
        $config->method('rankingLearnFromVerdicts')->willReturnCallback(fn (): bool => $this->learnFromVerdicts);
        $config->method('isEnabled')->willReturnCallback(static fn (?int $id = null): bool => $id !== 2);
        return $config;
    }

    /**
     * Store manager with active store views
     *
     * @param int[] $ids
     * @return StoreManagerInterface
     */
    private function stores(array $ids): StoreManagerInterface
    {
        $stores = [];
        foreach ($ids as $id) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn($id);
            $store->method('getIsActive')->willReturn(true);
            $stores[] = $store;
        }
        $manager = $this->createStub(StoreManagerInterface::class);
        $manager->method('getStores')->willReturn($stores);
        return $manager;
    }

    /**
     * Active model row with rule counts
     *
     * @param array $rules
     * @return array
     */
    private function model(array $rules): array
    {
        return ['version' => 3, 'status' => 'active', 'params' => ['prior' => [2, 2], 'rules' => $rules]];
    }

    /**
     * Bound value of the last recorded where() with that condition
     *
     * @param string $condition
     * @return mixed
     */
    private function where(string $condition)
    {
        $found = '<absent>';
        foreach ($this->wheres as $args) {
            if ($args[0] === $condition) {
                $found = $args[1] ?? null;
            }
        }
        return $found;
    }

    /**
     * Whether a where() with that condition was recorded
     *
     * @param string $condition
     * @return bool
     */
    private function hasWhere(string $condition): bool
    {
        foreach ($this->wheres as $args) {
            if ($args[0] === $condition) {
                return true;
            }
        }
        return false;
    }
}
