<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Panth\AiVisibility\Service\Learning\AlertLifecycle;
use PHPUnit\Framework\TestCase;

class AlertLifecycleTest extends TestCase
{
    private const KEY = ['store_id' => 1, 'series' => 'bot:gptbot', 'alert_type' => 'stopped', 'is_simulated' => 0];

    private const FINDING = [
        'observed' => 0.0,
        'expected' => 212.5,
        'expected_low' => 180.0,
        'expected_high' => 245.0,
        'p_value' => 0.000123456789,
        'window_hours' => 1,
        'details' => ['unit' => 'count'],
    ];

    public function testNothingHappensWithoutFindingOrOpenAlert(): void
    {
        $this->assertSame(
            ['action' => 'none', 'fields' => []],
            AlertLifecycle::apply(null, ['anomaly' => null, 'normal' => true], '2026-11-02 14:00:00', self::KEY)
        );
    }

    public function testFindingOpensAnAlert(): void
    {
        $change = AlertLifecycle::apply(null, $this->finding(), '2026-11-02 14:00:00', self::KEY);

        $this->assertSame('open', $change['action']);
        $fields = $change['fields'];
        $this->assertSame('open', $fields['status']);
        $this->assertSame('2026-11-02 14:00:00', $fields['first_at']);
        $this->assertSame('2026-11-02 14:00:00', $fields['last_at']);
        $this->assertSame(1, $fields['occurrences']);
        $this->assertSame(0, $fields['normal_streak']);
        $this->assertSame(212.5, $fields['expected']);
        $this->assertSame(0.0001234568, $fields['p_value'], 'rounded to the 10 decimals of the column');
        $this->assertSame(['checked_at' => '2026-11-02 14:00:00', 'unit' => 'count'], $fields['details']);
        $this->assertSame('bot:gptbot', $fields['series']);
        $this->assertSame(0, $fields['is_simulated']);
    }

    public function testRepeatedFindingUpdatesTheOpenAlert(): void
    {
        $open = $this->open(['occurrences' => 2, 'normal_streak' => 1]);
        $change = AlertLifecycle::apply($open, $this->finding(), '2026-11-02 15:00:00', self::KEY);

        $this->assertSame('update', $change['action']);
        $this->assertSame('2026-11-02 15:00:00', $change['fields']['last_at']);
        $this->assertSame(3, $change['fields']['occurrences']);
        $this->assertSame(0, $change['fields']['normal_streak']);
        $this->assertSame('2026-11-02 15:00:00', $change['fields']['details']['checked_at']);
        $this->assertArrayNotHasKey('status', $change['fields'], 'an acknowledged alert stays acknowledged');
    }

    public function testSameOrOlderHourChangesNothing(): void
    {
        $open = $this->open([]);
        foreach (['2026-11-02 14:00:00', '2026-11-02 13:00:00'] as $hour) {
            $this->assertSame('none', AlertLifecycle::apply($open, $this->finding(), $hour, self::KEY)['action']);
            $this->assertSame(
                'none',
                AlertLifecycle::apply($open, ['anomaly' => null, 'normal' => true], $hour, self::KEY)['action']
            );
        }
    }

    public function testThreeNormalHoursResolve(): void
    {
        $normal = ['anomaly' => null, 'normal' => true];
        $open = $this->open([]);
        $hours = ['2026-11-02 15:00:00', '2026-11-02 16:00:00', '2026-11-02 17:00:00'];
        $actions = [];
        foreach ($hours as $hour) {
            $change = AlertLifecycle::apply($open, $normal, $hour, self::KEY);
            $actions[] = $change['action'];
            $open = array_merge($open, $change['fields']);
        }

        $this->assertSame(['streak', 'streak', 'resolve'], $actions);
        $this->assertSame('resolved', $open['status']);
        $this->assertSame(3, $open['normal_streak']);
        $this->assertSame('2026-11-02 18:00:00', $open['resolved_at'], 'end of the third normal hour');
    }

    public function testNotNormalHourResetsTheStreak(): void
    {
        $change = AlertLifecycle::apply(
            $this->open(['normal_streak' => 2]),
            ['anomaly' => null, 'normal' => false],
            '2026-11-02 15:00:00',
            self::KEY
        );

        $this->assertSame('streak', $change['action']);
        $this->assertSame(0, $change['fields']['normal_streak']);
        $this->assertSame('2026-11-02 15:00:00', $change['fields']['details']['checked_at']);
    }

    public function testRowWithoutCheckedHourFallsBackToLastAt(): void
    {
        $open = $this->open([]);
        $open['details'] = [];
        $this->assertSame(
            'none',
            AlertLifecycle::apply($open, $this->finding(), '2026-11-02 14:00:00', self::KEY)['action']
        );
        $this->assertSame(
            'update',
            AlertLifecycle::apply($open, $this->finding(), '2026-11-02 15:00:00', self::KEY)['action']
        );
    }

    /**
     * Evaluation with the standard finding
     *
     * @return array
     */
    private function finding(): array
    {
        return ['anomaly' => self::FINDING, 'normal' => false];
    }

    /**
     * Open alert row checked at 14:00
     *
     * @param array $overrides
     * @return array
     */
    private function open(array $overrides): array
    {
        return array_merge([
            'alert_id' => 7,
            'status' => 'acknowledged',
            'first_at' => '2026-11-02 14:00:00',
            'last_at' => '2026-11-02 14:00:00',
            'occurrences' => 1,
            'normal_streak' => 0,
            'details' => ['checked_at' => '2026-11-02 14:00:00'],
        ], $overrides);
    }

    public function testNoNewAlertForAnHourTheNewestResolvedAlertAlreadyChecked(): void
    {
        $key = ['store_id' => 1, 'series' => 'bot:x', 'alert_type' => 'spike', 'is_simulated' => 0];
        $finding = ['anomaly' => ['observed' => 90, 'expected' => 20, 'window_hours' => 3], 'normal' => false];
        $this->assertSame(
            AlertLifecycle::ACTION_NONE,
            AlertLifecycle::apply(null, $finding, '2026-08-27 01:00:00', $key, '2026-08-27 02:00:00')['action']
        );
        $this->assertSame(
            AlertLifecycle::ACTION_NONE,
            AlertLifecycle::apply(null, $finding, '2026-08-27 02:00:00', $key, '2026-08-27 02:00:00')['action']
        );
        $this->assertSame(
            AlertLifecycle::ACTION_OPEN,
            AlertLifecycle::apply(null, $finding, '2026-08-27 03:00:00', $key, '2026-08-27 02:00:00')['action']
        );
    }
}
