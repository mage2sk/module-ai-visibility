<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\AlertDetectorInterface;
use Panth\AiVisibility\Api\AlertRepositoryInterface;
use Panth\AiVisibility\Model\Config;
use Psr\Log\LoggerInterface;

/**
 * Hourly anomaly detection (cron panth_aiv_hourly right after the rollup, or panth:aivisibility:alerts).
 *
 * Per store view: skipped while its baselines model is learning (or was reset), while the checked hour is not
 * rolled up yet, and when tracking is switched off (no data would look like "stopped"). Otherwise every series
 * with a normal level is checked with AlertRules for its alert types, using the last 24 hours up to the checked
 * hour, the series' window profile (recent level and window variance learned with the levels), the sensitivity
 * learned from feedback and the global setting; AlertLifecycle groups the findings into
 * one alert per (store, series, type) and resolves alerts after normal hours. New real alerts may be emailed
 * at once (AlertMailer). Stores whose crawler hits come from the access log import are checked one hour later
 * (the import runs every few minutes, so the last hour can still be incomplete).
 *
 * Simulated dry runs (CLI previews) roll up the simulated raw rows and learn the normal levels in memory, as of
 * the end of the day before the checked hour (like the nightly learning run); nothing is written or sent.
 * Without --at such a preview checks the newest simulated raw hour of each store view, not the real clock.
 *
 * Runs that write (cron, CLI without --dry-run) hold a lock, so two runs at the same time cannot open the same
 * alert twice; a run that finds the lock taken does nothing and says so (reason "busy").
 */
class AlertDetector implements AlertDetectorInterface
{
    public const REASON_DISABLED = 'alerts_disabled';
    public const REASON_INVALID_HOUR = 'invalid_hour';
    public const REASON_NO_DATA = 'no_data';
    public const REASON_LEARNING = 'learning';
    public const REASON_NOT_ROLLED_UP = 'not_rolled_up';
    public const REASON_TRACKING_OFF = 'tracking_off';
    public const REASON_FAILED = 'failed';
    public const REASON_BUSY = 'busy';

    /**
     * Lock held by a writing run
     */
    public const LOCK_NAME = 'panth_aiv_alert_detect';

    /**
     * @param Config $config
     * @param HourlySource $source
     * @param BaselineProvider $baselines
     * @param BaselineLearner $learner
     * @param AlertRepository $repository
     * @param AlertMailer $mailer
     * @param DateTime $dateTime
     * @param LoggerInterface $logger
     * @param LockManagerInterface|null $locks
     */
    public function __construct(
        private readonly Config $config,
        private readonly HourlySource $source,
        private readonly BaselineProvider $baselines,
        private readonly BaselineLearner $learner,
        private readonly AlertRepository $repository,
        private readonly AlertMailer $mailer,
        private readonly DateTime $dateTime,
        private readonly LoggerInterface $logger,
        private readonly ?LockManagerInterface $locks = null
    ) {
    }

    /**
     * @inheritdoc
     */
    public function detect(
        ?string $asOfHour = null,
        ?int $storeId = null,
        bool $dryRun = false,
        bool $simulated = false
    ): array {
        $result = ['opened' => 0, 'updated' => 0, 'resolved' => 0, 'checked' => 0, 'alerts' => [], 'reason' => ''];
        if (!$this->config->alertsEnabled()) {
            $result['reason'] = self::REASON_DISABLED;
            return $result;
        }
        if ($dryRun || $this->locks === null) {
            return $this->run($result, $asOfHour, $storeId, $dryRun, $simulated);
        }
        try {
            $locked = $this->locks->lock(self::LOCK_NAME, 0);
        } catch (\Throwable $e) {
            $this->logger->warning('Panth AI Visibility: alert detection could not take its lock: ' . $e->getMessage());
            $locked = false;
        }
        if (!$locked) {
            $result['reason'] = self::REASON_BUSY;
            return $result;
        }
        try {
            return $this->run($result, $asOfHour, $storeId, $dryRun, $simulated);
        } finally {
            try {
                $this->locks->unlock(self::LOCK_NAME);
            } catch (\Throwable $e) {
                $this->logger->warning('Panth AI Visibility: alert detection lock not released: ' . $e->getMessage());
            }
        }
    }

    /**
     * The detection run itself (see detect())
     *
     * @param array $result Empty run totals
     * @param string|null $asOfHour
     * @param int|null $storeId
     * @param bool $dryRun
     * @param bool $simulated
     * @return array
     */
    private function run(array $result, ?string $asOfHour, ?int $storeId, bool $dryRun, bool $simulated): array
    {
        try {
            $asOfTs = $asOfHour !== null
                ? HourlyRollup::hourTs($asOfHour)
                : HourlyRollup::latestCompleteHour((int)$this->dateTime->gmtTimestamp());
        } catch (\InvalidArgumentException $e) {
            $result['reason'] = self::REASON_INVALID_HOUR;
            return $result;
        }
        $fromRaw = $simulated && $dryRun;
        try {
            $stores = $storeId !== null ? [$storeId] : $this->source->storeIds($simulated, $fromRaw);
        } catch (\Throwable $e) {
            $this->logger->warning('Panth AI Visibility: alert detection could not list store views: '
                . $e->getMessage());
            $result['reason'] = self::REASON_FAILED;
            return $result;
        }
        if ($stores === []) {
            $result['reason'] = self::REASON_NO_DATA;
            return $result;
        }

        $reasons = [];
        $ran = false;
        $opened = [];
        foreach ($stores as $store) {
            try {
                $reason = $this->detectStore(
                    (int)$store,
                    $asOfTs,
                    $asOfHour === null,
                    $dryRun,
                    $simulated,
                    $result,
                    $opened
                );
            } catch (\Throwable $e) {
                $this->logger->warning(sprintf(
                    'Panth AI Visibility: alert detection for store %d failed: %s',
                    (int)$store,
                    $e->getMessage()
                ));
                $reason = self::REASON_FAILED;
            }
            if ($reason === '') {
                $ran = true;
            } else {
                $reasons[$reason] = $reason;
            }
        }
        if (!$ran) {
            $result['reason'] = implode(', ', $reasons);
        }
        if (!$dryRun && !$simulated && $opened !== []) {
            $this->mailer->notify($opened);
        }
        return $result;
    }

    /**
     * Check one store view; returns '' when it was checked, else the reason it was skipped
     *
     * @param int $storeId
     * @param int $asOfTs
     * @param bool $latest Whether the hour is the default "latest complete hour"
     * @param bool $dryRun
     * @param bool $simulated
     * @param array $result Run totals (updated)
     * @param array[] $opened Opened real alert rows (appended)
     * @return string
     */
    private function detectStore(
        int $storeId,
        int $asOfTs,
        bool $latest,
        bool $dryRun,
        bool $simulated,
        array &$result,
        array &$opened
    ): string {
        $fromRaw = $simulated && $dryRun;
        $types = null;
        if (!$simulated) {
            if (!$this->config->isEnabled($storeId)) {
                return self::REASON_TRACKING_OFF;
            }
            $types = $this->trackedTypes();
            if ($types === []) {
                return self::REASON_TRACKING_OFF;
            }
            if ($latest && $this->config->crawlerSource($storeId) === Config::CRAWLER_SOURCE_LOG) {
                $asOfTs -= 3600;
            }
        }

        if ($fromRaw && $latest) {
            // A preview of simulated data checks the newest simulated hour of this store view, not the clock.
            $newest = $this->source->newestRawHour(true, $storeId);
            if ($newest === null) {
                return self::REASON_NO_DATA;
            }
            $asOfTs = $newest;
        }
        $hoursTs = [];
        for ($ts = $asOfTs - (AlertRules::HISTORY_HOURS - 1) * 3600; $ts <= $asOfTs; $ts += 3600) {
            $hoursTs[] = $ts;
        }

        if ($fromRaw) {
            $model = $this->learner->compute($storeId, self::baselineEnd($asOfTs), true, true);
            if ($model['status'] !== BaselineLearner::STATUS_ACTIVE) {
                return self::REASON_LEARNING;
            }
            $levels = self::levelsForHours($model['levels'], $hoursTs);
            $profiles = $model['profiles'] ?? [];
        } else {
            if (!$this->baselines->isActive($storeId, $simulated)) {
                return self::REASON_LEARNING;
            }
            if (!$this->source->isRolledUp($storeId, $asOfTs, $simulated)) {
                return self::REASON_NOT_ROLLED_UP;
            }
            $levels = $this->baselines->levelsFor($storeId, $hoursTs, $simulated);
            $profiles = $this->baselines->profiles($storeId, $simulated);
        }

        $data = $this->source->series($storeId, $hoursTs[0], $asOfTs, $simulated, $fromRaw, array_keys($levels));
        $tuned = $this->repository->sensitivities($storeId, $simulated);
        $open = $this->repository->openByKey($storeId, $simulated);
        $lastChecked = $this->repository->lastCheckedByKey($storeId, $simulated);
        $global = $this->config->alertsSensitivity();
        $hour = gmdate('Y-m-d H:00:00', $asOfTs);
        $empty = ['value' => 0, 'num' => 0.0, 'den' => 0.0];

        ksort($levels);
        foreach ($levels as $series => $byHour) {
            $series = (string)$series;
            $seriesTypes = AlertRules::typesFor($series);
            if ($types !== null) {
                $seriesTypes = array_values(array_intersect($seriesTypes, $types));
            }
            if ($seriesTypes === []) {
                continue;
            }
            $hours = [];
            $hourLevels = [];
            foreach ($hoursTs as $ts) {
                $key = gmdate('Y-m-d H:00:00', $ts);
                $hours[] = $data[$series][$key] ?? $empty;
                $hourLevels[] = $byHour[$key] ?? null;
            }
            foreach ($seriesTypes as $type) {
                $result['checked']++;
                $key = $series . '|' . $type;
                $evaluation = AlertRules::evaluate(
                    $type,
                    $hours,
                    $hourLevels,
                    $tuned[$key] ?? 1.0,
                    $global,
                    $profiles[$series] ?? null
                );
                $identity = [
                    'store_id' => $storeId,
                    'series' => $series,
                    'alert_type' => $type,
                    'is_simulated' => (int)$simulated,
                ];
                $this->apply(
                    $open[$key] ?? null,
                    $evaluation,
                    $hour,
                    $identity,
                    $dryRun,
                    $result,
                    $opened,
                    $lastChecked[$key] ?? null
                );
                unset($open[$key]);
            }
        }
        // Open alerts of series that are no longer checked (no normal level any more) count as normal hours.
        foreach ($open as $row) {
            if ($types !== null && !in_array($row['alert_type'], $types, true)) {
                continue;
            }
            $this->apply(
                $row,
                ['anomaly' => null, 'normal' => true],
                $hour,
                [
                    'store_id' => $storeId,
                    'series' => (string)$row['series'],
                    'alert_type' => (string)$row['alert_type'],
                    'is_simulated' => (int)$simulated,
                ],
                $dryRun,
                $result,
                $opened
            );
        }
        return '';
    }

    /**
     * Apply one evaluation to the store (or only count it on dry runs)
     *
     * @param array|null $open
     * @param array $evaluation
     * @param string $hour
     * @param array $key
     * @param bool $dryRun
     * @param array $result
     * @param array[] $opened
     * @param string|null $lastChecked Last hour checked by the newest alert of the key (any status)
     * @return void
     */
    private function apply(
        ?array $open,
        array $evaluation,
        string $hour,
        array $key,
        bool $dryRun,
        array &$result,
        array &$opened,
        ?string $lastChecked = null
    ): void {
        $change = AlertLifecycle::apply($open, $evaluation, $hour, $key, $lastChecked);
        $fields = $change['fields'];
        switch ($change['action']) {
            case AlertLifecycle::ACTION_OPEN:
                if (!$dryRun) {
                    $fields['alert_id'] = $this->repository->insert($fields);
                    if (!$key['is_simulated']) {
                        $opened[] = $fields;
                    }
                }
                $result['opened']++;
                $result['alerts'][] = $fields;
                break;
            case AlertLifecycle::ACTION_UPDATE:
                if (!$dryRun) {
                    $this->repository->update((int)$open['alert_id'], $fields);
                }
                $result['updated']++;
                $result['alerts'][] = array_merge((array)$open, $fields);
                break;
            case AlertLifecycle::ACTION_RESOLVE:
                if (!$dryRun) {
                    $this->repository->update((int)$open['alert_id'], $fields);
                }
                $result['resolved']++;
                break;
            case AlertLifecycle::ACTION_STREAK:
                if (!$dryRun) {
                    $this->repository->update((int)$open['alert_id'], $fields);
                }
                break;
            default:
                break;
        }
    }

    /**
     * Alert types whose data is still being recorded
     *
     * @return string[]
     */
    private function trackedTypes(): array
    {
        $types = [];
        if ($this->config->trackCrawlers()) {
            array_push(
                $types,
                AlertRepositoryInterface::TYPE_STOPPED,
                AlertRepositoryInterface::TYPE_SPIKE,
                AlertRepositoryInterface::TYPE_ERRORS,
                AlertRepositoryInterface::TYPE_SLOW
            );
        }
        if ($this->config->trackVisits()) {
            $types[] = AlertRepositoryInterface::TYPE_VISITS_DROP;
        }
        return $types;
    }

    /**
     * Last hour learned for a simulated preview: the end of the day before the checked hour
     *
     * @param int $asOfTs
     * @return int
     */
    public static function baselineEnd(int $asOfTs): int
    {
        return intdiv($asOfTs, 86400) * 86400 - 3600;
    }

    /**
     * Levels of the given hours from learned levels (series => weekday => hour => level)
     *
     * @param array $levels
     * @param int[] $hoursTs
     * @return array<string, array<string, array>>
     */
    public static function levelsForHours(array $levels, array $hoursTs): array
    {
        $out = [];
        foreach ($levels as $series => $weekdays) {
            foreach ($hoursTs as $ts) {
                $level = $weekdays[(int)gmdate('N', $ts)][(int)gmdate('G', $ts)] ?? null;
                if ($level !== null) {
                    $out[(string)$series][gmdate('Y-m-d H:00:00', $ts)] = $level;
                }
            }
        }
        return $out;
    }
}
