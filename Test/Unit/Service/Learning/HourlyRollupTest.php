<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Service\Learning\HourlyRollup;
use PHPUnit\Framework\TestCase;

/**
 * Statements the hourly rollup sends (the SQL itself was also run against MySQL 8 with 200k hits per hour).
 */
class HourlyRollupTest extends TestCase
{
    /**
     * Recorded calls: [method, ...args]
     *
     * @var array<int, array>
     */
    private array $calls = [];

    /**
     * fetchOne answers by SQL fragment
     *
     * @var array<string, string|null>
     */
    private array $bounds = [];

    private string $now = '2026-11-02 12:30:00';

    private bool $failInsert = false;

    protected function setUp(): void
    {
        $this->calls = [];
        $this->bounds = [];
        $this->failInsert = false;
        $this->now = '2026-11-02 12:30:00';
    }

    public function testNothingToDoWithoutRawRows(): void
    {
        $this->assertSame(0, $this->rollup()->rollHours());
        $this->assertSame([], $this->writes());
    }

    public function testFirstRunBackfillsFromTheOldestRawHourWithSetBasedInserts(): void
    {
        $this->bounds = ['MIN(created_at) FROM `panth_aiv_hit`' => '2026-11-02 10:17:03'];

        $this->assertSame(2, $this->rollup()->rollHours(), '10:00 and 11:00 (12:00 is not complete)');

        $writes = $this->writes();
        $this->assertSame('begin', $writes[0][0]);
        $this->assertSame('delete', $writes[1][0]);
        $this->assertSame(
            ['hour >= ?' => '2026-11-02 10:00:00', 'hour <= ?' => '2026-11-02 11:00:00', 'is_simulated = ?' => 0],
            array_slice($writes[1][2], 0, 3, true)
        );
        $this->assertStringContainsString("series LIKE 'bot:%'", $writes[1][2][0]);
        $inserts = array_values(array_filter($writes, static fn (array $c): bool => $c[0] === 'query'));
        $this->assertCount(3, $inserts, 'bot, category and totals: no visit statements without raw visits');
        foreach ($inserts as [, $sql, $bind]) {
            $this->assertStringStartsWith('INSERT INTO `panth_aiv_hourly` (`hour`, `store_id`, `series`', $sql);
            $this->assertStringContainsString('GROUP BY hr, store_id', $sql);
            $this->assertStringContainsString('FROM `panth_aiv_hit`', $sql);
            $this->assertContains('2026-11-02 10:00:00', $bind);
            $this->assertContains('2026-11-02 12:00:00', $bind, 'raw range end is exclusive');
            $this->assertContains('cand:%', $bind);
            $this->assertContains('unknown', $bind);
        }
        $this->assertStringContainsString('CROSS JOIN', $inserts[2][1]);
        $zero = array_values(array_filter($writes, static fn (array $c): bool => $c[0] === 'insertMultiple'));
        $this->assertCount(1, $zero);
        $this->assertCount(4, $zero[0][2], 'bots:all = 0 for 2 store views x 2 hours');
        $this->assertSame(
            ['hour' => '2026-11-02 10:00:00', 'store_id' => 1, 'series' => 'bots:all', 'value' => 0,
                'aux_num' => null, 'aux_den' => null, 'is_simulated' => 0],
            $zero[0][2][0]
        );
        $this->assertSame('commit', end($writes)[0]);
    }

    public function testLaterRunsRollTheLastThreeHoursAgain(): void
    {
        $this->now = '2026-11-02 14:30:00';
        $this->bounds = [
            'MIN(created_at) FROM `panth_aiv_hit`' => '2026-11-01 00:00:00',
            'MIN(created_at) FROM `panth_aiv_visit`' => '2026-10-20 08:00:00',
            'MAX(`hour`)' => '2026-11-02 11:00:00',
        ];

        $this->assertSame(5, $this->rollup()->rollHours(), '09:00 to 13:00');
        $deletes = array_values(array_filter($this->writes(), static fn (array $c): bool => $c[0] === 'delete'));
        $this->assertCount(2, $deletes, 'hit series and visit series');
        $this->assertSame('2026-11-02 09:00:00', $deletes[0][2]['hour >= ?']);
        $this->assertStringContainsString("series LIKE 'src:%'", $deletes[1][2][0]);
        $inserts = array_filter($this->writes(), static fn (array $c): bool => $c[0] === 'query');
        $this->assertCount(5, $inserts);
    }

    public function testHoursBeforeTheRawFloorAreNeverRebuilt(): void
    {
        $this->bounds = [
            'MIN(created_at) FROM `panth_aiv_hit`' => '2026-11-02 08:00:00',
            'MIN(created_at) FROM `panth_aiv_visit`' => '2026-11-02 03:00:00',
        ];

        $this->assertSame(8, $this->rollup()->rollHours('2026-11-01 05:00:00', '2026-11-02 10:00:00'));
        $deletes = array_values(array_filter($this->writes(), static fn (array $c): bool => $c[0] === 'delete'));
        $this->assertSame('2026-11-02 08:00:00', $deletes[0][2]['hour >= ?'], 'hits: from the hit floor');
        $this->assertSame('2026-11-02 03:00:00', $deletes[1][2]['hour >= ?'], 'visits: from the visit floor');
    }

    public function testLongRangesAreSplitIntoDailyTransactions(): void
    {
        $this->bounds = ['MIN(created_at) FROM `panth_aiv_hit`' => '2026-11-01 00:00:00'];

        $this->assertSame(36, $this->rollup()->rollHours());
        $begins = array_filter($this->writes(), static fn (array $c): bool => $c[0] === 'begin');
        $this->assertCount(2, $begins);
    }

    public function testFailureRollsBackTheChunk(): void
    {
        $this->bounds = ['MIN(created_at) FROM `panth_aiv_hit`' => '2026-11-02 10:00:00'];
        $this->failInsert = true;

        try {
            $this->rollup()->rollHours();
            $this->fail('expected the failure to propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('lock wait', $e->getMessage());
        }
        $this->assertSame('rollBack', end($this->calls)[0]);
    }

    public function testSimulatedSliceRunsUpToTheNewestRawHour(): void
    {
        $this->bounds = [
            'MIN(created_at) FROM `panth_aiv_hit`' => '2026-11-02 10:00:00',
            'MAX(created_at) FROM `panth_aiv_hit`' => '2026-11-02 20:59:59',
        ];

        $this->assertSame(11, $this->rollup()->rollHours(null, null, true), 'ahead of the 12:30 clock');
        foreach (array_filter($this->writes(), static fn (array $c): bool => $c[0] === 'query') as [, , $bind]) {
            $this->assertContains(1, $bind);
            $this->assertNotContains(0, $bind);
        }
        $zero = array_values(array_filter($this->writes(), static fn (array $c): bool => $c[0] === 'insertMultiple'));
        $this->assertSame([], $zero, 'simulated zero rows only for store views seen in the slice');
    }

    public function testHourHelpers(): void
    {
        $this->assertSame(
            (int)strtotime('2026-11-02 11:00:00 UTC'),
            HourlyRollup::latestCompleteHour((int)strtotime('2026-11-02 12:59:59 UTC'))
        );
        $this->assertSame((int)strtotime('2026-11-02 14:00:00 UTC'), HourlyRollup::hourTs('2026-11-02 14'));
        $this->assertSame('2026-11-02 14:00:00', HourlyRollup::hourString((int)strtotime('2026-11-02 14:35 UTC')));
        $this->expectException(\InvalidArgumentException::class);
        HourlyRollup::hourTs('2026-11-02 14:30');
    }

    /**
     * Calls that change data or transactions
     *
     * @return array
     */
    private function writes(): array
    {
        return array_values(array_filter(
            $this->calls,
            static fn (array $c): bool => in_array($c[0], ['begin', 'commit', 'rollBack', 'delete', 'query',
                'insertMultiple'], true)
        ));
    }

    /**
     * Rollup with the recording adapter
     *
     * @return HourlyRollup
     */
    private function rollup(): HourlyRollup
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'distinct', 'order', 'limit', 'group'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $adapter = $this->createStub(AdapterInterface::class);
        $adapter->method('select')->willReturn($select);
        $adapter->method('quoteIdentifier')->willReturnCallback(static fn ($name): string => '`' . $name . '`');
        $adapter->method('quote')->willReturnCallback(static fn ($value): string => "'" . $value . "'");
        $adapter->method('quoteInto')->willReturnCallback(static function (string $text, $value): string {
            $value = is_array($value) ? implode(', ', array_map(static fn ($v): string => "'" . $v . "'", $value))
                : "'" . $value . "'";
            return str_replace('?', $value, $text);
        });
        $adapter->method('fetchOne')->willReturnCallback(function (string $sql): ?string {
            foreach ($this->bounds as $fragment => $value) {
                if (str_contains($sql, $fragment)) {
                    return $value;
                }
            }
            return null;
        });
        $adapter->method('fetchAll')->willReturn([]);
        $adapter->method('fetchCol')->willReturn([]);
        $adapter->method('beginTransaction')->willReturnCallback(function () use ($adapter) {
            $this->calls[] = ['begin'];
            return $adapter;
        });
        $adapter->method('commit')->willReturnCallback(function () use ($adapter) {
            $this->calls[] = ['commit'];
            return $adapter;
        });
        $adapter->method('rollBack')->willReturnCallback(function () use ($adapter) {
            $this->calls[] = ['rollBack'];
            return $adapter;
        });
        $adapter->method('delete')->willReturnCallback(function (string $table, $where): int {
            $this->calls[] = ['delete', $table, $where];
            return 0;
        });
        $adapter->method('query')->willReturnCallback(function (string $sql, array $bind = []) {
            if ($this->failInsert) {
                throw new \RuntimeException('lock wait');
            }
            $this->calls[] = ['query', $sql, $bind];
            return $this->createStub(\Zend_Db_Statement_Interface::class);
        });
        $adapter->method('insertMultiple')->willReturnCallback(function (string $table, array $rows): int {
            $this->calls[] = ['insertMultiple', $table, $rows];
            return count($rows);
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnArgument(0);

        $stores = [];
        foreach ([1, 2] as $id) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn($id);
            $stores[] = $store;
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturnCallback(fn (): int => (int)strtotime($this->now . ' UTC'));

        return new HourlyRollup($resource, $storeManager, $dateTime);
    }
    public function testOverflowCountersAreAddedToTheHitSeriesOfTheirHour(): void
    {
        $this->bounds = [
            'MIN(created_at) FROM `panth_aiv_hit`' => '2026-11-02 10:17:03',
            'SELECT 1 FROM `panth_aiv_overflow_hourly`' => '1',
        ];

        $this->rollup()->rollHours();

        $inserts = array_values(array_filter($this->writes(), static fn (array $c): bool => $c[0] === 'query'));
        $this->assertCount(6, $inserts, 'three raw statements, then three overflow statements');
        foreach (array_slice($inserts, 3) as [, $sql, $bind]) {
            $this->assertStringContainsString('FROM `panth_aiv_overflow_hourly`', $sql);
            $this->assertStringContainsString('SUM(hits)', $sql);
            $this->assertStringContainsString(
                'ON DUPLICATE KEY UPDATE `value` = `panth_aiv_hourly`.`value` + VALUES(`value`)',
                $sql
            );
            $this->assertContains('cand:%', $bind, 'candidates stay out like for raw hits');
            $this->assertContains('unknown', $bind);
            $this->assertContains('2026-11-02 12:00:00', $bind);
        }
        $this->assertStringNotContainsString('ms:bots', $inserts[5][1], 'overflow carries no response time');
        $this->assertStringContainsString("'e4xx:bots'", $inserts[5][1]);
        $this->assertSame('commit', end($this->calls)[0]);
    }

    public function testWithoutOverflowNothingExtraRuns(): void
    {
        $this->bounds = ['MIN(created_at) FROM `panth_aiv_hit`' => '2026-11-02 10:17:03'];
        $this->rollup()->rollHours();
        foreach ($this->writes() as $call) {
            if ($call[0] === 'query') {
                $this->assertStringNotContainsString('panth_aiv_overflow_hourly', $call[1]);
            }
        }
    }

    public function testOverflowIsAddedToCountsAndErrorDenominators(): void
    {
        $raw = ['hour' => '2026-11-02 14:00:00', 'store_id' => 1, 'series' => 'e4xx:bots', 'value' => 1,
            'aux_num' => null, 'aux_den' => 5];
        $overflow = ['hour' => '2026-11-02 14:00:00', 'store_id' => 1, 'series' => 'e4xx:bots', 'value' => 10,
            'aux_num' => null, 'aux_den' => 100];
        $this->assertSame(
            ['value' => 11, 'aux_den' => 105],
            array_intersect_key(HourlyRollup::addOverflow($raw, $overflow), ['value' => 0, 'aux_den' => 0])
        );
        $count = ['hour' => '2026-11-02 14:00:00', 'store_id' => 1, 'series' => 'bot:x', 'value' => 5,
            'aux_num' => null, 'aux_den' => null];
        $added = HourlyRollup::addOverflow($count, ['value' => 95, 'aux_den' => null] + $count);
        $this->assertSame(100, $added['value']);
        $this->assertNull($added['aux_den']);
    }
}
