<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\AutoAction;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\AutoActionInterface;
use Panth\AiVisibility\Api\RecommendationRepositoryInterface;
use Panth\AiVisibility\Service\Recommendation\Rule\NeverCrawledProducts;
use Psr\Log\LoggerInterface;

/**
 * Auto-action for "never crawled products": queues the product URLs in Panth IndexNow.
 *
 * Panth_IndexNow is optional, so none of its classes is referenced: the action writes the queue rows
 * exactly like its Queue::add() does (store_id, url_hash = sha1(url), url, action "update", attempts 0)
 * and its own cron submits them. This module never sends a request. Available only when the module is
 * enabled, its queue table exists and the store view has IndexNow switched on with a valid API key.
 *
 * Product URL = store base URL (link type, secure when the storefront is) + the product's url_rewrite
 * request path (direct, non-redirect rewrite; the one without category metadata first, then the
 * shortest). Products without such a rewrite are skipped. At most $limit URLs per run.
 * The payload keeps only the queue rows this action created (IDs + URL hashes); URLs that were already
 * queued belong to IndexNow and are never touched. undo() deletes our rows that are still queued; rows
 * that are gone were already submitted (IndexNow deletes rows once sent) and cannot be recalled. URLs that
 * were already queued by IndexNow itself are reported separately and never counted as submitted by us.
 */
class IndexNowAction implements AutoActionInterface
{
    public const MODULE = 'Panth_IndexNow';
    public const QUEUE_TABLE = 'panth_index_now_queue';
    public const XML_PATH_ENABLED = 'panth_index_now/indexnow/enabled';
    public const XML_PATH_API_KEY = 'panth_index_now/indexnow/api_key';
    public const API_KEY_PATTERN = '/^[a-zA-Z0-9-]{8,128}$/';
    public const QUEUE_ACTION_UPDATE = 'update';
    public const URL_REWRITE_TABLE = 'url_rewrite';

    /**
     * @param ModuleManager $moduleManager
     * @param ResourceConnection $resource
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ModuleManager $moduleManager,
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritdoc
     */
    public function ruleCode(): string
    {
        return NeverCrawledProducts::CODE;
    }

    /**
     * @inheritdoc
     */
    public function label(): string
    {
        return (string)__('Products no AI bot has fetched: submit their URLs through Panth IndexNow');
    }

    /**
     * @inheritdoc
     */
    public function isAvailable(int $storeId): bool
    {
        if ($storeId <= 0) {
            return false;
        }
        try {
            if (!$this->moduleManager->isEnabled(self::MODULE)
                || !$this->connection()->isTableExists($this->resource->getTableName(self::QUEUE_TABLE))
                || !$this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED, ScopeInterface::SCOPE_STORE, $storeId)
            ) {
                return false;
            }
            $key = trim(
                (string)$this->scopeConfig->getValue(self::XML_PATH_API_KEY, ScopeInterface::SCOPE_STORE, $storeId)
            );
            return (bool)preg_match(self::API_KEY_PATTERN, $key);
        } catch (\Throwable $e) {
            $this->logger->warning('Panth AI Visibility: IndexNow availability check failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * @inheritdoc
     */
    public function execute(array $recommendation, int $limit, bool $dryRun): array
    {
        $storeId = (int)($recommendation['store_id'] ?? 0);
        $payload = [
            'items' => 0,
            'subjects' => [],
            'store_id' => $storeId,
            'queued' => 0,
            'already_queued' => 0,
            'queue' => [],
        ];
        $ids = $this->productIds($recommendation);
        if ($storeId <= 0 || $limit <= 0 || $ids === []) {
            return $payload;
        }
        $urls = array_slice($this->productUrls($storeId, $ids), 0, $limit, true);
        if ($urls === []) {
            return $payload;
        }
        $hashes = [];
        foreach ($urls as $id => $url) {
            $hashes[$id] = sha1($url);
        }
        $connection = $this->connection();
        $table = $this->resource->getTableName(self::QUEUE_TABLE);
        $existing = $connection->fetchPairs(
            $connection->select()
                ->from($table, ['url_hash', 'queue_id'])
                ->where('store_id = ?', $storeId)
                ->where('url_hash IN (?)', array_values($hashes))
        );
        $rows = [];
        $newHashes = [];
        foreach ($urls as $id => $url) {
            if (!isset($existing[$hashes[$id]])) {
                $rows[] = [$storeId, $hashes[$id], $url, self::QUEUE_ACTION_UPDATE, 0];
                $newHashes[] = $hashes[$id];
            }
        }
        $payload['items'] = count($urls);
        $payload['subjects'] = array_map('strval', array_keys($urls));
        $payload['queued'] = count($rows);
        $payload['already_queued'] = count($urls) - count($rows);
        if ($dryRun || $rows === []) {
            return $payload;
        }
        // Same row as the IndexNow queue's own add(); a URL queued meanwhile is left alone.
        $connection->insertArray(
            $table,
            ['store_id', 'url_hash', 'url', 'action', 'attempts'],
            $rows,
            AdapterInterface::INSERT_IGNORE
        );
        $ours = $connection->fetchPairs(
            $connection->select()
                ->from($table, ['queue_id', 'url_hash'])
                ->where('store_id = ?', $storeId)
                ->where('url_hash IN (?)', $newHashes)
        );
        foreach ($ours as $queueId => $hash) {
            $payload['queue'][] = ['id' => (int)$queueId, 'hash' => (string)$hash];
        }
        return $payload;
    }

    /**
     * @inheritdoc
     */
    public function undo(array $payload): array
    {
        $items = max(0, (int)($payload['items'] ?? 0));
        $storeId = (int)($payload['store_id'] ?? 0);
        $recorded = [];
        foreach ((array)($payload['queue'] ?? []) as $row) {
            if (is_array($row) && (int)($row['id'] ?? 0) > 0 && is_string($row['hash'] ?? null)) {
                $recorded[(int)$row['id']] = $row['hash'];
            }
        }
        $table = $this->resource->getTableName(self::QUEUE_TABLE);
        $connection = $this->connection();
        $undone = 0;
        if ($recorded !== [] && $storeId > 0 && $connection->isTableExists($table)) {
            $still = $connection->fetchPairs(
                $connection->select()
                    ->from($table, ['queue_id', 'url_hash'])
                    ->where('store_id = ?', $storeId)
                    ->where('queue_id IN (?)', array_keys($recorded))
            );
            $delete = [];
            foreach ($still as $queueId => $hash) {
                // Same ID and same URL: still our row, not yet sent.
                if (($recorded[(int)$queueId] ?? null) === (string)$hash) {
                    $delete[] = (int)$queueId;
                }
            }
            if ($delete !== []) {
                $undone = (int)$connection->delete(
                    $table,
                    ['queue_id IN (?)' => $delete, 'store_id = ?' => $storeId]
                );
            }
        }
        // URLs that were already in IndexNow's queue were never ours: neither recalled nor "submitted by us".
        $alreadyQueued = min($items, max(0, (int)($payload['already_queued'] ?? 0)));
        $kept = max(0, $items - $alreadyQueued - $undone);
        $parts = [];
        if ($undone > 0) {
            $parts[] = __('%1 URL(s) were taken out of the IndexNow queue before they were sent.', $undone);
        }
        if ($kept > 0) {
            $parts[] = __(
                '%1 URL(s) were already submitted through IndexNow; submitted pings cannot be recalled.',
                $kept
            );
        }
        if ($alreadyQueued > 0) {
            $parts[] = __(
                '%1 URL(s) were already queued by IndexNow itself before this action and were left alone.',
                $alreadyQueued
            );
        }
        if ($parts === []) {
            $parts[] = __('Nothing to recall.');
        }
        return [
            'undone' => $undone,
            'kept' => $kept,
            'already_queued' => $alreadyQueued,
            'message' => implode(' ', array_map('strval', $parts)),
        ];
    }

    /**
     * Product IDs of the recommendation (evidence subjects), in order, unique
     *
     * @param array $recommendation
     * @return int[]
     */
    private function productIds(array $recommendation): array
    {
        $evidence = $recommendation['evidence'] ?? [];
        $list = is_array($evidence) ? ($evidence[RecommendationRepositoryInterface::EVIDENCE_SUBJECTS] ?? []) : [];
        $ids = [];
        foreach (is_array($list) ? $list : [] as $item) {
            $item = is_scalar($item) ? (string)$item : '';
            if (str_starts_with($item, 'product:')) {
                $item = substr($item, 8);
            }
            if ($item !== '' && ctype_digit($item) && (int)$item > 0) {
                $ids[(int)$item] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * Storefront URLs of products: product ID => URL, in the order of $ids
     *
     * @param int $storeId
     * @param int[] $ids
     * @return array<int, string>
     */
    private function productUrls(int $storeId, array $ids): array
    {
        $store = $this->storeManager->getStore($storeId);
        if (!$store instanceof Store) {
            return [];
        }
        $base = rtrim((string)$store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $store->isFrontUrlSecure()), '/') . '/';
        $connection = $this->connection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from(
                    $this->resource->getTableName(self::URL_REWRITE_TABLE),
                    ['entity_id', 'request_path', 'metadata']
                )
                ->where('entity_type = ?', 'product')
                ->where('store_id = ?', $storeId)
                ->where('redirect_type = ?', 0)
                ->where('entity_id IN (?)', $ids)
        );
        $best = [];
        foreach ($rows as $row) {
            $id = (int)$row['entity_id'];
            $path = ltrim((string)$row['request_path'], '/');
            if ($path === '') {
                continue;
            }
            $rank = [empty($row['metadata']) ? 0 : 1, strlen($path), $path];
            if (!isset($best[$id]) || $rank < $best[$id]['rank']) {
                $best[$id] = ['rank' => $rank, 'path' => $path];
            }
        }
        $urls = [];
        foreach ($ids as $id) {
            if (isset($best[$id])) {
                $urls[$id] = $base . $best[$id]['path'];
            }
        }
        return $urls;
    }

    /**
     * Default connection
     *
     * @return AdapterInterface
     */
    private function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }
}
