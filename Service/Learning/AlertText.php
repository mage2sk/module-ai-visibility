<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Panth\AiVisibility\Api\AlertRepositoryInterface;
use Panth\AiVisibility\Api\HourlyRollupInterface;
use Panth\AiVisibility\Service\BotNames;

/**
 * Plain-language name of a series and one-line description of an alert (email, CLI, admin).
 *
 * Returns unescaped text; callers escape for their output. Error-share alerts carry their unit in
 * details.unit: AlertRules stores observed / expected in percent (0-100, unit "percent"); "fraction" (0-1)
 * is accepted too. A row without a unit is read as percent, because that is what AlertRules writes. Every
 * place that shows an error share (alert email, Alerts page, dashboard card, weekly email) formats it with
 * percentOf() and percentText(), so the same alert reads the same everywhere.
 */
class AlertText
{
    public const UNIT_PERCENT = 'percent';
    public const UNIT_FRACTION = 'fraction';

    /**
     * @param BotNames $botNames
     */
    public function __construct(
        private readonly BotNames $botNames
    ) {
    }

    /**
     * Display name of a series key
     *
     * @param string $series
     * @return string
     */
    public function seriesLabel(string $series): string
    {
        switch ($series) {
            case HourlyRollupInterface::SERIES_BOTS_ALL:
                return (string)__('All AI crawlers');
            case HourlyRollupInterface::SERIES_VISITS_ALL:
                return (string)__('All AI visits');
            case HourlyRollupInterface::SERIES_4XX:
                return (string)__('AI crawler requests answered with 4xx errors');
            case HourlyRollupInterface::SERIES_5XX:
                return (string)__('AI crawler requests answered with 5xx errors');
            case HourlyRollupInterface::SERIES_MS:
                return (string)__('Response time for AI crawlers');
        }
        if (str_starts_with($series, HourlyRollupInterface::SERIES_BOT_PREFIX)) {
            return $this->botNames->nameFor(substr($series, strlen(HourlyRollupInterface::SERIES_BOT_PREFIX)));
        }
        if (str_starts_with($series, HourlyRollupInterface::SERIES_CATEGORY_PREFIX)) {
            return (string)__(
                'AI crawlers of type "%1"',
                substr($series, strlen(HourlyRollupInterface::SERIES_CATEGORY_PREFIX))
            );
        }
        if (str_starts_with($series, HourlyRollupInterface::SERIES_SOURCE_PREFIX)) {
            return (string)__(
                'AI visits from %1',
                substr($series, strlen(HourlyRollupInterface::SERIES_SOURCE_PREFIX))
            );
        }
        return $series;
    }

    /**
     * One-line description of an alert row
     *
     * @param array $alert Alert row (series, alert_type, observed, expected, window_hours)
     * @return string
     */
    public function describe(array $alert): string
    {
        $label = $this->seriesLabel((string)($alert['series'] ?? ''));
        $observed = self::number($alert['observed'] ?? 0);
        $expected = self::number($alert['expected'] ?? 0);
        $window = max(1, (int)($alert['window_hours'] ?? 1));
        switch ((string)($alert['alert_type'] ?? '')) {
            case AlertRepositoryInterface::TYPE_STOPPED:
                return (string)__(
                    '%1 stopped: no requests in the last %2 hour(s), normally about %3.',
                    $label,
                    $window,
                    $expected
                );
            case AlertRepositoryInterface::TYPE_SPIKE:
                return (string)__(
                    '%1 jumped: %2 requests in the last %3 hours, normally about %4.',
                    $label,
                    $observed,
                    $window,
                    $expected
                );
            case AlertRepositoryInterface::TYPE_ERRORS:
                return (string)__(
                    '%1: %2 of AI crawler requests in the last %3 hours, normally %4.',
                    $label,
                    self::percentText(self::percentOf($alert, $alert['observed'] ?? null)),
                    $window,
                    self::percentText(self::percentOf($alert, $alert['expected'] ?? null))
                );
            case AlertRepositoryInterface::TYPE_SLOW:
                return (string)__(
                    'AI crawler requests were slow: %1 ms on average in the last %2 hours, normally %3 ms.',
                    $observed,
                    $window,
                    $expected
                );
            case AlertRepositoryInterface::TYPE_VISITS_DROP:
                return (string)__(
                    '%1 dropped: %2 in the last %3 hours, normally about %4.',
                    $label,
                    $observed,
                    $window,
                    $expected
                );
        }
        return $label;
    }

    /**
     * A stored error-share value of an alert in percent, following the alert's details.unit; null when missing
     *
     * @param array $alert Alert row (details decoded)
     * @param mixed $value observed, expected, expected_low or expected_high of that row
     * @return float|null
     */
    public static function percentOf(array $alert, $value): ?float
    {
        if (!is_numeric($value) || !is_finite((float)$value)) {
            return null;
        }
        $details = is_array($alert['details'] ?? null) ? $alert['details'] : [];
        $unit = is_string($details['unit'] ?? null) ? $details['unit'] : self::UNIT_PERCENT;
        return $unit === self::UNIT_FRACTION ? (float)$value * 100 : (float)$value;
    }

    /**
     * Percentage with one decimal, e.g. "0.5%"; "-" for null
     *
     * @param float|null $percent Value in percent (0-100)
     * @return string
     */
    public static function percentText(?float $percent): string
    {
        return $percent === null ? '-' : number_format($percent, 1, '.', ',') . '%';
    }

    /**
     * Rounded number for text (no decimals from 10 up, one below)
     *
     * @param mixed $value
     * @return string
     */
    private static function number($value): string
    {
        $value = (float)$value;
        return abs($value) >= 10 ? number_format($value, 0, '.', ',') : number_format($value, 1, '.', ',');
    }
}
