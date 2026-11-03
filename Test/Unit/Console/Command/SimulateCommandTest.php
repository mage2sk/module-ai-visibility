<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Console\Command;

use Panth\AiVisibility\Console\Command\SimulateCommand;
use Panth\AiVisibility\Service\Simulator\Simulator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

class SimulateCommandTest extends TestCase
{
    /**
     * @var Simulator&Stub
     */
    private $simulator;

    private SimulateCommand $command;

    protected function setUp(): void
    {
        $this->simulator = $this->createStub(Simulator::class);
        $this->command = new SimulateCommand($this->simulator);
    }

    /**
     * Swap the stub for a mock when a test sets expectations
     *
     * @return Simulator&MockObject
     */
    private function mockSimulator()
    {
        $mock = $this->createMock(Simulator::class);
        $this->simulator = $mock;
        $this->command = new SimulateCommand($mock);
        return $mock;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function parse(array $options): array
    {
        $input = new ArrayInput($options, $this->command->getDefinition());
        // 2026-03-10 12:00:00 UTC
        return $this->command->parseOptions($input, 1773144000);
    }

    public function testDefaults(): void
    {
        $this->assertSame([
            'days' => 60,
            'seed' => 7,
            'store' => 1,
            'scale_permille' => 1000,
            'with_orders' => 0,
            'force' => false,
            'purge' => false,
            'until' => '2026-03-09',
            'scenario' => '',
            'hidden_share' => null,
            'plant' => '',
            'webmcp_sessions' => 0,
        ], $this->parse([]));
    }

    public function testExplicitValues(): void
    {
        $options = $this->parse([
            '--days' => '14', '--seed' => '123', '--store' => '2', '--scale' => '0.25',
            '--with-orders' => '30', '--until' => '2026-03-10', '--force' => true,
        ]);
        $this->assertSame(14, $options['days']);
        $this->assertSame(123, $options['seed']);
        $this->assertSame(2, $options['store']);
        $this->assertSame(250, $options['scale_permille']);
        $this->assertSame(30, $options['with_orders']);
        $this->assertSame('2026-03-10', $options['until']);
        $this->assertTrue($options['force']);
    }

    /**
     * @dataProvider scaleProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('scaleProvider')]
    public function testScaleIsParsedWithoutFloats(string $scale, int $permille): void
    {
        $this->assertSame($permille, $this->parse(['--scale' => $scale])['scale_permille']);
    }

    /**
     * @return array<string, array>
     */
    public static function scaleProvider(): array
    {
        return [
            'one' => ['1', 1000],
            'decimal' => ['2.5', 2500],
            'three decimals' => ['0.125', 125],
            'minimum' => ['0.01', 10],
            'maximum' => ['100', 100000],
        ];
    }

    /**
     * @dataProvider invalidProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidProvider')]
    public function testInvalidOptionsAreRejected(array $options, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $this->parse($options);
    }

    /**
     * @return array<string, array>
     */
    public static function invalidProvider(): array
    {
        return [
            'zero days' => [['--days' => '0'], '--days'],
            'too many days' => [['--days' => '401'], '--days'],
            'text days' => [['--days' => 'ten'], '--days'],
            'negative seed' => [['--seed' => '-1'], '--seed'],
            'admin store' => [['--store' => '0'], '--store'],
            'scale too small' => [['--scale' => '0.001'], '--scale'],
            'scale too big' => [['--scale' => '101'], '--scale'],
            'scale exponent' => [['--scale' => '1e2'], '--scale'],
            'orders too many' => [['--with-orders' => '10001'], '--with-orders'],
            'bad date' => [['--until' => '2026-02-30'], '--until'],
            'future date' => [['--until' => '2026-03-11'], 'future'],
            'purge with force' => [['--purge' => true, '--force' => true], '--purge'],
            'purge with orders' => [['--purge' => true, '--with-orders' => '3'], '--purge'],
            'purge with scenario' => [['--purge' => true, '--scenario' => 'fix-helped'], '--purge'],
            'unknown scenario' => [
                ['--scenario' => 'fix-maybe'],
                '--scenario must be one of: fix-helped, fix-no-effect, bot-stops',
            ],
            'share above 100' => [['--hidden-share' => '101'], '--hidden-share'],
            'negative share' => [['--hidden-share' => '-5'], '--hidden-share'],
            'decimal share' => [['--hidden-share' => '30.5'], '--hidden-share'],
            'unknown plant' => [['--plant' => 'sd-3x'], '--plant must be one of: none, sd-2x'],
            'purge with share' => [['--purge' => true, '--hidden-share' => '30'], '--purge'],
            'purge with plant' => [['--purge' => true, '--plant' => 'sd-2x'], '--purge'],
            'negative agent sessions' => [['--webmcp-sessions' => '-1'], '--webmcp-sessions'],
            'too many agent sessions' => [['--webmcp-sessions' => '100001'], '--webmcp-sessions'],
            'decimal agent sessions' => [['--webmcp-sessions' => '2.5'], '--webmcp-sessions'],
            'purge with agent sessions' => [
                ['--purge' => true, '--webmcp-sessions' => '5'],
                '--purge cannot be combined with --webmcp-sessions',
            ],
        ];
    }

    public function testInvalidOptionReturnsInvalidWithoutTouchingTheSimulator(): void
    {
        $this->mockSimulator()->expects($this->never())->method('simulate');
        $tester = new CommandTester($this->command);
        $this->assertSame(Command::INVALID, $tester->execute(['--days' => '0']));
        $this->assertStringContainsString('--days', $tester->getDisplay());
    }

    public function testRefusesWhenTablesAreMissing(): void
    {
        $mock = $this->mockSimulator();
        $mock->method('missingTables')->willReturn(['panth_aiv_hit']);
        $mock->expects($this->never())->method('simulate');
        $mock->expects($this->never())->method('purge');
        $tester = new CommandTester($this->command);
        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('setup:upgrade', $tester->getDisplay());
    }

    public function testSimulatorErrorIsPrintedAsFailure(): void
    {
        $this->simulator->method('missingTables')->willReturn([]);
        $this->simulator->method('simulate')->willThrowException(
            new \Magento\Framework\Exception\LocalizedException(__('Run again with --force to replace it.'))
        );
        $tester = new CommandTester($this->command);
        $this->assertSame(Command::FAILURE, $tester->execute(['--until' => '2026-01-31']));
        $this->assertStringContainsString('--force', $tester->getDisplay());
    }

    public function testPrintsSummary(): void
    {
        $mock = $this->mockSimulator();
        $mock->method('missingTables')->willReturn([]);
        $mock->expects($this->once())->method('simulate')
            ->with($this->callback(static fn(array $o) => $o['days'] === 5 && $o['until'] === '2026-01-31'))
            ->willReturn([
                'store' => 1, 'seed' => 7, 'scale_permille' => 1500, 'first_day' => '2026-01-27',
                'last_day' => '2026-01-31', 'days' => 5, 'replaced' => [], 'hits' => 6000,
                'live_fetches' => 1200, 'visits' => 250, 'landings' => 170, 'ai_clicks' => 180,
                'hidden_clicks' => 54, 'hidden_landings' => 14, 'candidate_hits' => 135,
                'candidate_visits' => 15, 'bot_candidate' => 4, 'source_candidate' => 5,
                'bot_candidate_ua' => 'SimAgent/1.0 (+https://example.invalid/bot)',
                'source_candidate_host' => 'assistant.example.invalid', 'orders' => 0, 'rolled_up' => 5,
                'rollup_skipped' => ['2026-01-27'], 'rollup_failed' => [],
            ]);
        $tester = new CommandTester($this->command);
        $this->assertSame(Command::SUCCESS, $tester->execute(['--days' => '5', '--until' => '2026-01-31']));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Simulated 5 day(s) for store 1 (2026-01-27 to 2026-01-31), seed 7, scale 1.500', $display);
        // 6000 raw hit rows = 5865 dashboard hits + 135 candidate hits, printed separately
        $this->assertMatchesRegularExpression('/AI crawler hits \(as counted on the dashboard\) +5865/', $display);
        $this->assertMatchesRegularExpression('/Unknown-bot candidate hits \(shown in Discovery\) +135/', $display);
        // "of which live-answer page fetches" belongs to the AI crawler hits line above it.
        $this->assertMatchesRegularExpression(
            '/AI crawler hits \(as counted on the dashboard\) +\d+\n +of which live-answer page fetches/',
            $display
        );
        $this->assertStringContainsString('SimAgent/1.0', $display);
        $this->assertStringContainsString('assistant.example.invalid', $display);
        $this->assertStringContainsString('Not re-rolled', $display);
        $this->assertStringContainsString('--purge', $display);
    }

    public function testPurgePrintsDeletedRows(): void
    {
        $mock = $this->mockSimulator();
        $mock->method('missingTables')->willReturn([]);
        $mock->expects($this->never())->method('simulate');
        $mock->expects($this->once())->method('purge')->willReturn([
            'deleted' => ['panth_aiv_hit' => 100, 'panth_aiv_visit' => 7],
            'rules' => 1,
            'rolled_up' => 3,
            'rollup_skipped' => [],
            'rollup_failed' => [],
        ]);
        $tester = new CommandTester($this->command);
        $this->assertSame(Command::SUCCESS, $tester->execute(['--purge' => true]));
        $this->assertStringContainsString('Deleted 107 simulated row(s); re-rolled 3 day(s).', $tester->getDisplay());
        $this->assertStringContainsString('Removed 1 rule(s)', $tester->getDisplay());
    }

    public function testPurgeIsStoreScopedOnlyWithAnExplicitStore(): void
    {
        $stub = $this->simulator;
        $stub->method('missingTables')->willReturn([]);
        $calls = [];
        $summary = ['deleted' => [], 'rules' => 0, 'rolled_up' => 0, 'rollup_skipped' => [], 'rollup_failed' => []];
        $stub->method('purge')->willReturnCallback(function () use (&$calls, $summary): array {
            $calls[] = 'all';
            return $summary;
        });
        $stub->method('purgeStore')->willReturnCallback(function (int $store) use (&$calls, $summary): array {
            $calls[] = $store;
            return $summary;
        });
        $tester = new CommandTester($this->command);
        $this->assertSame(Command::SUCCESS, $tester->execute(['--purge' => true]));
        $this->assertSame(Command::SUCCESS, $tester->execute(['--purge' => true, '--store' => '2']));
        $this->assertSame(['all', 2], $calls);
    }

    /**
     * @dataProvider scenarioProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('scenarioProvider')]
    public function testScenarioOptionIsPassedThrough(string $scenario): void
    {
        $this->assertSame($scenario, $this->parse(['--scenario' => $scenario, '--days' => '29'])['scenario']);
    }

    /**
     * @return array<string, array>
     */
    public static function scenarioProvider(): array
    {
        return ['helped' => ['fix-helped'], 'no effect' => ['fix-no-effect'], 'bot stops' => ['bot-stops']];
    }

    public function testPrintsThePlantedFix(): void
    {
        $mock = $this->mockSimulator();
        $mock->method('missingTables')->willReturn([]);
        $mock->expects($this->once())->method('simulate')
            ->with($this->callback(static fn(array $o) => $o['scenario'] === 'fix-helped'))
            ->willReturn([
                'store' => 1, 'seed' => 7, 'scale_permille' => 1000, 'first_day' => '2026-01-03',
                'last_day' => '2026-01-31', 'days' => 29, 'replaced' => [], 'hits' => 6000,
                'live_fetches' => 1200, 'visits' => 250, 'landings' => 170, 'ai_clicks' => 180,
                'hidden_clicks' => 54, 'hidden_landings' => 14, 'candidate_hits' => 0,
                'candidate_visits' => 0, 'bot_candidate' => null, 'source_candidate' => null,
                'bot_candidate_ua' => '', 'source_candidate_host' => '', 'orders' => 0, 'rolled_up' => 29,
                'rollup_skipped' => [], 'rollup_failed' => [],
                'fix' => [
                    'scenario' => 'fix-helped', 'effect_permille' => 500, 'rec_id' => 3, 'action_id' => 9,
                    'applied_day' => '2026-01-17', 'verify_after' => '2026-02-01', 'window_days' => 14,
                    'treated' => [11, 13, 15], 'controls' => [12, 14, 16], 'treated_before' => 400,
                    'treated_after' => 600, 'untreated_before' => 900, 'untreated_after' => 905, 'extra_hits' => 198,
                ],
            ]);
        $tester = new CommandTester($this->command);
        $this->assertSame(
            Command::SUCCESS,
            $tester->execute(['--days' => '29', '--until' => '2026-01-31', '--scenario' => 'fix-helped'])
        );
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Planted applied action #9 (fix-helped, expected effect +50%)', $display);
        $this->assertStringContainsString('applied 2026-01-17, verifiable from 2026-02-01 (window 14 days)', $display);
        $this->assertStringContainsString('before / after: 400 / 600; untreated product hits: 900 / 905', $display);
        $this->assertStringContainsString('Treated product IDs: 11, 13, 15; matched neighbours: 12, 14, 16', $display);
        $this->assertStringContainsString('panth:aivisibility:verify --action=9', $display);
    }

    public function testLearningPlantOptionsAreParsed(): void
    {
        $options = $this->parse([
            '--hidden-share' => '30', '--plant' => 'sd-2x', '--scenario' => 'bot-stops', '--days' => '63',
        ]);
        $this->assertSame(30, $options['hidden_share']);
        $this->assertSame('sd-2x', $options['plant']);
        $this->assertSame('bot-stops', $options['scenario']);
        $this->assertSame(0, $this->parse(['--hidden-share' => '0'])['hidden_share']);
        $this->assertSame(100, $this->parse(['--hidden-share' => '100'])['hidden_share']);
        $this->assertSame('none', $this->parse(['--plant' => 'none'])['plant']);
    }

    /**
     * Summary of a run with every 1.2 plant
     *
     * @return array<string, mixed>
     */
    private static function plantedSummary(): array
    {
        return [
            'store' => 1, 'seed' => 3, 'scale_permille' => 1000, 'first_day' => '2026-01-01',
            'last_day' => '2026-03-04', 'days' => 63, 'replaced' => [], 'hits' => 90000,
            'live_fetches' => 9000, 'visits' => 2600, 'landings' => 2100, 'ai_clicks' => 2200,
            'hidden_clicks' => 1150, 'hidden_landings' => 290, 'candidate_hits' => 0,
            'candidate_visits' => 0, 'bot_candidate' => null, 'source_candidate' => null,
            'bot_candidate_ua' => '', 'source_candidate_host' => '', 'orders' => 0, 'rolled_up' => 63,
            'rollup_skipped' => [], 'rollup_failed' => [], 'fix' => null,
            'hourly_rolled' => 1512, 'hourly_failed' => null,
            'hidden_share' => 30, 'true_hidden_share_permille' => 301,
            'bot_stop' => [
                'bot_code' => 'gptbot', 'series' => 'bot:gptbot', 'stop_at' => '2026-03-04 14:00:00',
                'removed_hits' => 97,
            ],
            'plant' => [
                'name' => 'sd-2x', 'factor' => 2, 'categories' => ['live', 'search'], 'products' => 203,
                'with_feature' => 203, 'complete' => [5, 9, 12], 'warning' => null, 'extra_fetches' => 140,
            ],
            'truth' => ['store' => 1, 'seed' => 3, 'hidden' => ['mode' => 'share']],
            'truth_file' => '/srv/var/panth_aiv_sim/truth_store_1.json',
            'truth_error' => null,
        ];
    }

    public function testPrintsThePlantedTruth(): void
    {
        $mock = $this->mockSimulator();
        $mock->method('missingTables')->willReturn([]);
        $mock->expects($this->once())->method('simulate')
            ->with($this->callback(static fn(array $o) => $o['hidden_share'] === 30 && $o['plant'] === 'sd-2x'))
            ->willReturn(self::plantedSummary());
        $tester = new CommandTester($this->command);
        $this->assertSame(Command::SUCCESS, $tester->execute([
            '--days' => '63', '--until' => '2026-03-04', '--hidden-share' => '30', '--plant' => 'sd-2x',
            '--scenario' => 'bot-stops',
        ]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Planted hidden share 30% of AI visits; reached 30.1%.', $display);
        $this->assertStringNotContainsString('cannot be reached', $display);
        $this->assertStringContainsString(
            'Planted stop: gptbot sends nothing from 2026-03-04 14:00:00 UTC (97 hit(s) left out); series bot:gptbot.',
            $display
        );
        $this->assertStringContainsString(
            'Planted readiness effect sd-2x: 3 of 203 product(s) with complete structured data (203 with a value), '
            . '140 extra fetch(es).',
            $display
        );
        $this->assertStringContainsString('Planted truth written to /srv/var/panth_aiv_sim/truth_store_1.json', $display);
    }

    public function testWarnsWhenTheShareOrThePlantCouldNotBeReached(): void
    {
        $summary = self::plantedSummary();
        $summary['hidden_share'] = 90;
        $summary['true_hidden_share_permille'] = 584;
        $summary['plant']['complete'] = [];
        $summary['plant']['extra_fetches'] = 0;
        $summary['plant']['warning'] = 'No product has complete structured data: nothing planted.';
        $summary['truth_file'] = null;
        $summary['truth_error'] = 'read-only';
        $summary['hourly_failed'] = 'hourly boom';
        $this->simulator->method('missingTables')->willReturn([]);
        $this->simulator->method('simulate')->willReturn($summary);
        $tester = new CommandTester($this->command);
        $this->assertSame(Command::SUCCESS, $tester->execute(['--until' => '2026-03-04', '--hidden-share' => '90']));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('reached 58.4%', $display);
        $this->assertStringContainsString('cannot be reached exactly', $display);
        $this->assertStringContainsString('nothing planted', $display);
        $this->assertStringContainsString('Could not write the planted truth file: read-only', $display);
        $this->assertStringContainsString('Hourly rollup failed: hourly boom', $display);
    }

    public function testJsonPrintsTheWholeSummaryOnly(): void
    {
        $this->simulator->method('missingTables')->willReturn([]);
        $this->simulator->method('simulate')->willReturnCallback(
            static function (array $options, $scenario, ?callable $progress): array {
                if ($progress !== null) {
                    $progress('Rolled up 63 day(s).');
                }
                return self::plantedSummary();
            }
        );
        $tester = new CommandTester($this->command);
        $this->assertSame(Command::SUCCESS, $tester->execute(
            ['--until' => '2026-03-04', '--json' => true],
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]
        ));
        $this->assertSame(self::plantedSummary(), json_decode(trim($tester->getDisplay()), true));
    }

    public function testWebmcpSessionsOptionIsParsed(): void
    {
        $this->assertSame(250, $this->parse(['--webmcp-sessions' => '250'])['webmcp_sessions']);
        $this->assertSame(0, $this->parse(['--webmcp-sessions' => '0'])['webmcp_sessions']);
        $this->assertSame(100000, $this->parse(['--webmcp-sessions' => '100000'])['webmcp_sessions']);
        // An explicit 0 is "off" and may go with --purge.
        $this->assertTrue($this->parse(['--purge' => true, '--webmcp-sessions' => '0'])['purge']);
    }

    public function testPrintsTheSimulatedAgentSessions(): void
    {
        $summary = self::plantedSummary();
        $summary['webmcp'] = [
            'sessions' => 40, 'calls' => 151, 'errors' => 4, 'rows' => 12, 'orders' => 2,
            'tools' => [
                'search_products' => ['calls' => 80, 'errors' => 1, 'sessions' => 30],
                'get_product' => ['calls' => 45, 'errors' => 2, 'sessions' => 8],
                'get_cart' => ['calls' => 20, 'errors' => 0, 'sessions' => 2],
                'add_to_cart' => ['calls' => 6, 'errors' => 1, 'sessions' => 0],
            ],
        ];
        $mock = $this->mockSimulator();
        $mock->method('missingTables')->willReturn([]);
        $mock->expects($this->once())->method('simulate')
            ->with($this->callback(static fn(array $o) => $o['webmcp_sessions'] === 40))
            ->willReturn($summary);
        $tester = new CommandTester($this->command);
        $this->assertSame(Command::SUCCESS, $tester->execute(
            ['--until' => '2026-03-04', '--webmcp-sessions' => '40', '--with-orders' => '50']
        ));
        $display = $tester->getDisplay();
        $this->assertStringContainsString(
            'Simulated browser agent (WebMCP) sessions: 40, tool calls: 151 (4 error(s)), orders: 2',
            $display
        );
        $this->assertStringContainsString(
            'Calls per tool: search_products 80, get_product 45, get_cart 20, add_to_cart 6',
            $display
        );
    }

    public function testSummaryWithoutAgentSessionsHasNoAgentLine(): void
    {
        $this->simulator->method('missingTables')->willReturn([]);
        $this->simulator->method('simulate')->willReturn(self::plantedSummary());
        $tester = new CommandTester($this->command);
        $this->assertSame(Command::SUCCESS, $tester->execute(['--until' => '2026-03-04']));
        $this->assertStringNotContainsString('WebMCP', $tester->getDisplay());
    }

    public function testJsonPurgeSummary(): void
    {
        $this->simulator->method('missingTables')->willReturn([]);
        $this->simulator->method('purge')->willReturn([
            'deleted' => ['panth_aiv_hit' => 4], 'rules' => 0, 'rolled_up' => 1, 'rollup_skipped' => [],
            'rollup_failed' => [], 'truth_removed' => true,
        ]);
        $tester = new CommandTester($this->command);
        $this->assertSame(Command::SUCCESS, $tester->execute(['--purge' => true, '--json' => true]));
        $decoded = json_decode(trim($tester->getDisplay()), true);
        $this->assertTrue($decoded['truth_removed']);
        $this->assertSame(['panth_aiv_hit' => 4], $decoded['deleted']);
    }
}
