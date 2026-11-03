<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Console\Command;

use Panth\AiVisibility\Api\IpListUpdaterInterface;
use Panth\AiVisibility\Console\Command\IpListsCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class IpListsCommandTest extends TestCase
{
    public function testShowPrintsStoredRangesAndNeverFetches(): void
    {
        $updater = $this->createMock(IpListUpdaterInterface::class);
        $updater->expects($this->never())->method('refresh');
        $updater->expects($this->once())->method('status')->willReturn([
            'ccbot' => ['ranges' => 4, 'ipv4' => 3, 'ipv6' => 1, 'fetched_at' => '2026-11-02 03:15:00'],
            'gptbot' => ['ranges' => 18, 'ipv4' => 18, 'ipv6' => 0, 'fetched_at' => null],
        ]);
        $tester = new CommandTester(new IpListsCommand($updater));

        $code = $tester->execute(['--show' => true, '--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertSame(
            "ccbot: 4 range(s) (3 IPv4, 1 IPv6), fetched 2026-11-02 03:15:00\n"
            . "gptbot: 18 range(s) (18 IPv4, 0 IPv6), fetched never\n",
            $tester->getDisplay(true)
        );
    }

    public function testShowWithNothingStored(): void
    {
        $updater = $this->createMock(IpListUpdaterInterface::class);
        $updater->expects($this->never())->method('refresh');
        $updater->method('status')->willReturn([]);
        $tester = new CommandTester(new IpListsCommand($updater));
        $this->assertSame(Command::SUCCESS, $tester->execute(['--show' => true]));
        $this->assertStringContainsString('No IP ranges are stored.', $tester->getDisplay());
    }

    public function testRefreshPrintsEveryListAndFailsWhenOneFailed(): void
    {
        $updater = $this->createMock(IpListUpdaterInterface::class);
        $updater->expects($this->once())->method('refresh')->with(false)->willReturn([
            'enabled' => true,
            'lists' => [
                ['bot_code' => 'gptbot', 'url' => 'https://example.com/gptbot.json', 'ok' => true, 'ranges' => 18,
                    'error' => ''],
                ['bot_code' => 'ccbot', 'url' => 'https://example.org/ccbot.json', 'ok' => false, 'ranges' => 0,
                    'error' => 'HTTP status 503'],
            ],
            'message' => '1 of 2 list(s) fetched and parsed.',
        ]);
        $tester = new CommandTester(new IpListsCommand($updater));

        $code = $tester->execute([]);
        $out = $tester->getDisplay(true);

        $this->assertSame(Command::FAILURE, $code);
        $this->assertStringContainsString('gptbot https://example.com/gptbot.json: 18 range(s)', $out);
        $this->assertStringContainsString('ccbot https://example.org/ccbot.json: failed - HTTP status 503', $out);
        $this->assertStringContainsString('1 of 2 list(s) fetched and parsed.', $out);
    }

    public function testDryRunIsPassedOn(): void
    {
        $updater = $this->createMock(IpListUpdaterInterface::class);
        $updater->expects($this->once())->method('refresh')->with(true)->willReturn(
            ['enabled' => true, 'lists' => [], 'message' => 'done']
        );
        $tester = new CommandTester(new IpListsCommand($updater));
        $this->assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
        $this->assertStringContainsString('Dry run: nothing is stored.', $tester->getDisplay());
    }

    public function testFeatureOffSaysSoAndSucceeds(): void
    {
        $updater = $this->createStub(IpListUpdaterInterface::class);
        $updater->method('refresh')->willReturn(
            ['enabled' => false, 'lists' => [], 'message' => 'Bot IP verification is off; no request was made.']
        );
        $tester = new CommandTester(new IpListsCommand($updater));
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('no request was made', $tester->getDisplay());
    }
}
