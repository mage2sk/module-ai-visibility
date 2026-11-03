<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Service\Learning\ModelStore;
use PHPUnit\Framework\TestCase;

/**
 * ModelStore against an in-memory panth_aiv_model table (the fake adapter understands exactly the
 * statements ModelStore issues).
 */
class ModelStoreTest extends TestCase
{
    private const BASE = ModelStoreInterface::MODEL_BASELINES;
    private const READY = ModelStoreInterface::MODEL_READINESS;

    /**
     * Stored rows by model_id
     *
     * @var array<int, array<string, mixed>>
     */
    private array $table = [];

    private int $autoId = 0;

    /**
     * @var string[]
     */
    private array $transactions = [];

    private string $now = '2026-11-02 04:50:00';

    private bool $failInsert = false;

    protected function setUp(): void
    {
        $this->table = [];
        $this->autoId = 0;
        $this->transactions = [];
        $this->failInsert = false;
    }

    public function testNothingStoredMeansBuiltInDefaults(): void
    {
        $store = $this->store();

        $this->assertNull($store->active(self::BASE, 1));
        $this->assertNull($store->current(self::BASE, 1));
        $this->assertSame([], $store->list());
        $this->assertFalse($store->rollback(self::BASE, 1));
        $this->assertSame(0, $store->reset(self::BASE, 1));
    }

    public function testLearningRunsUpdateOneRowInPlace(): void
    {
        $store = $this->store();

        $this->assertSame(1, $store->save(self::BASE, 1, 'learning', [], ['days' => 3], 72, 432));
        $this->now = '2026-11-03 04:50:00';
        $this->assertSame(1, $store->save(self::BASE, 1, 'learning', [], ['days' => 4], 96, 408));

        $this->assertCount(1, $this->table);
        $this->assertNull($store->active(self::BASE, 1), 'a learning model never replaces the defaults');
        $current = $store->current(self::BASE, 1);
        $this->assertSame('learning', $current['status']);
        $this->assertSame(1, $current['version']);
        $this->assertSame(96, $current['data_points']);
        $this->assertSame(408, $current['needed']);
        $this->assertSame(['days' => 4], $current['metrics']);
        $this->assertSame('2026-11-03 04:50:00', $current['trained_at']);
        $this->assertNull($current['activated_at']);
    }

    public function testActivatingRetiresTheLearningRowAndDecodesParams(): void
    {
        $store = $this->store();
        $store->save(self::BASE, 1, 'learning', [], [], 10, 50);

        $version = $store->save(self::BASE, 1, 'active', ['w' => [1.5, 2]], ['fit' => 0.9], 600, 25);

        $this->assertSame(2, $version);
        $active = $store->active(self::BASE, 1);
        $this->assertSame(2, $active['version']);
        $this->assertSame(['w' => [1.5, 2]], $active['params']);
        $this->assertSame(0, $active['needed'], 'an active model needs nothing more');
        $this->assertSame($this->now, $active['activated_at']);
        $this->assertSame(['retired', 'active'], $this->statuses(self::BASE, 1));
        $this->assertSame(['begin', 'commit', 'begin', 'commit'], $this->transactions);
    }

    public function testFallingBackToLearningRetiresTheActiveVersion(): void
    {
        $store = $this->store();
        $store->save(self::BASE, 1, 'active', ['a' => 1], [], 600, 0);

        $this->assertSame(2, $store->save(self::BASE, 1, 'learning', [], [], 5, 95));

        $this->assertNull($store->active(self::BASE, 1));
        $this->assertSame(['retired', 'learning'], $this->statuses(self::BASE, 1));
        $this->assertSame(95, $store->current(self::BASE, 1)['needed']);
    }

    public function testRollbackReactivatesThePreviousActiveVersion(): void
    {
        $store = $this->store();
        $store->save(self::BASE, 1, 'active', ['v' => 1], [], 100, 0);
        $store->save(self::BASE, 1, 'learning', [], [], 1, 9);
        $store->save(self::BASE, 1, 'active', ['v' => 3], [], 300, 0);

        $this->assertTrue($store->rollback(self::BASE, 1));
        $this->assertSame(['v' => 1], $store->active(self::BASE, 1)['params'], 'the learning version is skipped');
        $this->assertSame(['active', 'retired', 'retired'], $this->statuses(self::BASE, 1));

        $this->assertFalse($store->rollback(self::BASE, 1), 'nothing older was ever active');
        $this->assertSame(['v' => 1], $store->active(self::BASE, 1)['params'], 'a failed rollback changes nothing');
    }

    public function testRollbackFromLearningRestoresTheLastActiveVersion(): void
    {
        $store = $this->store();
        $store->save(self::BASE, 1, 'active', ['v' => 1], [], 100, 0);
        $store->save(self::BASE, 1, 'learning', [], [], 1, 9);

        $this->assertTrue($store->rollback(self::BASE, 1));

        $this->assertSame(1, $store->active(self::BASE, 1)['version']);
        $this->assertSame(['active', 'retired'], $this->statuses(self::BASE, 1));
    }

    public function testResetRetiresEverythingAndRollbackUndoesIt(): void
    {
        $store = $this->store();
        $store->save(self::BASE, 1, 'active', ['v' => 1], [], 100, 0);
        $store->save(self::BASE, 1, 'active', ['v' => 2], [], 200, 0);

        $this->assertSame(1, $store->reset(self::BASE, 1));

        $this->assertNull($store->active(self::BASE, 1));
        $this->assertNull($store->current(self::BASE, 1));
        $this->assertCount(2, $this->table, 'history is kept');

        $this->assertTrue($store->rollback(self::BASE, 1));
        $this->assertSame(2, $store->active(self::BASE, 1)['version']);
    }

    public function testNextTrainingAfterResetGetsANewVersion(): void
    {
        $store = $this->store();
        $store->save(self::BASE, 1, 'active', [], [], 100, 0);
        $store->reset(self::BASE, 1);

        $this->assertSame(2, $store->save(self::BASE, 1, 'learning', [], [], 1, 9));
        $this->assertSame(['retired', 'learning'], $this->statuses(self::BASE, 1));
    }

    public function testAtMostTenVersionsAreKept(): void
    {
        $store = $this->store();
        for ($i = 1; $i <= 12; $i++) {
            $this->assertSame($i, $store->save(self::BASE, 1, 'active', ['v' => $i], [], $i, 0));
        }

        $versions = array_map(static fn (array $row): int => (int)$row['version'], $this->rows(self::BASE, 1));
        $this->assertSame(range(3, 12), $versions);
        $this->assertSame(12, $store->active(self::BASE, 1)['version']);
    }

    public function testGroupsAreSeparatedByModelStoreAndSimulatedFlag(): void
    {
        $store = $this->store();
        $store->save(self::BASE, 1, 'active', ['real' => 1], [], 1, 0);
        $store->save(self::BASE, 1, 'active', ['sim' => 1], [], 1, 0, true);
        $store->save(self::BASE, 2, 'learning', [], [], 1, 5);
        $store->save(self::READY, 1, 'active', ['r' => 1], [], 1, 0);

        $this->assertSame(['real' => 1], $store->active(self::BASE, 1)['params']);
        $this->assertSame(['sim' => 1], $store->active(self::BASE, 1, true)['params']);
        $this->assertNull($store->active(self::BASE, 2));
        $this->assertSame(1, $store->active(self::BASE, 1, true)['version'], 'own version sequence');

        $store->reset(self::BASE, 1, true);
        $this->assertNotNull($store->active(self::BASE, 1), 'resetting simulated rows leaves real ones alone');
        $this->assertNotNull($store->active(self::READY, 1));
    }

    public function testListIsNewestFirstWithoutParamsAndOnlyOneSimulatedFlag(): void
    {
        $store = $this->store();
        $store->save(self::BASE, 1, 'active', ['big' => 1], ['fit' => 1], 1, 0);
        $store->save(self::BASE, 1, 'active', ['big' => 2], ['fit' => 2], 2, 0);
        $store->save(self::READY, 2, 'learning', [], [], 3, 7);
        $store->save(self::BASE, 1, 'active', [], [], 1, 0, true);

        $rows = $store->list();

        $this->assertSame(
            [['baselines', 1, 2, 'active'], ['baselines', 1, 1, 'retired'], ['readiness', 2, 1, 'learning']],
            array_map(
                static fn (array $r): array => [$r['model_code'], $r['store_id'], $r['version'], $r['status']],
                $rows
            )
        );
        $this->assertArrayNotHasKey('params', $rows[0]);
        $this->assertSame(['fit' => 2], $rows[0]['metrics']);
        $this->assertCount(1, $store->list(self::READY));
        $this->assertCount(2, $store->list(null, 1));
        $this->assertCount(1, $store->list(null, null, true));
        $this->assertCount(1, $store->list(null, null, false, 0), 'limit is clamped to at least 1');
    }

    public function testPruneRemovesRetiredVersionsBeyondTheLimitPerGroup(): void
    {
        for ($v = 1; $v <= 13; $v++) {
            $this->seed(self::BASE, 1, $v, $v === 13 ? 'active' : 'retired');
        }
        for ($v = 1; $v <= 3; $v++) {
            $this->seed(self::READY, 1, $v, 'retired');
        }

        $this->assertSame(3, $this->store()->prune());

        $versions = array_map(static fn (array $row): int => (int)$row['version'], $this->rows(self::BASE, 1));
        $this->assertSame(range(4, 13), $versions);
        $this->assertCount(3, $this->rows(self::READY, 1));
    }

    public function testInvalidJsonIsReadAsEmptyArrays(): void
    {
        $this->seed(self::BASE, 1, 1, 'active', '{broken', 'null');

        $active = $this->store()->active(self::BASE, 1);

        $this->assertSame([], $active['params']);
        $this->assertSame([], $active['metrics']);
    }

    public function testUnknownCodeOrStatusIsRejected(): void
    {
        $store = $this->store();
        $this->assertNull($store->current('nope', 1));
        $this->assertNull($store->active('nope', 1));

        foreach ([
            static fn () => $store->save('nope', 1, 'active', [], [], 0, 0),
            static fn () => $store->save(self::BASE, 1, 'retired', [], [], 0, 0),
            static fn () => $store->reset('nope', 1),
            static fn () => $store->rollback('nope', 1),
        ] as $call) {
            try {
                $call();
                $this->fail('InvalidArgumentException expected');
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame([], $this->table);
    }

    public function testFailedWriteRollsBackAndRethrows(): void
    {
        $store = $this->store();
        $store->save(self::BASE, 1, 'active', [], [], 1, 0);
        $this->failInsert = true;

        try {
            $store->save(self::BASE, 1, 'active', [], [], 2, 0);
            $this->fail('exception expected');
        } catch (\RuntimeException $e) {
            $this->assertSame('insert failed', $e->getMessage());
        }
        $this->assertSame('rollback', end($this->transactions));
    }

    public function testReadsAreCachedUntilTheNextWrite(): void
    {
        $store = $this->store();
        $store->save(self::BASE, 1, 'active', ['v' => 1], [], 1, 0);
        $this->assertSame(1, $store->active(self::BASE, 1)['version']);

        // A row changed behind the store's back is not seen within the same process...
        $this->seed(self::BASE, 1, 9, 'active');
        $this->assertSame(1, $store->active(self::BASE, 1)['version']);

        // ...until this store writes again.
        $store->reset(self::BASE, 1);
        $this->assertNull($store->current(self::BASE, 1));
    }

    public function testCurrentRowPrefersActiveThenNewestVersion(): void
    {
        $rows = [
            ['model_id' => 1, 'version' => 1, 'status' => 'active'],
            ['model_id' => 2, 'version' => 2, 'status' => 'learning'],
            ['model_id' => 3, 'version' => 3, 'status' => 'retired'],
        ];
        $this->assertSame(1, ModelStore::currentRow($rows)['model_id']);
        $rows[0]['status'] = 'learning';
        $this->assertSame(2, ModelStore::currentRow($rows)['model_id']);
        $this->assertNull(ModelStore::currentRow([['model_id' => 1, 'version' => 1, 'status' => 'retired']]));
    }

    /**
     * Regression (deep test F5-3): rolled back v3 -> v2, then Reset (everything retired), then Roll back again:
     * the previous active version is v2 (activated last), not v3 that the merchant rolled away from.
     */
    public function testRollbackTargetIsTheMostRecentlyActivatedVersion(): void
    {
        $rows = [
            ['model_id' => 1, 'version' => 1, 'status' => 'retired', 'activated_at' => '2026-10-01 04:50:00'],
            ['model_id' => 2, 'version' => 2, 'status' => 'retired', 'activated_at' => '2026-10-05 10:00:00'],
            ['model_id' => 3, 'version' => 3, 'status' => 'retired', 'activated_at' => '2026-10-03 04:50:00'],
        ];
        $this->assertSame(2, ModelStore::rollbackTarget($rows)['version']);

        // v2 active again after the rollback: the next rollback goes further back (v1), never forward to v3
        $rows[1]['status'] = 'active';
        $this->assertSame(1, ModelStore::rollbackTarget($rows)['version']);

        // same activation time: the newer version wins
        $tie = [
            ['model_id' => 1, 'version' => 1, 'status' => 'retired', 'activated_at' => '2026-10-01 04:50:00'],
            ['model_id' => 2, 'version' => 2, 'status' => 'retired', 'activated_at' => '2026-10-01 04:50:00'],
        ];
        $this->assertSame(2, ModelStore::rollbackTarget($tie)['version']);
    }

    public function testRollbackTargetIdsToPruneAndNextVersion(): void
    {
        $rows = [
            ['model_id' => 1, 'version' => 1, 'status' => 'retired', 'activated_at' => '2026-10-01 04:50:00'],
            ['model_id' => 2, 'version' => 2, 'status' => 'retired', 'activated_at' => null],
            ['model_id' => 3, 'version' => 3, 'status' => 'active', 'activated_at' => '2026-10-08 04:50:00'],
        ];
        $this->assertSame(1, ModelStore::rollbackTarget($rows)['model_id']);
        $this->assertSame([], ModelStore::idsToPrune($rows));
        $this->assertSame(4, ModelStore::nextVersion($rows));
        $this->assertSame(1, ModelStore::nextVersion([]));

        $many = [];
        for ($v = 1; $v <= 12; $v++) {
            $many[] = ['model_id' => $v, 'version' => $v, 'status' => $v === 1 ? 'active' : 'retired'];
        }
        // v1 is beyond the newest ten but not retired, so only v2 goes
        $this->assertSame([2], ModelStore::idsToPrune($many));
    }

    /**
     * Status of each row of a group, oldest version first
     *
     * @param string $code
     * @param int $storeId
     * @return string[]
     */
    private function statuses(string $code, int $storeId): array
    {
        return array_map(static fn (array $row): string => (string)$row['status'], $this->rows($code, $storeId));
    }

    /**
     * Rows of a real group, oldest version first
     *
     * @param string $code
     * @param int $storeId
     * @param int $sim
     * @return array[]
     */
    private function rows(string $code, int $storeId, int $sim = 0): array
    {
        $rows = array_values(array_filter(
            $this->table,
            static fn (array $r): bool => $r['model_code'] === $code && (int)$r['store_id'] === $storeId
                && (int)$r['is_simulated'] === $sim
        ));
        usort($rows, static fn (array $a, array $b): int => (int)$a['version'] <=> (int)$b['version']);
        return $rows;
    }

    /**
     * Put a row straight into the fake table
     *
     * @param string $code
     * @param int $storeId
     * @param int $version
     * @param string $status
     * @param string $params
     * @param string $metrics
     * @return void
     */
    private function seed(
        string $code,
        int $storeId,
        int $version,
        string $status,
        string $params = '[]',
        string $metrics = '[]'
    ): void {
        $id = ++$this->autoId;
        $this->table[$id] = [
            'model_id' => $id,
            'model_code' => $code,
            'store_id' => $storeId,
            'version' => $version,
            'status' => $status,
            'params' => $params,
            'metrics' => $metrics,
            'data_points' => 0,
            'needed' => 0,
            'trained_at' => '2026-10-01 04:50:00',
            'activated_at' => $status === 'active' ? '2026-10-01 04:50:00' : null,
            'is_simulated' => 0,
        ];
    }

    /**
     * ModelStore wired to the in-memory table
     *
     * @return ModelStore
     */
    private function store(): ModelStore
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('quoteIdentifier')->willReturnCallback(static fn ($name): string => '`' . $name . '`');
        $connection->method('beginTransaction')->willReturnCallback(function () use ($connection) {
            $this->transactions[] = 'begin';
            return $connection;
        });
        $connection->method('commit')->willReturnCallback(function () use ($connection) {
            $this->transactions[] = 'commit';
            return $connection;
        });
        $connection->method('rollBack')->willReturnCallback(function () use ($connection) {
            $this->transactions[] = 'rollback';
            return $connection;
        });
        $connection->method('fetchAll')->willReturnCallback(
            fn (string $sql, array $bind = []): array => $this->select($sql, $bind)
        );
        $connection->method('insert')->willReturnCallback(function (string $table, array $data): int {
            $this->assertSame('panth_aiv_model', $table);
            if ($this->failInsert) {
                throw new \RuntimeException('insert failed');
            }
            $id = ++$this->autoId;
            $this->table[$id] = ['model_id' => $id] + $data;
            return 1;
        });
        $connection->method('update')->willReturnCallback(function (string $table, array $data, array $where): int {
            $ids = $this->idsFromWhere($where);
            foreach ($ids as $id) {
                $this->table[$id] = array_merge($this->table[$id], $data);
            }
            return count($ids);
        });
        $connection->method('delete')->willReturnCallback(function (string $table, array $where): int {
            $ids = $this->idsFromWhere($where);
            foreach ($ids as $id) {
                unset($this->table[$id]);
            }
            return count($ids);
        });

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtDate')->willReturnCallback(fn (): string => $this->now);

        return new ModelStore($resource, new Json(), $dateTime);
    }

    /**
     * Existing model IDs addressed by a "model_id = ?" or "model_id IN (?)" condition
     *
     * @param array $where
     * @return int[]
     */
    private function idsFromWhere(array $where): array
    {
        $this->assertCount(1, $where);
        $ids = array_map('intval', (array)reset($where));
        return array_values(array_filter($ids, fn (int $id): bool => isset($this->table[$id])));
    }

    /**
     * The three SELECTs ModelStore issues: one group, list(), prune()
     *
     * @param string $sql
     * @param array $bind
     * @return array[]
     */
    private function select(string $sql, array $bind): array
    {
        $rows = array_values($this->table);
        if (str_contains($sql, 'WHERE model_code = ? AND store_id = ? AND is_simulated = ?')) {
            [$code, $storeId, $sim] = $bind;
            $rows = $this->rows((string)$code, (int)$storeId, (int)$sim);
        } elseif (str_contains($sql, 'WHERE is_simulated = ?')) {
            $sim = (int)array_shift($bind);
            $rows = array_filter($rows, static fn (array $r): bool => (int)$r['is_simulated'] === $sim);
            if (str_contains($sql, 'model_code = ?')) {
                $code = array_shift($bind);
                $rows = array_filter($rows, static fn (array $r): bool => $r['model_code'] === $code);
            }
            if (str_contains($sql, 'store_id = ?')) {
                $storeId = (int)array_shift($bind);
                $rows = array_filter($rows, static fn (array $r): bool => (int)$r['store_id'] === $storeId);
            }
            $rows = array_values($rows);
            usort($rows, static fn (array $a, array $b): int => [$a['model_code'], $a['store_id'], -$a['version']]
                <=> [$b['model_code'], $b['store_id'], -$b['version']]);
            preg_match('/LIMIT (\d+)$/', $sql, $m);
            $rows = array_slice($rows, 0, (int)$m[1]);
            $columns = array_flip([
                'model_id', 'model_code', 'store_id', 'version', 'status', 'metrics', 'data_points', 'needed',
                'trained_at', 'activated_at', 'is_simulated',
            ]);
            $rows = array_map(static fn (array $r): array => array_intersect_key($r, $columns), $rows);
        } else {
            $this->assertStringNotContainsString('WHERE', $sql);
        }
        // Like PDO: every value comes back as a string (or null)
        return array_map(
            static fn (array $r): array => array_map(static fn ($v) => $v === null ? null : (string)$v, $r),
            $rows
        );
    }
    public function testRollbackAndResetHoldForSevenDays(): void
    {
        $store = $this->store();
        $store->save(self::BASE, 1, 'active', ['v' => 1], ['fit' => 1], 100, 0);
        $store->save(self::BASE, 1, 'active', ['v' => 2], [], 200, 0);
        $this->assertNull(ModelStore::holdEnd($store->list(self::BASE, 1), $this->now), 'no hold before');

        $this->now = '2026-11-02 10:00:00';
        $this->assertTrue($store->rollback(self::BASE, 1));
        $active = $store->active(self::BASE, 1);
        $this->assertSame(['v' => 1], $active['params']);
        $this->assertSame(
            ['fit' => 1, 'held_until' => '2026-11-09 10:00:00', 'hold_reason' => 'rollback'],
            $active['metrics'],
            'earlier metrics are kept'
        );
        $rows = $store->list(self::BASE, 1);
        $this->assertSame('2026-11-09 10:00:00', ModelStore::holdEnd($rows, '2026-11-09 09:59:59'));
        $this->assertNull(ModelStore::holdEnd($rows, '2026-11-09 10:00:00'), 'the hold has ended');
        $this->assertNull(ModelStore::holdEnd($store->list(self::READY, 1), $this->now), 'other models are free');

        $this->now = '2026-11-03 08:00:00';
        $store->reset(self::BASE, 1);
        $rows = $store->list(self::BASE, 1);
        $this->assertSame('2026-11-10 08:00:00', ModelStore::holdEnd($rows, $this->now));
        $this->assertSame('reset', $rows[0]['metrics']['hold_reason'], 'remembered on the newest row');
        $this->assertSame(0, $store->reset(self::BASE, 1), 'nothing left to reset');
        $this->assertSame('2026-11-10 08:00:00', ModelStore::holdEnd($store->list(self::BASE, 1), $this->now));
    }

    public function testHoldEndIgnoresInvalidValues(): void
    {
        $now = '2026-11-02 10:00:00';
        $this->assertNull(ModelStore::holdEnd([['metrics' => ['held_until' => 'soon']]], $now));
        $this->assertNull(ModelStore::holdEnd([['metrics' => 'x'], ['metrics' => ['held_until' => ['x']]]], $now));
        $this->assertSame('2026-11-05 00:00:00', ModelStore::holdEnd([
            ['metrics' => ['held_until' => '2026-11-04 00:00:00']],
            ['metrics' => ['held_until' => '2026-11-05 00:00:00']],
        ], $now));
    }
}
