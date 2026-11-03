<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Cron;

use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\BaselineLearnerInterface;
use Panth\AiVisibility\Api\EffectivenessInterface;
use Panth\AiVisibility\Api\HiddenTrafficEstimatorInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Api\ReadinessModelInterface;
use Panth\AiVisibility\Cron\Learn;
use Panth\AiVisibility\Model\Config;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class LearnTest extends TestCase
{
    /**
     * Learner calls: "model:store" (store "all" for null)
     *
     * @var string[]
     */
    private array $calls = [];

    /**
     * Config flags by getter name
     *
     * @var array<string, bool>
     */
    private array $flags = [];

    /**
     * model code => store IDs that already have a model row
     *
     * @var array<string, int[]>
     */
    private array $trained = [];

    private ?\Throwable $baselineFailure = null;

    protected function setUp(): void
    {
        $this->calls = [];
        $this->trained = [];
        $this->baselineFailure = null;
        $this->flags = [
            'learningEnabled' => true,
            'hiddenEnabled' => true,
            'readinessEnabled' => true,
            'rankingLearnFromVerdicts' => true,
        ];
    }

    public function testMondayTrainsEveryModelForEveryStore(): void
    {
        $ran = $this->cron()->run(gmmktime(4, 50, 0, 11, 2, 2026)); // Monday

        $this->assertSame(['baselines', 'hidden', 'readiness', 'effectiveness'], $ran);
        $this->assertSame(['baselines:all', 'hidden:all', 'readiness:all', 'effectiveness:all'], $this->calls);
    }

    public function testOtherDaysTrainWeeklyModelsOnlyWhereNeverTrained(): void
    {
        $this->trained = ['hidden' => [1, 2], 'readiness' => [1]];

        $ran = $this->cron()->run(gmmktime(4, 50, 0, 11, 4, 2026)); // Wednesday

        $this->assertSame(['baselines', 'readiness:2', 'effectiveness'], $ran);
        $this->assertSame(['baselines:all', 'readiness:2', 'effectiveness:all'], $this->calls);
    }

    public function testNothingRunsWhileLearningIsOff(): void
    {
        $this->flags['learningEnabled'] = false;

        $this->assertSame([], $this->cron()->run(gmmktime(4, 50, 0, 11, 2, 2026)));
        $this->assertSame([], $this->calls);
    }

    public function testEachModelFollowsItsOwnSwitch(): void
    {
        $this->flags['hiddenEnabled'] = false;
        $this->flags['readinessEnabled'] = false;
        $this->flags['rankingLearnFromVerdicts'] = false;

        $this->assertSame(['baselines'], $this->cron()->run(gmmktime(4, 50, 0, 11, 2, 2026)));
    }

    public function testAFailingModelIsLoggedAndTheOthersStillRun(): void
    {
        $this->baselineFailure = new \RuntimeException('table missing');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with($this->stringContains('baselines model failed: table missing'));

        $ran = $this->cron($logger)->run(gmmktime(4, 50, 0, 11, 2, 2026));

        $this->assertSame(['hidden', 'readiness', 'effectiveness'], $ran);
    }

    public function testExecuteNeverThrows(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('learningEnabled')->willThrowException(new \RuntimeException('config broken'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $this->cron($logger, $config)->execute();
    }

    /**
     * Cron with recording learners and two store views (1, 2) plus the admin store
     *
     * @param LoggerInterface|null $logger
     * @param Config|null $config
     * @return Learn
     */
    private function cron(?LoggerInterface $logger = null, ?Config $config = null): Learn
    {
        if ($config === null) {
            $config = $this->createStub(Config::class);
            foreach ($this->flags as $getter => $value) {
                $config->method($getter)->willReturnCallback(fn (): bool => $this->flags[$getter]);
            }
        }
        $record = function (string $code): callable {
            return function (?int $storeId = null) use ($code): array {
                if ($code === 'baselines' && $this->baselineFailure !== null) {
                    throw $this->baselineFailure;
                }
                $this->calls[] = $code . ':' . ($storeId ?? 'all');
                return [];
            };
        };
        $baselines = $this->createStub(BaselineLearnerInterface::class);
        $baselines->method('learn')->willReturnCallback($record('baselines'));
        $hidden = $this->createStub(HiddenTrafficEstimatorInterface::class);
        $hidden->method('learn')->willReturnCallback($record('hidden'));
        $readiness = $this->createStub(ReadinessModelInterface::class);
        $readiness->method('learn')->willReturnCallback($record('readiness'));
        $effectiveness = $this->createStub(EffectivenessInterface::class);
        $effectiveness->method('learn')->willReturnCallback($record('effectiveness'));

        $models = $this->createStub(ModelStoreInterface::class);
        $models->method('current')->willReturnCallback(
            fn (string $code, int $storeId): ?array => in_array($storeId, $this->trained[$code] ?? [], true)
                ? ['status' => 'learning', 'version' => 1]
                : null
        );

        $stores = [];
        foreach ([2, 0, 1] as $id) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn($id);
            $stores[] = $store;
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);

        return new Learn(
            $config,
            $models,
            $baselines,
            $hidden,
            $readiness,
            $effectiveness,
            $storeManager,
            $logger ?? $this->createStub(LoggerInterface::class)
        );
    }
}
