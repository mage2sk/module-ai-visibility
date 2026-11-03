<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Console\Command;

use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Console\Command\ModelCommand;
use Panth\AiVisibility\Service\Learning\ModelChangeEffects;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class ModelCommandTest extends TestCase
{
    /** @var array[] list() rows */
    private array $rows = [];

    private array $calls = [];

    /** @var array<int, bool|\Throwable> store id => rollback() result */
    private array $rollbacks = [];

    private function command(): ModelCommand
    {
        $store = $this->createStub(ModelStoreInterface::class);
        $store->method('list')->willReturnCallback(function ($code = null, $storeId = null, $sim = false, $limit = 50): array {
            $this->calls[] = ['list', $code, $storeId, $sim];
            return array_values(array_filter(
                $this->rows,
                static fn (array $r): bool => ($code === null || $r['model_code'] === $code)
                    && ($storeId === null || $r['store_id'] === $storeId)
            ));
        });
        $store->method('reset')->willReturnCallback(function (string $code, int $storeId, bool $sim = false): int {
            $this->calls[] = ['reset', $code, $storeId, $sim];
            return 2;
        });
        $store->method('rollback')->willReturnCallback(function (string $code, int $storeId, bool $sim = false): bool {
            $this->calls[] = ['rollback', $code, $storeId, $sim];
            $result = $this->rollbacks[$storeId] ?? true;
            if ($result instanceof \Throwable) {
                throw $result;
            }
            return $result;
        });
        $store->method('active')->willReturn(['version' => 4]);
        $effects = $this->createStub(ModelChangeEffects::class);
        $effects->method('apply')->willReturnCallback(function (string $code, int $storeId): string {
            $this->calls[] = ['effects', $code, $storeId];
            return $code === 'readiness' ? 'Readiness scores of 5 products were recalculated.' : '';
        });
        return new ModelCommand($store, null, $effects);
    }

    private static function row(string $code, int $store, int $version, string $status): array
    {
        return ['model_code' => $code, 'store_id' => $store, 'version' => $version, 'status' => $status,
            'data_points' => 10, 'needed' => 0, 'trained_at' => '2026-11-01 04:50:00', 'activated_at' => null];
    }

    public function testListWithoutRows(): void
    {
        $tester = new CommandTester($this->command());
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('No model has been trained yet', $tester->getDisplay());
        $this->assertSame([['list', null, null, false]], $this->calls, 'real models only');
    }

    public function testListPrintsRows(): void
    {
        $this->rows = [self::row('hidden', 1, 3, 'active')];
        $tester = new CommandTester($this->command());
        $tester->execute(['--store' => '1']);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('trained (UTC)', $display);
        $this->assertMatchesRegularExpression('/hidden\s+1\s+3 active\s+10\s+0 2026-11-01 04:50:00 -/', $display);
    }

    public function testResetEveryStoreWithRows(): void
    {
        $this->rows = [self::row('readiness', 2, 1, 'active'), self::row('readiness', 1, 2, 'retired'),
            self::row('hidden', 3, 1, 'active')];
        $tester = new CommandTester($this->command());

        $this->assertSame(Command::SUCCESS, $tester->execute(['--reset' => 'READINESS']));
        $this->assertSame([
            ['reset', 'readiness', 1, false],
            ['effects', 'readiness', 1],
            ['reset', 'readiness', 2, false],
            ['effects', 'readiness', 2],
        ], array_slice($this->calls, 1));
        $this->assertStringContainsString('Store 2: readiness reset (2 version(s) retired)', $tester->getDisplay());
        $this->assertStringContainsString('Store 2: Readiness scores of 5 products were recalculated.', $tester->getDisplay());
    }

    public function testRollbackFailuresAndErrorsAreCountedAndOthersContinue(): void
    {
        $this->rollbacks = [1 => false, 2 => new \RuntimeException('deadlock'), 3 => true];
        $tester = new CommandTester($this->command());

        $this->assertSame(Command::FAILURE, $tester->execute(['--rollback' => 'hidden', '--store' => '1']));
        $this->assertStringContainsString('Store 1: hidden has no earlier version to roll back to.', $tester->getDisplay());

        $this->rows = [self::row('hidden', 2, 1, 'active'), self::row('hidden', 3, 1, 'active')];
        $tester = new CommandTester($this->command());
        $this->assertSame(Command::FAILURE, $tester->execute(['--rollback' => 'hidden']));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Store 2: hidden failed: deadlock', $display);
        $this->assertStringContainsString('Store 3: hidden rolled back to version 4.', $display);
    }

    public function testResetWithoutEffectsStillSucceeds(): void
    {
        $this->rows = [self::row('readiness', 1, 1, 'active')];
        $store = $this->createStub(ModelStoreInterface::class);
        $store->method('list')->willReturn($this->rows);
        $store->method('reset')->willReturn(1);
        $tester = new CommandTester(new ModelCommand($store));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--reset' => 'readiness']));
        $this->assertStringContainsString('Store 1: readiness reset (1 version(s) retired)', $tester->getDisplay());
    }

    public function testDiBindsEffectsProxyUnderTheConstructorParameterName(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 4) . '/etc/di.xml');
        $args = $xml->xpath(
            '//type[@name="Panth\AiVisibility\Console\Command\ModelCommand"]/arguments/argument'
        ) ?: [];
        $bound = [];
        foreach ($args as $arg) {
            $bound[(string)$arg['name']] = ltrim(trim((string)$arg), chr(92));
        }
        $this->assertSame(ModelChangeEffects::class . chr(92) . 'Proxy', $bound['effects'] ?? null);
        $this->assertSame(ModelStoreInterface::class . chr(92) . 'Proxy', $bound['models'] ?? null);

        $params = [];
        foreach ((new \ReflectionMethod(ModelCommand::class, '__construct'))->getParameters() as $param) {
            $params[$param->getName()] = (string)$param->getType();
        }
        $this->assertSame('?' . ModelChangeEffects::class, $params['effects'] ?? null);
        $this->assertSame([], array_diff(array_keys($bound), array_keys($params)), 'every bound name is a parameter');
    }
    public function testNothingToResetIsNotAnError(): void
    {
        $tester = new CommandTester($this->command());
        $this->assertSame(Command::SUCCESS, $tester->execute(['--reset' => 'baselines']));
        $this->assertStringContainsString('The baselines model has no stored versions.', $tester->getDisplay());
    }

    /**
     * @dataProvider invalidOptions
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidOptions')]
    public function testInvalidOptions(array $options, string $message): void
    {
        $tester = new CommandTester($this->command());
        $this->assertSame(Command::FAILURE, $tester->execute($options));
        $this->assertStringContainsString($message, $tester->getDisplay());
        $this->assertSame([], array_filter($this->calls, static fn (array $c): bool => $c[0] !== 'list'));
    }

    public static function invalidOptions(): array
    {
        return [
            'both' => [['--reset' => 'hidden', '--rollback' => 'hidden'], 'either --reset or --rollback'],
            'unknown model' => [['--reset' => 'all'], 'Model must be one of'],
            'bad store' => [['--reset' => 'hidden', '--store' => '1;2'], '--store must be a store view ID'],
        ];
    }
}
