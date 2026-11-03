<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Simulator;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Panth\AiVisibility\Api\HourlyRollupInterface;
use Panth\AiVisibility\Api\ProductFeatureExtractorInterface;
use Panth\AiVisibility\Api\RollupInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\RuleWriter;
use Panth\AiVisibility\Service\Readiness\SimulatedOverlay;
use Panth\AiVisibility\Service\Simulator\Simulator;
use Panth\AiVisibility\Service\Simulator\TruthStore;
use Panth\AiVisibility\Service\VisitWriter;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

class SimulatorTest extends TestCase
{
    /**
     * @var AdapterInterface&Stub
     */
    private $connection;

    /**
     * @var RollupInterface&Stub
     */
    private $rollup;

    /**
     * @var RuleWriter&Stub
     */
    private $ruleWriter;

    /**
     * @var array<int, array{0: string, 1: mixed}>
     */
    private array $deletes = [];

    /**
     * @var array<string, array<int, array>>
     */
    private array $inserted = [];

    /**
     * @var string[]
     */
    private array $missing = [];

    /**
     * fetch results per table: method => table => value
     *
     * @var array<string, array<string, mixed>>
     */
    private array $results = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $candidates = [];

    private int $inserts = 0;

    private int $windowDays = 3;

    /**
     * @var array<string, array<int, array>> single-row inserts into other tables, by table
     */
    private array $rowInserts = [];

    /**
     * @var array<string, array<string, mixed>> candidate rows inserted, by type
     */
    private array $candidateRows = [];

    /**
     * @var int[]
     */
    private array $deletedRules = [];

    /**
     * @var HourlyRollupInterface&Stub
     */
    private $hourly;

    /**
     * @var ProductFeatureExtractorInterface&Stub
     */
    private $features;

    /**
     * @var TruthStore&Stub
     */
    private $truthStore;

    /**
     * @var SimulatedOverlay&Stub
     */
    private $overlay;

    /**
     * Overlay calls: ['save', store, seed, ids] or ['clear', store]
     *
     * @var array<int, array>
     */
    private array $overlayCalls = [];

    /**
     * Truth arrays saved through the truth store: [store, truth]
     *
     * @var array<int, array{0: int, 1: array}>
     */
    private array $saved = [];

    private int $sampleRate = 25;

    protected function setUp(): void
    {
        $this->connection = $this->createStub(AdapterInterface::class);
        $this->rollup = $this->createStub(RollupInterface::class);
        $this->ruleWriter = $this->createStub(RuleWriter::class);
        $this->hourly = $this->createStub(HourlyRollupInterface::class);
        $this->features = $this->createStub(ProductFeatureExtractorInterface::class);
        $this->truthStore = $this->createStub(TruthStore::class);
        $this->overlay = $this->createStub(SimulatedOverlay::class);
        $this->overlayCalls = [];
        $this->overlay->method('save')->willReturnCallback(function (int $store, int $seed, array $ids): void {
            $this->overlayCalls[] = ['save', $store, $seed, $ids];
        });
        $this->overlay->method('clear')->willReturnCallback(function (int $store): void {
            $this->overlayCalls[] = ['clear', $store];
        });
        $this->saved = [];
        $this->truthStore->method('save')->willReturnCallback(function (int $store, array $truth): string {
            $this->saved[] = [$store, $truth];
            return '/var/www/html/var/panth_aiv_sim/truth_store_' . $store . '.json';
        });
        $this->deletes = [];
        $this->inserted = [];
        $this->missing = [];
        $this->candidates = [];
        $this->inserts = 0;
        $this->deletedRules = [];
        $this->results = [
            'fetchOne' => ['store' => '1', 'panth_aiv_recommendation' => '100', 'panth_aiv_action' => '200'],
            'fetchAll' => [
                'url_rewrite' => [
                    ['request_path' => 'shirt.html', 'entity_type' => 'product'],
                    ['request_path' => 'trousers.html', 'entity_type' => 'product'],
                    ['request_path' => 'men.html', 'entity_type' => 'category'],
                    ['request_path' => 'about-us', 'entity_type' => 'cms-page'],
                ],
            ],
            'fetchCol' => [],
        ];

        $this->connection->method('isTableExists')->willReturnCallback(
            fn($table) => !in_array($table, $this->missing, true)
        );
        $this->connection->method('select')->willReturnCallback(static fn() => new FakeSelect());
        $this->connection->method('delete')->willReturnCallback(function ($table, $where) {
            $this->deletes[] = [$table, $where];
            return 2;
        });
        $this->connection->method('insertMultiple')->willReturnCallback(function ($table, $rows) {
            $this->inserted[$table][] = $rows;
            return count($rows);
        });
        $this->connection->method('insertOnDuplicate')->willReturnCallback(function ($table, $rows, $fields) {
            $this->inserted[$table . '#dup:' . implode(',', $fields)][] = $rows;
            return count($rows);
        });
        $this->connection->method('insert')->willReturnCallback(function ($table, $row) {
            if ($table !== 'panth_aiv_candidate') {
                $this->rowInserts[$table][] = $row;
                return 1;
            }
            $this->inserts++;
            $this->candidateRows[$row['type']] = $row;
            $this->candidates[$row['type']] = [
                'candidate_id' => $row['type'] === 'bot' ? 21 : 22,
                'is_simulated' => 1,
            ];
            return 1;
        });
        $this->connection->method('fetchOne')->willReturnCallback(
            fn($select) => $this->results['fetchOne'][$select->table()] ?? '0'
        );
        $this->connection->method('fetchAll')->willReturnCallback(
            fn($select) => $this->results['fetchAll'][$select->table()] ?? []
        );
        $this->connection->method('fetchCol')->willReturnCallback(
            fn($select) => $this->results['fetchCol'][$select->table()] ?? []
        );
        $this->connection->method('fetchRow')->willReturnCallback(function ($select) {
            if ($select->table() === 'panth_aiv_candidate') {
                return $this->candidates[$select->whereValue('type = ?')] ?? false;
            }
            return ['hits' => 27, 'llms' => 2, 'robots' => 1, 'first_seen' => null, 'last_seen' => null];
        });
    }

    private function simulator(): Simulator
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $config = $this->createStub(Config::class);
        $config->method('verifyWindowDays')->willReturnCallback(fn () => $this->windowDays);
        $config->method('landingSampleRate')->willReturnCallback(fn () => $this->sampleRate);
        return new Simulator(
            $resource,
            $this->rollup,
            $this->ruleWriter,
            $config,
            $this->hourly,
            $this->features,
            $this->truthStore,
            $this->overlay
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function options(array $overrides = []): array
    {
        return $overrides + [
            'days' => 3,
            'seed' => 7,
            'store' => 1,
            'scale_permille' => 1000,
            'with_orders' => 0,
            'force' => false,
            'until' => '2026-03-03',
        ];
    }

    public function testPurgeDeletesOnlySimulatedRowsInEveryTable(): void
    {
        $this->results['fetchAll']['panth_aiv_hit'] = [['store_id' => '1', 'day' => '2026-03-01']];
        $this->results['fetchAll']['panth_aiv_visit_daily'] = [['store_id' => '2', 'day' => '2026-02-27']];
        $this->results['fetchCol']['panth_aiv_candidate'] = ['5'];
        $this->results['fetchCol']['panth_aiv_rule'] = ['9'];
        $this->ruleWriter->method('delete')->willReturnCallback(function ($ruleId) {
            $this->deletedRules[] = $ruleId;
        });
        $rolled = [];
        $this->rollup->method('rollupDay')->willReturnCallback(function ($day, $store) use (&$rolled) {
            $rolled[] = [$day, $store];
        });

        $summary = $this->simulator()->purge();

        $tables = array_column($this->deletes, 0);
        sort($tables);
        $expected = Simulator::SIMULATED_TABLES;
        sort($expected);
        $this->assertSame($expected, $tables);
        foreach ($this->deletes as [$table, $where]) {
            $this->assertSame(['is_simulated = ?' => 1], $where, $table);
        }
        $this->assertSame([['2026-03-01', 1], ['2026-02-27', 2]], $rolled);
        $this->assertSame(1, $summary['rules']);
        $this->assertSame([9], $this->deletedRules);
        $this->assertSame(2 * count(Simulator::SIMULATED_TABLES), array_sum($summary['deleted']));
        // Planted impacts, actions and recommendations go too, children first.
        $this->assertSame(
            ['panth_aiv_impact', 'panth_aiv_action', 'panth_aiv_recommendation'],
            array_slice(array_column($this->deletes, 0), 0, 3)
        );
        $this->assertSame(2, $summary['rolled_up']);
    }

    public function testStorePurgeDeletesOnlyThatStoresRows(): void
    {
        $this->results['fetchAll']['panth_aiv_hit'] = [
            ['store_id' => '1', 'day' => '2026-03-01'],
            ['store_id' => '2', 'day' => '2026-02-27'],
        ];
        $this->results['fetchCol']['panth_aiv_action'] = ['7'];
        $this->results['fetchCol']['panth_aiv_order'] = ['31'];
        $this->results['fetchCol']['panth_aiv_candidate'] = ['5'];
        $this->results['fetchCol']['panth_aiv_rule'] = ['9'];
        // Another store still has simulated raw rows: global rows stay.
        $this->results['fetchOne']['panth_aiv_hit'] = '1';
        $this->truthStore->method('clearStore')->willReturn(true);
        $this->truthStore->method('clear')->willThrowException(new \LogicException('global clear'));
        $rolled = [];
        $this->rollup->method('rollupDay')->willReturnCallback(function ($day, $store) use (&$rolled) {
            $rolled[] = [$day, $store];
        });

        $summary = $this->simulator()->purgeStore(2);

        $byTable = [];
        foreach ($this->deletes as [$table, $where]) {
            $byTable[$table] = $where;
        }
        $this->assertSame(['is_simulated = ?' => 1, 'action_id IN (?)' => [7]], $byTable['panth_aiv_impact']);
        $this->assertSame(['is_simulated = ?' => 1, 'order_id IN (?)' => [31]], $byTable['panth_aiv_order']);
        $this->assertArrayNotHasKey('panth_aiv_candidate', $byTable);
        $this->assertArrayNotHasKey('panth_aiv_ip_range', $byTable);
        $unscoped = ['panth_aiv_impact', 'panth_aiv_order', 'panth_aiv_candidate', 'panth_aiv_ip_range'];
        foreach (Simulator::SIMULATED_TABLES as $table) {
            if (in_array($table, $unscoped, true)) {
                continue;
            }
            $this->assertSame(['is_simulated = ?' => 1, 'store_id = ?' => 2], $byTable[$table] ?? null, $table);
        }
        $this->assertSame([], $this->deletedRules);
        $this->assertSame(0, $summary['rules']);
        $this->assertSame([['2026-02-27', 2]], $rolled);
        $this->assertTrue($summary['truth_removed']);
        $this->assertSame([['clear', 2]], $this->overlayCalls);
    }

    public function testStorePurgeRemovesGlobalRowsWhenNoStoreKeepsSimulatedData(): void
    {
        $this->results['fetchCol']['panth_aiv_candidate'] = ['5'];
        $this->results['fetchCol']['panth_aiv_rule'] = ['9'];
        $this->results['fetchOne']['panth_aiv_hit'] = false;
        $this->ruleWriter->method('delete')->willReturnCallback(function ($ruleId) {
            $this->deletedRules[] = $ruleId;
        });

        $summary = $this->simulator()->purgeStore(1);

        $this->assertContains(['panth_aiv_candidate', ['is_simulated = ?' => 1]], $this->deletes);
        $this->assertContains(['panth_aiv_ip_range', ['is_simulated = ?' => 1]], $this->deletes);
        $this->assertContains(['panth_aiv_hit', ['is_simulated = ?' => 1, 'store_id = ?' => 1]], $this->deletes);
        $this->assertNotContains(['panth_aiv_hit', ['is_simulated = ?' => 1]], $this->deletes);
        $this->assertSame([9], $this->deletedRules);
        $this->assertSame(1, $summary['rules']);
    }

    public function testPurgeRefusesWithoutTables(): void
    {
        $this->missing = ['panth_aiv_visit'];
        try {
            $this->simulator()->purge();
            $this->fail('Expected an exception.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('panth_aiv_visit', $e->getMessage());
        }
        $this->assertSame([], $this->deletes);
    }

    public function testSimulateRefusesWithoutTables(): void
    {
        $this->missing = ['panth_aiv_hit'];
        try {
            $this->simulator()->simulate(self::options());
            $this->fail('Expected an exception.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('panth_aiv_hit', $e->getMessage());
        }
        $this->assertSame([], $this->inserted);
    }

    public function testSimulateRequiresForceWhenSimulatedDataExists(): void
    {
        $this->results['fetchOne']['panth_aiv_hit'] = '12';
        try {
            $this->simulator()->simulate(self::options());
            $this->fail('Expected an exception.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('--force', $e->getMessage());
        }
        $this->assertSame([], $this->inserted);
        $this->assertSame([], $this->deletes);
    }

    public function testForceReplacesOnlySimulatedRowsOfThePeriod(): void
    {
        $this->results['fetchOne']['panth_aiv_hit'] = '12';
        $this->results['fetchCol']['panth_aiv_order'] = ['100', '101'];
        $summary = $this->simulator()->simulate(self::options(['force' => true]));

        $this->assertNotEmpty($this->deletes);
        foreach ($this->deletes as [$table, $where]) {
            $this->assertSame(1, $where['is_simulated = ?'] ?? null, $table);
            if ($table !== 'panth_aiv_order') {
                $this->assertSame(1, $where['store_id = ?'], $table);
            }
        }
        $this->assertSame(
            ['is_simulated = ?' => 1, 'order_id IN (?)' => [100, 101]],
            $this->deletes[count($this->deletes) - 1][1]
        );
        $this->assertNotEmpty($summary['replaced']);
    }

    public function testSimulateWritesFlaggedRowsInChunksAndRollsEveryDay(): void
    {
        $rolled = [];
        $this->rollup->method('rollupDay')->willReturnCallback(function ($day, $store) use (&$rolled) {
            $rolled[] = [$day, $store];
        });

        $summary = $this->simulator()->simulate(self::options());

        $this->assertArrayHasKey('panth_aiv_hit', $this->inserted);
        $hitRows = 0;
        foreach ($this->inserted as $table => $chunks) {
            foreach ($chunks as $chunk) {
                $this->assertLessThanOrEqual(Simulator::CHUNK_SIZE, count($chunk));
                foreach ($chunk as $row) {
                    $this->assertSame(1, $row['is_simulated'], $table);
                    if ($table === 'panth_aiv_hit') {
                        $this->assertSame('sim', $row['origin']);
                        $hitRows++;
                    }
                }
            }
        }
        $this->assertSame($summary['hits'], $hitRows);
        $this->assertGreaterThan(Simulator::CHUNK_SIZE, $hitRows);
        $this->assertSame([['2026-03-01', 1], ['2026-03-02', 1], ['2026-03-03', 1]], $rolled);
        $this->assertSame(21, $summary['bot_candidate']);
        $this->assertSame(22, $summary['source_candidate']);
        $this->assertSame(81, $summary['candidate_hits']);
        $this->assertSame(9, $summary['candidate_visits']);
        $this->assertSame([], $this->deletes);
    }

    public function testPlantedSourceCandidateUsesTheCollectorKey(): void
    {
        $this->simulator()->simulate(self::options());
        $row = $this->candidateRows['source'];
        $collectorKey = VisitWriter::hostCandidateKey('www.Assistant.Example.Invalid');
        $this->assertSame($collectorKey, $row['key_value']);
        $this->assertSame(VisitWriter::candidateKeyHash($collectorKey), $row['key_hash']);
        $this->assertSame(sha1('host:assistant.example.invalid'), $row['key_hash']);
    }

    public function testRealCandidateWithSameKeyIsNeverTouched(): void
    {
        $this->candidates['bot'] = ['candidate_id' => 3, 'is_simulated' => 0];
        $summary = $this->simulator()->simulate(self::options());
        $this->assertSame(1, $this->inserts);
        $this->assertNull($summary['bot_candidate']);
        $this->assertSame(0, $summary['candidate_hits']);
        foreach ($this->inserted['panth_aiv_hit'] as $chunk) {
            foreach ($chunk as $row) {
                $this->assertStringStartsNotWith('cand:3', $row['bot_code']);
            }
        }
    }

    public function testWithOrdersOnlyInsertsWithoutOverwriting(): void
    {
        $this->results['fetchAll']['sales_order'] = [
            ['entity_id' => '40', 'created_at' => '2026-03-02 10:00:00'],
            ['entity_id' => '39', 'created_at' => '2026-03-01 09:00:00'],
        ];
        $summary = $this->simulator()->simulate(self::options(['with_orders' => 5]));
        $this->assertSame(2, $summary['orders']);
        $rows = $this->inserted['panth_aiv_order#dup:order_id'][0];
        $this->assertSame([40, 39], array_column($rows, 'order_id'));
        foreach ($rows as $row) {
            $this->assertSame(1, $row['is_simulated']);
            $this->assertSame('referral', $row['channel']);
        }
    }

    public function testDaysWithPrunedRealRawRowsAreRolledUpWithoutTouchingRealRows(): void
    {
        // 2026-03-01 has real daily rows but its real raw rows were pruned. The per-slice rollup keeps
        // those real rows, so the simulated slice of that day is rolled up as well.
        $this->results['fetchCol']['panth_aiv_crawl_daily'] = ['2026-03-01', '2026-03-02'];
        $this->results['fetchCol']['panth_aiv_hit'] = ['2026-03-02'];
        // Earlier simulated rows exist, so --force replaces them (exercises the simulator's own deletes).
        $this->results['fetchOne']['panth_aiv_hit'] = '5';
        $rolled = [];
        $this->rollup->method('rollupDay')->willReturnCallback(function ($day) use (&$rolled) {
            $rolled[] = $day;
        });
        $summary = $this->simulator()->simulate(self::options(['force' => true]));
        $this->assertSame([], $summary['rollup_skipped']);
        $this->assertSame(['2026-03-01', '2026-03-02', '2026-03-03'], $rolled);
        // The simulator itself only ever deletes simulated rows.
        $this->assertNotEmpty($this->deletes);
        foreach ($this->deletes as [$table, $where]) {
            $this->assertSame(1, $where['is_simulated = ?'] ?? null, $table . ' delete must be limited to simulated rows');
        }
    }

    public function testRollupFailureIsReportedNotThrown(): void
    {
        $this->rollup->method('rollupDay')->willThrowException(new \RuntimeException('boom'));
        $summary = $this->simulator()->simulate(self::options(['days' => 1]));
        $this->assertSame(['2026-03-03: boom'], $summary['rollup_failed']);
        $this->assertSame(0, $summary['rolled_up']);
    }

    public function testRollupDeadlockIsRetriedThenSucceeds(): void
    {
        $attempts = 0;
        $this->rollup->method('rollupDay')->willReturnCallback(function () use (&$attempts): void {
            if (++$attempts < 3) {
                throw new \RuntimeException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found');
            }
        });
        $summary = $this->simulator()->simulate(self::options(['days' => 1]));
        $this->assertSame(3, $attempts);
        $this->assertSame([], $summary['rollup_failed']);
        $this->assertSame(1, $summary['rolled_up']);
    }

    public function testRollupDeadlockIsReportedAfterTheLastAttempt(): void
    {
        $attempts = 0;
        $this->rollup->method('rollupDay')->willReturnCallback(function () use (&$attempts): void {
            $attempts++;
            throw new \RuntimeException('Lock wait timeout exceeded');
        });
        $summary = $this->simulator()->simulate(self::options(['days' => 1]));
        $this->assertSame(Simulator::ROLLUP_ATTEMPTS, $attempts);
        $this->assertSame(['2026-03-03: Lock wait timeout exceeded'], $summary['rollup_failed']);
    }

    public function testOnlyDeadlocksAndLockTimeoutsAreRetryable(): void
    {
        $this->assertTrue(Simulator::isRetryable(new \RuntimeException('Deadlock found when trying to get lock')));
        $this->assertTrue(Simulator::isRetryable(
            new \RuntimeException('wrapped', 0, new \RuntimeException('SQLSTATE[HY000]: General error: 1205'))
        ));
        $this->assertFalse(Simulator::isRetryable(new \RuntimeException('boom')));
    }

    public function testUnknownStoreIsRejected(): void
    {
        $this->results['fetchOne']['store'] = false;
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Store view 9');
        $this->simulator()->simulate(self::options(['store' => 9]));
    }

    public function testStoreWithoutPathsIsRejected(): void
    {
        $this->results['fetchAll']['url_rewrite'] = [];
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('URL rewrites');
        $this->simulator()->simulate(self::options());
    }

    /**
     * url_rewrite rows: products with IDs 101.. (in path order) and one category
     *
     * @param int $products
     * @return array<int, array<string, mixed>>
     */
    private static function productRewrites(int $products = 20): array
    {
        $rows = [['request_path' => 'men.html', 'entity_type' => 'category', 'entity_id' => '5']];
        for ($i = 1; $i <= $products; $i++) {
            $rows[] = [
                'request_path' => sprintf('product-%02d.html', $i),
                'entity_type' => 'product',
                'entity_id' => (string) (100 + $i),
            ];
        }
        return $rows;
    }

    /**
     * Options of a 7-day scenario run ending 2026-03-07 (window 3: applied on the 4th)
     *
     * @param string $scenario
     * @param array $overrides
     * @return array<string, mixed>
     */
    private static function fixOptions(string $scenario, array $overrides = []): array
    {
        return self::options($overrides + ['days' => 7, 'until' => '2026-03-07', 'scenario' => $scenario]);
    }

    public function testFixScenarioPlantsAnAppliedSimulatedActionOnTreatedProducts(): void
    {
        $this->results['fetchAll']['url_rewrite'] = self::productRewrites();
        $summary = $this->simulator()->simulate(self::fixOptions('fix-helped'));

        $treated = ['101', '103', '105', '107', '109', '111', '113', '115', '117', '119'];
        $this->assertCount(1, $this->rowInserts['panth_aiv_recommendation']);
        $rec = $this->rowInserts['panth_aiv_recommendation'][0];
        $this->assertSame(Simulator::plantedFingerprint('fix-helped', 1), $rec['fingerprint']);
        $this->assertSame(sha1('never_crawled_products|1|sim:fix-helped'), $rec['fingerprint']);
        $this->assertSame('applied', $rec['status']);
        $this->assertSame('product', $rec['subject_type']);
        $this->assertSame('bot_hits', $rec['metric']);
        $this->assertSame(1, $rec['is_simulated']);
        $evidence = json_decode($rec['evidence'], true);
        $this->assertSame($treated, $evidence['subjects']);
        $this->assertSame(
            ['102', '104', '106', '108', '110', '112', '114', '116', '118', '120'],
            $evidence['controls']
        );

        $this->assertCount(1, $this->rowInserts['panth_aiv_action']);
        $action = $this->rowInserts['panth_aiv_action'][0];
        $this->assertSame(100, $action['rec_id']);
        $this->assertSame('never_crawled_products', $action['rule_code']);
        $this->assertSame(1, $action['store_id']);
        $this->assertSame($treated, json_decode($action['subjects'], true));
        // Window 3: applied on the 4th, before = 1st-3rd, after = 5th-7th, verifiable from the 8th.
        $this->assertSame('2026-03-04 12:00:00', $action['applied_at']);
        $this->assertSame('2026-03-08', $action['verify_after']);
        $this->assertSame('pending', $action['status']);
        $this->assertNull($action['applied_by']);
        $this->assertNull($action['undone_at']);
        $this->assertSame(1, $action['is_simulated']);

        $fix = $summary['fix'];
        $this->assertSame(200, $fix['action_id']);
        $this->assertSame(100, $fix['rec_id']);
        $this->assertSame([101, 103, 105, 107, 109, 111, 113, 115, 117, 119], $fix['treated']);
        $this->assertSame(500, $fix['effect_permille']);
        $ratio = $fix['treated_after'] / $fix['treated_before'];
        $controlRatio = $fix['untreated_after'] / $fix['untreated_before'];
        $this->assertGreaterThan(1.3, $ratio / $controlRatio);
        $this->assertLessThan(1.7, $ratio / $controlRatio);
        $this->assertGreaterThan(0, $fix['extra_hits']);
    }

    public function testFixNoEffectScenarioPlantsTheSameActionWithoutExtraHits(): void
    {
        $this->results['fetchAll']['url_rewrite'] = self::productRewrites();
        $summary = $this->simulator()->simulate(self::fixOptions('fix-no-effect'));
        $this->assertSame(0, $summary['fix']['extra_hits']);
        $this->assertSame(
            Simulator::plantedFingerprint('fix-no-effect', 1),
            $this->rowInserts['panth_aiv_recommendation'][0]['fingerprint']
        );
        $ratio = ($summary['fix']['treated_after'] / $summary['fix']['treated_before'])
            / ($summary['fix']['untreated_after'] / $summary['fix']['untreated_before']);
        $this->assertGreaterThan(0.85, $ratio);
        $this->assertLessThan(1.15, $ratio);
    }

    public function testPlainRunPlantsNothing(): void
    {
        $summary = $this->simulator()->simulate(self::options());
        $this->assertNull($summary['fix']);
        $this->assertSame([], $this->rowInserts);
        $this->assertSame([['clear', 1]], $this->overlayCalls, 'a run without --plant removes an old overlay');
    }

    public function testControlPlantRecordsTheSameOverlayButBoostsNothing(): void
    {
        $this->results['fetchAll']['url_rewrite'] = self::productRewrites();
        $this->features->method('features')->willReturnCallback(static function (int $store, array $ids): array {
            $out = [];
            foreach ($ids as $id) {
                $out[$id] = ['sd_complete' => 0.75];
            }
            return $out;
        });
        $summary = $this->simulator()->simulate(self::options(['plant' => 'none']));
        $overlay = SimulatedOverlay::select(range(101, 120), 7);
        $this->assertNotSame([], $overlay);
        $this->assertSame($overlay, $summary['plant']['overlay']);
        $this->assertSame([['save', 1, 7, $overlay]], $this->overlayCalls);
        $this->assertSame([], $summary['plant']['complete']);
        $this->assertSame(0, $summary['plant']['extra_fetches']);
    }

    public function testSd2xPlantWorksWhenEveryRealValueIsTheSame(): void
    {
        $this->results['fetchAll']['url_rewrite'] = self::productRewrites();
        $realCalls = [];
        $this->features->method('features')->willReturnCallback(
            static function (int $store, array $ids, bool $simulated = false) use (&$realCalls): array {
                $realCalls[] = $simulated;
                $out = [];
                foreach ($ids as $id) {
                    $out[$id] = ['sd_complete' => 0.75];
                }
                return $out;
            }
        );
        $summary = $this->simulator()->simulate(self::options(['plant' => 'sd-2x', 'seed' => 3]));
        $this->assertSame([false], $realCalls, 'the simulator reads real feature values');
        $this->assertSame(SimulatedOverlay::select(range(101, 120), 3), $summary['plant']['complete']);
        $this->assertNull($summary['plant']['warning']);
        $this->assertGreaterThan(0, $summary['plant']['extra_fetches']);
    }

    public function testOverlayWriteFailurePlantsNothing(): void
    {
        $this->results['fetchAll']['url_rewrite'] = self::productRewrites();
        $this->features->method('features')->willReturn([101 => ['sd_complete' => 0.75], 102 => ['sd_complete' => 1.0]]);
        $this->overlay = $this->createStub(SimulatedOverlay::class);
        $this->overlay->method('save')->willThrowException(new \RuntimeException('read-only var'));
        $summary = $this->simulator()->simulate(self::options(['plant' => 'sd-2x']));
        $this->assertSame([], $summary['plant']['complete']);
        $this->assertStringContainsString('nothing planted', (string) $summary['plant']['warning']);
    }

    public function testFixScenarioNeedsTwoWindowsOfDays(): void
    {
        $this->results['fetchAll']['url_rewrite'] = self::productRewrites();
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('at least 7 days');
        $this->simulator()->simulate(self::fixOptions('fix-helped', ['days' => 6]));
    }

    public function testFixScenarioNeedsSixProducts(): void
    {
        $this->results['fetchAll']['url_rewrite'] = self::productRewrites(5);
        try {
            $this->simulator()->simulate(self::fixOptions('fix-helped'));
            $this->fail('Expected an exception.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('at least 6 products', $e->getMessage());
        }
        $this->assertArrayNotHasKey('panth_aiv_action', $this->rowInserts);
        $this->assertSame([], $this->inserted);
    }

    public function testUnknownScenarioIsRejectedBeforeWriting(): void
    {
        try {
            $this->simulator()->simulate(self::options(['scenario' => 'fix-maybe']));
            $this->fail('Expected an exception.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('fix-maybe', $e->getMessage());
        }
        $this->assertSame([], $this->inserted);
    }

    public function testRerunReplacesOnlyEarlierPlantedSimulatedRows(): void
    {
        $this->results['fetchAll']['url_rewrite'] = self::productRewrites();
        $this->results['fetchCol']['panth_aiv_recommendation'] = ['7'];
        $this->simulator()->simulate(self::fixOptions('fix-helped'));
        $this->assertContains(
            ['panth_aiv_action', ['is_simulated = ?' => 1, 'rec_id IN (?)' => [7]]],
            $this->deletes
        );
        $this->assertContains(
            ['panth_aiv_recommendation', ['is_simulated = ?' => 1, 'rec_id IN (?)' => [7]]],
            $this->deletes
        );
        foreach ($this->deletes as [$table, $where]) {
            $this->assertSame(1, $where['is_simulated = ?'] ?? null, $table);
        }
    }

    public function testForceAlsoRemovesPlantedRowsOfTheStore(): void
    {
        $this->results['fetchOne']['panth_aiv_hit'] = '12';
        $this->results['fetchCol']['panth_aiv_recommendation'] = ['8'];
        $summary = $this->simulator()->simulate(self::options(['force' => true]));
        $this->assertContains(
            ['panth_aiv_action', ['is_simulated = ?' => 1, 'rec_id IN (?)' => [8]]],
            $this->deletes
        );
        $this->assertSame(2, $summary['replaced']['panth_aiv_action']);
    }

    public function testWindowComesFromTheVerificationConfig(): void
    {
        $this->windowDays = 5;
        $this->results['fetchAll']['url_rewrite'] = self::productRewrites();
        $summary = $this->simulator()->simulate(
            self::fixOptions('fix-helped', ['days' => 11, 'until' => '2026-03-11'])
        );
        $this->assertSame(5, $summary['fix']['window_days']);
        $this->assertSame('2026-03-06', $summary['fix']['applied_day']);
        $this->assertSame('2026-03-12', $summary['fix']['verify_after']);
    }

    /**
     * Every inserted row of a table
     *
     * @param string $table
     * @return array<int, array>
     */
    private function rows(string $table): array
    {
        $rows = [];
        foreach ($this->inserted[$table] ?? [] as $chunk) {
            foreach ($chunk as $row) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    public function testHiddenShareTruthIsRecordedPerDay(): void
    {
        $summary = $this->simulator()->simulate(self::options(['days' => 5, 'until' => '2026-03-05', 'hidden_share' => 30]));
        $this->assertSame(30, $summary['hidden_share']);
        $this->assertCount(1, $this->saved);
        [$store, $truth] = $this->saved[0];
        $this->assertSame(1, $store);
        $this->assertSame($truth, $summary['truth']);
        $this->assertSame('/var/www/html/var/panth_aiv_sim/truth_store_1.json', $summary['truth_file']);
        $this->assertSame('share', $truth['hidden']['mode']);
        $this->assertSame(30, $truth['hidden']['planned_share_percent']);
        $this->assertSame(250, $truth['landing_sample_permille']);
        $this->assertSame(['2026-03-01', '2026-03-02', '2026-03-03', '2026-03-04', '2026-03-05'], array_keys($truth['hidden']['days']));
        $hidden = 0;
        foreach ($truth['hidden']['days'] as $day => $row) {
            $this->assertSame(
                \Panth\AiVisibility\Service\Simulator\TrafficGenerator::hiddenTarget(30, $row['ai_clicks'], $row['direct_visits']),
                $row['hidden'],
                $day
            );
            $hidden += $row['hidden'];
        }
        $this->assertSame($summary['hidden_clicks'], $hidden);
        $this->assertSame($hidden, $truth['hidden']['totals']['hidden']);
        $this->assertSame($summary['hidden_landings'], $truth['hidden']['totals']['hidden_sampled']);
        // Confirmed truth = catalogue-source visit rows written (the planted candidate's visits left out).
        $confirmed = 0;
        foreach ($this->rows('panth_aiv_visit') as $row) {
            $confirmed += strncmp($row['source_code'], 'cand:', 5) === 0 ? 0 : 1;
        }
        $this->assertSame($confirmed, $truth['hidden']['totals']['confirmed']);
        $this->assertGreaterThan(285, $summary['true_hidden_share_permille']);
        $this->assertLessThan(315, $summary['true_hidden_share_permille']);
        $this->assertNull($truth['bot_stop']);
        $this->assertNull($truth['plant']);
    }

    public function testLandingsAreSampledWithTheCollectorRate(): void
    {
        $this->sampleRate = 0;
        $summary = $this->simulator()->simulate(self::options(['hidden_share' => 30]));
        $this->assertArrayNotHasKey('panth_aiv_landing', $this->inserted);
        $this->assertGreaterThan(0, $summary['hidden_clicks']);
        $this->assertSame(0, $summary['truth']['landing_sample_permille']);

        $this->setUp();
        $this->sampleRate = 100;
        $summary = $this->simulator()->simulate(self::options(['hidden_share' => 30]));
        $this->assertSame($summary['hidden_clicks'], $summary['hidden_landings']);
        $this->assertSame(1000, $summary['truth']['landing_sample_permille']);
    }

    public function testLegacyRunRecordsItsHiddenTruthToo(): void
    {
        $summary = $this->simulator()->simulate(self::options());
        $this->assertNull($summary['hidden_share']);
        $this->assertSame('legacy', $summary['truth']['hidden']['mode']);
        $this->assertSame($summary['hidden_clicks'], $summary['truth']['hidden']['totals']['hidden']);
    }

    /**
     * @dataProvider invalidPlantProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPlantProvider')]
    public function testInvalidPlantOptionsAreRejectedBeforeWriting(array $overrides, string $message): void
    {
        try {
            $this->simulator()->simulate(self::options($overrides));
            $this->fail('Expected an exception.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertSame([], $this->inserted);
        $this->assertSame([], $this->saved);
    }

    /**
     * @return array<string, array>
     */
    public static function invalidPlantProvider(): array
    {
        return [
            'share above 100' => [['hidden_share' => 101], 'from 0 to 100'],
            'negative share' => [['hidden_share' => -1], 'from 0 to 100'],
            'unknown plant' => [['plant' => 'sd-3x'], 'sd-3x'],
            'unknown scenario lists bot-stops' => [['scenario' => 'bot-starts'], 'bot-stops'],
        ];
    }

    public function testBotStopsScenarioDropsTheBusiestCrawlerFromTwoPmOnTheLastDay(): void
    {
        $summary = $this->simulator()->simulate(self::options(['scenario' => 'bot-stops']));
        $this->assertSame([
            'bot_code' => 'gptbot',
            'series' => 'bot:gptbot',
            'stop_at' => '2026-03-03 14:00:00',
            'removed_hits' => $summary['bot_stop']['removed_hits'],
        ], $summary['bot_stop']);
        $this->assertGreaterThan(30, $summary['bot_stop']['removed_hits']);
        $this->assertSame($summary['bot_stop'], $this->saved[0][1]['bot_stop']);
        $lastBefore = '';
        foreach ($this->rows('panth_aiv_hit') as $row) {
            if ($row['bot_code'] === 'gptbot') {
                $this->assertLessThan('2026-03-03 14:00:00', $row['created_at']);
                $lastBefore = max($lastBefore, $row['created_at']);
            }
        }
        $this->assertStringStartsWith('2026-03-03 13:', $lastBefore);
        $this->assertNull($summary['fix']);
        $this->assertSame([], $this->rowInserts);
    }

    public function testSd2xPlantBoostsProductsWithCompleteStructuredData(): void
    {
        $this->results['fetchAll']['url_rewrite'] = self::productRewrites();
        $requested = [];
        $this->features->method('features')->willReturnCallback(function (int $store, array $ids) use (&$requested) {
            $requested[] = [$store, $ids];
            $out = [];
            foreach ($ids as $id) {
                // Odd IDs complete, even ones three of four properties; 120 has no value at all.
                if ($id !== 120) {
                    $out[$id] = ['sd_complete' => $id % 2 === 1 ? 1.0 : 0.75, 'desc_words' => 4.2];
                }
            }
            return $out;
        });
        $summary = $this->simulator()->simulate(self::options(['plant' => 'sd-2x']));

        $this->assertCount(1, $requested);
        $this->assertSame(1, $requested[0][0]);
        $this->assertSame(range(101, 120), $requested[0][1]);
        $plant = $summary['plant'];
        $this->assertSame('sd-2x', $plant['name']);
        $this->assertSame(20, $plant['products']);
        $this->assertSame(19, $plant['with_feature']);
        // Boosted = real complete (odd IDs) plus the simulated-only overlay of seed 7 (40% of the 19 with a value).
        $overlay = SimulatedOverlay::select(range(101, 119), 7);
        $this->assertNotSame([], array_diff($overlay, range(101, 119, 2)), 'the overlay adds even IDs');
        $this->assertSame($overlay, $plant['overlay']);
        $this->assertSame([['save', 1, 7, $overlay]], $this->overlayCalls);
        $expected = array_values(array_unique(array_merge(range(101, 119, 2), $overlay)));
        sort($expected);
        $this->assertSame($expected, $plant['complete']);
        $this->assertNull($plant['warning']);
        $this->assertArrayNotHasKey('boost_paths', $plant);
        $this->assertGreaterThan(0, $plant['extra_fetches']);
        $this->assertSame($plant, $this->saved[0][1]['plant']);

        // Live / search hits on complete products are doubled against the same seed's control run.
        $boosted = $this->liveSearchProductHits(true);
        $this->setUp();
        $this->results['fetchAll']['url_rewrite'] = self::productRewrites();
        $control = $this->simulator()->simulate(self::options(['plant' => 'none']));
        $this->assertSame([], $control['plant']['complete']);
        $this->assertSame([], $control['plant']['overlay'], 'no feature values in the control stub, no overlay');
        $this->assertSame(0, $control['plant']['extra_fetches']);
        $this->assertSame(2 * $this->liveSearchProductHits(true), $boosted);
    }

    /**
     * Live and search bot hits on odd-numbered (complete) products in the inserted rows
     *
     * @param bool $complete
     * @return int
     */
    private function liveSearchProductHits(bool $complete): int
    {
        $count = 0;
        foreach ($this->rows('panth_aiv_hit') as $row) {
            if (!in_array($row['category'], ['live', 'search'], true)
                || !preg_match('#^/product-(\d+)\.html$#', $row['path'], $m)
            ) {
                continue;
            }
            $count += ((100 + (int) $m[1]) % 2 === 1) === $complete ? 1 : 0;
        }
        return $count;
    }

    public function testPlantShufflesProductPopularityPerSeed(): void
    {
        $this->results['fetchAll']['url_rewrite'] = self::productRewrites();
        $this->simulator()->simulate(self::options(['plant' => 'none']));
        $shuffled = $this->rows('panth_aiv_hit');
        $this->setUp();
        $this->results['fetchAll']['url_rewrite'] = self::productRewrites();
        $this->simulator()->simulate(self::options());
        $plain = $this->rows('panth_aiv_hit');
        $this->assertCount(count($plain), $shuffled);
        $this->assertNotSame(array_column($plain, 'path'), array_column($shuffled, 'path'));
    }

    public function testPlantWithoutFeatureValuesPlantsNothingAndSaysWhy(): void
    {
        $this->results['fetchAll']['url_rewrite'] = self::productRewrites();
        $this->features->method('features')->willReturn([]);
        $summary = $this->simulator()->simulate(self::options(['plant' => 'sd-2x']));
        $this->assertSame([], $summary['plant']['complete']);
        $this->assertSame(0, $summary['plant']['extra_fetches']);
        $this->assertStringContainsString('nothing planted', (string) $summary['plant']['warning']);
        $this->assertGreaterThan(0, $summary['hits']);
    }

    public function testPlantSurvivesAFailingFeatureExtractor(): void
    {
        $this->results['fetchAll']['url_rewrite'] = self::productRewrites();
        $this->features->method('features')->willThrowException(new \RuntimeException('no catalog'));
        $summary = $this->simulator()->simulate(self::options(['plant' => 'sd-2x']));
        $this->assertStringContainsString('no catalog', (string) $summary['plant']['warning']);
        $this->assertSame(0, $summary['plant']['extra_fetches']);
    }

    public function testPlantWarnsWhenEveryProductIsComplete(): void
    {
        $this->results['fetchAll']['url_rewrite'] = self::productRewrites(6);
        $this->features->method('features')->willReturnCallback(
            static fn(int $store, array $ids): array => array_fill_keys($ids, ['sd_complete' => 1.0])
        );
        $summary = $this->simulator()->simulate(self::options(['plant' => 'sd-2x']));
        $this->assertCount(6, $summary['plant']['complete']);
        $this->assertStringContainsString('no contrast', (string) $summary['plant']['warning']);
    }

    public function testSimulatedHourlySliceIsRolledUpForThePeriod(): void
    {
        $calls = [];
        $this->hourly->method('rollHours')->willReturnCallback(function ($from, $to, $sim) use (&$calls): int {
            $calls[] = [$from, $to, $sim];
            return 72;
        });
        $summary = $this->simulator()->simulate(self::options());
        $this->assertSame([['2026-03-01 00:00:00', '2026-03-03 23:00:00', true]], $calls);
        $this->assertSame(72, $summary['hourly_rolled']);
        $this->assertNull($summary['hourly_failed']);
    }

    public function testHourlyRollupFailureIsReportedNotThrown(): void
    {
        $this->hourly->method('rollHours')->willThrowException(new \RuntimeException('hourly boom'));
        $summary = $this->simulator()->simulate(self::options());
        $this->assertSame('hourly boom', $summary['hourly_failed']);
        $this->assertSame(0, $summary['hourly_rolled']);
        $this->assertSame(3, $summary['rolled_up']);
    }

    public function testTruthFileFailureIsReportedNotThrown(): void
    {
        $this->truthStore = $this->createStub(TruthStore::class);
        $this->truthStore->method('save')->willThrowException(new \RuntimeException('read-only var'));
        $summary = $this->simulator()->simulate(self::options());
        $this->assertNull($summary['truth_file']);
        $this->assertSame('read-only var', $summary['truth_error']);
        $this->assertGreaterThan(0, $summary['hits']);
    }

    public function testForceAlsoReplacesTheSimulatedHourlySliceOfTheStore(): void
    {
        $this->results['fetchOne']['panth_aiv_hit'] = '12';
        $summary = $this->simulator()->simulate(self::options(['force' => true]));
        $this->assertContains(['panth_aiv_hourly', [
            'is_simulated = ?' => 1,
            'store_id = ?' => 1,
            'hour >= ?' => '2026-03-01 00:00:00',
            'hour <= ?' => '2026-03-03 23:59:59',
        ]], $this->deletes);
        $this->assertSame(2, $summary['replaced']['panth_aiv_hourly']);
    }

    public function testPurgeCoversEveryLearningTableAndRemovesTheTruthFiles(): void
    {
        $this->truthStore->method('clear')->willReturn(true);
        $summary = $this->simulator()->purge();
        foreach ([
            'panth_aiv_hourly', 'panth_aiv_model', 'panth_aiv_baseline', 'panth_aiv_alert',
            'panth_aiv_series_tuning', 'panth_aiv_estimate_daily', 'panth_aiv_product_score', 'panth_aiv_ip_range',
        ] as $table) {
            $this->assertContains([$table, ['is_simulated = ?' => 1]], $this->deletes, $table);
        }
        $this->assertTrue($summary['truth_removed']);
    }

    public function testPurgeSurvivesATruthFileError(): void
    {
        $this->truthStore->method('clear')->willThrowException(new \RuntimeException('busy'));
        $lines = [];
        $summary = $this->simulator()->purge(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $this->assertFalse($summary['truth_removed']);
        $this->assertContains('Could not remove the simulator truth files: busy', $lines);
    }

    public function testDayAndHiddenTruthHandComputed(): void
    {
        $day = Simulator::dayTruth([
            'clicks' => 40, 'hidden' => 18, 'hidden_sampled' => 5, 'visits' => 50, 'candidate_visits' => 3,
            'landings' => 31,
        ]);
        // 50 visit rows - 3 candidate = 47 confirmed; 40 - 18 = 22 visible clicks, so 25 direct visits.
        $this->assertSame([
            'ai_clicks' => 40, 'hidden' => 18, 'hidden_sampled' => 5, 'confirmed' => 47, 'direct_visits' => 25,
            'candidate_visits' => 3, 'landings' => 31,
        ], $day);
        $other = ['ai_clicks' => 30, 'hidden' => 9, 'hidden_sampled' => 2, 'confirmed' => 41, 'direct_visits' => 20,
            'candidate_visits' => 0, 'landings' => 20];
        $truth = Simulator::hiddenTruth(30, ['2026-03-01' => $day, '2026-03-02' => $other]);
        $this->assertSame('share', $truth['mode']);
        $this->assertSame(
            ['ai_clicks' => 70, 'hidden' => 27, 'hidden_sampled' => 7, 'confirmed' => 88, 'direct_visits' => 45],
            $truth['totals']
        );
        // 27 / (88 + 27) = 0.23478 -> 235 per mille.
        $this->assertSame(235, $truth['true_share_permille']);
        $this->assertSame(0, Simulator::hiddenTruth(null, [])['true_share_permille']);
        $this->assertSame('legacy', Simulator::hiddenTruth(null, [])['mode']);
        // 1 / 8 = 0.125 -> 125; 1 / 3 = 333.3 -> 333; 2 / 3 = 666.7 -> 667 (half up).
        $row = ['ai_clicks' => 0, 'hidden_sampled' => 0, 'direct_visits' => 0];
        $this->assertSame(125, Simulator::hiddenTruth(1, [$row + ['hidden' => 1, 'confirmed' => 7]])['true_share_permille']);
        $this->assertSame(333, Simulator::hiddenTruth(1, [$row + ['hidden' => 1, 'confirmed' => 2]])['true_share_permille']);
        $this->assertSame(667, Simulator::hiddenTruth(1, [$row + ['hidden' => 2, 'confirmed' => 1]])['true_share_permille']);
    }

    /**
     * Fingerprint of a plain 3-day run with 5 orders, recorded on the 1.3 foundation code (581be85),
     * which has no agent simulation: a run without --webmcp-sessions must stay byte for byte the same
     */
    private const PLAIN_RUN_FINGERPRINT = 'da0db2f1fdbb3ec33b65e511386e0c7bf854b294';

    private const AGENT_TABLE = 'panth_aiv_agent_daily#dup:calls,errors,sessions';
    private const ORDER_TABLE = 'panth_aiv_order#dup:order_id';

    /**
     * Forget every write recorded so far (second run in the same test)
     *
     * @return void
     */
    private function resetWrites(): void
    {
        $this->inserted = [];
        $this->deletes = [];
        $this->saved = [];
        $this->rowInserts = [];
        $this->overlayCalls = [];
        $this->candidates = [];
        $this->candidateRows = [];
        $this->inserts = 0;
    }

    /**
     * Existing orders of store 1 for --with-orders: IDs from $newest down, one hour apart
     *
     * @param int $count
     * @param int $newest
     * @return void
     */
    private function orders(int $count, int $newest = 1000): void
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = [
                'entity_id' => (string) ($newest - $i),
                'created_at' => gmdate('Y-m-d H:i:s', 1772488800 - $i * 3600),
            ];
        }
        $this->results['fetchAll']['sales_order'] = $rows;
    }

    /**
     * Agent rows written by the last run, flattened
     *
     * @return array<int, array<string, mixed>>
     */
    private function agentRows(): array
    {
        $rows = [];
        foreach ($this->inserted[self::AGENT_TABLE] ?? [] as $chunk) {
            foreach ($chunk as $row) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    public function testRunWithoutAgentSessionsIsUnchanged(): void
    {
        $this->orders(5);
        $summary = $this->simulator()->simulate(self::options(['with_orders' => 5]));
        $this->assertArrayNotHasKey('webmcp', $summary);
        $this->assertArrayNotHasKey('webmcp', $summary['truth']);
        $this->assertArrayNotHasKey(self::AGENT_TABLE, $this->inserted);
        $fingerprint = sha1((string) json_encode([$this->inserted, $summary, $this->saved, $this->rowInserts]));
        $this->assertSame(self::PLAIN_RUN_FINGERPRINT, $fingerprint);

        // An explicit 0 is the same run.
        $this->resetWrites();
        $again = $this->simulator()->simulate(self::options(['with_orders' => 5, 'webmcp_sessions' => 0]));
        $this->assertSame(
            $fingerprint,
            sha1((string) json_encode([$this->inserted, $again, $this->saved, $this->rowInserts]))
        );
    }

    public function testAgentSessionsAddAgentRowsAndLeaveEveryOtherRowAlone(): void
    {
        $this->orders(40);
        $plain = $this->simulator()->simulate(self::options(['with_orders' => 40]));
        $plainInserted = $this->inserted;
        $plainOrders = array_column($plainInserted[self::ORDER_TABLE][0], null, 'order_id');
        $plainTruth = $this->saved[0][1];

        $this->resetWrites();
        $summary = $this->simulator()->simulate(self::options(['with_orders' => 40, 'webmcp_sessions' => 300]));

        $other = $this->inserted;
        unset($other[self::AGENT_TABLE], $other[self::ORDER_TABLE], $plainInserted[self::ORDER_TABLE]);
        $this->assertSame($plainInserted, $other, 'hits, visits and landings do not change');
        $this->assertSame(40, $summary['orders']);
        foreach ($this->inserted[self::ORDER_TABLE][0] as $row) {
            if ($row['channel'] !== 'webmcp') {
                $this->assertSame($plainOrders[$row['order_id']], $row, 'referral rows do not change');
            }
        }
        $withoutAgents = $summary;
        unset($withoutAgents['webmcp'], $withoutAgents['truth'], $plain['truth']);
        $this->assertSame($plain, $withoutAgents);
        $truth = $this->saved[0][1];
        $this->assertSame($summary['webmcp'], $truth['webmcp']);
        unset($truth['webmcp']);
        $this->assertSame($plainTruth, $truth);
    }

    public function testAgentRowsHaveTheTableShapeAndTheExactSessionTotal(): void
    {
        $lines = [];
        $summary = $this->simulator()->simulate(
            self::options(['webmcp_sessions' => 300]),
            null,
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            }
        );
        $rows = $this->agentRows();
        $this->assertNotEmpty($rows);
        $tools = [];
        $days = [];
        foreach ($rows as $row) {
            $this->assertSame(
                ['day', 'store_id', 'tool', 'calls', 'errors', 'sessions', 'is_simulated'],
                array_keys($row)
            );
            $this->assertSame(1, $row['is_simulated']);
            $this->assertSame(1, $row['store_id']);
            $this->assertLessThanOrEqual($row['calls'], $row['errors']);
            $days[$row['day']] = true;
            $tools[$row['tool']] = ($tools[$row['tool']] ?? 0) + $row['calls'];
        }
        $this->assertSame(['2026-03-01', '2026-03-02', '2026-03-03'], array_keys($days));
        $this->assertSame(300, array_sum(array_column($rows, 'sessions')));
        $this->assertGreaterThan($tools['get_product'], $tools['search_products']);
        $this->assertGreaterThan($tools['get_cart'], $tools['get_product']);
        $this->assertGreaterThan($tools['add_to_cart'], $tools['get_cart']);
        $agents = $summary['webmcp'];
        $this->assertSame(300, $agents['sessions']);
        $this->assertSame(array_sum(array_column($rows, 'calls')), $agents['calls']);
        $this->assertSame(array_sum(array_column($rows, 'errors')), $agents['errors']);
        $this->assertSame(count($rows), $agents['rows']);
        $this->assertSame(0, $agents['orders']);
        $this->assertSame($tools['search_products'], $agents['tools']['search_products']['calls']);
        $this->assertContains('Generated 300 simulated agent session(s).', $lines);
        // Rows of the same seed are the same; another seed gives other rows.
        $this->resetWrites();
        $this->simulator()->simulate(self::options(['webmcp_sessions' => 300]));
        $this->assertSame($rows, $this->agentRows());
        $this->resetWrites();
        $this->simulator()->simulate(self::options(['webmcp_sessions' => 300, 'seed' => 8]));
        $this->assertNotSame($rows, $this->agentRows());
    }

    public function testAgentOrdersAreASmallShareShapedLikeTheObserverRows(): void
    {
        $this->orders(200);
        $summary = $this->simulator()->simulate(self::options(['with_orders' => 200, 'webmcp_sessions' => 300]));
        $rows = $this->inserted[self::ORDER_TABLE][0];
        $agentRows = array_values(array_filter($rows, static fn(array $row) => $row['channel'] === 'webmcp'));
        $this->assertSame(200, $summary['orders']);
        $this->assertSame(count($agentRows), $summary['webmcp']['orders']);
        $this->assertSame(count($agentRows), $this->saved[0][1]['webmcp']['orders']);
        $this->assertGreaterThan(0, count($agentRows));
        $this->assertLessThan(30, count($agentRows), 'a small share');
        foreach ($agentRows as $row) {
            $this->assertSame(1, $row['is_simulated']);
            $this->assertSame('webmcp', $row['first_source']);
            $this->assertSame('webmcp', $row['last_source']);
            $this->assertNull($row['landing_path']);
            $this->assertNull($row['probability']);
            $this->assertLessThanOrEqual($row['last_at'], $row['first_at']);
            $this->assertLessThanOrEqual($row['created_at'], $row['last_at']);
        }
        foreach ($rows as $row) {
            $this->assertContains($row['channel'], ['referral', 'webmcp']);
        }
    }

    public function testNoMoreAgentOrdersThanAgentSessions(): void
    {
        $this->orders(200);
        $summary = $this->simulator()->simulate(self::options(['with_orders' => 200, 'webmcp_sessions' => 1]));
        $channels = array_count_values(array_column($this->inserted[self::ORDER_TABLE][0], 'channel'));
        $this->assertSame(1, $channels['webmcp'] ?? 0);
        $this->assertSame(1, $summary['webmcp']['orders']);
    }

    public function testInvalidAgentSessionCountIsRejectedBeforeWriting(): void
    {
        try {
            $this->simulator()->simulate(self::options(['webmcp_sessions' => 100001]));
            $this->fail('Expected an exception.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('Invalid simulator options', $e->getMessage());
        }
        $this->assertSame([], $this->inserted);
    }

    public function testPurgeScopesClearSimulatedAgentRows(): void
    {
        $this->simulator()->purge();
        $this->assertContains(['panth_aiv_agent_daily', ['is_simulated = ?' => 1]], $this->deletes);

        $this->resetWrites();
        $this->results['fetchOne']['panth_aiv_hit'] = '1';
        $summary = $this->simulator()->purgeStore(2);
        $this->assertContains(
            ['panth_aiv_agent_daily', ['is_simulated = ?' => 1, 'store_id = ?' => 2]],
            $this->deletes
        );
        $this->assertNotContains(['panth_aiv_agent_daily', ['is_simulated = ?' => 1]], $this->deletes);
        $this->assertSame(2, $summary['deleted']['panth_aiv_agent_daily']);
    }

    public function testForceAlsoReplacesTheAgentRowsOfThePeriod(): void
    {
        $this->results['fetchOne']['panth_aiv_hit'] = '12';
        $summary = $this->simulator()->simulate(self::options(['force' => true, 'webmcp_sessions' => 20]));
        $this->assertContains(['panth_aiv_agent_daily', [
            'is_simulated = ?' => 1,
            'store_id = ?' => 1,
            'day >= ?' => '2026-03-01',
            'day <= ?' => '2026-03-03',
        ]], $this->deletes);
        $this->assertSame(2, $summary['replaced']['panth_aiv_agent_daily']);
        $this->assertSame(20, array_sum(array_column($this->agentRows(), 'sessions')));
    }

    public function testForceWithoutEarlierAgentRowsKeepsTheReplacedSummary(): void
    {
        $this->results['fetchOne']['panth_aiv_hit'] = '12';
        $connection = $this->createStub(AdapterInterface::class);
        // The shared stub answers 2 for every delete; count zero agent rows through a fresh delete stub.
        $deletes = [];
        $base = $this->connection;
        foreach (['isTableExists', 'select', 'insertMultiple', 'insertOnDuplicate', 'insert', 'fetchOne', 'fetchAll',
            'fetchCol', 'fetchRow'] as $method) {
            $connection->method($method)->willReturnCallback(
                static fn(...$args) => $base->$method(...$args)
            );
        }
        $connection->method('delete')->willReturnCallback(function ($table, $where) use (&$deletes) {
            $deletes[] = $table;
            return $table === 'panth_aiv_agent_daily' ? 0 : 2;
        });
        $this->connection = $connection;
        $summary = $this->simulator()->simulate(self::options(['force' => true]));
        $this->assertContains('panth_aiv_agent_daily', $deletes);
        $this->assertArrayNotHasKey('panth_aiv_agent_daily', $summary['replaced']);
    }
}
