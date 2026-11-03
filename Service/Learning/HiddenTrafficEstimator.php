<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\HiddenTrafficEstimatorInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Model\Config;
use Psr\Log\LoggerInterface;

/**
 * Hidden (referrer-less) AI traffic estimate, model code "hidden".
 *
 * Trains on the last PERIOD_DAYS complete UTC days (fewer when raw hits, visits or landings are kept for a
 * shorter time): lag model from confirmed visits, excess of sampled direct landings inside live fetch windows,
 * range over days (HiddenTrafficModel). An active model writes one panth_aiv_estimate_daily row per day for
 * "all" and for every source with linked live bots; the rows of the period are replaced. The landing sample
 * rate is not stored per landing: the estimate divides by the CURRENT setting, so changing the rate mid-period
 * skews the next estimate until a full period has passed at the new rate.
 *
 * Estimates are kept apart from confirmed visits: the rows carry the confirmed count only for comparison.
 * latest() summarises the last N complete days through HiddenTrafficSummary: confirmed visits always come
 * from the visit report (also while learning), the estimate only from stored rows inside the range, and a
 * range only when those days lie inside the active model's own period (its sub_ranges parameter).
 */
class HiddenTrafficEstimator implements HiddenTrafficEstimatorInterface
{
    public const PERIOD_DAYS = 14;
    public const MIN_PERIOD_DAYS = 3;

    /**
     * Excluded path hashes kept in the model parameters (ProbableAi never tags those paths)
     */
    public const MAX_EXCLUDED_PARAMS = 500;

    /**
     * Time budget of one store view's fit; when it is used up the fit stops, is logged as skipped and the previous
     * model stays in use
     */
    public const FIT_BUDGET_SECONDS = 240;

    /**
     * @param HiddenTrafficData $data
     * @param HiddenTrafficModel $model
     * @param ModelStoreInterface $modelStore
     * @param ProbableAi $probableAi
     * @param Config $config
     * @param StoreManagerInterface $storeManager
     * @param DateTime $dateTime
     * @param LoggerInterface $logger
     * @param HiddenTrafficSummary $summary
     */
    public function __construct(
        private readonly HiddenTrafficData $data,
        private readonly HiddenTrafficModel $model,
        private readonly ModelStoreInterface $modelStore,
        private readonly ProbableAi $probableAi,
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager,
        private readonly DateTime $dateTime,
        private readonly LoggerInterface $logger,
        private readonly HiddenTrafficSummary $summary
    ) {
    }

    /**
     * @inheritdoc
     */
    public function learn(?int $storeId = null, bool $dryRun = false, bool $simulated = false): array
    {
        $summaries = [];
        foreach ($this->storeIds($storeId) as $id) {
            try {
                $summaries[$id] = $this->learnStore($id, $dryRun, $simulated);
            } catch (\Throwable $e) {
                $this->logger->warning('[Panth_AiVisibility] hidden traffic model failed: ' . $e->getMessage());
                $summaries[$id] = $this->summary(
                    $id,
                    self::STATUS_SKIPPED,
                    (string)__('Could not be trained: %1', $e->getMessage())
                );
            }
        }
        return $summaries;
    }

    /**
     * @inheritdoc
     *
     * The last N complete UTC days; confirmed visits from the visit report, the estimate from stored rows of
     * those days only (see HiddenTrafficSummary).
     */
    public function latest(int $storeId, int $days): array
    {
        return $this->summary->lastDays($storeId, $days);
    }

    /**
     * Train one store view
     *
     * @param int $storeId
     * @param bool $dryRun
     * @param bool $simulated
     * @return array
     */
    private function learnStore(int $storeId, bool $dryRun, bool $simulated): array
    {
        $held = $dryRun ? null : ModelStore::holdEnd(
            $this->modelStore->list(
                ModelStoreInterface::MODEL_HIDDEN,
                $storeId,
                $simulated,
                ModelStoreInterface::KEEP_VERSIONS + 1
            ),
            gmdate('Y-m-d H:i:s')
        );
        if ($held !== null) {
            return $this->summary($storeId, self::STATUS_SKIPPED, (string)__('Kept as set by the reset or rollback until %1 UTC; the nightly run learns again after that.', $held));
        }
        if (!$this->config->hiddenEnabled()) {
            return $this->summary($storeId, self::STATUS_SKIPPED, (string)__('Hidden traffic estimate is turned off.'));
        }
        if (!$this->config->isEnabled($storeId)) {
            return $this->summary(
                $storeId,
                self::STATUS_SKIPPED,
                (string)__('AI Visibility is disabled for this store view.')
            );
        }
        $rate = $this->config->landingSampleRate();
        if ($rate <= 0) {
            return $this->summary(
                $storeId,
                self::STATUS_SKIPPED,
                (string)__('Direct landing sampling is off (sample rate 0%), so hidden visits cannot be estimated.')
            );
        }
        $days = $this->periodDays();
        $to = intdiv((int)$this->dateTime->gmtTimestamp(), 86400) * 86400;
        $from = $to - $days * 86400;

        $live = $this->data->liveFetches($storeId, $simulated, $from - LagModel::MAX_LOOKBACK, $to);
        $visits = $this->data->linkedVisits($storeId, $simulated, $from, $to);
        $landings = $this->data->landings($storeId, $simulated, $from, $to, $live['paths']);
        $cells = $this->data->landingCells($storeId, $simulated, $from, $to);
        $minimum = $this->config->hiddenMinConfirmed();
        $fit = $this->model->fit(
            $visits,
            $live['fetches'],
            $landings,
            $cells,
            $from,
            $days,
            $rate / 100,
            $minimum,
            self::seed($storeId, $from),
            microtime(true) + self::FIT_BUDGET_SECONDS
        );

        if ($fit['status'] !== self::STATUS_ACTIVE) {
            $metrics = ['matched' => $fit['matched'], 'needed' => $fit['needed'], 'window' => $fit['window'],
                'period_from' => gmdate('Y-m-d', $from), 'days' => $days];
            $version = $dryRun ? null : $this->modelStore->save(
                ModelStoreInterface::MODEL_HIDDEN,
                $storeId,
                self::STATUS_LEARNING,
                [],
                $metrics,
                $fit['matched'],
                $fit['needed'],
                $simulated
            );
            if (!$dryRun) {
                $this->probableAi->forget($storeId);
            }
            return $this->summary(
                $storeId,
                self::STATUS_LEARNING,
                (string)__('Learning - needs %1 more AI visits that follow a live fetch', $fit['needed']),
                $version,
                $fit['matched'],
                $fit['needed'],
                $metrics
            );
        }

        $confirmedByDay = $this->data->confirmedByDay($storeId, $simulated, $from, $to);
        $confirmed = 0;
        foreach ($confirmedByDay as $bySource) {
            $confirmed += array_sum($bySource);
        }
        $estimate = $fit['estimate'];
        $details = [
            'period_from' => gmdate('Y-m-d', $from),
            'days' => $days,
            'window_seconds' => $fit['window'],
            'capture' => round($fit['capture'], 4),
            'precision' => round($estimate['precision'], 4),
            'precision_low' => round((float)($estimate['precision_low'] ?? 0.0), 4),
            'local_background' => (bool)($estimate['local'] ?? false),
            'reliable' => (bool)($estimate['reliable'] ?? true),
            'burst_score' => round((float)($estimate['burst_score'] ?? 0.0), 2),
            'trend_score' => round((float)($estimate['trend_score'] ?? 0.0), 2),
            'confirmed' => $confirmed,
            'estimated' => round($estimate['estimated'], 2),
            'low' => round($estimate['low'], 2),
            'high' => round($estimate['high'], 2),
            'level' => ExcessEstimator::LEVEL,
            'share' => self::share($estimate['estimated'], $confirmed),
            'share_low' => self::share($estimate['low'], $confirmed),
            'share_high' => self::share($estimate['high'], $confirmed),
            'observed' => $estimate['observed'],
            'expected' => round($estimate['expected'], 2),
            'paths' => $estimate['paths'],
            'excluded_paths' => count($estimate['excluded']),
            'excluded_share' => round($estimate['excluded_share'], 4),
            'sample_rate' => $rate,
            'sources' => array_map(static fn (float $v): float => round($v, 2), $fit['sources']),
            'days' => [],
        ];
        for ($d = 0; $d < $days; $d++) {
            $day = gmdate('Y-m-d', $from + $d * 86400);
            $details['days'][] = [
                'day' => $day,
                'confirmed' => (int)array_sum($confirmedByDay[$day] ?? []),
                'estimated' => round((float)$estimate['days'][$d], 2),
            ];
        }
        $version = null;
        if (!$dryRun) {
            $params = [
                'window' => $fit['window'],
                'capture' => $fit['capture'],
                'precision' => $estimate['precision'],
                'precision_low' => (float)($estimate['precision_low'] ?? 0.0),
                'observed' => $estimate['observed'],
                'excluded' => array_slice($estimate['excluded'], 0, self::MAX_EXCLUDED_PARAMS),
                'sample_rate' => $rate,
                'period_from' => gmdate('Y-m-d', $from),
                'days' => $days,
                'estimated' => $estimate['estimated'],
                'low' => $estimate['low'],
                'high' => $estimate['high'],
                'level' => ExcessEstimator::LEVEL,
                'sub_ranges' => self::compactRanges($estimate['sub_ranges'] ?? []),
                'reliable' => (bool)($estimate['reliable'] ?? true),
            ];
            $version = $this->modelStore->save(
                ModelStoreInterface::MODEL_HIDDEN,
                $storeId,
                self::STATUS_ACTIVE,
                $params,
                $details,
                $fit['matched'],
                0,
                $simulated
            );
            $this->data->replaceDailyRows(
                $storeId,
                $simulated,
                gmdate('Y-m-d', $from),
                gmdate('Y-m-d', $to),
                self::dailyRows($fit, $confirmedByDay, $from, $days, $version)
            );
            $this->probableAi->forget($storeId);
        }
        if (!$details['reliable']) {
            return $this->summary(
                $storeId,
                self::STATUS_ACTIVE,
                (string)__('Estimate not reliable for this period: direct traffic arrives in bursts that coincide with AI fetches.'),
                $version,
                $fit['matched'],
                0,
                $details
            );
        }
        return $this->summary(
            $storeId,
            self::STATUS_ACTIVE,
            (string)__(
                'About %1 hidden AI visits in %2 days (likely %3-%4), next to %5 confirmed',
                (int)round($estimate['estimated']),
                $days,
                (int)floor($estimate['low']),
                (int)ceil($estimate['high']),
                $confirmed
            ),
            $version,
            $fit['matched'],
            0,
            $details
        );
    }

    /**
     * Daily rows: "all" plus one per source
     *
     * Each source's total is spread over the days like the store total, so the estimates of the period always
     * add up to the period's estimate. The range of an "all" row is that day's own range from the bootstrap
     * (never a share of the period's range); source rows carry no range (est_low = est_high = estimated). The
     * range of a longer run of days is in the model parameters (sub_ranges), because day ranges cannot be added.
     *
     * @param array $fit
     * @param array $confirmedByDay array<string, array<string, int>>
     * @param int $from
     * @param int $days
     * @param int $version
     * @return array[]
     */
    public static function dailyRows(array $fit, array $confirmedByDay, int $from, int $days, int $version): array
    {
        $estimate = $fit['estimate'];
        $total = (float)$estimate['estimated'];
        $ranges = $estimate['sub_ranges'] ?? [];
        $rows = [];
        $totals = [HiddenTrafficEstimatorInterface::SOURCE_ALL => $total] + $fit['sources'];
        for ($d = 0; $d < $days; $d++) {
            $day = gmdate('Y-m-d', $from + $d * 86400);
            $weight = $total > 0.0 ? (float)$estimate['days'][$d] / $total : 1.0 / $days;
            foreach ($totals as $source => $sourceTotal) {
                $part = $total > 0.0 ? (float)$sourceTotal / $total : 0.0;
                $low = null;
                if ($source === HiddenTrafficEstimatorInterface::SOURCE_ALL) {
                    $part = 1.0;
                    $confirmed = array_sum($confirmedByDay[$day] ?? []);
                    $low = $ranges[$d . ':' . $d][0] ?? null;
                    $high = $ranges[$d . ':' . $d][1] ?? null;
                } else {
                    $confirmed = (int)($confirmedByDay[$day][$source] ?? 0);
                }
                $estimated = round($total * $weight * $part, 2);
                $rows[] = [
                    'day' => $day,
                    'source_code' => substr((string)$source, 0, 32),
                    'confirmed' => $confirmed,
                    'estimated' => $estimated,
                    'est_low' => $low === null ? $estimated : min($estimated, round(max(0.0, (float)$low), 2)),
                    'est_high' => $low === null ? $estimated : max($estimated, round((float)$high, 2)),
                    'model_version' => $version,
                ];
            }
        }
        return $rows;
    }

    /**
     * Sub-period ranges for the model parameters: "first:last" day index => [low, high], 2 decimals, low >= 0
     *
     * @param array $ranges array<string, array{0: float, 1: float}>
     * @return array<string, array{0: float, 1: float}>
     */
    public static function compactRanges(array $ranges): array
    {
        $result = [];
        foreach ($ranges as $key => $range) {
            if (!is_array($range) || !isset($range[0], $range[1])) {
                continue;
            }
            $result[(string)$key] = [round(max(0.0, (float)$range[0]), 2), round(max(0.0, (float)$range[1]), 2)];
        }
        return $result;
    }

    /**
     * Hidden share of all AI visits in percent (one decimal)
     *
     * @param float $hidden
     * @param int $confirmed
     * @return float
     */
    public static function share(float $hidden, int $confirmed): float
    {
        $total = $hidden + $confirmed;
        return $total > 0.0 ? round(100 * $hidden / $total, 1) : 0.0;
    }

    /**
     * Deterministic bootstrap seed of a store view and period
     *
     * @param int $storeId
     * @param int $from
     * @return int
     */
    public static function seed(int $storeId, int $from): int
    {
        return (int)hexdec(substr(hash('sha256', 'hidden|' . $storeId . '|' . $from), 0, 7));
    }

    /**
     * Period length: PERIOD_DAYS, shortened to fit the raw retention of hits, visits and landings
     *
     * @return int
     */
    private function periodDays(): int
    {
        $retention = min(
            $this->config->hitRetentionDays(),
            $this->config->rawVisitRetentionDays(),
            $this->config->landingRetentionDays()
        );
        // The oldest complete day must still be complete in the raw tables.
        return max(self::MIN_PERIOD_DAYS, min(self::PERIOD_DAYS, $retention - 1));
    }

    /**
     * Store view IDs to train
     *
     * @param int|null $storeId
     * @return int[]
     */
    private function storeIds(?int $storeId): array
    {
        if ($storeId !== null) {
            return [$storeId];
        }
        $ids = [];
        foreach ($this->storeManager->getStores() as $store) {
            $ids[] = (int)$store->getId();
        }
        sort($ids);
        return $ids;
    }

    /**
     * One run summary (LearnerInterface shape)
     *
     * @param int $storeId
     * @param string $status
     * @param string $message
     * @param int|null $version
     * @param int $dataPoints
     * @param int $needed
     * @param array $details
     * @return array
     */
    private function summary(
        int $storeId,
        string $status,
        string $message,
        ?int $version = null,
        int $dataPoints = 0,
        int $needed = 0,
        array $details = []
    ): array {
        return [
            'store_id' => $storeId,
            'status' => $status,
            'version' => $version,
            'data_points' => $dataPoints,
            'needed' => $needed,
            'message' => $message,
            'details' => $details,
        ];
    }
}
