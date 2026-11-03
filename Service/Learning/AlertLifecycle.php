<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Panth\AiVisibility\Api\AlertRepositoryInterface;

/**
 * Grouping and auto-resolve of alerts: what one checked hour does to the open alert of a (store, series, type).
 *
 * - No open alert + finding: open a new alert (first_at = last_at = the checked hour).
 * - Open (or acknowledged) alert + finding: update it (last_at, occurrences + 1, latest numbers, streak 0).
 * - Open alert + normal hour: normal_streak + 1; at RESOLVE_AFTER consecutive normal hours it is resolved
 *   (resolved_at = end of the checked hour).
 * - Open alert + neither (e.g. a stopped crawler that is still away but quiet at night): streak back to 0.
 * Each alert remembers the last checked hour (details.checked_at); a run for the same or an older hour leaves
 * it alone, so running the detection twice for one hour changes nothing. The same guard applies when the key
 * has no open alert but its newest (resolved) alert already checked that hour: re-checking an old hour never
 * opens a second alert for it.
 */
class AlertLifecycle
{
    public const ACTION_NONE = 'none';
    public const ACTION_OPEN = 'open';
    public const ACTION_UPDATE = 'update';
    public const ACTION_STREAK = 'streak';
    public const ACTION_RESOLVE = 'resolve';

    /**
     * Consecutive normal hours that resolve an alert
     */
    public const RESOLVE_AFTER = 3;

    /**
     * Fields to write for one checked hour
     *
     * @param array|null $open The open or acknowledged alert row of the key (details decoded), or null
     * @param array{anomaly: array|null, normal: bool} $evaluation AlertRules::evaluate() result
     * @param string $hour Checked hour 'Y-m-d H:00:00'
     * @param array{store_id: int, series: string, alert_type: string, is_simulated: int} $key
     * @param string|null $lastChecked Last hour checked by the newest alert of the key (any status), or null
     * @return array{action: string, fields: array}
     */
    public static function apply(
        ?array $open,
        array $evaluation,
        string $hour,
        array $key,
        ?string $lastChecked = null
    ): array {
        $anomaly = $evaluation['anomaly'] ?? null;
        $normal = (bool)($evaluation['normal'] ?? false);
        if ($open === null) {
            if ($anomaly === null || ($lastChecked !== null && $lastChecked !== '' && $lastChecked >= $hour)) {
                return ['action' => self::ACTION_NONE, 'fields' => []];
            }
            return [
                'action' => self::ACTION_OPEN,
                'fields' => [
                    'store_id' => (int)$key['store_id'],
                    'series' => (string)$key['series'],
                    'alert_type' => (string)$key['alert_type'],
                    'status' => AlertRepositoryInterface::STATUS_OPEN,
                    'first_at' => $hour,
                    'last_at' => $hour,
                    'occurrences' => 1,
                    'normal_streak' => 0,
                    'is_simulated' => (int)$key['is_simulated'],
                ] + self::numbers($anomaly, ['checked_at' => $hour]),
            ];
        }

        $details = is_array($open['details'] ?? null) ? $open['details'] : [];
        $checked = (string)($details['checked_at'] ?? $open['last_at'] ?? '');
        if ($checked !== '' && $checked >= $hour) {
            return ['action' => self::ACTION_NONE, 'fields' => []];
        }
        $details['checked_at'] = $hour;
        if ($anomaly !== null) {
            return [
                'action' => self::ACTION_UPDATE,
                'fields' => [
                    'last_at' => $hour,
                    'occurrences' => (int)($open['occurrences'] ?? 1) + 1,
                    'normal_streak' => 0,
                ] + self::numbers($anomaly, $details),
            ];
        }
        if (!$normal) {
            return ['action' => self::ACTION_STREAK, 'fields' => ['normal_streak' => 0, 'details' => $details]];
        }
        $streak = (int)($open['normal_streak'] ?? 0) + 1;
        if ($streak >= self::RESOLVE_AFTER) {
            return [
                'action' => self::ACTION_RESOLVE,
                'fields' => [
                    'status' => AlertRepositoryInterface::STATUS_RESOLVED,
                    'normal_streak' => $streak,
                    'resolved_at' => gmdate('Y-m-d H:i:s', (int)strtotime($hour . ' UTC') + 3600),
                    'details' => $details,
                ],
            ];
        }
        return ['action' => self::ACTION_STREAK, 'fields' => ['normal_streak' => $streak, 'details' => $details]];
    }

    /**
     * Columns of a finding, its details merged into $details
     *
     * @param array $anomaly
     * @param array $details
     * @return array
     */
    private static function numbers(array $anomaly, array $details): array
    {
        return [
            'observed' => $anomaly['observed'] ?? null,
            'expected' => $anomaly['expected'] ?? null,
            'expected_low' => $anomaly['expected_low'] ?? null,
            'expected_high' => $anomaly['expected_high'] ?? null,
            'p_value' => isset($anomaly['p_value']) ? round((float)$anomaly['p_value'], 10) : null,
            'window_hours' => (int)($anomaly['window_hours'] ?? 1),
            'details' => array_merge($details, (array)($anomaly['details'] ?? [])),
        ];
    }
}
