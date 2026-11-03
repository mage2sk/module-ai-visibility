<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Magento\Framework\App\ResourceConnection;
use Panth\AiVisibility\Api\BaselineLearnerInterface;
use Panth\AiVisibility\Api\BaselineProviderInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;

/**
 * Read access to the learned normal levels (panth_aiv_baseline).
 *
 * Levels are only handed out while the baselines model of the store view is active, and only the levels of
 * the active version (model_version), so a Rollback really uses the earlier levels: during learning and after
 * a Reset the built-in default is "no normal level known", so nothing is compared and no alert fires. An
 * active version whose levels are no longer stored counts as not active.
 * For error shares the median is the normal share of bot hits (0..1); for ms:bots it is the normal mean
 * response time in ms (see BaselineMath). The window profiles (trend and window overdispersion per series)
 * are kept in the active version's params.
 */
class BaselineProvider implements BaselineProviderInterface
{
    /**
     * Active version per "store|sim" that has level rows (null = none), cached per process
     *
     * @var array<string, int|null>
     */
    private array $versions = [];

    /**
     * @param ResourceConnection $resource
     * @param ModelStoreInterface $modelStore
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ModelStoreInterface $modelStore
    ) {
    }

    /**
     * @inheritdoc
     */
    public function expected(int $storeId, string $series, string $hourUtc, bool $simulated = false): ?array
    {
        try {
            $ts = HourlyRollup::hourTs($hourUtc);
        } catch (\InvalidArgumentException $e) {
            return null;
        }
        $version = $this->activeVersion($storeId, $simulated);
        if ($version === null) {
            return null;
        }
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from($this->resource->getTableName(BaselineLearnerInterface::TABLE), ['median', 'spread', 'samples'])
                ->where('store_id = ?', $storeId)
                ->where('series = ?', $series)
                ->where('weekday = ?', (int)gmdate('N', $ts))
                ->where('hour = ?', (int)gmdate('G', $ts))
                ->where('is_simulated = ?', (int)$simulated)
                ->where('model_version = ?', $version)
        );
        return is_array($row) && $row !== [] ? self::level($row) : null;
    }

    /**
     * Whether the store view's baselines model is active (normal levels may be used)
     *
     * @param int $storeId
     * @param bool $simulated
     * @return bool
     */
    public function isActive(int $storeId, bool $simulated): bool
    {
        return $this->activeVersion($storeId, $simulated) !== null;
    }

    /**
     * Version of the active baselines model when its levels are stored, else null
     *
     * @param int $storeId
     * @param bool $simulated
     * @return int|null
     */
    public function activeVersion(int $storeId, bool $simulated): ?int
    {
        $key = $storeId . '|' . (int)$simulated;
        if (array_key_exists($key, $this->versions)) {
            return $this->versions[$key];
        }
        $active = $this->modelStore->active(ModelStoreInterface::MODEL_BASELINES, $storeId, $simulated);
        $version = null;
        if ($active !== null) {
            $connection = $this->resource->getConnection();
            $found = $connection->fetchOne(
                $connection->select()
                    ->from($this->resource->getTableName(BaselineLearnerInterface::TABLE), ['samples'])
                    ->where('store_id = ?', $storeId)
                    ->where('is_simulated = ?', (int)$simulated)
                    ->where('model_version = ?', (int)$active['version'])
                    ->limit(1)
            );
            $version = $found !== false && $found !== null ? (int)$active['version'] : null;
        }
        return $this->versions[$key] = $version;
    }

    /**
     * Normal levels of every series for a list of hours: series => 'Y-m-d H:00:00' => level
     *
     * Only the active version's levels; empty when the model is not active.
     *
     * @param int $storeId
     * @param int[] $hourTs Unix times of the hours
     * @param bool $simulated
     * @return array<string, array<string, array{median: float, spread: float, samples: int}>>
     */
    public function levelsFor(int $storeId, array $hourTs, bool $simulated): array
    {
        $version = $hourTs === [] ? null : $this->activeVersion($storeId, $simulated);
        if ($version === null) {
            return [];
        }
        $slots = [];
        foreach ($hourTs as $ts) {
            $slots[(int)gmdate('N', $ts)][(int)gmdate('G', $ts)][] = gmdate('Y-m-d H:00:00', $ts);
        }
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(
                $this->resource->getTableName(BaselineLearnerInterface::TABLE),
                ['series', 'weekday', 'hour', 'median', 'spread', 'samples']
            )
            ->where('store_id = ?', $storeId)
            ->where('weekday IN (?)', array_keys($slots))
            ->where('is_simulated = ?', (int)$simulated)
            ->where('model_version = ?', $version);
        $out = [];
        $statement = $connection->query($select);
        while ($row = $statement->fetch(\PDO::FETCH_ASSOC)) {
            foreach ($slots[(int)$row['weekday']][(int)$row['hour']] ?? [] as $hour) {
                $out[(string)$row['series']][$hour] = self::level($row);
            }
        }
        return $out;
    }

    /**
     * Window profiles of the active version: series => {trend, disp} (BaselineMath::windowProfile())
     *
     * Empty when the model is not active or the version was learned before profiles existed; the rules then
     * use trend 1 and the summed hourly variances.
     *
     * @param int $storeId
     * @param bool $simulated
     * @return array<string, array{trend: float, disp: array<int, float>}>
     */
    public function profiles(int $storeId, bool $simulated): array
    {
        if ($this->activeVersion($storeId, $simulated) === null) {
            return [];
        }
        $active = $this->modelStore->active(ModelStoreInterface::MODEL_BASELINES, $storeId, $simulated);
        $profiles = $active['params']['profiles'] ?? [];
        $out = [];
        foreach (is_array($profiles) ? $profiles : [] as $series => $profile) {
            if (!is_array($profile)) {
                continue;
            }
            $disp = [];
            foreach (is_array($profile['disp'] ?? null) ? $profile['disp'] : [] as $window => $phi) {
                $disp[(int)$window] = (float)$phi;
            }
            $out[(string)$series] = ['trend' => (float)($profile['trend'] ?? 1.0), 'disp' => $disp];
        }
        return $out;
    }

    /**
     * Typed level of a row
     *
     * @param array $row
     * @return array{median: float, spread: float, samples: int}
     */
    private static function level(array $row): array
    {
        return [
            'median' => (float)$row['median'],
            'spread' => (float)$row['spread'],
            'samples' => (int)$row['samples'],
        ];
    }
}
