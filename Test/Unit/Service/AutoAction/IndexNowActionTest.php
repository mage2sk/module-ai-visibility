<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\AutoAction;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Service\AutoAction\IndexNowAction;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class IndexNowActionTest extends TestCase
{
    private const BASE = 'https://shop.example/';

    /**
     * IndexNow queue rows: queue_id => [store_id, url_hash, url, action, attempts]
     *
     * @var array<int, array>
     */
    private array $queue = [];

    /**
     * url_rewrite rows
     *
     * @var array<int, array>
     */
    private array $rewrites = [];

    /**
     * Recorded calls per select: object id => [[method, args], ...]
     *
     * @var array<int, array>
     */
    private array $selects = [];

    /**
     * @var array<int, array>
     */
    private array $inserts = [];

    private bool $moduleEnabled = true;

    private bool $tableExists = true;

    private bool $flag = true;

    private ?string $apiKey = 'abcdef12-3456';

    /**
     * @var array<int, array>
     */
    private array $flagCalls = [];

    private int $queries = 0;

    protected function setUp(): void
    {
        $this->queue = [];
        $this->rewrites = [
            ['entity_id' => '5', 'request_path' => 'gear/bag-five.html', 'metadata' => '{"category_id":"3"}', 'store_id' => 1],
            ['entity_id' => '5', 'request_path' => 'bag-five.html', 'metadata' => null, 'store_id' => 1],
            ['entity_id' => '7', 'request_path' => 'tee-seven.html', 'metadata' => null, 'store_id' => 1],
            ['entity_id' => '8', 'request_path' => 'other-store.html', 'metadata' => null, 'store_id' => 2],
            ['entity_id' => '9', 'request_path' => 'shirt-nine.html', 'metadata' => null, 'store_id' => 1],
        ];
        $this->selects = [];
        $this->inserts = [];
        $this->moduleEnabled = true;
        $this->tableExists = true;
        $this->flag = true;
        $this->apiKey = 'abcdef12-3456';
        $this->flagCalls = [];
        $this->queries = 0;
    }

    public function testRuleCodeAndLabel(): void
    {
        $action = $this->action();
        $this->assertSame('never_crawled_products', $action->ruleCode());
        $this->assertStringContainsString('Panth IndexNow', $action->label());
    }

    public function testAvailableOnlyWhenInstalledEnabledAndConfiguredForTheStoreView(): void
    {
        $this->assertTrue($this->action()->isAvailable(3));
        $this->assertSame([[IndexNowAction::XML_PATH_ENABLED, ScopeInterface::SCOPE_STORE, 3]], $this->flagCalls);
        $this->assertFalse($this->action()->isAvailable(0), 'no store view');
    }

    /**
     * @dataProvider unavailableProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unavailableProvider')]
    public function testUnavailable(string $field, $value): void
    {
        $this->{$field} = $value;
        $this->assertFalse($this->action()->isAvailable(1));
    }

    public static function unavailableProvider(): array
    {
        return [
            'module disabled or missing' => ['moduleEnabled', false],
            'queue table missing' => ['tableExists', false],
            'IndexNow switched off for the store view (the dev store today)' => ['flag', false],
            'no API key' => ['apiKey', null],
            'API key too short' => ['apiKey', 'abc123'],
            'API key with invalid characters' => ['apiKey', 'abcd efgh!'],
        ];
    }

    public function testBrokenChecksMeanUnavailable(): void
    {
        $modules = $this->createStub(ModuleManager::class);
        $modules->method('isEnabled')->willThrowException(new \RuntimeException('cache'));
        $action = new IndexNowAction(
            $modules,
            $this->resource(),
            $this->scopeConfig(),
            $this->storeManager(),
            $this->createStub(LoggerInterface::class)
        );
        $this->assertFalse($action->isAvailable(1));
    }

    public function testQueuesProductUrlsLikeIndexNowAndKeepsOnlyItsOwnRows(): void
    {
        $this->queue[40] = [1, sha1(self::BASE . 'tee-seven.html'), self::BASE . 'tee-seven.html', 'update', 0];

        $payload = $this->action()->execute($this->rec(['5', 'product:6', '7', 'x', '0', '5']), 10, false);

        $five = self::BASE . 'bag-five.html';
        $this->assertSame(2, $payload['items'], 'product 6 has no URL; 8 is another store view');
        $this->assertSame(['5', '7'], $payload['subjects']);
        $this->assertSame(1, $payload['queued']);
        $this->assertSame(1, $payload['already_queued']);
        $this->assertSame([['id' => 41, 'hash' => sha1($five)]], $payload['queue'], 'the row IndexNow had is not ours');
        $this->assertSame([1, sha1($five), $five, 'update', 0], $this->queue[41]);
        $this->assertSame(
            [['panth_index_now_queue', ['store_id', 'url_hash', 'url', 'action', 'attempts'], AdapterInterface::INSERT_IGNORE]],
            array_map(static fn (array $i): array => [$i[0], $i[1], $i[3]], $this->inserts)
        );
        $this->assertSame(1, $payload['store_id']);
    }

    public function testDirectRewriteWithoutCategoryIsPreferred(): void
    {
        $payload = $this->action()->execute($this->rec(['5']), 10, false);
        $this->assertSame(sha1(self::BASE . 'bag-five.html'), $payload['queue'][0]['hash']);
    }

    public function testLimitCapsTheUrls(): void
    {
        $payload = $this->action()->execute($this->rec(['9', '5', '7']), 2, false);

        $this->assertSame(['9', '5'], $payload['subjects'], 'subject order kept');
        $this->assertCount(2, $this->queue);
    }

    public function testDryRunWritesNothing(): void
    {
        $payload = $this->action()->execute($this->rec(['5', '7']), 10, true);

        $this->assertSame(2, $payload['items']);
        $this->assertSame(2, $payload['queued']);
        $this->assertSame([], $payload['queue']);
        $this->assertSame([], $this->inserts);
        $this->assertSame([], $this->queue);
    }

    public function testEverythingAlreadyQueuedInsertsNothing(): void
    {
        $this->queue[3] = [1, sha1(self::BASE . 'tee-seven.html'), self::BASE . 'tee-seven.html', 'update', 0];

        $payload = $this->action()->execute($this->rec(['7']), 10, false);

        $this->assertSame(1, $payload['items']);
        $this->assertSame([], $payload['queue']);
        $this->assertSame([], $this->inserts);
    }

    /**
     * @dataProvider nothingToDoProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('nothingToDoProvider')]
    public function testNothingToDo(array $rec, int $limit): void
    {
        $payload = $this->action()->execute($rec, $limit, false);

        $this->assertSame(0, $payload['items']);
        $this->assertSame([], $payload['subjects']);
        $this->assertSame([], $this->inserts);
    }

    public static function nothingToDoProvider(): array
    {
        return [
            'no subjects' => [['store_id' => 1, 'evidence' => []], 10],
            'store 0' => [['store_id' => 0, 'evidence' => ['subjects' => ['5']]], 10],
            'no limit left' => [['store_id' => 1, 'evidence' => ['subjects' => ['5']]], 0],
            'no product URL' => [['store_id' => 1, 'evidence' => ['subjects' => ['6']]], 10],
        ];
    }

    public function testUndoDeletesOnlyOurRowsThatAreStillQueued(): void
    {
        $five = self::BASE . 'bag-five.html';
        $this->queue[41] = [1, sha1($five), $five, 'update', 0];
        $this->queue[43] = [1, sha1('https://shop.example/re-used-id'), 'https://shop.example/re-used-id', 'update', 0];
        $this->queue[50] = [1, 'aaa', 'https://shop.example/not-ours', 'update', 0];
        $payload = [
            'items' => 3,
            'store_id' => 1,
            'queue' => [
                ['id' => 41, 'hash' => sha1($five)],
                ['id' => 42, 'hash' => sha1('sent already')],
                ['id' => 43, 'hash' => sha1('a different URL')],
            ],
        ];

        $result = $this->action()->undo($payload);

        $this->assertSame(1, $result['undone']);
        $this->assertSame(2, $result['kept']);
        $this->assertStringContainsString('cannot be recalled', $result['message']);
        $this->assertSame([43, 50], array_keys($this->queue));
    }

    public function testUndoMessages(): void
    {
        $this->queue[41] = [1, 'h1', 'u1', 'update', 0];
        $all = $this->action()->undo(['items' => 1, 'store_id' => 1, 'queue' => [['id' => 41, 'hash' => 'h1']]]);
        $this->assertSame(['undone' => 1, 'kept' => 0], array_slice($all, 0, 2));
        $this->assertStringContainsString('before they were sent', $all['message']);

        $none = $this->action()->undo(['items' => 2, 'store_id' => 1, 'queue' => [['id' => 41, 'hash' => 'h1']]]);
        $this->assertSame(['undone' => 0, 'kept' => 2], array_slice($none, 0, 2));
        $this->assertStringContainsString('already submitted', $none['message']);
    }

    public function testUndoReportsUrlsIndexNowHadQueuedItselfSeparately(): void
    {
        // 4 URLs: 1 was already in IndexNow's queue (not ours), 3 were queued by us: 1 still queued, 2 sent.
        $this->queue[41] = [1, 'h1', 'u1', 'update', 0];
        $result = $this->action()->undo([
            'items' => 4, 'store_id' => 1, 'queued' => 3, 'already_queued' => 1,
            'queue' => [['id' => 41, 'hash' => 'h1'], ['id' => 42, 'hash' => 'h2'], ['id' => 43, 'hash' => 'h3']],
        ]);

        $this->assertSame(['undone' => 1, 'kept' => 2, 'already_queued' => 1], array_slice($result, 0, 3));
        $this->assertStringContainsString('1 URL(s) were taken out of the IndexNow queue', $result['message']);
        $this->assertStringContainsString('2 URL(s) were already submitted', $result['message']);
        $this->assertStringContainsString('1 URL(s) were already queued by IndexNow itself', $result['message']);

        $only = $this->action()->undo(['items' => 2, 'store_id' => 1, 'already_queued' => 2, 'queue' => []]);
        $this->assertSame(['undone' => 0, 'kept' => 0, 'already_queued' => 2], array_slice($only, 0, 3));
        $this->assertStringNotContainsString('submitted', $only['message']);
    }

    public function testUndoWithoutTheQueueTableRecallsNothing(): void
    {
        $this->tableExists = false;
        $this->queue[41] = [1, 'h1', 'u1', 'update', 0];

        $result = $this->action()->undo(['items' => 1, 'store_id' => 1, 'queue' => [['id' => 41, 'hash' => 'h1']]]);

        $this->assertSame(0, $result['undone']);
        $this->assertSame([41], array_keys($this->queue));
    }

    public function testNeverReferencesTheOptionalModulesClasses(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 4) . '/Service/AutoAction/IndexNowAction.php');
        $this->assertStringNotContainsString('Panth\\IndexNow', $source);
        $this->assertStringNotContainsString('Submitter', preg_replace('/\/\*.*?\*\//s', '', $source));
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Recommendation row
     *
     * @param string[] $subjects
     * @return array
     */
    private function rec(array $subjects): array
    {
        return ['rec_id' => 10, 'store_id' => 1, 'rule_code' => 'never_crawled_products', 'evidence' => ['subjects' => $subjects]];
    }

    /**
     * Action on the fakes
     *
     * @return IndexNowAction
     */
    private function action(): IndexNowAction
    {
        $modules = $this->createStub(ModuleManager::class);
        $modules->method('isEnabled')->willReturnCallback(fn (string $name): bool => $name === 'Panth_IndexNow' && $this->moduleEnabled);
        return new IndexNowAction(
            $modules,
            $this->resource(),
            $this->scopeConfig(),
            $this->storeManager(),
            $this->createStub(LoggerInterface::class)
        );
    }

    /**
     * Scope config with the IndexNow switch and key
     *
     * @return ScopeConfigInterface
     */
    private function scopeConfig(): ScopeConfigInterface
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(function (...$args): bool {
            $this->flagCalls[] = $args;
            return $this->flag;
        });
        $config->method('getValue')->willReturnCallback(
            fn (string $path) => $path === IndexNowAction::XML_PATH_API_KEY ? $this->apiKey : null
        );
        return $config;
    }

    /**
     * Store manager with a secure storefront
     *
     * @return StoreManagerInterface
     */
    private function storeManager(): StoreManagerInterface
    {
        $store = $this->createStub(Store::class);
        $store->method('isFrontUrlSecure')->willReturn(true);
        $store->method('getBaseUrl')->willReturnCallback(
            static fn ($type = UrlInterface::URL_TYPE_LINK, $secure = null): string
                => $type === UrlInterface::URL_TYPE_LINK && $secure === true ? rtrim(self::BASE, '/') : 'http://wrong/'
        );
        $manager = $this->createStub(StoreManagerInterface::class);
        $manager->method('getStore')->willReturn($store);
        return $manager;
    }

    /**
     * Resource on the in-memory queue and url_rewrite rows
     *
     * @return ResourceConnection
     */
    private function resource(): ResourceConnection
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('isTableExists')->willReturnCallback(
            fn ($name): bool => $name === 'panth_index_now_queue' && $this->tableExists
        );
        $connection->method('select')->willReturnCallback(function () {
            $select = $this->createStub(Select::class);
            $id = spl_object_id($select);
            $this->selects[$id] = [];
            foreach (['from', 'where'] as $method) {
                $select->method($method)->willReturnCallback(function (...$args) use ($select, $id, $method) {
                    $this->selects[$id][] = [$method, $args];
                    return $select;
                });
            }
            return $select;
        });
        $connection->method('fetchPairs')->willReturnCallback(function ($select): array {
            $this->queries++;
            $calls = $this->selects[spl_object_id($select)];
            $columns = $this->arg($calls, 'from', 1);
            $store = $this->whereValue($calls, 'store_id = ?');
            $hashes = $this->whereValue($calls, 'url_hash IN (?)');
            $ids = $this->whereValue($calls, 'queue_id IN (?)');
            $out = [];
            foreach ($this->queue as $queueId => [$rowStore, $hash]) {
                if ($rowStore !== $store || ($hashes !== null && !in_array($hash, $hashes, true))
                    || ($ids !== null && !in_array($queueId, $ids, true))
                ) {
                    continue;
                }
                if ($columns === ['url_hash', 'queue_id']) {
                    $out[$hash] = (string)$queueId;
                } else {
                    $out[$queueId] = $hash;
                }
            }
            return $out;
        });
        $connection->method('fetchAll')->willReturnCallback(function ($select): array {
            $this->queries++;
            $calls = $this->selects[spl_object_id($select)];
            $this->assertSame('product', $this->whereValue($calls, 'entity_type = ?'));
            $this->assertSame(0, $this->whereValue($calls, 'redirect_type = ?'));
            $store = $this->whereValue($calls, 'store_id = ?');
            $ids = $this->whereValue($calls, 'entity_id IN (?)');
            return array_values(array_filter(
                $this->rewrites,
                static fn (array $r): bool => $r['store_id'] === $store && in_array((int)$r['entity_id'], $ids, true)
            ));
        });
        $connection->method('insertArray')->willReturnCallback(function ($table, array $columns, array $rows, $strategy = 0): int {
            $this->inserts[] = [$table, $columns, $rows, $strategy];
            $next = max(array_merge([40], array_keys($this->queue))) + 1;
            foreach ($rows as $row) {
                foreach ($this->queue as $existing) {
                    if ($existing[0] === $row[0] && $existing[1] === $row[1]) {
                        continue 2;
                    }
                }
                $this->queue[$next++] = $row;
            }
            return count($rows);
        });
        $connection->method('delete')->willReturnCallback(function ($table, $where): int {
            $deleted = 0;
            foreach ($where['queue_id IN (?)'] as $id) {
                if (isset($this->queue[$id]) && $this->queue[$id][0] === $where['store_id = ?']) {
                    unset($this->queue[$id]);
                    $deleted++;
                }
            }
            return $deleted;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        return $resource;
    }

    /**
     * Argument of the first call of a method
     *
     * @param array $calls
     * @param string $method
     * @param int $index
     * @return mixed
     */
    private function arg(array $calls, string $method, int $index)
    {
        foreach ($calls as [$name, $args]) {
            if ($name === $method) {
                return $args[$index] ?? null;
            }
        }
        return null;
    }

    /**
     * Bound value of a where() condition (null when absent)
     *
     * @param array $calls
     * @param string $condition
     * @return mixed
     */
    private function whereValue(array $calls, string $condition)
    {
        foreach ($calls as [$name, $args]) {
            if ($name === 'where' && $args[0] === $condition) {
                return $args[1] ?? null;
            }
        }
        return null;
    }
}
