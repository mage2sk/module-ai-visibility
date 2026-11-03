<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Api\ProbableAiInterface;
use Panth\AiVisibility\Model\Catalogue\BotCatalogue;
use Panth\AiVisibility\Model\Config;
use Psr\Log\LoggerInterface;

/**
 * Probability that a direct landing is a hidden AI visit.
 *
 * A no-referrer landing on a path that a linked live bot fetched within the learned window L before it gets
 * the learned window precision of the active "hidden" model (the share of in-window landings that are hidden
 * AI visits). Paths the model left out (fetched almost all the time) never get a probability.
 *
 * Tagging is allowed only when the model is sure enough: the LOWER end of the precision's bootstrap range
 * (precision_low) must reach the probable threshold, and the model must have seen at least
 * MIN_WINDOW_LANDINGS sampled landings inside fetch windows. With fewer, a single busy day can push the
 * point precision over 80% on a store without any hidden AI traffic (measured: 3 of 100 small-store runs).
 * Otherwise no landing gets a probability (and no query runs).
 *
 * Cost per landing: the model parameters come from the application cache (CACHE_LIFETIME, cleaned with the
 * CACHE_TAG whenever the model is trained, reset or rolled back - see ModelChangeEffects), then ONE indexed query on
 * panth_aiv_hit (path_hash, created_at). Never throws.
 */
class ProbableAi implements ProbableAiInterface
{
    public const CACHE_PREFIX = 'panth_aiv_hidden_model_';
    public const CACHE_TAG = 'PANTH_AIV_HIDDEN';
    public const CACHE_LIFETIME = 3600;

    /**
     * Fewest sampled in-window landings of the model before any landing can be tagged
     */
    public const MIN_WINDOW_LANDINGS = 30;

    /**
     * Parameters per store view loaded in this process
     *
     * @var array<int, array|null>
     */
    private array $loaded = [];

    /**
     * @param ResourceConnection $resource
     * @param ModelStoreInterface $modelStore
     * @param CacheInterface $cache
     * @param Config $config
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ModelStoreInterface $modelStore,
        private readonly CacheInterface $cache,
        private readonly Config $config,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritdoc
     */
    public function probabilityForLanding(int $storeId, string $path, \DateTimeImmutable $at): ?float
    {
        try {
            $params = $this->params($storeId);
            if (!$this->taggable($params)) {
                return null;
            }
            $hash = HiddenTrafficData::pathHash($path);
            if (isset($params['x'][$hash])) {
                return null;
            }
            $time = $at->getTimestamp();
            $connection = $this->resource->getConnection();
            $select = $connection->select()
                ->from($this->resource->getTableName(HiddenTrafficData::HIT_TABLE), ['found' => 'hit_id'])
                ->where('path_hash = ?', $hash)
                ->where('created_at >= ?', HiddenTrafficData::time($time - $params['w']))
                ->where('created_at <= ?', HiddenTrafficData::time($time))
                ->where('bot_code IN (?)', array_keys(BotCatalogue::LIVE_BOT_SOURCES))
                ->where('store_id = ?', $storeId)
                ->where('is_simulated = ?', 0)
                ->limit(1);
            return $connection->fetchOne($select) ? $params['p'] : null;
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] probable AI check failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Whether a landing of this store view can currently be tagged at all
     *
     * True when the feature is on, the model is active, the lower end of its precision range is at or above
     * the probable threshold and it saw at least MIN_WINDOW_LANDINGS in-window landings; the storefront
     * snippet sends unsampled landings only then.
     *
     * @param int $storeId
     * @return bool
     */
    public function canTag(int $storeId): bool
    {
        try {
            return $this->taggable($this->params($storeId));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Whether parameters allow tagging (see canTag())
     *
     * @param array|null $params
     * @return bool
     */
    private function taggable(?array $params): bool
    {
        return $params !== null
            && $params['n'] >= self::MIN_WINDOW_LANDINGS
            && $params['pl'] * 100 >= $this->config->hiddenProbableThreshold();
    }

    /**
     * Drop the cached parameters (after training, Reset or Rollback): the store view's entry and every entry
     * tagged CACHE_TAG
     *
     * @param int $storeId
     * @return void
     */
    public function forget(int $storeId): void
    {
        unset($this->loaded[$storeId]);
        try {
            $this->cache->remove(self::CACHE_PREFIX . $storeId);
            $this->cache->clean([self::CACHE_TAG]);
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] hidden model cache not cleared: ' . $e->getMessage());
        }
    }

    /**
     * Window, precision (point and lower end), in-window landings and left-out paths of the active real model,
     * or null (feature off / no active model)
     *
     * @param int $storeId
     * @return array{w: int, p: float, pl: float, n: int, x: array<string, bool>}|null
     */
    private function params(int $storeId): ?array
    {
        if (!$this->config->hiddenEnabled()) {
            return null;
        }
        if (array_key_exists($storeId, $this->loaded)) {
            return $this->loaded[$storeId];
        }
        $key = self::CACHE_PREFIX . $storeId;
        $cached = $this->cache->load($key);
        if (is_string($cached) && $cached !== '') {
            $data = json_decode($cached, true);
            if (is_array($data)) {
                return $this->loaded[$storeId] = self::fromCache($data);
            }
        }
        $params = self::fromModel($this->modelStore->active(ModelStoreInterface::MODEL_HIDDEN, $storeId));
        $this->cache->save(
            (string)json_encode($params === null ? ['a' => 0] : ['a' => 1] + $params),
            $key,
            [self::CACHE_TAG],
            self::CACHE_LIFETIME
        );
        return $this->loaded[$storeId] = $params;
    }

    /**
     * Usable parameters of an active model row, or null (a model trained before precision_low and observed
     * were stored gets pl = 0 and n = 0, so it cannot tag until it is trained again)
     *
     * @param array|null $row
     * @return array{w: int, p: float, pl: float, n: int, x: array<string, bool>}|null
     */
    public static function fromModel(?array $row): ?array
    {
        $params = $row['params'] ?? null;
        if (!is_array($params) || !isset($params['window'], $params['precision'])) {
            return null;
        }
        $window = (int)$params['window'];
        $precision = (float)$params['precision'];
        if ($window < LagModel::MIN_WINDOW || $window > LagModel::MAX_WINDOW || $precision <= 0.0) {
            return null;
        }
        $excluded = [];
        foreach ((array)($params['excluded'] ?? []) as $hash) {
            $excluded[(string)$hash] = true;
        }
        return [
            'w' => $window,
            'p' => min(1.0, $precision),
            // An estimate marked not reliable (bursts that coincide with fetches) never tags
            'pl' => ($params['reliable'] ?? true) === false
                ? 0.0
                : max(0.0, min(1.0, $precision, (float)($params['precision_low'] ?? 0.0))),
            'n' => max(0, (int)($params['observed'] ?? 0)),
            'x' => $excluded,
        ];
    }

    /**
     * Parameters from the cache entry, or null when the entry says "no active model" or is invalid
     *
     * @param array $data
     * @return array{w: int, p: float, pl: float, n: int, x: array<string, bool>}|null
     */
    private static function fromCache(array $data): ?array
    {
        if (empty($data['a']) || !isset($data['w'], $data['p'])) {
            return null;
        }
        $excluded = [];
        foreach ((array)($data['x'] ?? []) as $hash => $flag) {
            if ($flag) {
                $excluded[(string)$hash] = true;
            }
        }
        return [
            'w' => (int)$data['w'],
            'p' => (float)$data['p'],
            'pl' => (float)($data['pl'] ?? 0.0),
            'n' => (int)($data['n'] ?? 0),
            'x' => $excluded,
        ];
    }
}
