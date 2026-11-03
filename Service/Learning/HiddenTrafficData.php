<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Sql\Expression;
use Panth\AiVisibility\Api\HiddenTrafficEstimatorInterface;
use Panth\AiVisibility\Model\Catalogue\BotCatalogue;
use Panth\AiVisibility\Observer\TrackRequest;
use Panth\AiVisibility\Service\VisitWriter;

/**
 * Reads the raw event streams of the hidden traffic model and writes its daily rows.
 *
 * Paths are matched on the hash of the path as the crawler tracker stores it (TrackRequest::splitUri()):
 * visit and landing paths come from the browser (location.pathname, percent-encoded), so they are normalised
 * the same way before hashing. Every query is bound and limited to one store view, one data slice
 * (is_simulated) and the period; times are UTC.
 */
class HiddenTrafficData
{
    public const HIT_TABLE = 'panth_aiv_hit';
    public const VISIT_TABLE = 'panth_aiv_visit';
    public const LANDING_TABLE = 'panth_aiv_landing';

    private const CHUNK = 500;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * Live fetches of linked bots: path hash => source => unix times (ascending), plus the path of each hash
     *
     * @param int $storeId
     * @param bool $simulated
     * @param int $from
     * @param int $to
     * @return array{fetches: array<string, array<string, int[]>>, paths: array<string, string>}
     */
    public function liveFetches(int $storeId, bool $simulated, int $from, int $to): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::HIT_TABLE), ['path_hash', 'path', 'bot_code', 'created_at'])
            ->where('store_id = ?', $storeId)
            ->where('is_simulated = ?', $simulated ? 1 : 0)
            ->where('bot_code IN (?)', array_keys(BotCatalogue::LIVE_BOT_SOURCES))
            ->where('created_at >= ?', self::time($from))
            ->where('created_at < ?', self::time($to))
            ->order('created_at ASC');
        $fetches = [];
        $paths = [];
        $statement = $connection->query($select);
        while ($row = $statement->fetch()) {
            $source = BotCatalogue::sourceForBot((string)$row['bot_code']);
            if ($source === null) {
                continue;
            }
            $hash = (string)$row['path_hash'];
            $fetches[$hash][$source][] = self::unix((string)$row['created_at']);
            $paths[$hash] = (string)$row['path'];
        }
        return ['fetches' => $fetches, 'paths' => $paths];
    }

    /**
     * Confirmed visits of sources that have linked live bots: [unix time, normalised path hash, source]
     *
     * @param int $storeId
     * @param bool $simulated
     * @param int $from
     * @param int $to
     * @return array<int, array{0: int, 1: string, 2: string}>
     */
    public function linkedVisits(int $storeId, bool $simulated, int $from, int $to): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::VISIT_TABLE), ['created_at', 'landing_path', 'source_code'])
            ->where('store_id = ?', $storeId)
            ->where('is_simulated = ?', $simulated ? 1 : 0)
            ->where('source_code IN (?)', array_values(array_unique(BotCatalogue::LIVE_BOT_SOURCES)))
            ->where('created_at >= ?', self::time($from))
            ->where('created_at < ?', self::time($to))
            ->order('created_at ASC');
        $visits = [];
        $statement = $connection->query($select);
        while ($row = $statement->fetch()) {
            $visits[] = [
                self::unix((string)$row['created_at']),
                self::pathHash((string)$row['landing_path']),
                (string)$row['source_code'],
            ];
        }
        return $visits;
    }

    /**
     * Sampled direct landings on the given paths: normalised path hash => unix times
     *
     * @param int $storeId
     * @param bool $simulated
     * @param int $from
     * @param int $to
     * @param array $paths Normalised path hash => stored crawler path
     * @return array<string, int[]>
     */
    public function landings(int $storeId, bool $simulated, int $from, int $to, array $paths): array
    {
        // A landing row hashes the browser form of the path; non-ASCII paths differ from the crawler form.
        $lookup = [];
        foreach ($paths as $hash => $path) {
            $lookup[(string)$hash] = (string)$hash;
            $lookup[sha1(self::browserPath($path))] = (string)$hash;
        }
        $connection = $this->connection();
        $landings = [];
        foreach (array_chunk(array_keys($lookup), self::CHUNK) as $chunk) {
            $select = $connection->select()
                ->from($this->table(self::LANDING_TABLE), ['path_hash', 'path', 'created_at'])
                ->where('path_hash IN (?)', array_map('strval', $chunk))
                ->where('store_id = ?', $storeId)
                ->where('is_simulated = ?', $simulated ? 1 : 0)
                ->where('created_at >= ?', self::time($from))
                ->where('created_at < ?', self::time($to));
            $statement = $connection->query($select);
            while ($row = $statement->fetch()) {
                $hash = self::pathHash((string)$row['path']);
                if (isset($paths[$hash])) {
                    $landings[$hash][] = self::unix((string)$row['created_at']);
                }
            }
        }
        return $landings;
    }

    /**
     * Sampled direct landings of the whole store view per hour cell (day index x 24 + hour)
     *
     * @param int $storeId
     * @param bool $simulated
     * @param int $from
     * @param int $to
     * @return array<int, int>
     */
    public function landingCells(int $storeId, bool $simulated, int $from, int $to): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from(
                $this->table(self::LANDING_TABLE),
                [
                    'hour' => new Expression("DATE_FORMAT(created_at, '%Y-%m-%d %H:00:00')"),
                    'n' => new Expression('COUNT(*)'),
                ]
            )
            ->where('store_id = ?', $storeId)
            ->where('is_simulated = ?', $simulated ? 1 : 0)
            ->where('created_at >= ?', self::time($from))
            ->where('created_at < ?', self::time($to))
            ->group('hour');
        $cells = [];
        foreach ($connection->fetchPairs($select) as $hour => $count) {
            $cell = intdiv(self::unix((string)$hour) - $from, 3600);
            if ($cell >= 0) {
                $cells[$cell] = (int)$count;
            }
        }
        return $cells;
    }

    /**
     * Confirmed visits of known sources (no discovery candidates) per UTC day and source
     *
     * @param int $storeId
     * @param bool $simulated
     * @param int $from
     * @param int $to
     * @return array<string, array<string, int>> Y-m-d => source => visits
     */
    public function confirmedByDay(int $storeId, bool $simulated, int $from, int $to): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from(
                $this->table(self::VISIT_TABLE),
                [
                    'day' => new Expression('DATE(created_at)'),
                    'source_code',
                    'n' => new Expression('COUNT(*)'),
                ]
            )
            ->where('store_id = ?', $storeId)
            ->where('is_simulated = ?', $simulated ? 1 : 0)
            ->where('source_code NOT LIKE ?', VisitWriter::CANDIDATE_PREFIX . '%')
            ->where('created_at >= ?', self::time($from))
            ->where('created_at < ?', self::time($to))
            ->group(['day', 'source_code']);
        $result = [];
        foreach ($connection->fetchAll($select) as $row) {
            $result[(string)$row['day']][(string)$row['source_code']] = (int)$row['n'];
        }
        return $result;
    }

    /**
     * Replace the daily rows of a store view and slice for the days of the period (one transaction)
     *
     * @param int $storeId
     * @param bool $simulated
     * @param string $fromDay Y-m-d, inclusive
     * @param string $toDay Y-m-d, exclusive
     * @param array[] $rows Rows without store_id / is_simulated
     * @return void
     */
    public function replaceDailyRows(int $storeId, bool $simulated, string $fromDay, string $toDay, array $rows): void
    {
        $connection = $this->connection();
        $table = $this->table(HiddenTrafficEstimatorInterface::TABLE);
        $connection->beginTransaction();
        try {
            $connection->delete($table, [
                'store_id = ?' => $storeId,
                'is_simulated = ?' => $simulated ? 1 : 0,
                'day >= ?' => $fromDay,
                'day < ?' => $toDay,
            ]);
            $insert = [];
            foreach ($rows as $row) {
                $insert[] = $row + ['store_id' => $storeId, 'is_simulated' => $simulated ? 1 : 0];
            }
            if ($insert !== []) {
                $connection->insertMultiple($table, $insert);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * Stored real daily rows of a store view from a day on (up to a day when given), oldest first
     *
     * @param int $storeId
     * @param string $fromDay Y-m-d
     * @param string|null $toDay Y-m-d, inclusive
     * @return array[]
     */
    public function dailyRows(int $storeId, string $fromDay, ?string $toDay = null): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from(
                $this->table(HiddenTrafficEstimatorInterface::TABLE),
                ['day', 'source_code', 'confirmed', 'estimated', 'est_low', 'est_high', 'model_version']
            )
            ->where('store_id = ?', $storeId)
            ->where('is_simulated = ?', 0)
            ->where('day >= ?', $fromDay)
            ->order(['day ASC', 'source_code ASC']);
        if ($toDay !== null) {
            $select->where('day <= ?', $toDay);
        }
        return $connection->fetchAll($select);
    }

    /**
     * Hash of a path in the crawler tracker's normal form
     *
     * @param string $path
     * @return string
     */
    public static function pathHash(string $path): string
    {
        return sha1(TrackRequest::splitUri($path)[0]);
    }

    /**
     * Browser (percent-encoded) form of a stored crawler path: bytes outside printable ASCII and spaces encoded
     *
     * @param string $path
     * @return string
     */
    public static function browserPath(string $path): string
    {
        return (string)preg_replace_callback(
            '/[^\x21-\x7E]/',
            static fn (array $m): string => '%' . strtoupper(bin2hex($m[0])),
            $path
        );
    }

    /**
     * UTC datetime string of a unix time
     *
     * @param int $time
     * @return string
     */
    public static function time(int $time): string
    {
        return gmdate('Y-m-d H:i:s', $time);
    }

    /**
     * Unix time of a stored UTC datetime string
     *
     * @param string $value
     * @return int
     */
    public static function unix(string $value): int
    {
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
        return $time instanceof \DateTimeImmutable ? $time->getTimestamp() : 0;
    }

    /**
     * Connection
     *
     * @return AdapterInterface
     */
    private function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /**
     * Prefixed table name
     *
     * @param string $name
     * @return string
     */
    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }
}
