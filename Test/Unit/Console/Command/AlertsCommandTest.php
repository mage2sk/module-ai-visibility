<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Console\Command;

use Panth\AiVisibility\Api\AlertDetectorInterface;
use Panth\AiVisibility\Console\Command\AlertsCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class AlertsCommandTest extends TestCase
{
    /**
     * @var array<int, array> detect() calls
     */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->calls = [];
    }

    public function testDefaultsToTheLatestHourForEveryStore(): void
    {
        $tester = new CommandTester($this->command());

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertSame([[null, null, false, false]], $this->calls);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Checked 12 series: 1 alert(s) opened, 0 updated, 2 resolved.', $display);
        $this->assertStringContainsString(
            '[stopped] store 1 bot:gptbot at 2026-10-30 14:00:00: observed 0, expected 212.5 (normal 180-245, 1h window, p=1.23e-12)',
            $display
        );
    }

    public function testSimulatedDryRunAtAnHourAsJson(): void
    {
        $tester = new CommandTester($this->command());

        $code = $tester->execute([
            '--simulated' => true, '--dry-run' => true, '--at' => '2026-10-30 14:00', '--store' => '1', '--json' => true,
        ]);

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertSame([['2026-10-30 14:00:00', 1, true, true]], $this->calls);
        $json = json_decode(trim($tester->getDisplay()), true);
        $this->assertIsArray($json, 'only JSON on the output');
        $this->assertSame('2026-10-30 14:00:00', $json['at']);
        $this->assertTrue($json['simulated']);
        $this->assertSame(12, $json['checked']);
        $this->assertSame([
            'store_id' => 1,
            'series' => 'bot:gptbot',
            'type' => 'stopped',
            'status' => 'open',
            'window_hours' => 1,
            'observed' => 0.0,
            'expected' => 212.5,
            'expected_low' => 180.0,
            'expected_high' => 245.0,
            'p_value' => 1.23e-12,
            'hour' => '2026-10-30 14:00:00',
            'first_at' => '2026-10-30 14:00:00',
        ], $json['alerts'][0]);
    }

    /**
     * @dataProvider invalidOptions
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidOptions')]
    public function testInvalidOptionsFail(array $options, string $message): void
    {
        $tester = new CommandTester($this->command());

        $this->assertSame(Command::FAILURE, $tester->execute($options));
        $this->assertStringContainsString($message, $tester->getDisplay());
        $this->assertSame([], $this->calls);
    }

    public static function invalidOptions(): array
    {
        return [
            'simulated without dry run' => [['--simulated' => true], '--simulated is only allowed'],
            'store text' => [['--store' => 'main'], '--store must be'],
            'half hour' => [['--at' => '2026-10-30 14:30'], '--at must be'],
            'bad day' => [['--at' => '2026-02-30 14:00'], '--at must be'],
        ];
    }

    public function testReasonIsPrinted(): void
    {
        $tester = new CommandTester($this->command(['checked' => 0, 'reason' => 'not_rolled_up', 'alerts' => []]));
        $tester->execute(['--dry-run' => true]);
        $this->assertStringContainsString('Dry run', $tester->getDisplay());
        $this->assertStringContainsString('Note: not rolled up', $tester->getDisplay());
    }

    /**
     * Command over a detector stub
     *
     * @param array|null $result
     * @return AlertsCommand
     */
    private function command(?array $result = null): AlertsCommand
    {
        $result ??= [
            'opened' => 1, 'updated' => 0, 'resolved' => 2, 'checked' => 12, 'reason' => '',
            'alerts' => [[
                'store_id' => 1, 'series' => 'bot:gptbot', 'alert_type' => 'stopped', 'status' => 'open',
                'observed' => 0.0, 'expected' => 212.5, 'expected_low' => 180.0, 'expected_high' => 245.0,
                'p_value' => 1.23e-12, 'window_hours' => 1, 'first_at' => '2026-10-30 14:00:00',
                'last_at' => '2026-10-30 14:00:00',
            ]],
        ];
        $detector = $this->createStub(AlertDetectorInterface::class);
        $detector->method('detect')->willReturnCallback(function (...$args) use ($result): array {
            $this->calls[] = $args;
            return $result;
        });
        return new AlertsCommand($detector);
    }
}
