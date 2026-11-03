<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\BaselineLearnerInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Model\Config;
use Psr\Log\LoggerInterface;

/**
 * Learns normal levels per series, ISO weekday and UTC hour (model "baselines", table panth_aiv_baseline).
 *
 * For each series the same weekday/hour slot is collected over the last learning/baseline_weeks weeks up to
 * the latest complete hour. A count hour without a row is 0, but only from the hour the series first
 * appeared (a bot first seen last week has no zeros before that). Slot level: see BaselineMath (median and
 * spread for counts, pooled share / mean for error shares and response times). A slot with fewer than
 * MIN_SLOT_SAMPLES samples falls back to the same UTC hour over all weekdays. Count spreads are raised to the
 * series-wide burstiness (BaselineMath::dispersionScale()) so rare bursts seen elsewhere in the week count as normal.
 * Each count and error-share series also gets a window profile (BaselineMath::windowProfile(): how much whole
 * windows of 1-24 hours really vary, and the recent level ratio), stored in the model version's params
 * ("profiles") and read by BaselineProvider::profiles() for the alert rules.
 *
 * Status "learning" until the store view has learning/min_weeks of hourly data ("Learning - needs N more days
 * of data"); no baseline rows are written meanwhile and no alerts fire. An active run stores a new model
 * version and writes its levels under that version (model_version) in one transaction; the levels of the
 * versions the model store still keeps stay, so a Rollback brings back the levels of that version too
 * (BaselineProvider reads the active version). While a merchant Reset or Rollback holds
 * (ModelStoreInterface::heldUntil()) the nightly run changes nothing. Simulated dry runs compute everything
 * from the raw rows and write nothing.
 */
class BaselineLearner implements BaselineLearnerInterface
{
    /**
     * Fewer samples in a weekday/hour slot fall back to the hour over all weekdays
     */
    public const MIN_SLOT_SAMPLES = 3;

    /**
     * Rows per multi-row INSERT
     */
    public const INSERT_CHUNK = 500;

    /**
     * @param HourlySource $source
     * @param ModelStoreInterface $modelStore
     * @param Config $config
     * @param ResourceConnection $resource
     * @param DateTime $dateTime
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly HourlySource $source,
        private readonly ModelStoreInterface $modelStore,
        private readonly Config $config,
        private readonly ResourceConnection $resource,
        private readonly DateTime $dateTime,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritdoc
     */
    public function learn(?int $storeId = null, bool $dryRun = false, bool $simulated = false): array
    {
        $fromRaw = $simulated && $dryRun;
        $end = HourlyRollup::latestCompleteHour((int)$this->dateTime->gmtTimestamp());
        $summaries = [];
        try {
            $stores = $storeId !== null ? [$storeId] : $this->source->storeIds($simulated, $fromRaw);
        } catch (\Throwable $e) {
            $this->logger->warning('Panth AI Visibility: baselines could not list store views: ' . $e->getMessage());
            return [];
        }
        foreach ($stores as $store) {
            // A simulated preview learns up to the newest simulated hour of that store view.
            $storeEnd = $fromRaw ? ($this->source->newestRawHour(true, (int)$store) ?? $end) : $end;
            $summaries[$store] = $this->learnStore((int)$store, $storeEnd, $dryRun, $simulated, $fromRaw);
        }
        return $summaries;
    }

    /**
     * Compute the normal levels of one store view as of an hour, without writing
     *
     * @param int $storeId
     * @param int $endTs Last hour included (Unix time)
     * @param bool $simulated
     * @param bool $fromRaw
     * @return array{status: string, days: int, needed: int, levels: array, profiles: array, series: int,
     *     slots: int, fallbacks: int, weeks: int}
     */
    public function compute(int $storeId, int $endTs, bool $simulated, bool $fromRaw): array
    {
        $weeks = $this->config->learningBaselineWeeks();
        $minDays = $this->config->learningMinWeeks() * 7;
        $firstSeen = $this->source->firstSeen($storeId, $simulated, $fromRaw);
        $firstSeen = array_filter($firstSeen, static fn (int $ts): bool => $ts <= $endTs);
        $days = $firstSeen === [] ? 0 : max(0, intdiv($endTs + 3600 - min($firstSeen), 86400));
        $result = [
            'status' => self::STATUS_LEARNING,
            'days' => $days,
            'needed' => max(0, $minDays - $days),
            'levels' => [],
            'profiles' => [],
            'series' => 0,
            'slots' => 0,
            'fallbacks' => 0,
            'weeks' => $weeks,
        ];
        if ($days < $minDays) {
            return $result;
        }
        $startTs = $endTs - $weeks * 7 * 86400 + 3600;
        $series = $this->source->series($storeId, $startTs, $endTs, $simulated, $fromRaw);
        foreach (array_keys($firstSeen) as $key) {
            $series[$key] ??= [];
        }
        $built = self::buildLevels($series, $firstSeen, $startTs, $endTs);
        return array_merge($result, $built, ['status' => self::STATUS_ACTIVE, 'needed' => 0]);
    }

    /**
     * Normal levels of every series (pure function)
     *
     * @param array<string, array<string, array{value: int|float, num?: float, den?: float}>> $series
     * @param array<string, int> $firstSeen series => first hour (Unix time)
     * @param int $startTs First hour of the learning window
     * @param int $endTs Last hour of the learning window
     * @return array{levels: array<string, array<int, array<int, array{median: float, spread: float,
     *     samples: int}>>>, profiles: array<string, array{trend: float, disp: array<int, float>}>,
     *     series: int, slots: int, fallbacks: int}
     */
    public static function buildLevels(array $series, array $firstSeen, int $startTs, int $endTs): array
    {
        $hours = [];
        for ($ts = $startTs; $ts <= $endTs; $ts += 3600) {
            $hours[] = [$ts, gmdate('Y-m-d H:00:00', $ts), (int)gmdate('N', $ts), (int)gmdate('G', $ts)];
        }
        $levels = [];
        $profiles = [];
        $slots = 0;
        $fallbacks = 0;
        ksort($series);
        foreach ($series as $key => $rows) {
            $key = (string)$key;
            $kind = BaselineMath::kind($key);
            $first = $firstSeen[$key] ?? $startTs;
            $bySlot = [];
            $byHour = [];
            // Every hour from the first one: [ts, observed, weekday, hour, index in its slot, index in its hour]
            $sequence = [];
            foreach ($hours as [$ts, $hour, $weekday, $hourOfDay]) {
                if ($ts < $first) {
                    continue;
                }
                $row = $rows[$hour] ?? null;
                if ($kind === BaselineMath::KIND_COUNT) {
                    $sample = $row === null ? 0.0 : (float)$row['value'];
                } else {
                    if ($row === null || (float)($row['den'] ?? 0) <= 0) {
                        $sequence[] = [$ts, 0.0, $weekday, $hourOfDay, null, null];
                        continue;
                    }
                    $num = $kind === BaselineMath::KIND_SHARE ? (float)$row['value'] : (float)($row['num'] ?? 0);
                    $sample = [$num, (float)$row['den']];
                }
                $sequence[] = [
                    $ts,
                    is_array($sample) ? $sample[0] : $sample,
                    $weekday,
                    $hourOfDay,
                    count($bySlot[$weekday][$hourOfDay] ?? []),
                    count($byHour[$hourOfDay] ?? []),
                ];
                $bySlot[$weekday][$hourOfDay][] = $sample;
                $byHour[$hourOfDay][] = $sample;
            }
            $residuals = [];
            $pooled = [];
            for ($weekday = 1; $weekday <= 7; $weekday++) {
                for ($hourOfDay = 0; $hourOfDay < 24; $hourOfDay++) {
                    $samples = $bySlot[$weekday][$hourOfDay] ?? [];
                    if (count($samples) < self::MIN_SLOT_SAMPLES) {
                        $samples = $byHour[$hourOfDay] ?? [];
                        if ($samples === []) {
                            continue;
                        }
                        $pooled[$weekday][$hourOfDay] = true;
                        $fallbacks++;
                    }
                    if ($kind === BaselineMath::KIND_COUNT) {
                        $level = BaselineMath::countLevel($samples);
                        foreach ($bySlot[$weekday][$hourOfDay] ?? [] as $sample) {
                            $residuals[] = [$sample, $level['median']];
                        }
                    } else {
                        $level = BaselineMath::ratioLevel($samples);
                    }
                    $levels[$key][$weekday][$hourOfDay] = $level;
                    $slots++;
                }
            }
            $scale = $kind === BaselineMath::KIND_COUNT ? BaselineMath::dispersionScale($residuals) : 0.0;
            if ($scale > 0.0) {
                foreach ($levels[$key] as $weekday => $hoursOfDay) {
                    foreach ($hoursOfDay as $hourOfDay => $level) {
                        $levels[$key][$weekday][$hourOfDay]['spread'] = max(
                            $level['spread'],
                            $scale * sqrt(max(0.0, $level['median']) + 1.0)
                        );
                    }
                }
            }
            if ($kind !== BaselineMath::KIND_MEAN && $sequence !== []) {
                $profiles[$key] = self::profile($kind, $sequence, $bySlot, $byHour, $pooled);
            }
        }
        return [
            'levels' => $levels,
            'profiles' => $profiles,
            'series' => count($levels),
            'slots' => $slots,
            'fallbacks' => $fallbacks,
        ];
    }

    /**
     * Window profile of a count or share series (BaselineMath::windowProfile())
     *
     * The expectation of each learned hour is its normal level learned without that hour (leave-one-out median
     * for counts; leave-one-out pooled share x that hour's bot hits for error shares), from the same samples
     * the level uses (its weekday/hour slot, or the hour over all weekdays for pooled slots), so the measured
     * spread of window totals is an honest out-of-sample error, including the error of the medians themselves.
     *
     * @param string $kind
     * @param array $sequence
     * @param array $bySlot
     * @param array $byHour
     * @param array $pooled weekday => hour => true for slots that use the hour over all weekdays
     * @return array{trend: float, disp: array<int, float>}
     */
    private static function profile(string $kind, array $sequence, array $bySlot, array $byHour, array $pooled): array
    {
        $count = $kind === BaselineMath::KIND_COUNT;
        $loo = static fn (array $samples): array => $count
            ? BaselineMath::looMedians($samples)
            : array_map(
                static fn (float $share, array $pair): float => $share * $pair[1],
                BaselineMath::looShares($samples),
                $samples
            );
        $slotLoo = [];
        $hourLoo = [];
        $observed = [];
        $expected = [];
        $hoursTs = [];
        foreach ($sequence as [$ts, $value, $weekday, $hourOfDay, $slotIndex, $hourIndex]) {
            $hoursTs[] = $ts;
            $observed[] = $value;
            if ($slotIndex === null) {
                $expected[] = 0.0;
            } elseif (isset($pooled[$weekday][$hourOfDay])) {
                $hourLoo[$hourOfDay] ??= $loo($byHour[$hourOfDay]);
                $expected[] = $hourLoo[$hourOfDay][$hourIndex];
            } else {
                $slotLoo[$weekday][$hourOfDay] ??= $loo($bySlot[$weekday][$hourOfDay]);
                $expected[] = $slotLoo[$weekday][$hourOfDay][$slotIndex];
            }
        }
        return BaselineMath::windowProfile($observed, $expected, $hoursTs, $count);
    }

    /**
     * Learn one store view and return its summary; never throws
     *
     * @param int $storeId
     * @param int $endTs
     * @param bool $dryRun
     * @param bool $simulated
     * @param bool $fromRaw
     * @return array
     */
    private function learnStore(int $storeId, int $endTs, bool $dryRun, bool $simulated, bool $fromRaw): array
    {
        try {
            $held = $dryRun ? null : ModelStore::holdEnd(
                $this->modelStore->list(
                    ModelStoreInterface::MODEL_BASELINES,
                    $storeId,
                    $simulated,
                    ModelStoreInterface::KEEP_VERSIONS + 1
                ),
                gmdate('Y-m-d H:i:s', (int)$this->dateTime->gmtTimestamp())
            );
            if ($held !== null) {
                return [
                    'store_id' => $storeId,
                    'status' => self::STATUS_SKIPPED,
                    'version' => null,
                    'data_points' => 0,
                    'needed' => 0,
                    'message' => (string)__(
                        'Kept as set by the reset or rollback until %1 UTC; the nightly run learns again after that.',
                        $held
                    ),
                    'details' => ['held_until' => $held],
                ];
            }
            $result = $this->compute($storeId, $endTs, $simulated, $fromRaw);
            $metrics = [
                'unit' => 'days',
                'days' => $result['days'],
                'needed_days' => $result['needed'],
                'weeks' => $result['weeks'],
                'series' => $result['series'],
                'slots' => $result['slots'],
                'fallback_slots' => $result['fallbacks'],
                'end_hour' => gmdate('Y-m-d H:00:00', $endTs),
            ];
            $version = null;
            if ($result['status'] === self::STATUS_ACTIVE) {
                $message = (string)__(
                    'Normal levels learned for %1 series from %2 days of data.',
                    $result['series'],
                    min($result['days'], $result['weeks'] * 7)
                );
                if (!$dryRun) {
                    $version = $this->modelStore->save(
                        ModelStoreInterface::MODEL_BASELINES,
                        $storeId,
                        ModelStoreInterface::STATUS_ACTIVE,
                        [
                            'weeks' => $result['weeks'],
                            'end_hour' => $metrics['end_hour'],
                            'slots' => $result['slots'],
                            'profiles' => $result['profiles'],
                        ],
                        $metrics,
                        $result['days'],
                        0,
                        $simulated
                    );
                    $this->writeLevels($storeId, $simulated, $result['levels'], $version);
                }
            } else {
                $message = (int)$result['needed'] === 1
                    ? (string)__('Learning - needs 1 more day of data')
                    : (string)__('Learning - needs %1 more days of data', $result['needed']);
                if (!$dryRun) {
                    $version = $this->modelStore->save(
                        ModelStoreInterface::MODEL_BASELINES,
                        $storeId,
                        ModelStoreInterface::STATUS_LEARNING,
                        [],
                        $metrics,
                        $result['days'],
                        $result['needed'],
                        $simulated
                    );
                }
            }
            return [
                'store_id' => $storeId,
                'status' => $result['status'],
                'version' => $version,
                'data_points' => $result['days'],
                'needed' => $result['needed'],
                'message' => $message,
                'details' => $metrics,
            ];
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'Panth AI Visibility: baselines for store %d failed: %s',
                $storeId,
                $e->getMessage()
            ));
            return [
                'store_id' => $storeId,
                'status' => self::STATUS_SKIPPED,
                'version' => null,
                'data_points' => 0,
                'needed' => 0,
                'message' => (string)__('Normal levels could not be learned: %1', $e->getMessage()),
                'details' => [],
            ];
        }
    }

    /**
     * Write the levels of a new version; drop the levels of versions the model store no longer keeps
     *
     * @param int $storeId
     * @param bool $simulated
     * @param array $levels series => weekday => hour => level
     * @param int $version
     * @return void
     */
    private function writeLevels(int $storeId, bool $simulated, array $levels, int $version): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $rows = [];
        foreach ($levels as $series => $weekdays) {
            foreach ($weekdays as $weekday => $hours) {
                foreach ($hours as $hour => $level) {
                    $rows[] = [
                        'store_id' => $storeId,
                        'series' => (string)$series,
                        'weekday' => (int)$weekday,
                        'hour' => (int)$hour,
                        'median' => round((float)$level['median'], 4),
                        'spread' => round((float)$level['spread'], 4),
                        'samples' => min(65535, (int)$level['samples']),
                        'model_version' => $version,
                        'is_simulated' => (int)$simulated,
                    ];
                }
            }
        }
        $kept = [$version => $version];
        foreach ($this->modelStore->list(
            ModelStoreInterface::MODEL_BASELINES,
            $storeId,
            $simulated,
            ModelStoreInterface::KEEP_VERSIONS + 1
        ) as $model) {
            $kept[(int)$model['version']] = (int)$model['version'];
        }
        $slice = ['store_id = ?' => $storeId, 'is_simulated = ?' => (int)$simulated];
        $connection->beginTransaction();
        try {
            $connection->delete($table, $slice + ['model_version = ?' => $version]);
            foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
                $connection->insertMultiple($table, $chunk);
            }
            $connection->delete($table, $slice + ['model_version NOT IN (?)' => array_values($kept)]);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }
}
