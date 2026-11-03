<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Console\Command;

use Panth\AiVisibility\Api\BaselineLearnerInterface;
use Panth\AiVisibility\Api\EffectivenessInterface;
use Panth\AiVisibility\Api\HiddenTrafficEstimatorInterface;
use Panth\AiVisibility\Api\ReadinessModelInterface;
use Panth\AiVisibility\Console\Command\LearnCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class LearnCommandTest extends TestCase
{
    /** @var array<int, array{0: string, 1: ?int, 2: bool, 3: bool}> learn() calls */
    private array $calls = [];

    /** @var array<string, array|\Throwable> model => learn() result */
    private array $results = [];

    private function command(): LearnCommand
    {
        $make = function (string $interface, string $code) {
            $learner = $this->createStub($interface);
            $learner->method('learn')->willReturnCallback(
                function (?int $storeId = null, bool $dryRun = false, bool $simulated = false) use ($code): array {
                    $this->calls[] = [$code, $storeId, $dryRun, $simulated];
                    $result = $this->results[$code] ?? [];
                    if ($result instanceof \Throwable) {
                        throw $result;
                    }
                    return $result;
                }
            );
            return $learner;
        };
        return new LearnCommand(
            $make(BaselineLearnerInterface::class, 'baselines'),
            $make(HiddenTrafficEstimatorInterface::class, 'hidden'),
            $make(ReadinessModelInterface::class, 'readiness'),
            $make(EffectivenessInterface::class, 'effectiveness')
        );
    }

    public function testAllModelsRunInOrderWithOneLinePerStore(): void
    {
        $this->results['baselines'] = [1 => ['store_id' => 1, 'status' => 'learning', 'version' => 1, 'data_points' => 9,
            'needed' => 12, 'message' => 'Learning - needs 12 more days of data']];
        $tester = new CommandTester($this->command());

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertSame(['baselines', 'hidden', 'readiness', 'effectiveness'], array_column($this->calls, 0));
        $display = $tester->getDisplay();
        $this->assertStringContainsString(
            'baselines store 1: learning, version 1, 9 data points, 12 more needed - Learning - needs 12 more days of data',
            $display
        );
        $this->assertStringContainsString('hidden: nothing to learn.', $display);
    }

    public function testOneModelOneStoreDryRunSimulated(): void
    {
        $tester = new CommandTester($this->command());
        $this->assertSame(Command::SUCCESS, $tester->execute([
            '--model' => 'Readiness', '--store' => '2', '--dry-run' => true, '--simulated' => true,
        ]));
        $this->assertSame([['readiness', 2, true, true]], $this->calls);
        $this->assertStringContainsString('Dry run: nothing is written.', $tester->getDisplay());
    }

    /**
     * @dataProvider invalidOptions
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidOptions')]
    public function testInvalidOptionsFailWithoutLearning(array $options, string $message): void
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
            'simulated json without dry run' => [['--simulated' => true, '--json' => true], '--simulated is only allowed'],
            'unknown model' => [['--model' => 'magic'], '--model must be one of'],
            'store text' => [['--store' => 'x'], '--store must be a store view ID'],
            'store negative' => [['--store' => '-1'], '--store must be a store view ID'],
        ];
    }

    public function testFailingLearnerIsReportedAndOthersRun(): void
    {
        $this->results['hidden'] = new \RuntimeException('table missing');
        $tester = new CommandTester($this->command());

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertCount(4, $this->calls);
        $this->assertStringContainsString('hidden: table missing', $tester->getDisplay());
    }

    public function testJsonPrintsOneObjectPerModelWithTheLearnerArrayPassedThrough(): void
    {
        $this->results['hidden'] = [1 => ['store_id' => 1, 'status' => 'active', 'version' => 3, 'data_points' => 40,
            'needed' => 0, 'message' => 'ok "quoted" <b>', 'details' => ['lag_p90' => 412.0, 'share' => 0.3, 'url' => 'a/b']]];
        $this->results['readiness'] = new \RuntimeException('boom');
        $tester = new CommandTester($this->command());

        $this->assertSame(Command::FAILURE, $tester->execute(['--json' => true, '--dry-run' => true, '--simulated' => true]));
        $lines = array_values(array_filter(explode("\n", trim($tester->getDisplay()))));
        $this->assertCount(4, $lines, 'no other output in JSON mode');
        $decoded = array_map(static fn (string $line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), $lines);

        $this->assertSame(['baselines', 'hidden', 'readiness', 'effectiveness'], array_column($decoded, 'model'));
        $this->assertSame(
            ['model' => 'baselines', 'dry_run' => true, 'simulated' => true, 'results' => [], 'error' => null],
            $decoded[0]
        );
        $this->assertSame($this->results['hidden'][1], $decoded[1]['results'][0]);
        $this->assertSame(412.0, $decoded[1]['results'][0]['details']['lag_p90']);
        $this->assertStringContainsString('"url":"a/b"', $lines[1]);
        $this->assertSame('boom', $decoded[2]['error']);
        $this->assertSame([], $decoded[2]['results']);
    }

    public function testJsonForOneModel(): void
    {
        $tester = new CommandTester($this->command());
        $this->assertSame(Command::SUCCESS, $tester->execute(['--json' => true, '--model' => 'effectiveness']));
        $this->assertSame([['effectiveness', null, false, false]], $this->calls);
        $this->assertSame(
            '{"model":"effectiveness","dry_run":false,"simulated":false,"results":[],"error":null}',
            trim($tester->getDisplay())
        );
    }

    public function testSummaryLineDefaults(): void
    {
        $this->assertSame('<info>x</info> store 0: skipped, 0 data points', LearnCommand::summaryLine('x', []));
    }
}
