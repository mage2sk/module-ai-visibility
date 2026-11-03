<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\AutoAction;

use Magento\Framework\Exception\LocalizedException;
use Panth\AiVisibility\Service\AutoAction\Runner;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RunnerTest extends TestCase
{
    use FakeActionDbTrait;

    public function testKillSwitchOffDoesNothingAtAll(): void
    {
        $this->enabled = [false];
        $action = $this->action();
        $this->rec(10);

        foreach ([false, true] as $dryRun) {
            $result = $this->runner([$action])->run($dryRun);
            $this->assertFalse($result['enabled']);
            $this->assertSame([], $result['actions']);
            $this->assertSame(0, $result['items']);
            $this->assertStringContainsString('switched off', $result['message']);
        }
        $this->assertSame([], $action->calls, 'not even isAvailable() is asked');
        $this->assertSame([], $this->sql, 'no query at all');
        $this->assertSame('open', $this->recs[10]['status']);
    }

    public function testSavedOffInTheDatabaseWinsOverLoadedConfiguration(): void
    {
        $this->savedSwitch = '0';
        $action = $this->action();
        $this->rec(10);

        $result = $this->runner([$action])->run();

        $this->assertFalse($result['enabled']);
        $this->assertSame([], $action->calls);
    }

    public function testUnreadableKillSwitchCountsAsOff(): void
    {
        $this->failSwitchRead = true;
        $action = $this->action();
        $this->rec(10);

        $this->assertFalse($this->runner([$action])->run()['enabled']);
        $this->assertSame([], $action->calls);
    }

    public function testKillSwitchIsRecheckedBeforeEveryAction(): void
    {
        // start: on; before rec 11: on; before rec 12: switched off in the admin meanwhile
        $this->enabled = [true, true, false];
        $action = $this->action();
        $this->rec(11, 90);
        $this->rec(12, 50);

        $result = $this->runner([$action])->run();

        $this->assertTrue($result['stopped']);
        $this->assertSame([11], array_column($result['actions'], 'rec_id'));
        $this->assertSame('open', $this->recs[12]['status']);
        $this->assertSame(1, $action->executions());
        $this->assertStringContainsString('switched off', $result['message']);
    }

    public function testKillSwitchSavedOffDuringTheRunStopsIt(): void
    {
        $action = $this->action();
        $action->onExecute = function (): void {
            $this->savedSwitch = '0';
        };
        $this->rec(11, 90);
        $this->rec(12, 50);

        $result = $this->runner([$action])->run();

        $this->assertSame(1, $action->executions());
        $this->assertTrue($result['stopped']);
    }

    public function testAppliesTheFixAndLogsAnAutoActionLikeAManualOne(): void
    {
        $action = $this->action(['items' => 3, 'subjects' => ['5', '6', '7'], 'queue' => [['id' => 1, 'hash' => 'h']]]);
        $this->rec(10, 80, 1, ['subjects' => ['5', '6', '7', '8']]);

        $result = $this->runner([$action])->run();

        $this->assertTrue($result['enabled']);
        $this->assertSame(3, $result['items']);
        $this->assertSame(
            [['rec_id' => 10, 'items' => 3, 'action_id' => 1, 'rule_code' => 'never_crawled_products', 'store_id' => 1]],
            $result['actions']
        );
        $this->assertSame('1 auto-action(s) touched 3 item(s).', $result['message']);
        $row = $this->actionRows[1];
        $this->assertSame('auto', $row['origin']);
        $this->assertSame('auto', $row['applied_by']);
        $this->assertSame('pending', $row['status']);
        $this->assertSame('2026-11-02 05:30:00', $row['applied_at']);
        $this->assertSame('2026-11-10', $row['verify_after'], 'applied day + 7-day window + 1, like manual fixes');
        $this->assertSame('bot_hits', $row['metric']);
        $this->assertSame('never_crawled_products', $row['rule_code']);
        $this->assertSame(1, $row['store_id']);
        $this->assertSame(0, $row['is_simulated']);
        $this->assertSame(['5', '6', '7'], json_decode($row['subjects'], true), 'verified on what was touched');
        $payload = json_decode($row['auto_payload'], true);
        $this->assertSame(3, $payload['items']);
        $this->assertSame([['id' => 1, 'hash' => 'h']], $payload['queue']);
        $this->assertSame('applied', $this->recs[10]['status']);
        $this->assertSame([[10, 50, false]], $action->executeArgs, 'remaining daily limit passed');
    }

    public function testSecondRunAndRunsAfterAnUndoNeverActAgain(): void
    {
        $action = $this->action();
        $this->rec(10);
        $runner = $this->runner([$action]);

        $runner->run();
        $this->assertSame([], $runner->run()['actions'], 'the recommendation is applied now');

        $runner->undo(1);
        $this->assertSame('open', $this->recs[10]['status']);
        $this->assertSame([], $runner->run()['actions'], 'an undone auto-action is not redone');
        $this->assertSame(1, $action->executions());
        $this->assertCount(1, $this->actionRows);
    }

    public function testReopenedRecommendationIsActedOnAgainOnlyAfterVerificationFinished(): void
    {
        $action = $this->action();
        $this->rec(10, 50, 1, ['subjects' => ['9']]);
        $runner = $this->runner([$action]);
        $runner->run();

        // Reopened while the first action is still pending: no second action.
        $this->recs[10]['status'] = 'open';
        $this->assertSame([], $runner->run()['actions'], 'pending action blocks');

        foreach (['insufficient', 'verified'] as $i => $status) {
            $this->actionRows[array_key_last($this->actionRows)]['status'] = $status;
            $this->recs[10]['status'] = 'open';
            $this->assertSame([10], array_column($runner->run()['actions'], 'rec_id'), $status . ' does not block');
            $this->assertSame($i + 2, $action->executions());
        }
    }

    public function testCandidatesFollowTheSharedRanking(): void
    {
        $this->rec(10);
        $this->runner([$this->action()])->run(true);

        $candidates = array_values(array_filter($this->sql, static fn (string $s): bool => str_contains($s, 'NOT EXISTS')));
        $this->assertStringContainsString('(RANKING) AS rank_score', $candidates[0]);
        $this->assertStringContainsString('ORDER BY rank_score DESC, r.affected_count DESC, r.rec_id ASC', $candidates[0]);
        $this->assertSame('2026-10-03 05:30:00', $this->rankBind['since']);
        $this->assertSame(['pending', 'undone'], [$this->rankBind['pending'], $this->rankBind['undone']]);
    }

    public function testSkippedStoreViewsAreNamedInTheMessage(): void
    {
        $action = $this->action();
        $action->available = [1 => false, 3 => true];
        $this->rec(10, 90, 1);
        $this->rec(11, 85, 1);
        $this->rec(12, 80, 2); // module disabled on store 2
        $this->rec(13, 70, 3);

        $result = $this->runner([$action])->run();

        $this->assertStringStartsWith('1 auto-action(s) touched 1 item(s). Store view 1', $result['message']);
        $this->assertCount(2, $result['skipped'], 'one line per store view and action');
        $this->assertStringContainsString('Store view 1 was skipped: "Recording action" is not available', $result['message']);
        $this->assertStringContainsString('Store view 2 was skipped: AI Visibility is disabled there.', $result['message']);
    }

    public function testDuplicateIsCaughtInsideTheClaimingTransaction(): void
    {
        $this->rec(10);
        $this->actionRows[5] = $this->autoRow(5, 10, 'undone', ['items' => 2]);
        $this->ignoreNotExists = true; // the candidate query raced with another run
        $action = $this->action();

        $result = $this->runner([$action])->run();

        $this->assertSame([], $result['actions']);
        $this->assertSame(0, $action->executions());
        $this->assertSame('open', $this->recs[10]['status'], 'claim rolled back');
        $this->assertSame([5], array_keys($this->actionRows));
        $this->assertSame(1, $this->rollbacks);
    }

    public function testRecommendationClaimedByAnotherRequestIsSkipped(): void
    {
        $this->rec(10);
        $this->claimFails = true;
        $action = $this->action();

        $this->assertSame([], $this->runner([$action])->run()['actions']);
        $this->assertSame(0, $action->executions());
        $this->assertSame([], $this->actionRows);
    }

    public function testDailyLimitCountsItemsAlreadyTouchedToday(): void
    {
        $this->limit = 5;
        $this->actionRows[3] = $this->autoRow(3, 99, 'undone', ['items' => 3]);
        $this->actionRows[2] = $this->autoRow(2, 98, 'pending', ['items' => 40], '2026-11-01 05:30:00');
        $action = $this->action(['items' => 2, 'subjects' => ['1', '2']]);
        $this->rec(10, 80);
        $this->rec(11, 70);

        $result = $this->runner([$action])->run();

        $this->assertSame([[10, 2, false]], $action->executeArgs, 'yesterday does not count, undone ones do');
        $this->assertSame(2, $result['items']);
        $this->assertSame('open', $this->recs[11]['status'], 'limit reached after the first action');
    }

    public function testUsedUpDailyLimitDoesNothing(): void
    {
        $this->limit = 3;
        $this->actionRows[3] = $this->autoRow(3, 99, 'pending', ['items' => 3]);
        $action = $this->action();
        $this->rec(10);

        $result = $this->runner([$action])->run();

        $this->assertSame(0, $action->executions());
        $this->assertStringContainsString('daily limit of 3', $result['message']);
    }

    public function testActionThatTouchesNothingLeavesNoTrace(): void
    {
        $action = $this->action(['items' => 0, 'subjects' => []]);
        $this->rec(10);

        $result = $this->runner([$action])->run();

        $this->assertSame([], $result['actions']);
        $this->assertSame([], $this->actionRows);
        $this->assertSame('open', $this->recs[10]['status']);
    }

    public function testFailingActionIsReleasedAndTheNextOneStillRuns(): void
    {
        $action = $this->action();
        $action->throwFor = [10];
        $this->rec(10, 90);
        $this->rec(11, 50);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with($this->stringContains('recommendation 10'));

        $result = $this->runner([$action], $logger)->run();

        $this->assertSame([11], array_column($result['actions'], 'rec_id'));
        $this->assertSame(['recommendation 10: queue down'], $result['errors']);
        $this->assertSame('open', $this->recs[10]['status']);
        $this->assertSame([11], array_map(static fn (array $r): int => $r['rec_id'], array_values($this->actionRows)));
    }

    public function testUnavailableActionDisabledStoreAndUnselectedRulesAreSkipped(): void
    {
        $action = $this->action();
        $action->available = [1 => false, 3 => true];
        $this->rec(10, 90, 1);
        $this->rec(11, 80, 2); // module disabled on store 2
        $this->rec(12, 70, 3);
        $this->rec(13, 60, 3, [], 'bot_404'); // rule without an auto-action

        $result = $this->runner([$action])->run();

        $this->assertSame([12], array_column($result['actions'], 'rec_id'));
        $this->assertSame('open', $this->recs[10]['status']);
        $this->assertSame('open', $this->recs[11]['status']);
    }

    public function testNothingSelectedDoesNothing(): void
    {
        $this->rules = ['bot_404'];
        $action = $this->action();
        $this->rec(10);

        $result = $this->runner([$action])->run();

        $this->assertTrue($result['enabled']);
        $this->assertSame(0, $action->executions());
        $this->assertStringContainsString('No fix is selected', $result['message']);
    }

    public function testDryRunPlansButChangesNothing(): void
    {
        $action = $this->action(['items' => 4, 'subjects' => ['1', '2', '3', '4']]);
        $this->rec(10);

        $result = $this->runner([$action])->run(true);

        $this->assertSame(4, $result['items']);
        $this->assertSame([[10, 50, true]], $action->executeArgs);
        $this->assertSame([], $this->actionRows);
        $this->assertSame('open', $this->recs[10]['status']);
        $this->assertSame(0, $this->writes);
        $this->assertStringStartsWith('Dry run', $result['message']);
    }

    public function testCandidateQueryReadsRealOpenRowsWithoutAutoActions(): void
    {
        $this->rec(10);
        $this->rec(11, 50, 1, [], 'never_crawled_products', 1);

        $result = $this->runner([$this->action()])->run();

        $this->assertSame([10], array_column($result['actions'], 'rec_id'), 'simulated rows are never acted on');
        $candidates = array_values(array_filter($this->sql, static fn (string $s): bool => str_contains($s, 'NOT EXISTS')));
        $this->assertCount(1, $candidates);
        $this->assertStringContainsString('r.is_simulated = 0', $candidates[0]);
        $this->assertStringContainsString('a.origin = :origin', $candidates[0]);
        $this->assertStringContainsString('r.status = :status', $candidates[0]);
    }

    public function testUndoMarksUndoneRecallsAndReopensEvenWithTheKillSwitchOff(): void
    {
        $this->rec(10, 80, 1, [], 'never_crawled_products', 0, 'applied');
        $this->actionRows[4] = $this->autoRow(4, 10, 'pending', ['items' => 3, 'subjects' => ['1'], 'queue' => [1]]);
        $this->enabled = [false];
        $action = $this->action();
        $action->undoResult = ['undone' => 2, 'kept' => 1, 'message' => '2 removed, 1 sent'];

        $result = $this->runner([$action])->undo(4);

        $this->assertSame(['undone' => 2, 'kept' => 1, 'message' => '2 removed, 1 sent'], $result);
        $this->assertSame([['items' => 3, 'subjects' => ['1'], 'queue' => [1]]], $action->undoArgs);
        $this->assertSame('undone', $this->actionRows[4]['status']);
        $this->assertSame('2026-11-02 05:30:00', $this->actionRows[4]['undone_at']);
        $this->assertSame('open', $this->recs[10]['status']);
        $payload = json_decode($this->actionRows[4]['auto_payload'], true);
        $this->assertSame(2, $payload['undo']['undone']);
    }

    /**
     * @dataProvider refusedUndoProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedUndoProvider')]
    public function testUndoRefuses(?string $origin, string $status, string $message): void
    {
        if ($origin !== null) {
            $this->actionRows[4] = $this->autoRow(4, 10, $status, ['items' => 1]);
            $this->actionRows[4]['origin'] = $origin;
        }
        $action = $this->action();

        try {
            $this->runner([$action])->undo(4);
            $this->fail('expected an exception');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertSame([], $action->undoArgs);
    }

    public static function refusedUndoProvider(): array
    {
        return [
            'unknown action' => [null, 'pending', 'does not exist'],
            'manual action' => ['manual', 'pending', 'not an auto-action'],
            'already undone' => ['auto', 'undone', 'already undone'],
            'verified keeps its verdict' => ['auto', 'verified', 'already verified'],
            'insufficient keeps its verdict' => ['auto', 'insufficient', 'already verified'],
        ];
    }

    public function testUndoWhenTheActionIsGoneOrFailsStillMarksUndone(): void
    {
        $this->actionRows[4] = $this->autoRow(4, null, 'pending', ['items' => 3]);
        $result = $this->runner([])->undo(4);
        $this->assertSame(3, $result['kept']);
        $this->assertSame('undone', $this->actionRows[4]['status']);

        $this->actionRows[5] = $this->autoRow(5, null, 'pending', ['items' => 2]);
        $action = $this->action();
        $action->undoThrows = true;
        $result = $this->runner([$action])->undo(5);
        $this->assertSame(['undone' => 0, 'kept' => 2], array_slice($result, 0, 2));
        $this->assertSame('undone', $this->actionRows[5]['status']);
    }

    public function testActionsAreKeyedByRuleCode(): void
    {
        $action = $this->action();
        $runner = $this->runner([new \stdClass(), $action]);
        $this->assertSame(['never_crawled_products' => $action], $runner->actions());
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Runner on the fake database
     *
     * @param array $actions
     * @param LoggerInterface|null $logger
     * @return Runner
     */
    private function runner(array $actions, ?LoggerInterface $logger = null): Runner
    {
        return $this->fakeRunner($actions, $logger);
    }
}
