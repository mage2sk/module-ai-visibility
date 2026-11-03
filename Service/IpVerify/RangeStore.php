<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\IpVerify;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Panth\AiVisibility\Api\IpListUpdaterInterface;

/**
 * Stored bot IP ranges (panth_aiv_ip_range) and their compiled, cached form.
 *
 * Rows hold packed addresses (4 bytes IPv4, 16 bytes IPv6). The compiled form is one Magento cache entry
 * (tag IpListUpdaterInterface::CACHE_TAG) per shop: per bot the fetch time and the merged ranges as two
 * sorted arrays (starts, ends) per family, IPv4 as integers and IPv6 as 32-digit lower-case hex, so a
 * lookup is a binary search. A cold cache is rebuilt from the table once and saved even when empty, so
 * the table is read at most once per cache lifetime, never per request.
 */
class RangeStore
{
    public const TABLE = IpListUpdaterInterface::TABLE;

    public const CACHE_KEY = 'panth_aiv_ip_ranges';

    /**
     * Version of the compiled format (a cache entry of another version is rebuilt)
     */
    public const FORMAT = 1;

    /**
     * Cache lifetime in seconds; the entry is replaced after every refresh anyway
     */
    public const CACHE_LIFETIME = 2592000;

    private const INSERT_CHUNK = 500;

    /**
     * @var array<string, array>|null Compiled ranges of this process
     */
    private ?array $compiled = null;

    /**
     * @param ResourceConnection $resource
     * @param CacheInterface $cache
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly CacheInterface $cache
    ) {
    }

    /**
     * Replace every real range of one bot in a single transaction
     *
     * @param string $botCode
     * @param array<int, array{0: int, 1: string, 2: string, 3: string}> $ranges [family, from, to, source url]
     * @param string $fetchedAt 'Y-m-d H:i:s' UTC
     * @return int Rows written
     */
    public function replace(string $botCode, array $ranges, string $fetchedAt): int
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $rows = [];
        foreach ($ranges as $range) {
            $rows[] = [
                'bot_code' => $botCode,
                'ip_from' => $range[1],
                'ip_to' => $range[2],
                'family' => (int)$range[0],
                'source_url' => mb_substr((string)($range[3] ?? ''), 0, 255),
                'fetched_at' => $fetchedAt,
                'is_simulated' => 0,
            ];
        }
        $connection->beginTransaction();
        try {
            $connection->delete($table, ['bot_code = ?' => $botCode, 'is_simulated = ?' => 0]);
            foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
                $connection->insertMultiple($table, $chunk);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        $this->compiled = null;
        return count($rows);
    }

    /**
     * Delete the real ranges of bots that are no longer configured
     *
     * @param string[] $keepBotCodes
     * @return int Rows deleted
     */
    public function purgeExcept(array $keepBotCodes): int
    {
        $where = ['is_simulated = ?' => 0];
        if ($keepBotCodes !== []) {
            $where['bot_code NOT IN (?)'] = array_values($keepBotCodes);
        }
        $deleted = (int)$this->resource->getConnection()->delete(
            $this->resource->getTableName(self::TABLE),
            $where
        );
        $this->compiled = null;
        return $deleted;
    }

    /**
     * Stored real ranges per bot: bot_code => {ranges, ipv4, ipv6, fetched_at}
     *
     * @return array<string, array{ranges: int, ipv4: int, ipv6: int, fetched_at: string|null}>
     */
    public function status(): array
    {
        $connection = $this->resource->getConnection();
        $rows = $connection->fetchAll(
            'SELECT bot_code, COUNT(*) AS ranges, SUM(CASE WHEN family = 4 THEN 1 ELSE 0 END) AS ipv4,'
            . ' SUM(CASE WHEN family = 6 THEN 1 ELSE 0 END) AS ipv6, MIN(fetched_at) AS fetched_at'
            . ' FROM ' . $connection->quoteIdentifier($this->resource->getTableName(self::TABLE))
            . ' WHERE is_simulated = ? GROUP BY bot_code ORDER BY bot_code',
            [0]
        );
        $result = [];
        foreach ($rows as $row) {
            $result[(string)$row['bot_code']] = [
                'ranges' => (int)$row['ranges'],
                'ipv4' => (int)$row['ipv4'],
                'ipv6' => (int)$row['ipv6'],
                'fetched_at' => isset($row['fetched_at']) ? (string)$row['fetched_at'] : null,
            ];
        }
        return $result;
    }

    /**
     * Compiled ranges: bot_code => {fetched: unix time, 4: [starts, ends], 6: [starts, ends]}
     *
     * One cache read per process; the table is only read when the cache entry is missing or outdated.
     *
     * @return array<string, array>
     */
    public function compiled(): array
    {
        if ($this->compiled !== null) {
            return $this->compiled;
        }
        $raw = $this->cache->load(self::CACHE_KEY);
        if (is_string($raw) && $raw !== '') {
            $data = json_decode($raw, true);
            if (is_array($data) && ($data['format'] ?? null) === self::FORMAT && is_array($data['bots'] ?? null)) {
                return $this->compiled = $data['bots'];
            }
        }
        return $this->rebuildCache();
    }

    /**
     * Compile the stored ranges and replace the cache entry
     *
     * @return array<string, array>
     */
    public function rebuildCache(): array
    {
        $this->cache->clean([IpListUpdaterInterface::CACHE_TAG]);
        $bots = self::compile($this->storedRanges());
        $this->cache->save(
            (string)json_encode(['format' => self::FORMAT, 'bots' => $bots]),
            self::CACHE_KEY,
            [IpListUpdaterInterface::CACHE_TAG],
            self::CACHE_LIFETIME
        );
        return $this->compiled = $bots;
    }

    /**
     * Compile stored rows into sorted, merged lookup arrays
     *
     * @param array<int, array<string, mixed>> $rows bot_code, family, ip_from, ip_to, fetched_at
     * @return array<string, array>
     */
    public static function compile(array $rows): array
    {
        $ranges = [];
        $fetched = [];
        foreach ($rows as $row) {
            $from = (string)($row['ip_from'] ?? '');
            $to = (string)($row['ip_to'] ?? '');
            $length = strlen($from);
            if (($length !== 4 && $length !== 16) || strlen($to) !== $length || strcmp($from, $to) > 0) {
                continue;
            }
            $bot = (string)$row['bot_code'];
            $ranges[$bot][] = [IpMath::ipFamily($from), $from, $to];
            $time = self::timestamp($row['fetched_at'] ?? null);
            // The oldest fetch time of a bot's rows decides whether its list is stale.
            $fetched[$bot] = isset($fetched[$bot]) ? min($fetched[$bot], $time) : $time;
        }
        $bots = [];
        foreach ($ranges as $bot => $list) {
            $entry = ['fetched' => $fetched[$bot], '4' => [[], []], '6' => [[], []]];
            foreach (IpMath::merge($list) as [$family, $from, $to]) {
                $entry[(string)$family][0][] = self::key($from);
                $entry[(string)$family][1][] = self::key($to);
            }
            $bots[$bot] = $entry;
        }
        return $bots;
    }

    /**
     * Lookup key of a packed address: integer for IPv4, lower-case hex for IPv6
     *
     * @param string $packed
     * @return int|string
     */
    public static function key(string $packed)
    {
        if (strlen($packed) === 4) {
            return (int)unpack('N', $packed)[1];
        }
        return bin2hex($packed);
    }

    /**
     * Real rows of the table
     *
     * @return array<int, array<string, mixed>>
     */
    private function storedRanges(): array
    {
        $connection = $this->resource->getConnection();
        return $connection->fetchAll(
            'SELECT bot_code, family, ip_from, ip_to, fetched_at FROM '
            . $connection->quoteIdentifier($this->resource->getTableName(self::TABLE))
            . ' WHERE is_simulated = ? ORDER BY bot_code, family, ip_from',
            [0]
        );
    }

    /**
     * Unix time of a 'Y-m-d H:i:s' UTC value (0 when missing or invalid, which reads as stale)
     *
     * @param mixed $value
     * @return int
     */
    private static function timestamp($value): int
    {
        if (!is_string($value) || $value === '' || str_starts_with($value, '0000')) {
            return 0;
        }
        try {
            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
