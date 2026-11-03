<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Panth\AiVisibility\Model\Catalogue\BotCatalogue;
use Panth\AiVisibility\Service\Learning\HiddenTrafficData;
use Panth\AiVisibility\Test\Unit\Service\Simulator\FakeSelect;
use PHPUnit\Framework\TestCase;

class HiddenTrafficDataTest extends TestCase
{
    private const F = 1790035200; // 2026-09-22 00:00:00 UTC

    /**
     * @var FakeSelect[]
     */
    private array $selects = [];

    /**
     * @var array<int, array>
     */
    private array $writes = [];

    /**
     * @param array<int, array[]> $results Rows per query, in query order
     * @param array $pairs fetchPairs result
     * @return HiddenTrafficData
     */
    private function data(array $results = [], array $pairs = []): HiddenTrafficData
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(fn () => $this->selects[] = new FakeSelect());
        $connection->method('query')->willReturnCallback(function () use (&$results) {
            $rows = array_shift($results) ?? [];
            $statement = $this->createStub(\Zend_Db_Statement_Interface::class);
            $statement->method('fetch')->willReturnCallback(function () use (&$rows) {
                return array_shift($rows) ?? false;
            });
            return $statement;
        });
        $connection->method('fetchPairs')->willReturn($pairs);
        $connection->method('fetchAll')->willReturnCallback(fn () => array_shift($results) ?? []);
        $connection->method('beginTransaction')->willReturnCallback(function () use ($connection) {
            $this->writes[] = ['begin'];
            return $connection;
        });
        $connection->method('delete')->willReturnCallback(function ($table, $where) {
            $this->writes[] = ['delete', $table, $where];
            return 1;
        });
        $connection->method('insertMultiple')->willReturnCallback(function ($table, $rows) {
            $this->writes[] = ['insertMultiple', $table, $rows];
            return count($rows);
        });
        $connection->method('commit')->willReturnCallback(function () use ($connection) {
            $this->writes[] = ['commit'];
            return $connection;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name) => 'pfx_' . $name);
        return new HiddenTrafficData($resource);
    }

    public function testLiveFetchesAreGroupedByPathAndLinkedSource(): void
    {
        $result = $this->data([[
            ['path_hash' => 'h1', 'path' => '/a', 'bot_code' => 'chatgpt_user', 'created_at' => '2026-09-22 00:00:10'],
            ['path_hash' => 'h1', 'path' => '/a', 'bot_code' => 'claude_web', 'created_at' => '2026-09-22 00:01:00'],
            ['path_hash' => 'h2', 'path' => '/b', 'bot_code' => 'gptbot', 'created_at' => '2026-09-22 00:02:00'],
        ]])->liveFetches(4, true, self::F, self::F + 86400);

        $this->assertSame(['h1' => ['chatgpt' => [self::F + 10], 'claude' => [self::F + 60]]], $result['fetches']);
        $this->assertSame(['h1' => '/a'], $result['paths']);
        $select = $this->selects[0];
        $this->assertSame('pfx_panth_aiv_hit', $select->table());
        $this->assertSame(4, $select->whereValue('store_id = ?'));
        $this->assertSame(1, $select->whereValue('is_simulated = ?'));
        $this->assertSame(array_keys(BotCatalogue::LIVE_BOT_SOURCES), $select->whereValue('bot_code IN (?)'));
        $this->assertSame('2026-09-22 00:00:00', $select->whereValue('created_at >= ?'));
        $this->assertSame('2026-09-23 00:00:00', $select->whereValue('created_at < ?'));
    }

    public function testVisitAndLandingPathsAreNormalisedLikeCrawlerPaths(): void
    {
        $visits = $this->data([[
            ['created_at' => '2026-09-22 01:00:00', 'landing_path' => '/caf%C3%A9.html', 'source_code' => 'chatgpt'],
        ]])->linkedVisits(1, false, self::F, self::F + 86400);
        $this->assertSame([[self::F + 3600, sha1('/café.html'), 'chatgpt']], $visits);
        $this->assertSame(['chatgpt', 'perplexity', 'claude', 'mistral', 'meta_ai'], $this->selects[0]->whereValue('source_code IN (?)'));

        $this->selects = [];
        $landings = $this->data([[
            ['path_hash' => sha1('/caf%C3%A9.html'), 'path' => '/caf%C3%A9.html', 'created_at' => '2026-09-22 02:00:00'],
            ['path_hash' => sha1('/plain.html'), 'path' => '/plain.html', 'created_at' => '2026-09-22 03:00:00'],
            ['path_hash' => 'other', 'path' => '/other.html', 'created_at' => '2026-09-22 03:00:00'],
        ]])->landings(1, false, self::F, self::F + 86400, [sha1('/café.html') => '/café.html', sha1('/plain.html') => '/plain.html']);
        $this->assertSame([sha1('/café.html') => [self::F + 7200], sha1('/plain.html') => [self::F + 10800]], $landings);
        $this->assertSame(
            [sha1('/café.html'), sha1('/caf%C3%A9.html'), sha1('/plain.html')],
            $this->selects[0]->whereValue('path_hash IN (?)'),
            'both the crawler and the browser form are looked up'
        );
    }

    public function testLandingCellsAreHourIndexesFromThePeriodStart(): void
    {
        $cells = $this->data([], ['2026-09-22 00:00:00' => '3', '2026-09-23 05:00:00' => '2'])
            ->landingCells(1, false, self::F, self::F + 2 * 86400);
        $this->assertSame([0 => 3, 29 => 2], $cells);
    }

    public function testConfirmedByDayExcludesCandidates(): void
    {
        $byDay = $this->data([[
            ['day' => '2026-09-22', 'source_code' => 'chatgpt', 'n' => '4'],
            ['day' => '2026-09-22', 'source_code' => 'gemini', 'n' => '1'],
        ]])->confirmedByDay(1, false, self::F, self::F + 86400);
        $this->assertSame(['2026-09-22' => ['chatgpt' => 4, 'gemini' => 1]], $byDay);
        $this->assertSame('cand:%', $this->selects[0]->whereValue('source_code NOT LIKE ?'));
    }

    public function testReplaceDailyRowsDeletesThePeriodSliceThenInserts(): void
    {
        $this->data()->replaceDailyRows(2, false, '2026-09-22', '2026-10-06', [['day' => '2026-09-22', 'source_code' => 'all']]);
        $this->assertSame([
            ['begin'],
            ['delete', 'pfx_panth_aiv_estimate_daily', [
                'store_id = ?' => 2, 'is_simulated = ?' => 0, 'day >= ?' => '2026-09-22', 'day < ?' => '2026-10-06',
            ]],
            ['insertMultiple', 'pfx_panth_aiv_estimate_daily', [
                ['day' => '2026-09-22', 'source_code' => 'all', 'store_id' => 2, 'is_simulated' => 0],
            ]],
            ['commit'],
        ], $this->writes);
    }

    public function testPathAndTimeHelpers(): void
    {
        $this->assertSame(sha1('/a b/café'), HiddenTrafficData::pathHash('/a%20b/caf%C3%A9?x=1'));
        $this->assertSame('/caf%C3%A9%20x.html', HiddenTrafficData::browserPath('/café x.html'));
        $this->assertSame('/plain-1_2.html', HiddenTrafficData::browserPath('/plain-1_2.html'));
        $this->assertSame('2026-09-22 00:00:10', HiddenTrafficData::time(self::F + 10));
        $this->assertSame(self::F + 10, HiddenTrafficData::unix('2026-09-22 00:00:10'));
        $this->assertSame(0, HiddenTrafficData::unix('not a date'));
    }
}
