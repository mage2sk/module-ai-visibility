<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\DeepTest;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Service\AutoAction\IndexNowAction;
use Panth\AiVisibility\Service\Learning\Effectiveness;
use Panth\AiVisibility\Test\Unit\Service\AutoAction\FakeActionDbTrait;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Deep test F4 (1.2): ranking multiplier math and auto-action semantics.
 *
 * Failing tests prove defects:
 * - testUnavailableActionTellsWhy: Runner::run() reports "0 auto-action(s) touched 0 item(s)." when
 *   the only selected action is unavailable (Panth_IndexNow off), no reason.
 * - testReopenedRecommendationIsActedOnAgainAfterItsFixWasVerified: one fingerprint per store for
 *   never_crawled_products, so the NOT EXISTS (any auto action of the rec) filter makes the auto-action
 *   a once-per-store-view-forever action.
 * - testUndoDoesNotCallUrlsIndexNowQueuedItselfAlreadySubmitted: already_queued URLs (IndexNow's own
 *   rows, possibly still queued) are reported as "already submitted".
 */
class V12F4Test extends TestCase
{
    use FakeActionDbTrait;

    /**
     * @dataProvider multiplierProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('multiplierProvider')]
    public function testMultiplierMatchesTheSpecFormula(int $helped, int $noEffect, int $worse, float $expected): void
    {
        $this->assertEqualsWithDelta($expected, Effectiveness::multiplierFor($helped, $noEffect, $worse), 1e-12);
    }

    /**
     * p = (h + 2) / (h + n + w + 4), multiplier = clamp(2p, 0.5, 1.5), 1.0 without verdicts
     *
     * @return array
     */
    public static function multiplierProvider(): array
    {
        return [
            'none' => [0, 0, 0, 1.0],
            'one helped' => [1, 0, 0, 1.2],
            'one no effect' => [0, 1, 0, 0.8],
            'one worse' => [0, 0, 1, 0.8],
            '3h 1n' => [3, 1, 0, 1.25],
            '0h 1n 3w' => [0, 1, 3, 0.5],
            '4 not helped' => [0, 2, 2, 0.5],
            '3 not helped' => [0, 3, 0, 4 / 7],
            '20 helped clamps' => [20, 0, 0, 1.5],
            '8h 0n' => [8, 0, 0, 1.5],
            '2h 2w' => [2, 0, 2, 1.0],
            'negative counts ignored' => [-5, 0, 0, 1.0],
        ];
    }

    public function testUnavailableActionTellsWhy(): void
    {
        $action = $this->action();
        $action->available = [1 => false];
        $this->rec(10, 90, 1);

        $result = $this->fakeRunner([$action])->run();

        $this->assertSame([], $result['actions']);
        $this->assertStringNotContainsString(
            '0 auto-action(s) touched 0 item(s)',
            $result['message'],
            'the merchant / CLI must learn that the action is not available (e.g. Panth IndexNow off)'
        );
    }

    public function testReopenedRecommendationIsActedOnAgainAfterItsFixWasVerified(): void
    {
        $action = $this->action();
        $this->rec(10, 50, 1, ['subjects' => ['9', '10']]);
        $runner = $this->fakeRunner([$action]);
        $runner->run();
        $this->assertCount(1, $this->actionRows);

        // Nightly verification finished; 30 days later the engine reopens the same fingerprint (same rec_id).
        foreach ($this->actionRows as $id => $row) {
            $this->actionRows[$id]['status'] = 'verified';
            $this->actionRows[$id]['applied_at'] = '2026-09-20 05:30:00';
        }
        $this->recs[10]['status'] = 'open';
        $this->recs[10]['evidence'] = ['subjects' => ['12', '13', '14']];

        $runner->run();
        $this->assertSame(2, $action->executions(), 'new never-crawled products of the store are never auto-submitted again');
    }

    public function testUndoDoesNotCallUrlsIndexNowQueuedItselfAlreadySubmitted(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('isTableExists')->willReturn(true);
        $connection->method('fetchPairs')->willReturn([]);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $action = new IndexNowAction(
            $this->createStub(ModuleManager::class),
            $resource,
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(LoggerInterface::class)
        );
        // execute() payload when the one URL was already in IndexNow's queue: nothing of ours was inserted.
        $result = $action->undo([
            'items' => 1, 'subjects' => ['9'], 'store_id' => 2, 'queued' => 0, 'already_queued' => 1, 'queue' => [],
        ]);

        $this->assertStringNotContainsString('already submitted', $result['message']);
    }
}
