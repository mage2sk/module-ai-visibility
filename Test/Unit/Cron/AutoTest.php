<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Cron;

use Panth\AiVisibility\Api\AutoActionRunnerInterface;
use Panth\AiVisibility\Cron\Auto;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Test\Unit\Service\AutoAction\FakeActionDbTrait;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AutoTest extends TestCase
{
    use FakeActionDbTrait;

    public function testKillSwitchOffNeverCallsTheRunner(): void
    {
        $runner = $this->createMock(AutoActionRunnerInterface::class);
        $runner->expects($this->never())->method('run');

        (new Auto($runner, $this->config(false), $this->createStub(LoggerInterface::class)))->execute();
    }

    public function testKillSwitchOnRunsForReal(): void
    {
        $runner = $this->createMock(AutoActionRunnerInterface::class);
        $runner->expects($this->once())->method('run')->with(false)->willReturn(['enabled' => true]);

        (new Auto($runner, $this->config(true), $this->createStub(LoggerInterface::class)))->execute();
    }

    public function testFailuresAreLoggedNeverThrown(): void
    {
        $runner = $this->createStub(AutoActionRunnerInterface::class);
        $runner->method('run')->willThrowException(new \RuntimeException('db gone'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with($this->stringContains('db gone'));

        (new Auto($runner, $this->config(true), $logger))->execute();
    }

    public function testWithTheRealRunnerNothingHappensWhileSwitchedOff(): void
    {
        $this->enabled = [false];
        $this->rec(10);
        $action = $this->action();

        (new Auto($this->fakeRunner([$action]), $this->killSwitchConfig(), $this->createStub(LoggerInterface::class)))
            ->execute();

        $this->assertSame([], $action->calls);
        $this->assertSame([], $this->actionRows);
        $this->assertSame('open', $this->recs[10]['status']);
    }

    public function testWithTheRealRunnerTheFixIsAppliedWhenSwitchedOn(): void
    {
        $this->rec(10);
        $action = $this->action();

        (new Auto($this->fakeRunner([$action]), $this->killSwitchConfig(), $this->createStub(LoggerInterface::class)))
            ->execute();

        $this->assertSame(1, $action->executions());
        $this->assertSame('auto', $this->actionRows[1]['origin']);
    }

    /**
     * Config with the kill switch
     *
     * @param bool $enabled
     * @return Config
     */
    private function config(bool $enabled): Config
    {
        $config = $this->createStub(Config::class);
        $config->method('autoActionsEnabled')->willReturn($enabled);
        return $config;
    }
}
