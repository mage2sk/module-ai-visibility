<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Panth\AiVisibility\Service\Learning\AlertRules;
use Panth\AiVisibility\Service\Learning\CountTail;
use PHPUnit\Framework\TestCase;

/**
 * Alert rules against hand-computed thresholds and tail probabilities.
 */
class AlertRulesTest extends TestCase
{
    public function testTypesPerSeries(): void
    {
        $this->assertSame(['stopped', 'spike'], AlertRules::typesFor('bot:gptbot'));
        $this->assertSame(['stopped', 'spike'], AlertRules::typesFor('cat:training'));
        $this->assertSame(['stopped', 'spike'], AlertRules::typesFor('bots:all'));
        $this->assertSame(['errors'], AlertRules::typesFor('e4xx:bots'));
        $this->assertSame(['errors'], AlertRules::typesFor('e5xx:bots'));
        $this->assertSame(['slow'], AlertRules::typesFor('ms:bots'));
        $this->assertSame(['visits_drop'], AlertRules::typesFor('src:chatgpt'));
        $this->assertSame(['visits_drop'], AlertRules::typesFor('visits:all'));
        $this->assertSame([], AlertRules::typesFor('other'));
    }

    /**
     * @dataProvider alphaCases
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('alphaCases')]
    public function testAlphaUsesBothSensitivitiesWithinBounds(float $series, float $global, float $expected): void
    {
        $this->assertEqualsWithDelta($expected, AlertRules::alpha($series, $global), 1e-15);
    }

    public static function alphaCases(): array
    {
        return [
            'default' => [1.0, 1.0, 0.0005],
            'not useful once' => [0.7, 1.0, 0.00035],
            'useful once, global 2' => [1.25, 2.0, 0.00125],
            'clamped low' => [0.1, 0.2, 0.000125],
            'clamped high' => [9.0, 3.0, 0.002],
        ];
    }

    public function testStoppedOneHourWindow(): void
    {
        // median 10, spread 3 -> variance max(10, 9) = 10 = mean -> Poisson; P(0) = e^-10 = 4.5e-5 < 0.0005
        $result = AlertRules::evaluate('stopped', $this->counts([12, 9, 0]), $this->levels(3, 10, 3));

        $this->assertFalse($result['normal']);
        $anomaly = $result['anomaly'];
        $this->assertSame(1, $anomaly['window_hours']);
        $this->assertSame(0.0, $anomaly['observed']);
        $this->assertSame(10.0, $anomaly['expected']);
        $this->assertEqualsWithDelta(exp(-10), $anomaly['p_value'], 1e-15);
        $this->assertEqualsWithDelta(10 - 2 * sqrt(10), $anomaly['expected_low'], 1e-4);
        $this->assertEqualsWithDelta(10 + 2 * sqrt(10), $anomaly['expected_high'], 1e-4);
    }

    public function testStoppedNeedsTwoHoursAtSixPerHour(): void
    {
        // 1 hour: e^-6 = 0.0025 (too likely); 2 hours: e^-12 = 6.1e-6
        $one = AlertRules::evaluate('stopped', $this->counts([6, 7, 0]), $this->levels(3, 6, 2));
        $this->assertNull($one['anomaly']);
        $two = AlertRules::evaluate('stopped', $this->counts([6, 0, 0]), $this->levels(3, 6, 2));
        $this->assertSame(2, $two['anomaly']['window_hours']);
        $this->assertEqualsWithDelta(exp(-12), $two['anomaly']['p_value'], 1e-18);
    }

    public function testStoppedNegativeBinomialAndSensitivity(): void
    {
        // median 10, spread 10 -> variance 100 per hour. P(0) = p^r with p = 0.1:
        // 1 h r = 100/90 -> 0.077; 2 h r = 400/180 -> 0.0060; 3 h r = 900/270 -> 10^-3.333 = 4.64e-4 < 5e-4
        $hours = $this->counts([0, 0, 0]);
        $levels = $this->levels(3, 10, 10);
        $result = AlertRules::evaluate('stopped', $hours, $levels);
        $this->assertSame(3, $result['anomaly']['window_hours']);
        $this->assertEqualsWithDelta(10 ** (-10 / 3), $result['anomaly']['p_value'], 1e-12);
        $this->assertSame(0.0, $result['anomaly']['expected_low'], '30 - 2 sqrt(300) is below 0');
        $this->assertEqualsWithDelta(30 + 2 * sqrt(300), $result['anomaly']['expected_high'], 1e-4);

        // "Not useful" lowered the sensitivity: alpha 0.00035 < 4.64e-4 -> no alert
        $this->assertNull(AlertRules::evaluate('stopped', $hours, $levels, 0.7)['anomaly']);
        // Global sensitivity 0.5 -> alpha 0.00025 -> no alert either
        $this->assertNull(AlertRules::evaluate('stopped', $hours, $levels, 1.0, 0.5)['anomaly']);
    }

    public function testStoppedNeedsAnExpectedOfFive(): void
    {
        $result = AlertRules::evaluate('stopped', $this->counts([0, 0, 0]), $this->levels(3, 1, 1));
        $this->assertNull($result['anomaly']);
        $this->assertFalse($result['normal'], 'still away, so an open alert stays open');
    }

    public function testStoppedIsBackWhenTheLatestHourHasHitsOrTheNormalLevelFell(): void
    {
        $back = AlertRules::evaluate('stopped', $this->counts([0, 0, 4]), $this->levels(3, 10, 3));
        $this->assertNull($back['anomaly']);
        $this->assertTrue($back['normal']);

        $learned = AlertRules::evaluate('stopped', $this->counts([0, 0, 0]), $this->levels(3, 0.2, 0.5));
        $this->assertTrue($learned['normal'], 'a normal level below 1 per 3 hours means the baseline moved on');
    }

    public function testLevelsWithTooFewSamplesAreNotUsed(): void
    {
        $levels = $this->levels(3, 10, 3);
        $levels[2]['samples'] = 2;
        $this->assertNull(AlertRules::evaluate('stopped', $this->counts([9, 9, 0]), $levels)['anomaly']);
        $levels[2] = null;
        $this->assertNull(AlertRules::evaluate('stopped', $this->counts([9, 9, 0]), $levels)['anomaly']);
    }

    public function testSpike(): void
    {
        $levels = $this->levels(3, 10, sqrt(10));
        // expected 30, variance 30: 70 >= 60, >= 20 and > 30 + 3 sqrt(30) = 46.4; Poisson tail tiny
        $result = AlertRules::evaluate('spike', $this->counts([20, 20, 30]), $levels);
        $this->assertSame(3, $result['anomaly']['window_hours']);
        $this->assertSame(70.0, $result['anomaly']['observed']);
        $this->assertSame(30.0, $result['anomaly']['expected']);
        $this->assertEqualsWithDelta(CountTail::poissonSf(70, 30.0), $result['anomaly']['p_value'], 1e-20);
        $this->assertFalse($result['normal']);

        // 55 < 2 x 30
        $this->assertNull(AlertRules::evaluate('spike', $this->counts([20, 20, 15]), $levels)['anomaly']);
        // 19 < 20 even though 2 x expected
        $small = AlertRules::evaluate('spike', $this->counts([5, 7, 7]), $this->levels(3, 1, 1));
        $this->assertNull($small['anomaly']);
        $this->assertTrue($small['normal']);
    }

    public function testBurstySlotDoesNotSpikeOnAUsualBurst(): void
    {
        // median 0, spread 100 per hour: normal range up to 3 x sqrt(3 x 100^2) = 519.6
        $levels = $this->levels(3, 0, 100);
        $this->assertNull(AlertRules::evaluate('spike', $this->counts([0, 300, 0]), $levels)['anomaly']);
    }

    public function testErrors(): void
    {
        $levels = $this->levels(3, 0.02, 0.01);
        // 30 / 300 = 10 % < 2 % + 10 points
        $this->assertNull(AlertRules::evaluate('errors', $this->ratio([10, 10, 10], [100, 100, 100]), $levels)['anomaly']);
        // 45 / 300 = 15 %: binomial P(X >= 45 | 300, 0.02)
        $result = AlertRules::evaluate('errors', $this->ratio([15, 15, 15], [100, 100, 100]), $levels);
        $anomaly = $result['anomaly'];
        $this->assertSame(15.0, $anomaly['observed']);
        $this->assertSame(2.0, $anomaly['expected']);
        $this->assertEqualsWithDelta(CountTail::binomialSf(45, 300, 0.02), $anomaly['p_value'], 1e-20);
        $this->assertSame(['unit' => 'percent', 'errors' => 45, 'hits' => 300], $anomaly['details']);
        // fewer than 30 bot hits
        $this->assertNull(AlertRules::evaluate('errors', $this->ratio([5, 5, 5], [9, 9, 9]), $levels)['anomaly']);
    }

    /**
     * @dataProvider slowThresholds
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('slowThresholds')]
    public function testSlowThreshold(float $normal, float $sensitivity, float $expected): void
    {
        $this->assertEqualsWithDelta($expected, AlertRules::slowThreshold($normal, $sensitivity), 1e-9);
    }

    public static function slowThresholds(): array
    {
        return [
            '400 ms: normal + 500 wins' => [400.0, 1.0, 900.0],
            '2000 ms: double wins' => [2000.0, 1.0, 4000.0],
            'not useful halves alerts' => [400.0, 0.5, 1800.0],
            'useful never below the floor' => [400.0, 2.0, 650.0],
        ];
    }

    public function testSlow(): void
    {
        $levels = $this->levels(3, 400, 50);
        // mean 1000 ms > 900
        $result = AlertRules::evaluate('slow', $this->ratio([10, 10, 10], [10, 10, 10], 10000), $levels);
        $this->assertSame(1000.0, $result['anomaly']['observed']);
        $this->assertSame(400.0, $result['anomaly']['expected']);
        $this->assertSame(900.0, $result['anomaly']['expected_high']);
        $this->assertNull($result['anomaly']['p_value']);
        // mean 850 ms
        $this->assertNull(AlertRules::evaluate('slow', $this->ratio([10, 10, 10], [10, 10, 10], 8500), $levels)['anomaly']);
        // 1000 ms but sensitivity 0.5 -> threshold 1800
        $this->assertNull(
            AlertRules::evaluate('slow', $this->ratio([10, 10, 10], [10, 10, 10], 10000), $levels, 0.5)['anomaly']
        );
        // too few timed hits
        $this->assertNull(AlertRules::evaluate('slow', $this->ratio([5, 5, 5], [5, 5, 5], 10000), $levels)['anomaly']);
    }

    public function testVisitsDrop(): void
    {
        // 24 hours at median 2 (variance 2): expected 48; 20 visits -> Poisson P(X <= 20 | 48)
        $levels = $this->levels(24, 2, sqrt(2));
        $hours = $this->counts(array_merge(array_fill(0, 20, 1), array_fill(0, 4, 0)));
        $result = AlertRules::evaluate('visits_drop', $hours, $levels);
        $this->assertSame(24, $result['anomaly']['window_hours']);
        $this->assertSame(20.0, $result['anomaly']['observed']);
        $this->assertSame(48.0, $result['anomaly']['expected']);
        $this->assertEqualsWithDelta(CountTail::poissonCdf(20, 48.0), $result['anomaly']['p_value'], 1e-18);
        $this->assertLessThan(0.0005, $result['anomaly']['p_value']);

        // 35 visits: P(X <= 35 | 48) is about 0.03
        $this->assertNull(AlertRules::evaluate('visits_drop', $this->counts(array_fill(0, 24, 35 / 24)), $levels)['anomaly']);
        // expected 7.2 < 10
        $this->assertNull(
            AlertRules::evaluate('visits_drop', $this->counts(array_fill(0, 24, 0)), $this->levels(24, 0.3, 0.6))['anomaly']
        );
    }

    public function testWindowProfileWidensAndShiftsCountWindows(): void
    {
        // per hour: mean 1.5 x 10, variance 1.5 x 10 + 1.5^2 x (4^2 - 10) = 28.5; window: max(3 x 28.5, 45 + 0.1 x 45^2)
        $levels = $this->levels(3, 10.0, 4.0);
        $this->assertSame([30.0, 48.0], AlertRules::countWindow($levels, 3));
        $this->assertEqualsWithDelta([45.0, 247.5], AlertRules::countWindow($levels, 3, [
            'trend' => 1.5,
            'disp' => [3 => 0.1],
        ]), 1e-9);
        $this->assertEqualsWithDelta([45.0, 85.5], AlertRules::countWindow($levels, 3, ['trend' => 1.5]), 1e-9);
        $this->assertSame(2.0, AlertRules::trend(['trend' => 5.0]));
        $this->assertSame(1.0, AlertRules::trend(['trend' => 0.0]));
        $this->assertSame(1.0, AlertRules::trend([]));
        $this->assertSame(0.0, AlertRules::phi(['disp' => [3 => 0.1]], 24));
    }

    public function testVisitsDropUsesTheLearnedDayVariance(): void
    {
        // 528 vs 720 expected: far outside Poisson, but days with a 20 % spread (phi 0.04) see that every week
        $levels = $this->levels(24, 30.0, sqrt(30.0));
        $hours = $this->counts(array_fill(0, 24, 22));
        $profile = ['trend' => 1.0, 'disp' => [24 => 0.04]];
        $this->assertNotNull(AlertRules::evaluate('visits_drop', $hours, $levels)['anomaly']);
        $this->assertNull(AlertRules::evaluate('visits_drop', $hours, $levels, 1.0, 1.0, $profile)['anomaly']);

        // 288 (40 %) is still a drop; variance 720 + 0.04 x 720^2 = 21456
        $low = $this->counts(array_fill(0, 24, 12));
        $finding = AlertRules::evaluate('visits_drop', $low, $levels, 1.0, 1.0, $profile)['anomaly'];
        $this->assertNotNull($finding);
        $this->assertSame(round(720 + 2 * sqrt(21456), 4), $finding['expected_high']);
        $this->assertLessThan(AlertRules::BASE_ALPHA, $finding['p_value']);
    }

    public function testSpikeIsMeasuredAgainstTheRecentLevel(): void
    {
        // 70 in three hours is a spike against 30, not against a level that doubled in the last days (60)
        $levels = $this->levels(3, 10.0, sqrt(10.0));
        $hours = $this->counts([23, 23, 24]);
        $this->assertNotNull(AlertRules::evaluate('spike', $hours, $levels)['anomaly']);
        $this->assertNull(AlertRules::evaluate('spike', $hours, $levels, 1.0, 1.0, ['trend' => 2.0])['anomaly']);
    }

    public function testErrorsAllowForAShareThatMovesFromDayToDay(): void
    {
        // 15 of 90 hits against a normal 5 %: binomial p ~ 1e-5; with phi 0.5 the variance is
        // 90 x 0.05 x 0.95 + 0.5 x 4.5^2 = 14.4 and 15 errors are no longer unusual
        $hours = $this->ratio([5, 5, 5], [30, 30, 30]);
        $levels = $this->levels(3, 0.05, 0.01);
        $this->assertNotNull(AlertRules::evaluate('errors', $hours, $levels)['anomaly']);
        $this->assertNull(
            AlertRules::evaluate('errors', $hours, $levels, 1.0, 1.0, ['disp' => [3 => 0.5]])['anomaly']
        );
    }

    public function testUnknownTypeIsNormal(): void
    {
        $this->assertSame(['anomaly' => null, 'normal' => true], AlertRules::evaluate('x', [], []));
    }

    /**
     * Hours with counts
     *
     * @param array $values
     * @return array
     */
    private function counts(array $values): array
    {
        return array_map(static fn ($v): array => ['value' => $v, 'num' => 0.0, 'den' => 0.0], $values);
    }

    /**
     * Hours with value / den (and num = $numEach for response times)
     *
     * @param array $values
     * @param array $dens
     * @param float $numEach
     * @return array
     */
    private function ratio(array $values, array $dens, float $numEach = 0.0): array
    {
        $out = [];
        foreach ($values as $i => $value) {
            $out[] = ['value' => $value, 'num' => $numEach, 'den' => (float)$dens[$i]];
        }
        return $out;
    }

    /**
     * $n identical levels
     *
     * @param int $n
     * @param float $median
     * @param float $spread
     * @return array
     */
    private function levels(int $n, float $median, float $spread): array
    {
        return array_fill(0, $n, ['median' => $median, 'spread' => $spread, 'samples' => 8]);
    }
}
