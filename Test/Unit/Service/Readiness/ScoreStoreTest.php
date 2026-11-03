<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Readiness;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Panth\AiVisibility\Service\Readiness\ScoreStore;
use PHPUnit\Framework\TestCase;

/**
 * Stored readiness scores: rewrite per store slice and the lowest-first list.
 */
class ScoreStoreTest extends TestCase
{
    public function testReplaceUpsertsRowsAndDeletesProductsNotScoredThisRun(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $inserted = [];
        $connection->expects($this->exactly(2))->method('insertOnDuplicate')->willReturnCallback(
            function (string $table, array $data, array $fields) use (&$inserted): int {
                $this->assertSame('panth_aiv_product_score', $table);
                $this->assertSame(['score', 'features', 'missing', 'model_version', 'computed_at'], $fields);
                $inserted = array_merge($inserted, $data);
                return count($data);
            }
        );
        $connection->expects($this->once())->method('delete')->with('panth_aiv_product_score', [
            'store_id = ?' => 2,
            'is_simulated = ?' => 1,
            'computed_at < ?' => '2026-11-02 04:50:00',
        ]);
        $rows = [];
        for ($id = 1; $id <= 501; $id++) {
            $rows[$id] = ['score' => $id === 1 ? 140 : 40, 'missing' => ['in_llms', 'bad code!'], 'features' => ['reviews' => 1.234567]];
        }

        $written = $this->store($connection)->replace(2, true, $rows, 4, '2026-11-02 04:50:00');

        $this->assertSame(501, $written);
        $this->assertCount(501, $inserted);
        $this->assertSame([
            'store_id' => 2,
            'product_id' => 1,
            'score' => 100,
            'features' => '{"reviews":1.2346}',
            'missing' => 'in_llms,badcode',
            'model_version' => 4,
            'computed_at' => '2026-11-02 04:50:00',
            'is_simulated' => 1,
        ], $inserted[0]);
    }

    public function testLowestReadsRealRowsLowestFirstWithBoundedLimit(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('quoteIdentifier')->willReturnCallback(static fn (string $name): string => '`' . $name . '`');
        $connection->expects($this->once())->method('fetchAll')->with(
            $this->callback(static function (string $sql): bool {
                return str_contains($sql, 'WHERE s.store_id = ? AND s.is_simulated = 0')
                    && str_contains($sql, 'ORDER BY s.score ASC, s.product_id ASC LIMIT 1000 OFFSET 0');
            }),
            [3]
        )->willReturn([
            ['product_id' => '9', 'score' => '12', 'missing' => 'sd_complete,reviews', 'features' => '{"reviews":0}',
                'computed_at' => '2026-11-02 04:50:00'],
            ['product_id' => '4', 'score' => '30', 'missing' => '', 'features' => 'not json', 'computed_at' => '2026-11-02 04:50:00'],
        ]);

        $rows = $this->store($connection)->lowest(3, 5000, -4);

        $this->assertSame([
            'product_id' => 9,
            'score' => 12,
            'missing' => ['sd_complete', 'reviews'],
            'features' => ['reviews' => 0],
            'computed_at' => '2026-11-02 04:50:00',
        ], $rows[0]);
        $this->assertSame([], $rows[1]['missing']);
        $this->assertSame([], $rows[1]['features']);
    }

    public function testMissingListKeepsWholeCodesWithinTheColumn(): void
    {
        $codes = array_fill(0, 30, 'days_since_update');
        $list = ScoreStore::missingList($codes);
        $this->assertLessThanOrEqual(255, strlen($list));
        $this->assertSame(14, count(explode(',', $list)));
        $this->assertSame('', ScoreStore::missingList(['', '!!']));
    }

    /**
     * @param AdapterInterface $connection
     * @return ScoreStore
     */
    private function store(AdapterInterface $connection): ScoreStore
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        return new ScoreStore($resource, new Json());
    }
}
