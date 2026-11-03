<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\HiddenTrafficEstimatorInterface;
use Panth\AiVisibility\Api\LearnerInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Report\DateRange;
use Panth\AiVisibility\Service\Report\ReportRepository;
use Psr\Log\LoggerInterface;

/**
 * Hidden AI traffic of one store view for a date range (real rows only), for the dashboard card, the weekly
 * email and HiddenTrafficEstimator::latest().
 *
 * Confirmed AI visits always come from the visit report for the range itself (also while the model is still
 * learning), so they match the dashboard. The estimate only sums the stored panth_aiv_estimate_daily rows
 * inside the range: a range the model never covered has covered_days 0 ("no estimate for this range")
 * instead of the numbers of another period.
 */
class HiddenTrafficSummary
{
    /**
     * Longest "last N days" period of latest()
     */
    public const MAX_DAYS = 90;

    /**
     * @param HiddenTrafficData $data
     * @param ModelStoreInterface $modelStore
     * @param ReportRepository $reports
     * @param Config $config
     * @param DateTime $dateTime
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly HiddenTrafficData $data,
        private readonly ModelStoreInterface $modelStore,
        private readonly ReportRepository $reports,
        private readonly Config $config,
        private readonly DateTime $dateTime,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Summary of a store view for a date range
     *
     * Status is LearnerInterface::STATUS_ACTIVE or STATUS_LEARNING; "days" = daily "all" rows inside the range
     * (day, confirmed, estimated, est_low, est_high: that day's own range), "sources" = per-source totals of
     * those rows (estimate only, no range), covered_days = days of the range with an estimate, range_days =
     * days in the range.
     *
     * The estimate is the sum of the daily rows. Ranges cannot be added up day by day, so low / high come from
     * the active model's range of exactly the covered days (its sub_ranges parameter); has_range = false (and
     * low = high = estimated) when the covered days were written by another model version, are not
     * consecutive, or the model has no range for them. reliable = false when the active model found that direct
     * landings arrive in bursts together with the AI fetches: the card and the email then show no number at all.
     *
     * @param int $storeId
     * @param DateRange $range
     * @return array{status: string, needed: int, confirmed: int, estimated: float, low: float, high: float,
     *     has_range: bool, reliable: bool, days: array[], sources: array[], from: string, to: string,
     *     range_days: int,
     *     covered_days: int}
     */
    public function forRange(int $storeId, DateRange $range): array
    {
        $result = [
            'status' => LearnerInterface::STATUS_LEARNING,
            'needed' => $this->config->hiddenMinConfirmed(),
            'confirmed' => 0,
            'estimated' => 0.0,
            'low' => 0.0,
            'high' => 0.0,
            'has_range' => false,
            'reliable' => true,
            'days' => [],
            'sources' => [],
            'from' => $range->from(),
            'to' => $range->to(),
            'range_days' => $range->dayCount(),
            'covered_days' => 0,
        ];
        try {
            $result['confirmed'] = max(0, $this->reports->visitTotal($range, $storeId, false));
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] hidden traffic confirmed visits failed: ' . $e->getMessage());
        }
        try {
            $current = $this->modelStore->current(ModelStoreInterface::MODEL_HIDDEN, $storeId);
            if ($current === null || $current['status'] !== LearnerInterface::STATUS_ACTIVE) {
                $result['needed'] = $current !== null ? (int)$current['needed'] : $result['needed'];
                return $result;
            }
            $result['status'] = LearnerInterface::STATUS_ACTIVE;
            $result['needed'] = 0;
            $sources = [];
            $versions = [];
            foreach ($this->data->dailyRows($storeId, $range->from(), $range->to()) as $row) {
                $estimated = (float)$row['estimated'];
                $source = (string)$row['source_code'];
                if ($source === HiddenTrafficEstimatorInterface::SOURCE_ALL) {
                    $result['days'][] = [
                        'day' => (string)$row['day'],
                        'confirmed' => (int)$row['confirmed'],
                        'estimated' => $estimated,
                        'est_low' => (float)$row['est_low'],
                        'est_high' => (float)$row['est_high'],
                    ];
                    $result['estimated'] += $estimated;
                    $versions[(int)($row['model_version'] ?? 0)] = true;
                    continue;
                }
                $sources[$source] ??= ['source_code' => $source, 'confirmed' => 0, 'estimated' => 0.0,
                    'low' => 0.0, 'high' => 0.0];
                $sources[$source]['confirmed'] += (int)$row['confirmed'];
                $sources[$source]['estimated'] += $estimated;
                $sources[$source]['low'] = $sources[$source]['estimated'];
                $sources[$source]['high'] = $sources[$source]['estimated'];
            }
            $result['sources'] = array_values($sources);
            $result['covered_days'] = count(array_unique(array_column($result['days'], 'day')));
            $result['low'] = $result['estimated'];
            $result['high'] = $result['estimated'];
            $span = count($versions) === 1 ? self::rangeOf($current, (int)array_key_first($versions), $result['days']) : null;
            $result['reliable'] = ($current['params']['reliable'] ?? true) !== false;
            if ($span !== null && $result['reliable']) {
                $result['has_range'] = true;
                $result['low'] = min($result['estimated'], $span[0]);
                $result['high'] = max($result['estimated'], $span[1]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] hidden traffic summary failed: ' . $e->getMessage());
        }
        return $result;
    }

    /**
     * The active model's range for exactly the given daily rows, or null
     *
     * Null unless the rows were written by that model version, their days are consecutive and inside the
     * model's period, and the model stored a range for that run of days.
     *
     * @param array $model Active model row (version, params with period_from, days, sub_ranges)
     * @param int $version Model version of the rows
     * @param array[] $days Daily "all" rows, oldest first
     * @return array{0: float, 1: float}|null
     */
    public static function rangeOf(array $model, int $version, array $days): ?array
    {
        $params = is_array($model['params'] ?? null) ? $model['params'] : [];
        $ranges = is_array($params['sub_ranges'] ?? null) ? $params['sub_ranges'] : [];
        if ($days === [] || $ranges === [] || $version <= 0 || $version !== (int)($model['version'] ?? 0)) {
            return null;
        }
        $start = HiddenTrafficData::unix((string)($params['period_from'] ?? '') . ' 00:00:00');
        if ($start <= 0) {
            return null;
        }
        $indexes = [];
        foreach ($days as $row) {
            $indexes[] = intdiv(HiddenTrafficData::unix((string)$row['day'] . ' 00:00:00') - $start, 86400);
        }
        $indexes = array_values(array_unique($indexes));
        sort($indexes);
        $first = $indexes[0];
        $last = $indexes[count($indexes) - 1];
        if ($first < 0 || $last - $first !== count($indexes) - 1) {
            return null;
        }
        $range = $ranges[$first . ':' . $last] ?? null;
        if (!is_array($range) || !isset($range[0], $range[1])) {
            return null;
        }
        return [max(0.0, (float)$range[0]), (float)$range[1]];
    }

    /**
     * Summary of the last N complete UTC days (N clamped to 1-MAX_DAYS)
     *
     * @param int $storeId
     * @param int $days
     * @return array
     */
    public function lastDays(int $storeId, int $days): array
    {
        return $this->forRange($storeId, self::lastDaysRange($days, (int)$this->dateTime->gmtTimestamp()));
    }

    /**
     * The last N complete UTC days before $now (N clamped to 1-MAX_DAYS)
     *
     * @param int $days
     * @param int $now Unix time
     * @return DateRange
     */
    public static function lastDaysRange(int $days, int $now): DateRange
    {
        $days = max(1, min(self::MAX_DAYS, $days));
        $today = intdiv($now, 86400) * 86400;
        return new DateRange(
            gmdate('Y-m-d', $today - $days * 86400),
            gmdate('Y-m-d', $today - 86400),
            DateRange::PERIOD_CUSTOM
        );
    }
}
