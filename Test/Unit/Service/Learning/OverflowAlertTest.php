<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Panth\AiVisibility\Service\Learning\AlertRules;
use Panth\AiVisibility\Service\Learning\HourlyRollup;
use PHPUnit\Framework\TestCase;

/**
 * Raw daily cap reached: the hits above it come from panth_aiv_overflow_hourly and are added to the hourly
 * series (HourlyRollup), so the alert rules see the real counts.
 *
 * Scenario: GPTBot normally sends 100 requests an hour (spread 10). The raw cap is reached at 10:00; from then
 * on every hit goes to the overflow counters only.
 */
class OverflowAlertTest extends TestCase
{
    /**
     * Levels for the 24 checked hours
     *
     * @return array
     */
    private static function levels(): array
    {
        return array_fill(0, 24, ['median' => 100.0, 'spread' => 10.0, 'samples' => 8]);
    }

    /**
     * Hourly bot:gptbot rows of a capped day: raw rows until 10:00, then overflow only
     *
     * @param int $overflowPerHour Hits per hour after the cap
     * @param bool $withOverflow Whether the overflow counters are added (false = the 1.2.0 behaviour)
     * @return array<int, array{value: int}>
     */
    private static function hours(int $overflowPerHour, bool $withOverflow): array
    {
        $out = [];
        for ($h = 0; $h < 24; $h++) {
            $raw = ['hour' => sprintf('2026-11-02 %02d:00:00', $h), 'store_id' => 1, 'series' => 'bot:gptbot',
                'value' => $h < 10 ? 100 : 0, 'aux_num' => null, 'aux_den' => null];
            $row = $raw;
            if ($h >= 10 && $withOverflow) {
                $row = HourlyRollup::addOverflow($raw, ['value' => $overflowPerHour, 'aux_den' => null] + $raw);
            }
            $out[] = ['value' => (int)$row['value']];
        }
        return $out;
    }

    public function testCappedDayWithoutOverflowLooksLikeAStoppedCrawler(): void
    {
        // What 1.2.0 did: every hour after the cap reads 0 -> "stopped" for every bot
        $verdict = AlertRules::evaluate('stopped', self::hours(100, false), self::levels());
        $this->assertNotNull($verdict['anomaly']);
    }

    public function testCappedDayWithOverflowRaisesNoStoppedAlert(): void
    {
        foreach ([1, 3, 6, 14] as $hoursAfterCap) {
            $hours = array_slice(self::hours(100, true), 0, 10 + $hoursAfterCap);
            $levels = array_slice(self::levels(), 0, 10 + $hoursAfterCap);
            $verdict = AlertRules::evaluate('stopped', $hours, $levels);
            $this->assertNull($verdict['anomaly'], $hoursAfterCap . ' hour(s) after the cap');
            $this->assertTrue($verdict['normal']);
        }
    }

    public function testSpikeAfterTheCapIsCountedInFull(): void
    {
        $verdict = AlertRules::evaluate('spike', self::hours(400, true), self::levels());
        $this->assertNotNull($verdict['anomaly']);
        // 3 hours x 400 overflow hits, nothing from the raw table
        $this->assertSame(1200.0, $verdict['anomaly']['observed']);
        $this->assertSame(300.0, $verdict['anomaly']['expected']);

        $this->assertNull(AlertRules::evaluate('spike', self::hours(400, false), self::levels())['anomaly']);
    }
}
