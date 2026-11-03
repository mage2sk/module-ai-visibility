<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\IpVerify;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Panth\AiVisibility\Api\IpListUpdaterInterface;
use Panth\AiVisibility\Service\IpVerify\RangeStore;
use PHPUnit\Framework\TestCase;

class RangeStoreTest extends TestCase
{
    /**
     * @var array<int, array{0: string, 1: mixed, 2: mixed}> Recorded calls [method, table/sql, data]
     */
    private array $calls = [];

    /**
     * @var array<int, array<string, mixed>> Rows served for the range SELECT
     */
    private array $rows = [];

    /**
     * @var array<string, string> Cache entries
     */
    private array $cacheData = [];

    /**
     * @var array<int, array{0: string, 1: array, 2: mixed}> Cache saves [id, tags, lifetime]
     */
    private array $saves = [];

    /**
     * @var int Cache reads
     */
    private int $loads = 0;

    /**
     * @var \Throwable|null Thrown by insertMultiple
     */
    private ?\Throwable $insertFailure = null;

    protected function setUp(): void
    {
        $this->calls = [];
        $this->rows = [];
        $this->cacheData = [];
        $this->saves = [];
        $this->loads = 0;
        $this->insertFailure = null;
    }

    public function testCompileMergesRangesAndUsesTheOldestFetchTime(): void
    {
        $compiled = RangeStore::compile([
            self::row('gptbot', '20.171.207.0', '20.171.207.255', '2026-10-30 03:15:00'),
            self::row('gptbot', '20.171.208.0', '20.171.208.255', '2026-10-29 03:15:00'),
            self::row(
                'gptbot',
                '2600:1f28:365:8000::',
                '2600:1f28:365:80ff:ffff:ffff:ffff:ffff',
                '2026-10-30 03:15:00'
            ),
            self::row('ccbot', '3.41.188.32', '3.41.188.39', '2026-10-30 03:15:00'),
        ]);

        $this->assertSame(['gptbot', 'ccbot'], array_keys($compiled));
        $gpt = $compiled['gptbot'];
        $this->assertSame(gmmktime(3, 15, 0, 10, 29, 2026), $gpt['fetched']);
        // 20.171.207.0 = 20 * 2^24 + 171 * 2^16 + 207 * 2^8 = 346803968; the adjacent block is merged up to
        // 20.171.208.255 = 20 * 2^24 + 171 * 2^16 + 208 * 2^8 + 255 = 346804479
        $this->assertSame([[346803968], [346804479]], $gpt['4']);
        $this->assertSame(
            [['26001f2803658000' . str_repeat('0', 16)], ['26001f28036580ff' . str_repeat('f', 16)]],
            $gpt['6']
        );
        $this->assertSame([[], []], $compiled['ccbot']['6']);
    }

    public function testCompileSkipsCorruptRows(): void
    {
        $compiled = RangeStore::compile([
            ['bot_code' => 'gptbot', 'ip_from' => 'abc', 'ip_to' => 'abc', 'fetched_at' => '2026-10-30 03:15:00'],
            self::row('gptbot', '20.171.207.9', '20.171.207.0', '2026-10-30 03:15:00'),
            ['bot_code' => 'gptbot', 'ip_from' => inet_pton('20.171.207.0'), 'ip_to' => inet_pton('2600::'),
                'fetched_at' => '2026-10-30 03:15:00'],
            self::row('ccbot', '3.41.188.32', '3.41.188.39', 'garbage'),
        ]);
        $this->assertSame(['ccbot'], array_keys($compiled));
        $this->assertSame(0, $compiled['ccbot']['fetched'], 'An unreadable fetch time reads as stale');
    }

    public function testKey(): void
    {
        $this->assertSame(0, RangeStore::key((string)inet_pton('0.0.0.0')));
        $this->assertSame(4294967295, RangeStore::key((string)inet_pton('255.255.255.255')));
        $this->assertSame(str_repeat('0', 31) . '1', RangeStore::key((string)inet_pton('::1')));
    }

    public function testColdCacheIsBuiltOnceFromTheTableAndSavedWithItsTag(): void
    {
        $this->rows = [self::row('gptbot', '20.171.207.0', '20.171.207.255', '2026-10-30 03:15:00')];
        $store = $this->store();

        $first = $store->compiled();
        $second = $store->compiled();

        $this->assertSame($first, $second);
        $this->assertSame(1, $this->loads, 'One cache read per process');
        $this->assertCount(1, $this->selects(), 'The table is read once');
        $this->assertStringContainsString('WHERE is_simulated = ?', $this->selects()[0][1]);
        $this->assertCount(1, $this->saves);
        [$id, $tags, $lifetime] = $this->saves[0];
        $this->assertSame(RangeStore::CACHE_KEY, $id);
        $this->assertSame([IpListUpdaterInterface::CACHE_TAG], $tags);
        $this->assertSame(RangeStore::CACHE_LIFETIME, $lifetime);
    }

    public function testWarmCacheMakesNoDatabaseQuery(): void
    {
        $this->rows = [self::row('gptbot', '20.171.207.0', '20.171.207.255', '2026-10-30 03:15:00')];
        $expected = $this->store()->compiled();
        $this->calls = [];
        $this->saves = [];

        $fresh = $this->store();
        $this->assertSame($expected, $fresh->compiled());
        $this->assertSame([], $this->calls, 'No database call on a warm cache');
        $this->assertSame([], $this->saves);
    }

    public function testEmptyTableIsCachedSoItIsNotReadAgain(): void
    {
        $this->assertSame([], $this->store()->compiled());
        $this->calls = [];
        $this->assertSame([], $this->store()->compiled());
        $this->assertSame([], $this->selects());
    }

    /**
     * @dataProvider unusableCacheEntries
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unusableCacheEntries')]
    public function testOutdatedOrBrokenCacheEntriesAreRebuilt(string $entry): void
    {
        $this->cacheData[RangeStore::CACHE_KEY] = $entry;
        $this->rows = [self::row('ccbot', '3.41.188.32', '3.41.188.39', '2026-10-30 03:15:00')];
        $compiled = $this->store()->compiled();
        $this->assertSame(['ccbot'], array_keys($compiled));
        $this->assertCount(1, $this->selects());
    }

    public static function unusableCacheEntries(): array
    {
        return [
            'not json' => ['{oops'],
            'other format' => ['{"format":0,"bots":{}}'],
            'no bots' => ['{"format":1}'],
        ];
    }

    public function testReplaceSwapsOneBotsRealRowsInATransaction(): void
    {
        $store = $this->store();
        $written = $store->replace('gptbot', [
            [4, inet_pton('20.171.207.0'), inet_pton('20.171.207.255'), 'https://example.com/gptbot.json'],
            [6, inet_pton('2600:1f28:365:8000::'), inet_pton('2600:1f28:365:80ff:ffff:ffff:ffff:ffff'),
                'https://example.com/gptbot.json'],
        ], '2026-11-02 03:15:00');

        $this->assertSame(2, $written);
        $this->assertSame(['beginTransaction', 'delete', 'insertMultiple', 'commit'], array_column($this->calls, 0));
        $this->assertSame(['bot_code = ?' => 'gptbot', 'is_simulated = ?' => 0], $this->calls[1][2]);
        $rows = $this->calls[2][2];
        $this->assertSame([
            'bot_code' => 'gptbot',
            'ip_from' => inet_pton('20.171.207.0'),
            'ip_to' => inet_pton('20.171.207.255'),
            'family' => 4,
            'source_url' => 'https://example.com/gptbot.json',
            'fetched_at' => '2026-11-02 03:15:00',
            'is_simulated' => 0,
        ], $rows[0]);
        $this->assertSame(6, $rows[1]['family']);
        $this->assertSame(16, strlen($rows[1]['ip_from']));
    }

    public function testFailedReplaceRollsBackAndKeepsTheOldRows(): void
    {
        $this->insertFailure = new \RuntimeException('disk full');
        try {
            $this->store()->replace('gptbot', [[4, inet_pton('20.171.207.0'), inet_pton('20.171.207.255'), '']], 'x');
            $this->fail('The error must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('disk full', $e->getMessage());
        }
        $this->assertSame(['beginTransaction', 'delete', 'rollBack'], array_column($this->calls, 0));
    }

    public function testPurgeKeepsConfiguredBots(): void
    {
        $this->store()->purgeExcept(['gptbot', 'ccbot']);
        $this->store()->purgeExcept([]);
        $this->assertSame(
            ['is_simulated = ?' => 0, 'bot_code NOT IN (?)' => ['gptbot', 'ccbot']],
            $this->calls[0][2]
        );
        $this->assertSame(['is_simulated = ?' => 0], $this->calls[1][2]);
    }

    public function testStatusCountsRangesPerBot(): void
    {
        $this->rows = [
            ['bot_code' => 'ccbot', 'ranges' => '4', 'ipv4' => '3', 'ipv6' => '1',
                'fetched_at' => '2026-11-02 03:15:00'],
            ['bot_code' => 'gptbot', 'ranges' => '18', 'ipv4' => '18', 'ipv6' => null, 'fetched_at' => null],
        ];
        $this->assertSame([
            'ccbot' => ['ranges' => 4, 'ipv4' => 3, 'ipv6' => 1, 'fetched_at' => '2026-11-02 03:15:00'],
            'gptbot' => ['ranges' => 18, 'ipv4' => 18, 'ipv6' => 0, 'fetched_at' => null],
        ], $this->store()->status());
        $this->assertStringContainsString('GROUP BY bot_code', $this->selects()[0][1]);
    }

    public function testRebuildAfterReplaceUsesTheNewRows(): void
    {
        $store = $this->store();
        $this->assertSame([], $store->compiled());
        $this->rows = [self::row('gptbot', '20.171.207.0', '20.171.207.255', '2026-11-02 03:15:00')];
        $store->replace('gptbot', [], '2026-11-02 03:15:00');
        $this->assertSame(['gptbot'], array_keys($store->rebuildCache()));
        $this->assertSame(['gptbot'], array_keys($this->store()->compiled()), 'The new entry is in the cache');
    }

    /**
     * Store with stubbed database and cache
     *
     * @return RangeStore
     */
    private function store(): RangeStore
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('quoteIdentifier')->willReturnCallback(static fn ($name): string => '`' . $name . '`');
        $connection->method('fetchAll')->willReturnCallback(function (string $sql, array $bind = []) {
            $this->calls[] = ['fetchAll', $sql, $bind];
            return $this->rows;
        });
        $connection->method('delete')->willReturnCallback(function (string $table, $where) {
            $this->calls[] = ['delete', $table, $where];
            return 3;
        });
        $connection->method('insertMultiple')->willReturnCallback(function (string $table, array $rows) {
            if ($this->insertFailure !== null) {
                throw $this->insertFailure;
            }
            $this->calls[] = ['insertMultiple', $table, $rows];
            return count($rows);
        });
        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
            $connection->method($method)->willReturnCallback(function () use ($method, $connection) {
                $this->calls[] = [$method, '', null];
                return $connection;
            });
        }
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturnCallback(function (string $id) {
            $this->loads++;
            return $this->cacheData[$id] ?? false;
        });
        $cache->method('save')->willReturnCallback(function ($data, $id, $tags = [], $lifetime = null) {
            $this->cacheData[$id] = $data;
            $this->saves[] = [$id, $tags, $lifetime];
            return true;
        });
        $cache->method('clean')->willReturnCallback(function ($tags = []) {
            $this->cacheData = [];
            return true;
        });
        return new RangeStore($resource, $cache);
    }

    /**
     * Recorded SELECTs
     *
     * @return array
     */
    private function selects(): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => $c[0] === 'fetchAll'));
    }

    /**
     * Stored row
     *
     * @param string $bot
     * @param string $from
     * @param string $to
     * @param string $fetchedAt
     * @return array
     */
    private static function row(string $bot, string $from, string $to, string $fetchedAt): array
    {
        $packedFrom = (string)inet_pton($from);
        return [
            'bot_code' => $bot,
            'family' => strlen($packedFrom) === 4 ? '4' : '6',
            'ip_from' => $packedFrom,
            'ip_to' => (string)inet_pton($to),
            'fetched_at' => $fetchedAt,
        ];
    }
}
