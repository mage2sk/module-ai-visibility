<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Learning\AlertDetector;
use Panth\AiVisibility\Service\Learning\AlertMailer;
use Panth\AiVisibility\Service\Learning\AlertRepository;
use Panth\AiVisibility\Service\Learning\BaselineLearner;
use Panth\AiVisibility\Service\Learning\BaselineProvider;
use Panth\AiVisibility\Service\Learning\HourlySource;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AlertDetectorTest extends TestCase
{
    private const AS_OF = '2026-11-02 14:00:00';

    /**
     * @var array<string, mixed> Config answers by getter
     */
    private array $config = [];

    private bool $active = true;
    private bool $rolled = true;

    /**
     * @var array<string, array> Open alerts by key
     */
    private array $open = [];

    /**
     * @var array<int, array> Repository writes
     */
    private array $writes = [];

    /**
     * @var array<int, array> Mailer calls
     */
    private array $mailed = [];

    /**
     * @var array<int, array> series() calls: [from, to, fromRaw]
     */
    private array $reads = [];

    /**
     * @var array|null learner compute() answer
     */
    private ?array $computed = null;

    /**
     * @var array<string, string> lastCheckedByKey() answer
     */
    private array $lastChecked = [];

    /**
     * @var int|null newestRawHour() answer
     */
    private ?int $newestRaw = null;

    /**
     * @var array<int, int|null> learner compute() end hours
     */
    private array $computeEnds = [];

    /**
     * @var LockManagerInterface|null
     */
    private ?LockManagerInterface $locks = null;

    protected function setUp(): void
    {
        $this->config = [
            'alertsEnabled' => true,
            'alertsSensitivity' => 1.0,
            'isEnabled' => true,
            'trackCrawlers' => true,
            'trackVisits' => true,
            'crawlerSource' => 'magento',
        ];
        $this->active = true;
        $this->rolled = true;
        $this->open = [];
        $this->writes = [];
        $this->mailed = [];
        $this->reads = [];
        $this->computed = null;
        $this->lastChecked = [];
        $this->newestRaw = null;
        $this->computeEnds = [];
        $this->locks = null;
    }

    public function testRecheckingAResolvedHourDoesNotOpenTheAlertAgain(): void
    {
        // The stopped alert of this key was opened at 14:00 and resolved later; no alert is open now.
        $this->lastChecked = ['bot:gptbot|stopped' => '2026-11-02 17:00:00'];
        $result = $this->detector()->detect(self::AS_OF, 1);
        $this->assertSame(0, $result['opened']);
        $this->assertSame([], $this->writes);
        $this->assertSame([], $this->mailed);

        $this->lastChecked = ['bot:gptbot|stopped' => '2026-11-02 13:00:00'];
        $this->assertSame(1, $this->detector()->detect(self::AS_OF, 1)['opened'], 'a newer hour still opens');
    }

    public function testWritingRunsHoldALockAndABusyRunDoesNothing(): void
    {
        $calls = [];
        $locks = $this->createStub(LockManagerInterface::class);
        $locks->method('lock')->willReturnCallback(function (string $name, int $timeout) use (&$calls): bool {
            $calls[] = ['lock', $name, $timeout];
            return true;
        });
        $locks->method('unlock')->willReturnCallback(function (string $name) use (&$calls): bool {
            $calls[] = ['unlock', $name];
            return true;
        });
        $this->locks = $locks;
        $this->assertSame(1, $this->detector()->detect(self::AS_OF, 1)['opened']);
        $this->assertSame(
            [['lock', AlertDetector::LOCK_NAME, 0], ['unlock', AlertDetector::LOCK_NAME]],
            $calls
        );

        $busy = $this->createStub(LockManagerInterface::class);
        $busy->method('lock')->willReturn(false);
        $this->locks = $busy;
        $this->writes = [];
        $result = $this->detector()->detect(self::AS_OF, 1);
        $this->assertSame('busy', $result['reason']);
        $this->assertSame(0, $result['checked']);
        $this->assertSame([], $this->writes);
    }

    public function testDryRunsNeedNoLock(): void
    {
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects($this->never())->method('lock');
        $this->locks = $locks;
        $this->assertSame(1, $this->detector()->detect(self::AS_OF, 1, true)['opened']);
    }

    public function testSimulatedPreviewWithoutHourChecksTheNewestSimulatedHourOfTheStore(): void
    {
        $this->active = false;
        $this->computed = ['status' => 'active', 'levels' => ['bot:gptbot' => $this->weekLevels(100.0, 10.0)]];
        $this->newestRaw = (int)strtotime('2026-08-26 23:00:00 UTC');

        $result = $this->detector()->detect(null, 1, true, true);

        $this->assertSame('', $result['reason']);
        $this->assertSame($this->newestRaw, $this->reads[0][1], 'not the real clock (2026-11-02 14:00)');
        $this->assertSame([(int)strtotime('2026-08-25 23:00:00 UTC')], $this->computeEnds);

        $this->newestRaw = null;
        $this->assertSame('no_data', $this->detector()->detect(null, 1, true, true)['reason']);
    }

    public function testNothingRunsWhenAlertsAreOff(): void
    {
        $this->config['alertsEnabled'] = false;
        $result = $this->detector()->detect(self::AS_OF, 1);
        $this->assertSame('alerts_disabled', $result['reason']);
        $this->assertSame(0, $result['checked']);
    }

    public function testLearningStoresAreSkipped(): void
    {
        $this->active = false;
        $result = $this->detector()->detect(self::AS_OF, 1);
        $this->assertSame('learning', $result['reason']);
        $this->assertSame([], $this->reads);
    }

    public function testHourNotRolledUpYetIsSkipped(): void
    {
        $this->rolled = false;
        $this->assertSame('not_rolled_up', $this->detector()->detect(self::AS_OF, 1)['reason']);
    }

    public function testTrackingSwitchedOffIsNotMistakenForAStop(): void
    {
        $this->config['isEnabled'] = false;
        $this->assertSame('tracking_off', $this->detector()->detect(self::AS_OF, 1)['reason']);
        $this->assertSame([], $this->writes);
    }

    public function testInvalidHour(): void
    {
        $this->assertSame('invalid_hour', $this->detector()->detect('2026-11-02 14:30', 1)['reason']);
    }

    public function testStoppedCrawlerOpensAnAlertAndEmailsIt(): void
    {
        $result = $this->detector()->detect(self::AS_OF, 1);

        $this->assertSame('', $result['reason']);
        $this->assertSame(2, $result['checked'], 'stopped and spike for bot:gptbot');
        $this->assertSame(1, $result['opened']);
        $this->assertSame('insert', $this->writes[0][0]);
        $fields = $this->writes[0][1];
        $this->assertSame('stopped', $fields['alert_type']);
        $this->assertSame('bot:gptbot', $fields['series']);
        $this->assertSame(self::AS_OF, $fields['first_at']);
        $this->assertSame(100.0, $fields['expected']);
        $this->assertSame(0, $fields['is_simulated']);
        $this->assertSame(41, $result['alerts'][0]['alert_id']);
        $this->assertCount(1, $this->mailed);
        $this->assertSame(41, $this->mailed[0][0]['alert_id']);
        $this->assertSame([[strtotime('2026-11-01 15:00:00 UTC'), strtotime(self::AS_OF . ' UTC'), false]], $this->reads);
    }

    public function testDryRunWritesAndSendsNothing(): void
    {
        $result = $this->detector()->detect(self::AS_OF, 1, true);
        $this->assertSame(1, $result['opened']);
        $this->assertArrayNotHasKey('alert_id', $result['alerts'][0]);
        $this->assertSame([], $this->writes);
        $this->assertSame([], $this->mailed);
    }

    public function testOpenAlertCountsNormalHoursOnlyForTrackedTypes(): void
    {
        $this->config['trackCrawlers'] = false;
        $this->open = ['visits:all|visits_drop' => [
            'alert_id' => 9, 'series' => 'visits:all', 'alert_type' => 'visits_drop', 'normal_streak' => 2,
            'occurrences' => 1, 'last_at' => '2026-11-02 12:00:00', 'details' => ['checked_at' => '2026-11-02 13:00:00'],
        ]];

        $result = $this->detector()->detect(self::AS_OF, 1);

        $this->assertSame(0, $result['checked'], 'crawler types are not checked while crawler tracking is off');
        $this->assertSame(1, $result['resolved'], 'third normal hour of an alert whose series has no level');
        $this->assertSame(['update', 9], [$this->writes[0][0], $this->writes[0][1]]);
        $this->assertSame('resolved', $this->writes[0][2]['status']);
    }

    public function testLogImportStoresAreCheckedOneHourLater(): void
    {
        $this->config['crawlerSource'] = 'log';
        $this->detector()->detect(null, 1, true);
        $this->assertSame(strtotime('2026-11-02 13:00:00 UTC'), $this->reads[0][1], 'clock 15:05 -> 13:00');
    }

    public function testSimulatedDryRunLearnsInMemory(): void
    {
        $this->active = false;
        $this->computed = ['status' => 'active', 'levels' => ['bot:gptbot' => $this->weekLevels(100.0, 10.0)]];

        $result = $this->detector()->detect(self::AS_OF, 1, true, true);

        $this->assertSame('', $result['reason']);
        $this->assertSame(1, $result['opened']);
        $this->assertTrue($this->reads[0][2], 'series computed from raw rows');
        $this->assertSame([], $this->writes);

        $this->computed = ['status' => 'learning', 'levels' => []];
        $this->assertSame('learning', $this->detector()->detect(self::AS_OF, 1, true, true)['reason']);
    }

    public function testBaselineEndIsTheEndOfThePreviousDay(): void
    {
        $this->assertSame(
            strtotime('2026-11-01 23:00:00 UTC'),
            AlertDetector::baselineEnd((int)strtotime(self::AS_OF . ' UTC'))
        );
    }

    /**
     * Level for every weekday / hour
     *
     * @param float $median
     * @param float $spread
     * @return array
     */
    private function weekLevels(float $median, float $spread): array
    {
        $out = [];
        for ($d = 1; $d <= 7; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $out[$d][$h] = ['median' => $median, 'spread' => $spread, 'samples' => 8];
            }
        }
        return $out;
    }

    /**
     * Detector over stubs: bot:gptbot at 100 an hour (normal 100 +/- 10) that sends nothing in the checked hour
     *
     * @return AlertDetector
     */
    private function detector(): AlertDetector
    {
        $config = $this->createStub(Config::class);
        foreach ($this->config as $method => $value) {
            $config->method($method)->willReturnCallback(fn () => $this->config[$method]);
        }
        $source = $this->createStub(HourlySource::class);
        $source->method('isRolledUp')->willReturnCallback(fn (): bool => $this->rolled);
        $source->method('newestRawHour')->willReturnCallback(fn (): ?int => $this->newestRaw);
        $source->method('series')->willReturnCallback(function (int $s, int $from, int $to, bool $sim, bool $raw) {
            $this->reads[] = [$from, $to, $raw];
            $rows = [];
            for ($ts = $from; $ts < $to; $ts += 3600) {
                $rows[gmdate('Y-m-d H:00:00', $ts)] = ['value' => 100, 'num' => 0.0, 'den' => 0.0];
            }
            return ['bot:gptbot' => $rows];
        });
        $baselines = $this->createStub(BaselineProvider::class);
        $baselines->method('isActive')->willReturnCallback(fn (): bool => $this->active);
        $baselines->method('levelsFor')->willReturnCallback(function (int $store, array $hours): array {
            return AlertDetector::levelsForHours(['bot:gptbot' => $this->weekLevels(100.0, 10.0)], $hours);
        });
        $learner = $this->createStub(BaselineLearner::class);
        $learner->method('compute')->willReturnCallback(function (int $store, int $end): array {
            $this->computeEnds[] = $end;
            return $this->computed ?? [];
        });
        $repository = $this->createStub(AlertRepository::class);
        $repository->method('sensitivities')->willReturn([]);
        $repository->method('openByKey')->willReturnCallback(fn (): array => $this->open);
        $repository->method('lastCheckedByKey')->willReturnCallback(fn (): array => $this->lastChecked);
        $repository->method('insert')->willReturnCallback(function (array $fields): int {
            $this->writes[] = ['insert', $fields];
            return 41;
        });
        $repository->method('update')->willReturnCallback(function (int $id, array $fields): void {
            $this->writes[] = ['update', $id, $fields];
        });
        $mailer = $this->createStub(AlertMailer::class);
        $mailer->method('notify')->willReturnCallback(function (array $alerts): int {
            $this->mailed[] = $alerts;
            return count($alerts);
        });
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn((int)strtotime('2026-11-02 15:05:00 UTC'));

        return new AlertDetector(
            $config,
            $source,
            $baselines,
            $learner,
            $repository,
            $mailer,
            $dateTime,
            $this->createStub(LoggerInterface::class),
            $this->locks
        );
    }
}
