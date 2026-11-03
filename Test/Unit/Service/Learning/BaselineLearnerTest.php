<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Learning\BaselineLearner;
use Panth\AiVisibility\Service\Learning\HourlySource;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class BaselineLearnerTest extends TestCase
{
    /**
     * Monday
     */
    private const START = '2026-10-05 00:00:00';
    private const END = '2026-10-25 23:00:00';

    /**
     * ModelStore::save() calls
     *
     * @var array<int, array>
     */
    private array $saves = [];

    /**
     * Rows returned by the model store's list()
     *
     * @var array<int, array>
     */
    private array $history = [];

    /**
     * Adapter writes
     *
     * @var array<int, array>
     */
    private array $writes = [];

    /**
     * Params of ModelStore::save() calls
     *
     * @var array<int, array>
     */
    private array $params = [];

    protected function setUp(): void
    {
        $this->params = [];
        $this->saves = [];
        $this->history = [];
        $this->writes = [];
    }

    public function testSlotMedianAndSpreadWithZerosForMissingHours(): void
    {
        $series = ['bot:a' => [
            '2026-10-05 10:00:00' => ['value' => 4],
            '2026-10-12 10:00:00' => ['value' => 6],
            '2026-10-19 10:00:00' => ['value' => 8],
        ]];
        $built = BaselineLearner::buildLevels($series, ['bot:a' => $this->ts(self::START)], $this->ts(self::START), $this->ts(self::END));

        // Monday 10:00: 4 6 8 -> median 6, MAD 2 -> 2.9652 (q90 term 1.25, sqrt 6 = 2.45)
        $monday = $built['levels']['bot:a'][1][10];
        $this->assertSame(6.0, $monday['median']);
        $this->assertEqualsWithDelta(1.4826 * 2, $monday['spread'], 1e-9);
        $this->assertSame(3, $monday['samples']);
        // Tuesday 10:00 had no rows: three zero samples
        $this->assertSame(['median' => 0.0, 'spread' => 0.0, 'samples' => 3], $built['levels']['bot:a'][2][10]);
        $this->assertSame(168, $built['slots']);
        $this->assertSame(0, $built['fallbacks']);
    }

    public function testNoZerosBeforeTheSeriesFirstAppearedAndFallbackToTheHour(): void
    {
        $rows = [];
        $first = $this->ts('2026-10-19 00:00:00');
        for ($ts = $first; $ts <= $this->ts(self::END); $ts += 3600) {
            $rows[gmdate('Y-m-d H:00:00', $ts)] = ['value' => 5];
        }
        $built = BaselineLearner::buildLevels(['bot:new' => $rows], ['bot:new' => $first], $this->ts(self::START), $this->ts(self::END));

        // one sample per weekday slot -> the hour over all 7 weekdays: seven 5s
        $level = $built['levels']['bot:new'][3][14];
        $this->assertSame(5.0, $level['median']);
        $this->assertEqualsWithDelta(sqrt(5), $level['spread'], 1e-12);
        $this->assertSame(7, $level['samples']);
        $this->assertSame(168, $built['fallbacks']);
    }

    public function testShareSeriesUsesHoursWithBotHitsOnly(): void
    {
        $series = ['e4xx:bots' => [
            '2026-10-06 12:00:00' => ['value' => 2, 'num' => 0, 'den' => 100],
            '2026-10-13 12:00:00' => ['value' => 3, 'num' => 0, 'den' => 100],
            '2026-10-20 12:00:00' => ['value' => 10, 'num' => 0, 'den' => 100],
            '2026-10-21 12:00:00' => ['value' => 0, 'num' => 0, 'den' => 0],
        ]];
        $built = BaselineLearner::buildLevels($series, [], $this->ts(self::START), $this->ts(self::END));

        $level = $built['levels']['e4xx:bots'][2][12];
        $this->assertEqualsWithDelta(0.05, $level['median'], 1e-12, 'pooled 15 / 300');
        $this->assertEqualsWithDelta(1.4826 * 0.01, $level['spread'], 1e-12);
        $this->assertSame(3, $level['samples']);
        $this->assertArrayNotHasKey(13, $built['levels']['e4xx:bots'][2], 'no bot hits at 13:00 at all');
    }

    public function testProfilesForCountAndShareSeries(): void
    {
        $rows = [];
        $ms = [];
        for ($ts = $this->ts(self::START); $ts <= $this->ts(self::END); $ts += 3600) {
            $rows[gmdate('Y-m-d H:00:00', $ts)] = ['value' => 2, 'num' => 0.0, 'den' => 40.0];
            $ms[gmdate('Y-m-d H:00:00', $ts)] = ['value' => 40, 'num' => 8000.0, 'den' => 40.0];
        }
        $built = BaselineLearner::buildLevels(
            ['bot:a' => $rows, 'e4xx:bots' => $rows, 'ms:bots' => $ms],
            [],
            $this->ts(self::START),
            $this->ts(self::END)
        );
        $this->assertSame(['bot:a', 'e4xx:bots'], array_keys($built['profiles']), 'no profile for response times');
        $this->assertSame(1.0, $built['profiles']['bot:a']['trend']);
        $this->assertSame(1.0, $built['profiles']['e4xx:bots']['trend'], 'shares have no level ratio');
        $this->assertSame([1 => 0.0, 2 => 0.0, 3 => 0.0, 24 => 0.0], $built['profiles']['e4xx:bots']['disp']);
    }

    public function testMeanSeriesUsesTotalMsPerTimedHit(): void
    {
        $series = ['ms:bots' => [
            '2026-10-07 09:00:00' => ['value' => 10, 'num' => 3000, 'den' => 10],
            '2026-10-14 09:00:00' => ['value' => 10, 'num' => 5000, 'den' => 10],
            '2026-10-21 09:00:00' => ['value' => 20, 'num' => 4000, 'den' => 20],
        ]];
        $level = BaselineLearner::buildLevels($series, [], $this->ts(self::START), $this->ts(self::END))
            ['levels']['ms:bots'][3][9];
        $this->assertEqualsWithDelta(12000 / 40, $level['median'], 1e-12);
    }

    public function testLearningUntilMinWeeksOfData(): void
    {
        $learner = $this->learner(['bot:a' => $this->ts('2026-10-26 00:00:00')], '2026-11-05 00:30:00');

        $summary = $learner->learn(1)[1];

        $this->assertSame('learning', $summary['status']);
        $this->assertSame(10, $summary['data_points']);
        $this->assertSame(11, $summary['needed']);
        $this->assertSame('Learning - needs 11 more days of data', $summary['message']);
        $this->assertSame(1, $summary['version']);
        $this->assertSame(['baselines', 1, 'learning', 10, 11, false], $this->saves[0]);
        $this->assertSame([], $this->writes, 'no baseline rows while learning');
    }

    public function testActiveRunSavesAVersionAndReplacesTheRows(): void
    {
        $learner = $this->learner(['bot:a' => $this->ts('2026-10-01 00:00:00')], '2026-11-05 00:30:00');

        $summary = $learner->learn(1)[1];

        $this->assertSame('active', $summary['status']);
        $this->assertSame(1, $summary['version']);
        $this->assertSame(35, $summary['data_points']);
        $this->assertSame(0, $summary['needed']);
        $this->assertSame('Normal levels learned for 1 series from 35 days of data.', $summary['message']);
        $this->assertSame(['baselines', 1, 'active', 35, 0, false], $this->saves[0]);
        $this->assertSame(
            ['trend' => 1.0, 'disp' => [1 => 0.0, 2 => 0.0, 3 => 0.0, 24 => 0.0]],
            $this->params[0]['profiles']['bot:a'],
            'a perfectly steady series: level ratio 1, no extra window variance'
        );
        $this->assertSame(
            ['begin', 'delete', 'insertMultiple', 'delete', 'commit'],
            array_column($this->writes, 0)
        );
        $this->assertSame(['store_id = ?' => 1, 'is_simulated = ?' => 0, 'model_version = ?' => 1], $this->writes[1][1]);
        $rows = $this->writes[2][1];
        $this->assertCount(168, $rows);
        $this->assertSame(1, $rows[0]['model_version']);
        $this->assertSame(
            ['store_id = ?' => 1, 'is_simulated = ?' => 0, 'model_version NOT IN (?)' => [1]],
            $this->writes[3][1],
            'only levels of versions the model store no longer keeps are dropped'
        );
    }

    public function testLevelsOfKeptVersionsStayForARollback(): void
    {
        $this->history = [['version' => 4, 'status' => 'active', 'metrics' => []],
            ['version' => 3, 'status' => 'retired', 'metrics' => []]];
        $learner = $this->learner(['bot:a' => $this->ts('2026-10-01 00:00:00')], '2026-11-05 00:30:00');

        $learner->learn(1);

        $this->assertSame(
            ['store_id = ?' => 1, 'is_simulated = ?' => 0, 'model_version NOT IN (?)' => [1, 4, 3]],
            $this->writes[3][1]
        );
    }

    public function testNightlyRunKeepsAMerchantRollbackOrResetWhileItsHoldRuns(): void
    {
        $this->history = [['version' => 2, 'status' => 'active',
            'metrics' => ['held_until' => '2026-11-08 10:00:00', 'hold_reason' => 'rollback']]];
        $learner = $this->learner(['bot:a' => $this->ts('2026-10-01 00:00:00')], '2026-11-05 00:30:00');

        $summary = $learner->learn(1)[1];

        $this->assertSame('skipped', $summary['status']);
        $this->assertStringContainsString('until 2026-11-08 10:00:00 UTC', $summary['message']);
        $this->assertSame([], $this->saves, 'no new version replaces the rolled-back one');
        $this->assertSame([], $this->writes);

        $this->assertSame('active', $learner->learn(1, true)[1]['status'], 'a dry run still previews');

        $after = $this->learner(['bot:a' => $this->ts('2026-10-01 00:00:00')], '2026-11-08 10:00:00');
        $this->assertSame('active', $after->learn(1)[1]['status'], 'the hold has ended');
    }

    public function testOneMissingDayIsSingular(): void
    {
        $learner = $this->learner(['bot:a' => $this->ts('2026-10-16 00:00:00')], '2026-11-05 00:30:00');
        $this->assertSame('Learning - needs 1 more day of data', $learner->learn(1)[1]['message']);
    }

    public function testDryRunWritesNothing(): void
    {
        $learner = $this->learner(['bot:a' => $this->ts('2026-10-01 00:00:00')], '2026-11-05 00:30:00');

        $summary = $learner->learn(1, true)[1];

        $this->assertSame('active', $summary['status']);
        $this->assertNull($summary['version']);
        $this->assertSame([], $this->saves);
        $this->assertSame([], $this->writes);
    }

    public function testDataProblemsAreReportedNotThrown(): void
    {
        $learner = $this->learner(null, '2026-11-05 00:30:00');

        $summary = $learner->learn(3)[3];

        $this->assertSame('skipped', $summary['status']);
        $this->assertStringContainsString('table gone', $summary['message']);
    }

    /**
     * Unix time of a UTC datetime
     *
     * @param string $at
     * @return int
     */
    private function ts(string $at): int
    {
        return (int)strtotime($at . ' UTC');
    }

    /**
     * Learner over stubbed hourly data: one series, value 3 every hour since $firstSeen
     *
     * @param array|null $firstSeen null = the source fails
     * @param string $now
     * @return BaselineLearner
     */
    private function learner(?array $firstSeen, string $now): BaselineLearner
    {
        $source = $this->createStub(HourlySource::class);
        if ($firstSeen === null) {
            $source->method('firstSeen')->willThrowException(new \RuntimeException('table gone'));
        } else {
            $source->method('firstSeen')->willReturn($firstSeen);
        }
        $source->method('series')->willReturnCallback(static function (int $s, int $from, int $to) use ($firstSeen) {
            $rows = [];
            for ($ts = max($from, (int)min($firstSeen)); $ts <= $to; $ts += 3600) {
                $rows[gmdate('Y-m-d H:00:00', $ts)] = ['value' => 3, 'num' => 0.0, 'den' => 0.0];
            }
            return ['bot:a' => $rows];
        });
        $models = $this->createStub(ModelStoreInterface::class);
        $models->method('list')->willReturnCallback(fn (): array => $this->history);
        $models->method('save')->willReturnCallback(function (...$args): int {
            $this->saves[] = [$args[0], $args[1], $args[2], $args[5], $args[6], $args[7] ?? false];
            $this->params[] = $args[3];
            return 1;
        });
        $config = $this->createStub(Config::class);
        $config->method('learningBaselineWeeks')->willReturn(8);
        $config->method('learningMinWeeks')->willReturn(3);
        $adapter = $this->createStub(AdapterInterface::class);
        foreach (['beginTransaction' => 'begin', 'commit' => 'commit', 'rollBack' => 'rollBack'] as $method => $name) {
            $adapter->method($method)->willReturnCallback(function () use ($name, $adapter) {
                $this->writes[] = [$name];
                return $adapter;
            });
        }
        $adapter->method('delete')->willReturnCallback(function ($table, $where): int {
            $this->writes[] = ['delete', $where];
            return 0;
        });
        $adapter->method('insertMultiple')->willReturnCallback(function ($table, $rows): int {
            $this->writes[] = ['insertMultiple', $rows];
            return count($rows);
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnArgument(0);
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn($this->ts($now));

        return new BaselineLearner(
            $source,
            $models,
            $config,
            $resource,
            $dateTime,
            $this->createStub(LoggerInterface::class)
        );
    }
}
