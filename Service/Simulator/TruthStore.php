<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Simulator;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;

/**
 * The planted truth of the last simulator run per store, as a JSON file for test harnesses.
 *
 * File: var/panth_aiv_sim/truth_store_<store_id>.json, replaced by every run for that store and removed
 * by --purge. It holds what the learning models should find (true hidden visits per day, the crawler
 * that stopped and when, the products a readiness plant boosted, the planted fix), never real data.
 */
class TruthStore
{
    public const DIRECTORY = 'panth_aiv_sim';
    public const FORMAT_VERSION = 1;

    /**
     * @param Filesystem $filesystem
     */
    public function __construct(
        private readonly Filesystem $filesystem
    ) {
    }

    /**
     * Write the truth of a store's run; returns the absolute file path
     *
     * @param int $storeId
     * @param array<string, mixed> $truth
     * @return string
     * @throws \Magento\Framework\Exception\FileSystemException
     */
    public function save(int $storeId, array $truth): string
    {
        $directory = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
        $relative = self::relativePath($storeId);
        $directory->writeFile(
            $relative,
            json_encode(
                ['format' => self::FORMAT_VERSION] + $truth,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ) . "\n"
        );
        return $directory->getAbsolutePath($relative);
    }

    /**
     * Remove every truth file
     *
     * @return bool Whether there was anything to remove
     * @throws \Magento\Framework\Exception\FileSystemException
     */
    public function clear(): bool
    {
        $directory = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
        if (!$directory->isExist(self::DIRECTORY)) {
            return false;
        }
        $directory->delete(self::DIRECTORY);
        return true;
    }

    /**
     * Remove the truth file of one store
     *
     * @param int $storeId
     * @return bool Whether there was a file to remove
     * @throws \Magento\Framework\Exception\FileSystemException
     */
    public function clearStore(int $storeId): bool
    {
        $directory = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
        $relative = self::relativePath($storeId);
        if (!$directory->isExist($relative)) {
            return false;
        }
        $directory->delete($relative);
        return true;
    }

    /**
     * Path of a store's truth file relative to var/
     *
     * @param int $storeId
     * @return string
     */
    public static function relativePath(int $storeId): string
    {
        return self::DIRECTORY . '/truth_store_' . $storeId . '.json';
    }
}
