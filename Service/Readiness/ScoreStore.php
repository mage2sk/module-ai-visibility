<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Readiness;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Serialize\Serializer\Json;
use Panth\AiVisibility\Api\ReadinessModelInterface;

/**
 * Stored readiness scores (panth_aiv_product_score): rewritten per store view and slice by each learn run,
 * read lowest first by the admin page and CSV export (real rows only).
 */
class ScoreStore
{
    public const INSERT_CHUNK = 500;
    public const MAX_LIMIT = 1000;
    private const MISSING_LENGTH = 255;

    /**
     * @param ResourceConnection $resource
     * @param Json $json
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Json $json
    ) {
    }

    /**
     * Replace the scores of a store view slice: upsert the given rows, then delete rows of products that
     * were not scored in this run
     *
     * @param int $storeId
     * @param bool $simulated
     * @param array<int, array{score: int, missing: string[], features: array}> $rows product_id => score row
     * @param int $modelVersion 0 = built-in weights
     * @param string $computedAt 'Y-m-d H:i:s' UTC
     * @return int Rows written
     */
    public function replace(int $storeId, bool $simulated, array $rows, int $modelVersion, string $computedAt): int
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(ReadinessModelInterface::TABLE);
        $written = 0;
        foreach (array_chunk($rows, self::INSERT_CHUNK, true) as $chunk) {
            $data = [];
            foreach ($chunk as $productId => $row) {
                $data[] = [
                    'store_id' => $storeId,
                    'product_id' => (int)$productId,
                    'score' => max(0, min(100, (int)$row['score'])),
                    'features' => $this->json->serialize(self::roundValues((array)($row['features'] ?? []))),
                    'missing' => self::missingList((array)($row['missing'] ?? [])),
                    'model_version' => max(0, $modelVersion),
                    'computed_at' => $computedAt,
                    'is_simulated' => $simulated ? 1 : 0,
                ];
            }
            if ($data !== []) {
                $written += count($data);
                $connection->insertOnDuplicate(
                    $table,
                    $data,
                    ['score', 'features', 'missing', 'model_version', 'computed_at']
                );
            }
        }
        $connection->delete($table, [
            'store_id = ?' => $storeId,
            'is_simulated = ?' => $simulated ? 1 : 0,
            'computed_at < ?' => $computedAt,
        ]);
        return $written;
    }

    /**
     * Lowest stored real scores of a store view, lowest first (ties: product ID)
     *
     * @param int $storeId
     * @param int $limit 1-1000
     * @param int $offset
     * @return array<int, array{product_id: int, score: int, missing: string[], features: array, computed_at: string}>
     */
    public function lowest(int $storeId, int $limit, int $offset = 0): array
    {
        $connection = $this->resource->getConnection();
        $sql = 'SELECT s.product_id, s.score, s.missing, s.features, s.computed_at FROM '
            . $connection->quoteIdentifier($this->resource->getTableName(ReadinessModelInterface::TABLE)) . ' AS s'
            . ' WHERE s.store_id = ? AND s.is_simulated = 0 ORDER BY s.score ASC, s.product_id ASC'
            . ' LIMIT ' . max(1, min(self::MAX_LIMIT, $limit)) . ' OFFSET ' . max(0, $offset);
        $result = [];
        foreach ($connection->fetchAll($sql, [$storeId]) as $row) {
            $features = [];
            try {
                $decoded = $this->json->unserialize((string)($row['features'] ?? ''));
                $features = is_array($decoded) ? $decoded : [];
            } catch (\InvalidArgumentException $e) {
                $features = [];
            }
            $missing = trim((string)($row['missing'] ?? ''));
            $result[] = [
                'product_id' => (int)$row['product_id'],
                'score' => (int)$row['score'],
                'missing' => $missing === '' ? [] : explode(',', $missing),
                'features' => $features,
                'computed_at' => (string)$row['computed_at'],
            ];
        }
        return $result;
    }

    /**
     * Comma list of feature codes that fits the column (whole codes only)
     *
     * @param string[] $codes
     * @return string
     */
    public static function missingList(array $codes): string
    {
        $list = '';
        foreach ($codes as $code) {
            $code = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$code));
            if ($code === '' || $code === null) {
                continue;
            }
            $next = $list === '' ? $code : $list . ',' . $code;
            if (strlen($next) > self::MISSING_LENGTH) {
                break;
            }
            $list = $next;
        }
        return $list;
    }

    /**
     * Feature values rounded to 4 decimals for storage
     *
     * @param array $features
     * @return array
     */
    private static function roundValues(array $features): array
    {
        foreach ($features as $code => $value) {
            $features[$code] = round((float)$value, 4);
        }
        return $features;
    }
}
