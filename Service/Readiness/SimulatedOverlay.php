<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Readiness;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;

/**
 * Simulated-only structured-data overlay for the readiness release gate.
 *
 * Many dev catalogues have no GTIN / MPN attribute, so every product has the same sd_complete value and a
 * planted "complete structured data" effect has nothing to attach to. A simulator run with --plant picks a
 * deterministic ~40% of the eligible products per seed and records them here; the feature extractor reports
 * sd_complete = 1.0 for them ONLY when it is called in simulated mode. Real mode never reads this file and
 * nothing is written to catalogue or module tables.
 *
 * File: var/panth_aiv_sim/sd_overlay_store_<store_id>.json (the simulator's folder, removed by --purge).
 */
class SimulatedOverlay
{
    public const DIRECTORY = 'panth_aiv_sim';
    public const FORMAT_VERSION = 1;

    /**
     * Share of eligible products put into the overlay, in permille
     */
    public const SHARE_PERMILLE = 400;

    /**
     * @var array<int, array<int, true>> store_id => product_id => true (read once per process)
     */
    private array $cache = [];

    /**
     * @param Filesystem $filesystem
     */
    public function __construct(
        private readonly Filesystem $filesystem
    ) {
    }

    /**
     * Deterministic ~40% of the product IDs for a seed, sorted ascending
     *
     * @param int[] $productIds
     * @param int $seed
     * @return int[]
     */
    public static function select(array $productIds, int $seed): array
    {
        $picked = [];
        foreach ($productIds as $id) {
            $id = (int)$id;
            if ($id > 0 && hexdec(substr(sha1($seed . ':' . $id), 0, 7)) % 1000 < self::SHARE_PERMILLE) {
                $picked[$id] = $id;
            }
        }
        sort($picked);
        return array_values($picked);
    }

    /**
     * Record the overlay products of a store (replaces the previous overlay)
     *
     * @param int $storeId
     * @param int $seed
     * @param int[] $productIds
     * @return void
     * @throws \Magento\Framework\Exception\FileSystemException
     */
    public function save(int $storeId, int $seed, array $productIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $productIds)));
        sort($ids);
        $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR)->writeFile(
            self::relativePath($storeId),
            json_encode([
                'format' => self::FORMAT_VERSION,
                'store' => $storeId,
                'seed' => $seed,
                'feature' => 'sd_complete',
                'products' => $ids,
            ], JSON_PRETTY_PRINT) . "\n"
        );
        $this->cache[$storeId] = array_fill_keys($ids, true);
    }

    /**
     * Remove the overlay of a store (a simulator run without --plant)
     *
     * @param int $storeId
     * @return void
     * @throws \Magento\Framework\Exception\FileSystemException
     */
    public function clear(int $storeId): void
    {
        $directory = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
        $relative = self::relativePath($storeId);
        if ($directory->isExist($relative)) {
            $directory->delete($relative);
        }
        $this->cache[$storeId] = [];
    }

    /**
     * Overlay products of a store: product_id => true (empty when there is no valid overlay file)
     *
     * @param int $storeId
     * @return array<int, true>
     */
    public function products(int $storeId): array
    {
        if (isset($this->cache[$storeId])) {
            return $this->cache[$storeId];
        }
        $ids = [];
        try {
            $directory = $this->filesystem->getDirectoryRead(DirectoryList::VAR_DIR);
            $relative = self::relativePath($storeId);
            if ($directory->isExist($relative)) {
                $data = json_decode((string)$directory->readFile($relative), true);
                if (is_array($data) && (int)($data['store'] ?? -1) === $storeId
                    && is_array($data['products'] ?? null)
                ) {
                    foreach ($data['products'] as $id) {
                        if (is_numeric($id) && (int)$id > 0) {
                            $ids[(int)$id] = true;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            $ids = [];
        }
        $this->cache[$storeId] = $ids;
        return $ids;
    }

    /**
     * Path of a store's overlay file relative to var/
     *
     * @param int $storeId
     * @return string
     */
    public static function relativePath(int $storeId): string
    {
        return self::DIRECTORY . '/sd_overlay_store_' . $storeId . '.json';
    }
}
