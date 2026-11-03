<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Console\Command;

use Panth\AiVisibility\Api\AutoActionRunnerInterface;
use Panth\AiVisibility\Console\Command\AutoCommand;
use Panth\AiVisibility\Test\Unit\Service\AutoAction\FakeActionDbTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class AutoCommandTest extends TestCase
{
    use FakeActionDbTrait;

    public function testNothingHappensWhileTheKillSwitchIsOffDryRunIncluded(): void
    {
        $this->enabled = [false];
        $this->rec(10);
        $action = $this->action();
        $tester = new CommandTester(new AutoCommand($this->fakeRunner([$action])));

        foreach ([[], ['--dry-run' => true]] as $input) {
            $this->assertSame(Command::SUCCESS, $tester->execute($input));
            $this->assertStringContainsString('switched off (global kill switch)', $tester->getDisplay());
        }
        $this->assertSame([], $action->calls);
        $this->assertSame([], $this->actionRows);
        $this->assertSame('open', $this->recs[10]['status']);
    }

    public function testRunsAndPrintsEachAction(): void
    {
        $this->rec(10, 50, 3);
        $action = $this->action(['items' => 2, 'subjects' => ['4', '5']]);
        $tester = new CommandTester(new AutoCommand($this->fakeRunner([$action])));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay();
        $this->assertStringContainsString('never_crawled_products, store 3, recommendation #10: 2 item(s) (action #1)', $display);
        $this->assertStringContainsString('1 auto-action(s) touched 2 item(s).', $display);
    }

    public function testDryRunPassesTheFlagAndChangesNothing(): void
    {
        $this->rec(10);
        $action = $this->action(['items' => 2, 'subjects' => ['4', '5']]);
        $tester = new CommandTester(new AutoCommand($this->fakeRunner([$action])));

        $tester->execute(['--dry-run' => true]);

        $this->assertStringContainsString('Dry run: nothing is changed.', $tester->getDisplay());
        $this->assertSame([[10, 50, true]], $action->executeArgs);
        $this->assertSame([], $this->actionRows);
    }

    public function testErrorsGiveExitCodeOne(): void
    {
        $runner = $this->createStub(AutoActionRunnerInterface::class);
        $runner->method('run')->willReturn([
            'enabled' => true, 'actions' => [], 'items' => 0, 'message' => 'done',
            'errors' => ['recommendation 4: <queue> down'],
        ]);
        $tester = new CommandTester(new AutoCommand($runner));

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('recommendation 4: <queue> down', $tester->getDisplay());
    }
}
