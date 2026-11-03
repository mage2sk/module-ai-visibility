<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Learning\HiddenTrafficData;
use Panth\AiVisibility\Service\Learning\HiddenTrafficSummary;
use Panth\AiVisibility\Service\Report\DateRange;
use Panth\AiVisibility\Service\Report\ReportRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class HiddenTrafficSummaryTest extends TestCase
{
    private const NOW = 1793594400; // 2026-11-02 04:00:00 UTC

    /**
     * @var array<int, array{0: string, 1: array}>
     */
    private array $calls = [];

    private function summary(?array $current, array $rows = [], int $confirmed = 0): HiddenTrafficSummary
    {
        $data = $this->createStub(HiddenTrafficData::class);
        $data->method('dailyRows')->willReturnCallback(function (...$args) use ($rows) {
            $this->calls[] = ['dailyRows', $args];
            return $rows;
        });
        $models = $this->createStub(ModelStoreInterface::class);
        $models->method('current')->willReturn($current);
        $reports = $this->createStub(ReportRepository::class);
        $reports->method('visitTotal')->willReturnCallback(function (DateRange $range, int $storeId, bool $sim) use ($confirmed) {
            $this->calls[] = ['visitTotal', [$range->from(), $range->to(), $storeId, $sim]];
            return $confirmed;
        });
        $config = $this->createStub(Config::class);
        $config->method('hiddenMinConfirmed')->willReturn(30);
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(self::NOW);
        return new HiddenTrafficSummary($data, $models, $reports, $config, $dateTime, $this->createStub(LoggerInterface::class));
    }

    public function testLastDaysAreCompleteUtcDaysClampedTo90(): void
    {
        $week = HiddenTrafficSummary::lastDaysRange(7, self::NOW);
        $this->assertSame(['2026-10-26', '2026-11-01', 7], [$week->from(), $week->to(), $week->dayCount()]);
        $long = HiddenTrafficSummary::lastDaysRange(500, self::NOW);
        $this->assertSame(['2026-08-04', '2026-11-01', 90], [$long->from(), $long->to(), $long->dayCount()]);
        $this->assertSame(1, HiddenTrafficSummary::lastDaysRange(0, self::NOW)->dayCount());
    }

    public function testLearningStillReportsConfirmedVisitsOfTheRange(): void
    {
        $range = new DateRange('2026-10-01', '2026-10-10', DateRange::PERIOD_CUSTOM);
        $learning = $this->summary(['status' => 'learning', 'needed' => 12], [], 41)->forRange(2, $range);

        $this->assertSame(['learning', 12, 41, 0.0], [$learning['status'], $learning['needed'], $learning['confirmed'], $learning['estimated']]);
        $this->assertSame([['visitTotal', ['2026-10-01', '2026-10-10', 2, false]]], $this->calls, 'real visits of the range, no estimate rows read');
        $this->assertSame(30, $this->summary(null)->forRange(2, $range)['needed'], 'never trained: the configured minimum');
    }

    private function model(int $version = 5): array
    {
        // Fit period 2026-10-19 .. 2026-11-01 (14 days); index 12 = Oct 31, 13 = Nov 1
        return ['status' => 'active', 'needed' => 0, 'version' => $version, 'params' => [
            'period_from' => '2026-10-19',
            'days' => 14,
            'sub_ranges' => ['12:13' => [0.4, 9.5], '13:13' => [0.0, 4.25], '0:13' => [10.0, 60.0]],
        ]];
    }

    private function rows(int $versionA = 5, int $versionB = 5): array
    {
        return [
            ['day' => '2026-10-31', 'source_code' => 'all', 'confirmed' => '5', 'estimated' => '2.50', 'est_low' => '1.00', 'est_high' => '4.00', 'model_version' => (string)$versionA],
            ['day' => '2026-10-31', 'source_code' => 'chatgpt', 'confirmed' => '3', 'estimated' => '2.00', 'est_low' => '2.00', 'est_high' => '2.00', 'model_version' => (string)$versionA],
            ['day' => '2026-11-01', 'source_code' => 'all', 'confirmed' => '4', 'estimated' => '1.50', 'est_low' => '0.50', 'est_high' => '3.00', 'model_version' => (string)$versionB],
        ];
    }

    /**
     * Regression (re-verifier H-B1): the range of a period is the model's own range of exactly those days, never
     * the sum of the day ranges (1.0 + 0.5 / 4.0 + 3.0 here)
     */
    public function testActiveSumsEstimatesAndTakesTheModelsRangeOfThoseDays(): void
    {
        $range = new DateRange('2026-10-26', '2026-11-01', DateRange::PERIOD_CUSTOM);
        $latest = $this->summary($this->model(), $this->rows(), 77)->forRange(2, $range);

        $this->assertSame(['dailyRows', [2, '2026-10-26', '2026-11-01']], $this->calls[1], 'rows bounded on both ends');
        $this->assertSame('active', $latest['status']);
        $this->assertSame(77, $latest['confirmed'], 'confirmed from the visit report, not from the estimate rows');
        $this->assertSame([4.0, 0.4, 9.5, true], [$latest['estimated'], $latest['low'], $latest['high'], $latest['has_range']]);
        $this->assertSame([2, 7], [$latest['covered_days'], $latest['range_days']]);
        $this->assertCount(2, $latest['days']);
        $this->assertSame([1.0, 4.0], [$latest['days'][0]['est_low'], $latest['days'][0]['est_high']], 'a day keeps its own range');
        $this->assertSame(
            [['source_code' => 'chatgpt', 'confirmed' => 3, 'estimated' => 2.0, 'low' => 2.0, 'high' => 2.0]],
            $latest['sources'],
            'sources: estimate only'
        );

        // A single day; the range always holds the estimate
        $day = new DateRange('2026-11-01', '2026-11-01', DateRange::PERIOD_CUSTOM);
        $one = $this->summary($this->model(), [$this->rows()[2]], 1)->forRange(2, $day);
        $this->assertSame([1.5, 0.0, 4.25, true], [$one['estimated'], $one['low'], $one['high'], $one['has_range']]);
    }

    public function testNoRangeAcrossModelVersionsOrWithoutAStoredRange(): void
    {
        $range = new DateRange('2026-10-26', '2026-11-01', DateRange::PERIOD_CUSTOM);
        // Oct 31 written by an older fit: a 30/90-day preset mixes fits -> point estimate only
        $mixed = $this->summary($this->model(), $this->rows(4, 5), 0)->forRange(2, $range);
        $this->assertSame([4.0, 4.0, 4.0, false], [$mixed['estimated'], $mixed['low'], $mixed['high'], $mixed['has_range']]);
        // Rows of a version that is no longer active (rolled back)
        $old = $this->summary($this->model(6), $this->rows(), 0)->forRange(2, $range);
        $this->assertFalse($old['has_range']);
        // A model trained before sub-period ranges existed
        $model = $this->model();
        unset($model['params']['sub_ranges']);
        $this->assertFalse($this->summary($model, $this->rows(), 0)->forRange(2, $range)['has_range']);
    }

    public function testModelMarkedNotReliableGivesNoRange(): void
    {
        $model = $this->model();
        $model['params']['reliable'] = false;
        $range = new DateRange('2026-10-26', '2026-11-01', DateRange::PERIOD_CUSTOM);
        $result = $this->summary($model, $this->rows(), 0)->forRange(2, $range);
        $this->assertSame([false, false], [$result['reliable'], $result['has_range']]);
        $this->assertTrue($this->summary($this->model(), $this->rows(), 0)->forRange(2, $range)['reliable']);
    }

    public function testRangeOfNeedsConsecutiveDaysInsideThePeriod(): void
    {
        $model = $this->model();
        $day = static fn (string $d): array => ['day' => $d];
        $this->assertSame([0.4, 9.5], HiddenTrafficSummary::rangeOf($model, 5, [$day('2026-10-31'), $day('2026-11-01')]));
        $this->assertSame([10.0, 60.0], HiddenTrafficSummary::rangeOf($model, 5, [$day('2026-10-19'), $day('2026-10-20'),
            $day('2026-10-21'), $day('2026-10-22'), $day('2026-10-23'), $day('2026-10-24'), $day('2026-10-25'),
            $day('2026-10-26'), $day('2026-10-27'), $day('2026-10-28'), $day('2026-10-29'), $day('2026-10-30'),
            $day('2026-10-31'), $day('2026-11-01')]));
        $this->assertNull(HiddenTrafficSummary::rangeOf($model, 5, [$day('2026-10-30'), $day('2026-11-01')]), 'gap');
        $this->assertNull(HiddenTrafficSummary::rangeOf($model, 5, [$day('2026-10-18')]), 'before the period');
        $this->assertNull(HiddenTrafficSummary::rangeOf($model, 5, [$day('2026-10-25')]), 'no range stored for it');
        $this->assertNull(HiddenTrafficSummary::rangeOf($model, 5, []));
        $this->assertNull(HiddenTrafficSummary::rangeOf($model, 4, [$day('2026-11-01')]), 'other version');
    }

    /**
     * Regression (deep test F2-1): a custom range the model never covered (Oct 1-10 while the stored rows are
     * Oct 19 - Nov 1) has no estimate, instead of the numbers of the last N days.
     */
    public function testRangeWithoutStoredRowsHasNoEstimate(): void
    {
        $range = new DateRange('2026-10-01', '2026-10-10', DateRange::PERIOD_CUSTOM);
        $result = $this->summary(['status' => 'active', 'needed' => 0], [], 15)->forRange(1, $range);

        $this->assertSame(['active', 15, 0.0, 0, 10], [
            $result['status'], $result['confirmed'], $result['estimated'], $result['covered_days'], $result['range_days'],
        ]);
    }

    public function testLastDaysUsesTheCompleteDays(): void
    {
        $this->summary(['status' => 'active', 'needed' => 0])->lastDays(3, 7);
        $this->assertSame(['visitTotal', ['2026-10-26', '2026-11-01', 3, false]], $this->calls[0]);
        $this->assertSame(['dailyRows', [3, '2026-10-26', '2026-11-01']], $this->calls[1]);
    }
}
