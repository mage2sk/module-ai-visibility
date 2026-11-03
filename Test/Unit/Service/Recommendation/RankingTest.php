<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Recommendation;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Panth\AiVisibility\Api\EffectivenessInterface;
use Panth\AiVisibility\Service\Recommendation\Ranking;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RankingTest extends TestCase
{
    /**
     * Rows of the DISTINCT (rule, store) query
     *
     * @var array
     */
    private array $pairs = [];

    /**
     * Multipliers the effectiveness model returns: "rule|store" => value
     *
     * @var array<string, float>
     */
    private array $multipliers = [];

    /**
     * Captured [sql, bind] of the pairs query
     *
     * @var array
     */
    private array $pairQuery = [];

    private bool $fail = false;

    public function testExpressionIsImpactTimesFeedbackTimesMultiplier(): void
    {
        $this->pairs = [
            ['rule_code' => 'bot_404', 'store_id' => '1'],
            ['rule_code' => 'llms_not_served', 'store_id' => '1'],
            ['rule_code' => 'bot_404', 'store_id' => '2'],
            ['rule_code' => 'never_crawled_products', 'store_id' => '2'],
        ];
        $this->multipliers = [
            'bot_404|1' => 0.5,
            'llms_not_served|1' => 1.0,
            'bot_404|2' => 4 / 7,
            'never_crawled_products|2' => 9.0,
        ];
        $bind = ['status' => 'open'];

        $sql = $this->ranking()->expression($bind, null, false, (int)strtotime('2026-11-02 05:30:00 UTC'));

        $this->assertStringStartsWith('(r.impact_score * CASE WHEN EXISTS (SELECT 1 FROM panth_aiv_recommendation AS f', $sql);
        $this->assertStringContainsString('f.feedback = -1 AND f.is_simulated = 0', $sql);
        $this->assertStringContainsString('>= :since) THEN 0.5 ELSE 1 END', $sql);
        // 1.0 is left out; out-of-range values are clamped to 0.5-1.5; sorted by rule|store
        $this->assertStringEndsWith(
            ' * CASE WHEN r.store_id = 1 AND r.rule_code = :rank_rule0 THEN 0.500000'
            . ' WHEN r.store_id = 2 AND r.rule_code = :rank_rule1 THEN 0.571429'
            . ' WHEN r.store_id = 2 AND r.rule_code = :rank_rule2 THEN 1.500000 ELSE 1 END)',
            $sql
        );
        $this->assertSame([
            'status' => 'open',
            'since' => '2026-10-03 05:30:00',
            'rank_rule0' => 'bot_404',
            'rank_rule1' => 'bot_404',
            'rank_rule2' => 'never_crawled_products',
        ], $bind);
        [$pairSql, $pairBind] = $this->pairQuery;
        $this->assertStringContainsString('status = :rank_status AND is_simulated = :rank_simulated', $pairSql);
        $this->assertStringNotContainsString(':rank_store', $pairSql);
        $this->assertSame(['rank_status' => 'open', 'rank_simulated' => 0], $pairBind);
    }

    public function testAllNeutralMultipliersAddNoCase(): void
    {
        $this->pairs = [['rule_code' => 'bot_404', 'store_id' => '1']];
        $this->multipliers = ['bot_404|1' => 1.0];
        $bind = [];

        $sql = $this->ranking()->expression($bind, 1, true);

        $this->assertStringEndsWith('THEN 0.5 ELSE 1 END)', $sql);
        $this->assertSame(['rank_status' => 'open', 'rank_simulated' => 1, 'rank_store' => 1], $this->pairQuery[1]);
        $this->assertSame(['since'], array_keys($bind));
    }

    public function testUnreadableMultipliersCountAsNeutral(): void
    {
        $this->fail = true;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with($this->stringContains('using 1.0'));
        $bind = [];

        $sql = (new Ranking($this->resource(), $this->effectiveness(), $logger))->expression($bind);

        $this->assertStringEndsWith('THEN 0.5 ELSE 1 END)', $sql);
    }

    public function testMultipliersAreListedOncePerRuleAndStore(): void
    {
        $this->pairs = [
            ['rule_code' => 'bot_404', 'store_id' => '1'],
            ['rule_code' => 'bot_404', 'store_id' => '1'],
            ['rule_code' => '', 'store_id' => '1'],
        ];
        $this->multipliers = ['bot_404|1' => 1.25];
        $this->assertSame(
            ['bot_404|1' => ['rule' => 'bot_404', 'store' => 1, 'multiplier' => 1.25]],
            $this->ranking()->multipliers()
        );
    }

    /**
     * Ranking under test
     *
     * @return Ranking
     */
    private function ranking(): Ranking
    {
        return new Ranking($this->resource(), $this->effectiveness(), $this->createStub(LoggerInterface::class));
    }

    /**
     * Effectiveness stub on $this->multipliers
     *
     * @return EffectivenessInterface
     */
    private function effectiveness(): EffectivenessInterface
    {
        $effectiveness = $this->createStub(EffectivenessInterface::class);
        $effectiveness->method('multiplier')->willReturnCallback(
            fn (string $rule, int $store): float => $this->multipliers[$rule . '|' . $store] ?? 1.0
        );
        return $effectiveness;
    }

    /**
     * Resource with an adapter answering the pairs query
     *
     * @return ResourceConnection
     */
    private function resource(): ResourceConnection
    {
        $adapter = $this->createStub(AdapterInterface::class);
        $adapter->method('fetchAll')->willReturnCallback(function (string $sql, array $bind): array {
            if ($this->fail) {
                throw new \RuntimeException('db');
            }
            $this->pairQuery = [$sql, $bind];
            return $this->pairs;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnArgument(0);
        return $resource;
    }
}
