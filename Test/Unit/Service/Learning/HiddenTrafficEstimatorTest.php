<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Learning\ExcessEstimator;
use Panth\AiVisibility\Service\Learning\HiddenTrafficData;
use Panth\AiVisibility\Service\Learning\HiddenTrafficEstimator;
use Panth\AiVisibility\Service\Learning\HiddenTrafficModel;
use Panth\AiVisibility\Service\Learning\HiddenTrafficSummary;
use Panth\AiVisibility\Service\Learning\LagModel;
use Panth\AiVisibility\Service\Learning\ProbableAi;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class HiddenTrafficEstimatorTest extends TestCase
{
    private const NOW = 1793594400; // 2026-11-02 04:00:00 UTC
    private const TODAY = 1793577600; // 2026-11-02 00:00:00 UTC

    /**
     * @var array<int, array{0: string, 1: array}>
     */
    private array $calls = [];

    /**
     * @var array<int, string>
     */
    private array $warnings = [];

    private function estimator(array $options = []): HiddenTrafficEstimator
    {
        $o = array_merge([
            'hidden' => true,
            'enabled' => true,
            'rate' => 25,
            'fit' => null,
            'current' => null,
            'rows' => [],
            'confirmed' => [],
            'throw' => null,
        ], $options);

        $data = $this->createStub(HiddenTrafficData::class);
        $data->method('liveFetches')->willReturnCallback(function (...$args) use ($o) {
            $this->calls[] = ['liveFetches', $args];
            if ($o['throw'] !== null) {
                throw $o['throw'];
            }
            return ['fetches' => ['h' => ['chatgpt' => [1]]], 'paths' => ['h' => '/p']];
        });
        $data->method('linkedVisits')->willReturnCallback(function (...$args) {
            $this->calls[] = ['linkedVisits', $args];
            return [[5, 'h', 'chatgpt']];
        });
        $data->method('landings')->willReturnCallback(function (...$args) {
            $this->calls[] = ['landings', $args];
            return ['h' => [7]];
        });
        $data->method('landingCells')->willReturn([0 => 1]);
        $data->method('confirmedByDay')->willReturn($o['confirmed']);
        $data->method('replaceDailyRows')->willReturnCallback(function (...$args) {
            $this->calls[] = ['replaceDailyRows', $args];
        });
        $data->method('dailyRows')->willReturnCallback(function (...$args) use ($o) {
            $this->calls[] = ['dailyRows', $args];
            return $o['rows'];
        });

        $model = $this->createStub(HiddenTrafficModel::class);
        $model->method('fit')->willReturnCallback(function (...$args) use ($o) {
            $this->calls[] = ['fit', $args];
            return $o['fit'];
        });

        $models = $this->createStub(ModelStoreInterface::class);
        $models->method('save')->willReturnCallback(function (...$args) {
            $this->calls[] = ['save', $args];
            return 4;
        });
        $models->method('current')->willReturn($o['current']);

        $probable = $this->createStub(ProbableAi::class);
        $probable->method('forget')->willReturnCallback(function (int $storeId) {
            $this->calls[] = ['forget', [$storeId]];
        });

        $config = $this->createStub(Config::class);
        $config->method('hiddenEnabled')->willReturn($o['hidden']);
        $config->method('isEnabled')->willReturn($o['enabled']);
        $config->method('landingSampleRate')->willReturn($o['rate']);
        $config->method('hiddenMinConfirmed')->willReturn(30);
        $config->method('hitRetentionDays')->willReturn(30);
        $config->method('rawVisitRetentionDays')->willReturn(30);
        $config->method('landingRetentionDays')->willReturn(15);

        $stores = [];
        foreach ([3, 1] as $id) {
            $store = $this->createStub(Store::class);
            $store->method('getId')->willReturn($id);
            $stores[] = $store;
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);

        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(self::NOW);

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message) {
            $this->warnings[] = $message;
        });
        $summary = $this->createStub(HiddenTrafficSummary::class);
        $summary->method('lastDays')->willReturnCallback(function (...$args) {
            $this->calls[] = ['lastDays', $args];
            return ['status' => 'active'];
        });
        return new HiddenTrafficEstimator(
            $data,
            $model,
            $models,
            $probable,
            $config,
            $storeManager,
            $dateTime,
            $logger,
            $summary
        );
    }

    private function names(): array
    {
        return array_column($this->calls, 0);
    }

    private function activeFit(): array
    {
        $days = array_fill(0, 14, 0.0);
        $days[12] = 30.0;
        $days[13] = 10.0;
        return [
            'status' => 'active',
            'matched' => 120,
            'needed' => 0,
            'window' => 240,
            'capture' => 0.9,
            'p90' => 240.0,
            'estimate' => [
                'raw' => 40.0, 'estimated' => 40.0, 'low' => 20.0, 'high' => 60.0, 'observed' => 12,
                'expected' => 3.0, 'precision' => 0.75, 'paths' => 9, 'excluded' => ['x'],
                'excluded_share' => 0.1, 'days' => $days, 'day_raw' => $days, 'precision_low' => 0.5,
                'local' => false, 'sub_ranges' => ['0:13' => [20.0, 60.0], '13:13' => [2.344, 21.5], '12:13' => [-1.0, 70.0]],
            ],
            'sources' => ['chatgpt' => 30.0, 'claude' => 10.0],
        ];
    }

    public function testSwitchesAndSampleRateSkipWithoutReadingData(): void
    {
        $off = $this->estimator(['hidden' => false])->learn(2);
        $this->assertSame('skipped', $off[2]['status']);
        $this->assertSame('Hidden traffic estimate is turned off.', $off[2]['message']);
        $this->assertSame('skipped', $this->estimator(['enabled' => false])->learn(2)[2]['status']);
        $noSample = $this->estimator(['rate' => 0])->learn(2)[2];
        $this->assertSame('skipped', $noSample['status']);
        $this->assertStringContainsString('sample rate 0%', $noSample['message']);
        $this->assertSame([], $this->calls);
    }

    public function testPeriodIsTheCompleteDaysTheRawTablesStillHold(): void
    {
        // Landings are kept 15 days: 14 complete days before today (00:00 UTC).
        $this->estimator(['fit' => ['status' => 'learning', 'matched' => 0, 'needed' => 30, 'window' => 30]])
            ->learn(2, true);
        $from = self::TODAY - 14 * 86400;
        $this->assertSame([2, false, $from - 1800, self::TODAY], $this->calls[0][1], 'fetches 30 min earlier');
        $this->assertSame([2, false, $from, self::TODAY], $this->calls[1][1]);
        $this->assertSame([2, false, $from, self::TODAY, ['h' => '/p']], $this->calls[2][1]);
        $fit = $this->calls[3][1];
        $this->assertSame([$from, 14, 0.25, 30], [$fit[4], $fit[5], $fit[6], $fit[7]]);
        $this->assertSame(HiddenTrafficEstimator::seed(2, $from), $fit[8]);
    }

    public function testLearningIsSavedInPlaceWithNeededVisits(): void
    {
        $fit = ['status' => 'learning', 'matched' => 12, 'needed' => 18, 'window' => 30];
        $summary = $this->estimator(['fit' => $fit])->learn(2)[2];

        $this->assertSame('learning', $summary['status']);
        $this->assertSame(4, $summary['version']);
        $this->assertSame(12, $summary['data_points']);
        $this->assertSame(18, $summary['needed']);
        $this->assertSame('Learning - needs 18 more AI visits that follow a live fetch', $summary['message']);
        $save = $this->calls[4];
        $this->assertSame('save', $save[0]);
        $this->assertSame(['hidden', 2, 'learning', []], array_slice($save[1], 0, 4));
        $this->assertSame([12, 18, false], array_slice($save[1], 5));
        $this->assertSame(['forget', [2]], $this->calls[5]);
        $this->assertNotContains('replaceDailyRows', $this->names());
    }

    public function testActiveModelIsSavedAndDailyRowsReplaced(): void
    {
        $confirmed = ['2026-11-01' => ['chatgpt' => 7, 'gemini' => 3]];
        $summary = $this->estimator(['fit' => $this->activeFit(), 'confirmed' => $confirmed])->learn(2)[2];

        $this->assertSame('active', $summary['status']);
        $this->assertSame(4, $summary['version']);
        $this->assertSame('About 40 hidden AI visits in 14 days (likely 20-60), next to 10 confirmed', $summary['message']);
        $details = $summary['details'];
        $this->assertSame(10, $details['confirmed']);
        $this->assertSame(80.0, $details['share']);
        $this->assertSame(66.7, $details['share_low']);
        $this->assertSame(85.7, $details['share_high']);
        $this->assertSame(ExcessEstimator::LEVEL, $details['level']);
        $this->assertCount(14, $details['days']);
        $this->assertSame(['day' => '2026-11-01', 'confirmed' => 10, 'estimated' => 10.0], $details['days'][13]);

        $save = $this->calls[array_search('save', $this->names(), true)][1];
        $this->assertSame(['hidden', 2, 'active'], array_slice($save, 0, 3));
        $this->assertSame(240, $save[3]['window']);
        $this->assertSame(0.75, $save[3]['precision']);
        $this->assertSame(['x'], $save[3]['excluded']);
        $this->assertSame([0.5, 12], [$save[3]['precision_low'], $save[3]['observed']], 'what probable AI tagging needs');
        $this->assertSame(
            ['0:13' => [20.0, 60.0], '13:13' => [2.34, 21.5], '12:13' => [0.0, 70.0]],
            $save[3]['sub_ranges'],
            'sub-period ranges stored with the model, rounded, never below 0'
        );
        $this->assertSame([120, 0, false], array_slice($save, 5));

        $replace = $this->calls[array_search('replaceDailyRows', $this->names(), true)][1];
        $this->assertSame([2, false, '2026-10-19', '2026-11-02'], array_slice($replace, 0, 4));
        $this->assertCount(14 * 3, $replace[4], 'all + chatgpt + claude per day');
        $this->assertContains('forget', $this->names());
    }

    public function testDryRunWritesNothing(): void
    {
        $summary = $this->estimator(['fit' => $this->activeFit()])->learn(2, true, true)[2];
        $this->assertSame('active', $summary['status']);
        $this->assertNull($summary['version']);
        $this->assertSame(40.0, $summary['details']['estimated']);
        $this->assertSame(true, $this->calls[0][1][1], 'simulated slice read');
        foreach (['save', 'replaceDailyRows', 'forget'] as $write) {
            $this->assertNotContains($write, $this->names());
        }
    }

    public function testEveryStoreViewAndFailuresBecomeSkipped(): void
    {
        $summaries = $this->estimator(['throw' => new \RuntimeException('db down')])->learn();
        $this->assertSame([1, 3], array_keys($summaries));
        $this->assertSame('skipped', $summaries[1]['status']);
        $this->assertSame('Could not be trained: db down', $summaries[1]['message']);
        $this->assertCount(2, $this->warnings);
    }

    /**
     * Regression (re-verifier H-B1): a day's range is its own bootstrap range, never the period's range shrunk in
     * proportion to the day's estimate (that was far too narrow for single days: 32-52 of 100 held the truth).
     * Source rows carry no range.
     */
    public function testDailyRowsCarryEachDaysOwnRange(): void
    {
        $fit = [
            'estimate' => ['estimated' => 8.0, 'low' => 4.0, 'high' => 12.0, 'days' => [2.0, 0.0, 6.0],
                'sub_ranges' => ['0:0' => [-0.5, 5.25], '1:1' => [0.0, 2.0], '2:2' => [6.5, 9.0], '0:2' => [4.0, 12.0]]],
            'sources' => ['chatgpt' => 6.0, 'claude' => 2.0],
        ];
        $from = self::TODAY - 3 * 86400;
        $rows = HiddenTrafficEstimator::dailyRows($fit, ['2026-10-30' => ['chatgpt' => 4, 'gemini' => 1]], $from, 3, 9);

        $this->assertCount(9, $rows);
        $this->assertSame(
            ['day' => '2026-10-30', 'source_code' => 'all', 'confirmed' => 5, 'estimated' => 2.0, 'est_low' => 0.0,
                'est_high' => 5.25, 'model_version' => 9],
            $rows[0]
        );
        // chatgpt has 6/8 of the total: 2 x 0.75 = 1.5, no range of its own
        $this->assertSame(['chatgpt', 4, 1.5, 1.5, 1.5], [
            $rows[1]['source_code'], $rows[1]['confirmed'], $rows[1]['estimated'], $rows[1]['est_low'], $rows[1]['est_high'],
        ]);
        $this->assertSame(['claude', 0, 0.5], [$rows[2]['source_code'], $rows[2]['confirmed'], $rows[2]['estimated']]);
        $all = array_values(array_filter($rows, static fn (array $row) => $row['source_code'] === 'all'));
        $this->assertSame(8.0, array_sum(array_column($all, 'estimated')), 'estimates still add up to the period');
        $this->assertSame([0.0, 2.0], [$all[1]['est_low'], $all[1]['est_high']]);
        // A day range always holds the day's estimate
        $this->assertSame([6.0, 9.0], [$all[2]['est_low'], $all[2]['est_high']]);

        // Without sub-period ranges (one-day period) a row has no range
        $plain = HiddenTrafficEstimator::dailyRows(
            ['estimate' => ['estimated' => 3.0, 'low' => 0.0, 'high' => 9.0, 'days' => [3.0]], 'sources' => []],
            [],
            $from,
            1,
            9
        );
        $this->assertSame([3.0, 3.0, 3.0], [$plain[0]['estimated'], $plain[0]['est_low'], $plain[0]['est_high']]);
    }

    public function testLatestIsTheSummaryOfTheLastCompleteDays(): void
    {
        $this->assertSame(['status' => 'active'], $this->estimator()->latest(2, 7));
        $this->assertSame([['lastDays', [2, 7]]], $this->calls);
    }

    public function testModelAndEstimatorClassesAreWiredForRealUse(): void
    {
        // The real model runs on what the data layer returns (smoke test without stubs for the math).
        $fit = (new HiddenTrafficModel(new LagModel(), new ExcessEstimator()))->fit([], [], [], [], self::TODAY, 14, 0.25, 30, 1);
        $this->assertSame(['learning', 0, 30], [$fit['status'], $fit['matched'], $fit['needed']]);
    }
}
