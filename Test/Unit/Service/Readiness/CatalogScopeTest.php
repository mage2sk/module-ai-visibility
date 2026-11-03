<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Readiness;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Service\Readiness\CatalogScope;
use Panth\AiVisibility\Service\Recommendation\Rule\Support\StockStatusLookup;
use PHPUnit\Framework\TestCase;

/**
 * Catalogue reads: bound SQL, store-over-default values, URL choice, review and timing aggregation.
 */
class CatalogScopeTest extends TestCase
{
    /**
     * @var array<int, array{0: string, 1: array}>
     */
    private array $queries = [];

    protected function setUp(): void
    {
        $this->queries = [];
    }

    public function testEligibleProductsAreEnabledVisibleAndInTheWebsite(): void
    {
        $scope = $this->scope(['fetchPairs' => [9 => '2026-10-01 00:00:00', 12 => '2026-10-02 00:00:00']]);

        $result = $scope->filterEligible(1, [12, 9, 9, -1]);

        $this->assertSame([9 => '2026-10-01 00:00:00', 12 => '2026-10-02 00:00:00'], $result);
        [$sql, $bind] = $this->lastQuery();
        $this->assertStringContainsString('COALESCE(ss.value, sd.value) = 1', $sql);
        $this->assertStringContainsString('COALESCE(vs.value, vd.value) IN (2, 3, 4)', $sql);
        $this->assertStringContainsString('w.website_id = ?', $sql);
        // status id 97, visibility id 99, store 1, website 5, then the IDs
        $this->assertSame([97, 99, 97, 1, 99, 1, 5, 12, 9], $bind);
        $this->assertSame([], $scope->filterEligible(1, []));
    }

    public function testEligibleIdsAreLimitedAndOrdered(): void
    {
        $scope = $this->scope(['fetchCol' => ['3', '8']]);

        $this->assertSame([3, 8], $scope->eligibleIds(0, 20001));
        [$sql, $bind] = $this->lastQuery();
        $this->assertStringEndsWith('ORDER BY e.entity_id ASC LIMIT 20001', $sql);
        $this->assertStringNotContainsString('website', $sql, 'store 0 has no website filter');
        $this->assertSame([97, 99], $bind);
    }

    public function testAttributeValuesPreferTheStoreValueAndDropEmptyOnes(): void
    {
        $scope = $this->scope(['fetchAll' => [
            ['entity_id' => '1', 'default_value' => '5', 'store_value' => '7'],
            ['entity_id' => '2', 'default_value' => '5', 'store_value' => null],
            ['entity_id' => '3', 'default_value' => '  ', 'store_value' => null],
        ]]);

        $this->assertSame([1 => '7', 2 => '5'], $scope->attributeValues('manufacturer', 2, [1, 2, 3]));
        [$sql, $bind] = $this->lastQuery();
        $this->assertStringContainsString('catalog_product_entity_int', $sql);
        $this->assertSame([83, 83, 2, 1, 2, 3], $bind);
        $this->assertSame([], $scope->attributeValues('sku', 2, [1]), 'static attributes are not EAV values');
        $this->assertFalse($scope->hasAttribute('unknown_code'));
    }

    public function testProductPathPrefersTheRewriteWithoutCategoryPath(): void
    {
        $scope = $this->scope(['fetchAll' => [
            ['entity_id' => '4', 'request_path' => 'men/tops/tee.html', 'metadata' => '{"category_id":"3"}'],
            ['entity_id' => '4', 'request_path' => 'tee-long-name.html', 'metadata' => null],
            ['entity_id' => '6', 'request_path' => 'gear/bags/b.html', 'metadata' => '{"category_id":"4"}'],
            ['entity_id' => '6', 'request_path' => 'gear/b.html', 'metadata' => '{"category_id":"3"}'],
        ]]);

        $this->assertSame([4 => 'tee-long-name.html', 6 => 'gear/b.html'], $scope->productPaths(1, [4, 6]));
        $this->assertSame(['product', 1, 4, 6], $this->lastQuery()[1]);
        $this->assertSame([], $scope->productPaths(0, [4]));
    }

    public function testReviewCountsBindTheStoreBeforeTheStatus(): void
    {
        $scope = $this->scope(['fetchPairs' => [5 => '3']]);

        $this->assertSame([5 => 3], $scope->reviewCounts(1, [5, 6]));
        [$sql, $bind] = $this->lastQuery();
        $this->assertStringContainsString('rs.store_id = ?', $sql);
        $this->assertSame(['product', 1, 1, 5, 6], $bind);

        $scope->reviewCounts(0, [5]);
        $this->assertSame(['product', 1, 5], $this->lastQuery()[1]);
    }

    public function testBotMsIsTheMeanOfTimedHitsOfRealRows(): void
    {
        $scope = $this->scope(['fetchAll' => [
            ['entity_id' => '5', 'total_ms' => '3000', 'timed' => '6'],
            ['entity_id' => '6', 'total_ms' => '0', 'timed' => '0'],
        ]]);

        $this->assertSame([5 => 500.0], $scope->botMs(1, [5, 6], '2026-08-04'));
        [$sql, $bind] = $this->lastQuery();
        $this->assertStringContainsString('p.is_simulated = 0', $sql);
        $this->assertSame(['product', '2026-08-04', 1, 5, 6], $bind);
    }

    public function testPricedCombinesTheAttributeAndThePriceIndex(): void
    {
        $scope = $this->scope([
            'fetchAll' => [['entity_id' => '1', 'default_value' => '9.99', 'store_value' => null]],
            'fetchCol' => ['2'],
        ]);

        $this->assertSame([1 => true, 2 => true], $scope->priced(1, [1, 2, 3]));
        $this->assertSame([5, 0, 1, 2, 3], $this->lastQuery()[1], 'website 5, not logged in');
    }

    public function testIdListsAreCleanedAndCapped(): void
    {
        $ids = CatalogScope::cleanIds(array_merge(['7', 7, 0, -3, 'x'], range(100, 700)));
        $this->assertSame(7, $ids[0]);
        $this->assertCount(CatalogScope::CHUNK, $ids);
        $this->assertSame('?, ?, ?', CatalogScope::placeholders(3));
    }

    /**
     * Scope over a fake adapter that answers attribute lookups and the given fetch results
     *
     * @param array<string, mixed> $results Method => result
     * @return CatalogScope
     */
    private function scope(array $results): CatalogScope
    {
        $attributes = [
            'status' => ['attribute_id' => '97', 'backend_type' => 'int'],
            'visibility' => ['attribute_id' => '99', 'backend_type' => 'int'],
            'manufacturer' => ['attribute_id' => '83', 'backend_type' => 'int'],
            'price' => ['attribute_id' => '77', 'backend_type' => 'decimal'],
            'sku' => ['attribute_id' => '74', 'backend_type' => 'static'],
        ];
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('quoteIdentifier')->willReturnArgument(0);
        $connection->method('tableColumnExists')->willReturn(false);
        $connection->method('isTableExists')->willReturn(true);
        $connection->method('fetchRow')->willReturnCallback(
            static fn (string $sql, array $bind) => $attributes[$bind[1]] ?? false
        );
        foreach (['fetchAll' => [], 'fetchPairs' => [], 'fetchCol' => []] as $method => $default) {
            $connection->method($method)->willReturnCallback(function (string $sql, array $bind) use ($results, $method, $default) {
                $this->queries[] = [$sql, $bind];
                return $results[$method] ?? $default;
            });
        }
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn(5);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new CatalogScope($resource, $storeManager, $this->createStub(StockStatusLookup::class));
    }

    /**
     * @return array{0: string, 1: array}
     */
    private function lastQuery(): array
    {
        return $this->queries[count($this->queries) - 1];
    }
}
