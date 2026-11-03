<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\DeepTest;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Service\Learning\AlertLifecycle;
use Panth\AiVisibility\Service\Learning\AlertMailer;
use Panth\AiVisibility\Service\Learning\AlertRepository;
use Panth\AiVisibility\Service\Learning\AlertRules;
use Panth\AiVisibility\Service\Learning\CountTail;
use PHPUnit\Framework\TestCase;

/**
 * Deep test F1 (alerts and baselines, 1.2): tails against independent references, sensitivity bounds,
 * grouping / resolve, feedback changes after clamping and the email throttle look-back.
 */
class V12F1Test extends TestCase
{
    /**
     * Reference tails computed independently (direct pmf summation in log space, Python) for
     * findings the detector produced on simulated store data
     *
     * @return array<string, array{0: string, 1: int, 2: float, 3: float, 4: float}>
     */
    public static function tailProvider(): array
    {
        return [
            'visits_drop 24h' => ['lower', 19, 49.0, 78.424571608463, 4.1713012939e-05],
            'visits_drop flat' => ['lower', 9, 36.0, 100.61901182775, 2.7450458636e-04],
            'stopped 1h' => ['lower', 0, 10.5, 18.909350165324, 4.4715443797e-04],
            'spike category' => ['upper', 152, 74.0, 110.40136817082, 2.9675037279e-10],
            'spike all bots' => ['upper', 317, 153.0, 319.66356211935, 4.0176791319e-14],
            'poisson upper' => ['upper', 30, 15.0, 15.0, 4.1844966833e-04],
            'poisson lower' => ['lower', 3, 15.0, 15.0, 2.1137850347e-04],
            'large negative binomial' => ['upper', 260000, 200000.0, 9.0e8, 3.0195891373e-02],
            'errors binomial' => ['binom', 23, 152.0, 0.015572715572716, 3.9080176523e-16],
            'errors binomial 2' => ['binom', 23, 174.0, 0.023598879273742, 3.4747040407e-11],
        ];
    }

    /**
     * @dataProvider tailProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('tailProvider')]
    public function testTailsMatchIndependentReference(string $kind, int $k, float $a, float $b, float $expected): void
    {
        if ($kind === 'lower') {
            $p = CountTail::lowerTail($k, $a, $b);
        } elseif ($kind === 'upper') {
            $p = CountTail::upperTail($k, $a, $b);
        } else {
            $p = CountTail::binomialSf($k, (int)$a, $b);
        }
        $this->assertEqualsWithDelta($expected, $p, $expected * 1e-8);
    }

    public function testGlobalMultiplierAndSeriesSensitivityMoveTheThreshold(): void
    {
        $levels = [
            ['median' => 12, 'spread' => 4.6233956291247, 'samples' => 4],
            ['median' => 9, 'spread' => 4.0549862129529, 'samples' => 4],
            ['median' => 10.5, 'spread' => 4.3484882620658, 'samples' => 4],
        ];
        $hours = [['value' => 11], ['value' => 9], ['value' => 0]];
        // p = 4.47e-4: alert at 1.0 x 1.0, none at 0.5 global, global above 2 is clamped to 2
        $this->assertNotNull(AlertRules::evaluate('stopped', $hours, $levels, 1.0, 1.0)['anomaly']);
        $this->assertNull(AlertRules::evaluate('stopped', $hours, $levels, 1.0, 0.5)['anomaly']);
        $this->assertNull(AlertRules::evaluate('stopped', $hours, $levels, 0.7, 1.0)['anomaly']);
        $this->assertEqualsWithDelta(0.001, AlertRules::alpha(1.0, 5.0), 1e-12);
        $this->assertEqualsWithDelta(0.000125, AlertRules::alpha(0.1, 0.1), 1e-12);
    }

    public function testManyFeedbackClicksStayInBounds(): void
    {
        $s = 1.0;
        for ($i = 0; $i < 20; $i++) {
            $s = AlertRepository::tuneSensitivity($s, AlertRepository::FEEDBACK_NOT_USEFUL);
        }
        $this->assertSame(0.5, $s);
        for ($i = 0; $i < 20; $i++) {
            $s = AlertRepository::tuneSensitivity($s, AlertRepository::FEEDBACK_USEFUL);
        }
        $this->assertSame(2.0, $s);
        $this->assertSame(0.7, AlertRepository::tuneSensitivity(1.0, -1));
        $this->assertSame(1.25, AlertRepository::tuneSensitivity(1.0, 1));
    }

    /**
     * Changing an answer must give the sensitivity the corrected answer would have given (fails today:
     * the clamped factor is divided out, 1.9 -> Useful -> changed to Not useful ends at 1.12, not 1.33)
     */
    public function testChangedAnswerAfterClampGivesCorrectedSensitivity(): void
    {
        $useful = AlertRepository::tuneSensitivity(1.9, AlertRepository::FEEDBACK_USEFUL);
        $changed = AlertRepository::tuneSensitivity($useful, AlertRepository::FEEDBACK_NOT_USEFUL, 1, 1.9);
        $this->assertEqualsWithDelta(1.33, $changed, 0.001);
        $notUseful = AlertRepository::tuneSensitivity(0.6, AlertRepository::FEEDBACK_NOT_USEFUL);
        $back = AlertRepository::tuneSensitivity($notUseful, AlertRepository::FEEDBACK_USEFUL, -1, 0.6);
        $this->assertEqualsWithDelta(0.75, $back, 0.001);
    }

    public function testResolveAfterThreeNormalHoursAndIdempotentReruns(): void
    {
        $key = ['store_id' => 2, 'series' => 'bot:x', 'alert_type' => 'spike', 'is_simulated' => 1];
        $finding = ['anomaly' => ['observed' => 90, 'expected' => 20, 'window_hours' => 3], 'normal' => false];
        $normal = ['anomaly' => null, 'normal' => true];
        $open = AlertLifecycle::apply(null, $finding, '2026-08-26 23:00:00', $key);
        $this->assertSame(AlertLifecycle::ACTION_OPEN, $open['action']);
        $row = $open['fields'];
        foreach (['2026-08-27 00:00:00', '2026-08-27 01:00:00'] as $hour) {
            $step = AlertLifecycle::apply($row, $normal, $hour, $key);
            $this->assertSame(AlertLifecycle::ACTION_STREAK, $step['action']);
            $row = array_merge($row, $step['fields']);
        }
        $this->assertSame(AlertLifecycle::ACTION_NONE, AlertLifecycle::apply($row, $normal, '2026-08-27 01:00:00', $key)['action']);
        $last = AlertLifecycle::apply($row, $normal, '2026-08-27 02:00:00', $key);
        $this->assertSame(AlertLifecycle::ACTION_RESOLVE, $last['action']);
        $this->assertSame('2026-08-27 03:00:00', $last['fields']['resolved_at']);
    }

    public function testThrottleWindowBoundary(): void
    {
        $now = 1_800_000_000;
        $this->assertTrue(AlertMailer::isThrottled($now - 24 * 3600 + 1, $now, 24));
        $this->assertFalse(AlertMailer::isThrottled($now - 24 * 3600, $now, 24));
        $this->assertFalse(AlertMailer::isThrottled(null, $now, 24));
    }

    /**
     * Throttle must see the last email of a key even after five later (throttled) alerts of that key
     * (fails today: lastEmailedAt() only reads the 5 newest rows, so a flapping series is emailed again
     * inside the throttle window)
     */
    public function testLastEmailedAtSeesEmailBehindFiveThrottledAlerts(): void
    {
        $emailedAt = '2026-11-01 13:06:54';
        // newest first: the new alert, four throttled alerts, then the emailed one
        $details = ['{}', '{}', '{}', '{}', '{}', '{"emailed_at":"' . $emailedAt . '"}'];
        $limit = PHP_INT_MAX;
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'order'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $select->method('limit')->willReturnCallback(function ($n) use (&$limit, $select) {
            $limit = (int)$n;
            return $select;
        });
        $adapter = $this->createStub(AdapterInterface::class);
        $adapter->method('select')->willReturn($select);
        $adapter->method('fetchCol')->willReturnCallback(function () use (&$limit, $details) {
            return array_slice($details, 0, $limit);
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnArgument(0);
        $repository = new AlertRepository($resource, new Json(), $this->createStub(DateTime::class));
        $this->assertSame(
            (int)strtotime($emailedAt . ' UTC'),
            $repository->lastEmailedAt(2, 'bot:x', 'spike')
        );
    }
}
