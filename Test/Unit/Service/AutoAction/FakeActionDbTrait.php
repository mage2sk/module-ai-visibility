<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\AutoAction;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\RecommendationRepositoryInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\AutoAction\Runner;
use Panth\AiVisibility\Service\Recommendation\Ranking;
use Psr\Log\LoggerInterface;

/**
 * In-memory recommendations, action log and kill-switch row for the auto-action runner tests.
 *
 * The fake adapter answers the runner's queries with the same semantics as the SQL (conditional updates,
 * transactions with rollback, the candidate filter), so the tests check behaviour, not query strings.
 */
trait FakeActionDbTrait
{
    /**
     * Values autoActionsEnabled() returns, in order (the last one repeats)
     *
     * @var bool[]
     */
    private array $enabled = [true];

    /**
     * Saved default-scope value of auto_actions/enabled (null = no row)
     *
     * @var string|null
     */
    private ?string $savedSwitch = null;

    private bool $failSwitchRead = false;

    /**
     * @var string[]
     */
    private array $rules = ['never_crawled_products'];

    private int $limit = 50;

    /**
     * @var array<int, array>
     */
    private array $recs = [];

    /**
     * @var array<int, array>
     */
    private array $actionRows = [];

    /**
     * Candidate query ignores the NOT EXISTS filter (simulates a race with another run)
     *
     * @var bool
     */
    private bool $ignoreNotExists = false;

    /**
     * The open -> applied claim affects no row (another request claimed it)
     *
     * @var bool
     */
    private bool $claimFails = false;

    private int $rollbacks = 0;

    private int $writes = 0;

    /**
     * @var string[]
     */
    private array $sql = [];

    /**
     * @var array|null
     */
    private ?array $snapshot = null;

    private int $lastId = 0;

    /**
     * Bind values the candidate query got from the ranking (proves the runner uses the shared ranking)
     *
     * @var array
     */
    private array $rankBind = [];

    /**
     * Real runner on the fake database (now = 2026-11-02 05:30 UTC, 7-day verify window, store 2 disabled)
     *
     * @param array $actions
     * @param LoggerInterface|null $logger
     * @return Runner
     */
    private function fakeRunner(array $actions, ?LoggerInterface $logger = null): Runner
    {
        $config = $this->createStub(Config::class);
        $config->method('autoActionsEnabled')->willReturnCallback(function (): bool {
            return count($this->enabled) > 1 ? (bool)array_shift($this->enabled) : (bool)$this->enabled[0];
        });
        $config->method('autoActionsRules')->willReturnCallback(fn (): array => $this->rules);
        $config->method('autoActionsDailyLimit')->willReturnCallback(fn (): int => $this->limit);
        $config->method('verifyWindowDays')->willReturn(7);
        $config->method('isEnabled')->willReturnCallback(static fn (?int $id = null): bool => $id !== 2);
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(strtotime('2026-11-02 05:30:00 UTC'));
        return new Runner(
            $config,
            $this->fakeResource(),
            $this->fakeRecommendations(),
            $dateTime,
            new Json(),
            $logger ?? $this->createStub(LoggerInterface::class),
            $this->fakeRanking(),
            $actions
        );
    }

    /**
     * Ranking stub: a marker expression; the fake candidate query orders by impact like the real one at 1.0
     *
     * @return Ranking
     */
    private function fakeRanking(): Ranking
    {
        $ranking = $this->createStub(Ranking::class);
        $ranking->method('expression')->willReturnCallback(function (array &$bind): string {
            $bind['since'] = '2026-10-03 05:30:00';
            $this->rankBind = $bind;
            return '(RANKING)';
        });
        return $ranking;
    }

    /**
     * Whether an action log row keeps its recommendation from another auto-action (pending or undone)
     *
     * @param array $row
     * @param array $bind
     * @return bool
     */
    private static function blocks(array $row, array $bind): bool
    {
        return $row['origin'] === ($bind['origin'] ?? null)
            && (in_array($row['status'], [$bind['pending'] ?? null, $bind['undone'] ?? null], true)
                || ($row['undone_at'] ?? null) !== null);
    }

    /**
     * Config stub of the fake runner (kill switch from $this->enabled)
     *
     * @return Config
     */
    private function killSwitchConfig(): Config
    {
        $config = $this->createStub(Config::class);
        $config->method('autoActionsEnabled')->willReturnCallback(fn (): bool => (bool)end($this->enabled));
        return $config;
    }

    /**
     * Recording action with a payload
     *
     * @param array $payload
     * @return RecordingAction
     */
    private function action(array $payload = ['items' => 1, 'subjects' => ['1']]): RecordingAction
    {
        return new RecordingAction($payload);
    }

    /**
     * Add a recommendation
     *
     * @param int $id
     * @param int $impact
     * @param int $storeId
     * @param array $evidence
     * @param string $rule
     * @param int $simulated
     * @param string $status
     * @return void
     */
    private function rec(
        int $id,
        int $impact = 50,
        int $storeId = 1,
        array $evidence = [],
        string $rule = 'never_crawled_products',
        int $simulated = 0,
        string $status = 'open'
    ): void {
        $this->recs[$id] = [
            'rec_id' => $id,
            'rule_code' => $rule,
            'store_id' => $storeId,
            'subject_ref' => 'products:never_crawled',
            'metric' => 'bot_hits',
            'status' => $status,
            'impact_score' => $impact,
            'evidence' => $evidence,
            'is_simulated' => $simulated,
        ];
    }

    /**
     * Auto-action log row
     *
     * @param int $id
     * @param int|null $recId
     * @param string $status
     * @param array $payload
     * @param string $appliedAt
     * @return array
     */
    private function autoRow(int $id, ?int $recId, string $status, array $payload, string $appliedAt = '2026-11-02 01:00:00'): array
    {
        return [
            'action_id' => $id,
            'rec_id' => $recId,
            'rule_code' => 'never_crawled_products',
            'store_id' => 1,
            'metric' => 'bot_hits',
            'origin' => 'auto',
            'applied_by' => 'auto',
            'status' => $status,
            'applied_at' => $appliedAt,
            'undone_at' => $status === 'undone' ? '2026-11-02 02:00:00' : null,
            'auto_payload' => json_encode($payload),
            'is_simulated' => 0,
        ];
    }

    /**
     * Recommendation repository on $this->recs
     *
     * @return RecommendationRepositoryInterface
     */
    private function fakeRecommendations(): RecommendationRepositoryInterface
    {
        $repo = $this->createStub(RecommendationRepositoryInterface::class);
        $repo->method('get')->willReturnCallback(fn (int $id): ?array => $this->recs[$id] ?? null);
        $repo->method('setStatus')->willReturnCallback(function (int $id, string $status): void {
            $this->writes++;
            $this->recs[$id]['status'] = $status;
        });
        return $repo;
    }

    /**
     * Resource with the fake adapter
     *
     * @return ResourceConnection
     */
    private function fakeResource(): ResourceConnection
    {
        $connection = $this->createStub(Mysql::class);
        $connection->method('quoteIdentifier')->willReturnCallback(static fn ($name): string => '`' . $name . '`');
        $connection->method('fetchOne')->willReturnCallback(function ($sql, $bind = []) {
            $this->sql[] = (string)$sql;
            if (str_contains((string)$sql, 'core_config_data')) {
                if ($this->failSwitchRead) {
                    throw new \RuntimeException('db');
                }
                return $this->savedSwitch ?? false;
            }
            foreach ($this->actionRows as $id => $row) {
                if ($row['rec_id'] === ($bind['rec'] ?? null) && self::blocks($row, $bind)) {
                    return (string)$id;
                }
            }
            return false;
        });
        $connection->method('fetchAll')->willReturnCallback(function ($sql, $bind = []): array {
            $this->sql[] = (string)$sql;
            $codes = [];
            foreach ($bind as $key => $value) {
                if (preg_match('/^r\d+$/', (string)$key)) {
                    $codes[] = $value;
                }
            }
            $out = [];
            foreach ($this->recs as $rec) {
                if ($rec['status'] !== $bind['status'] || $rec['is_simulated'] !== 0
                    || !in_array($rec['rule_code'], $codes, true)
                ) {
                    continue;
                }
                if (!$this->ignoreNotExists) {
                    foreach ($this->actionRows as $row) {
                        if ($row['rec_id'] === $rec['rec_id'] && self::blocks($row, $bind)) {
                            continue 2;
                        }
                    }
                }
                $out[] = $rec;
            }
            usort($out, static fn (array $a, array $b): int
                => [$b['impact_score'], $a['rec_id']] <=> [$a['impact_score'], $b['rec_id']]);
            return array_map(static fn (array $r): array => [
                'rec_id' => (string)$r['rec_id'],
                'rule_code' => $r['rule_code'],
                'store_id' => (string)$r['store_id'],
            ], $out);
        });
        $connection->method('fetchCol')->willReturnCallback(function ($sql, $bind = []): array {
            $this->sql[] = (string)$sql;
            $out = [];
            foreach ($this->actionRows as $row) {
                if ($row['origin'] === $bind['origin'] && $row['is_simulated'] === 0 && $row['applied_at'] >= $bind['today']) {
                    $out[] = $row['auto_payload'];
                }
            }
            return $out;
        });
        $connection->method('fetchRow')->willReturnCallback(function ($sql, $bind = []) {
            $this->sql[] = (string)$sql;
            return $this->actionRows[$bind['id'] ?? 0] ?? false;
        });
        $connection->method('update')->willReturnCallback(function ($table, array $data, $where = ''): int {
            $this->writes++;
            $where = (array)$where;
            if ($table === 'panth_aiv_recommendation') {
                $id = $where['rec_id = ?'];
                $status = $where['status = ?'] ?? null;
                if (!isset($this->recs[$id]) || ($status !== null && $this->recs[$id]['status'] !== $status)
                    || ($this->claimFails && ($data['status'] ?? '') === 'applied')
                ) {
                    return 0;
                }
                $this->recs[$id] = array_merge($this->recs[$id], $data);
                return 1;
            }
            $id = (int)$where['action_id = ?'];
            $status = $where['status = ?'] ?? null;
            if (!isset($this->actionRows[$id]) || ($status !== null && $this->actionRows[$id]['status'] !== $status)
                || (in_array('undone_at IS NULL', $where, true) && $this->actionRows[$id]['undone_at'] !== null)
            ) {
                return 0;
            }
            $this->actionRows[$id] = array_merge($this->actionRows[$id], $data);
            return 1;
        });
        $connection->method('insert')->willReturnCallback(function ($table, array $data): int {
            $this->writes++;
            $this->lastId = max(array_merge([0], array_keys($this->actionRows))) + 1;
            $this->actionRows[$this->lastId] = ['action_id' => $this->lastId] + $data;
            return 1;
        });
        $connection->method('lastInsertId')->willReturnCallback(fn (): string => (string)$this->lastId);
        $connection->method('delete')->willReturnCallback(function ($table, $where = ''): int {
            $this->writes++;
            $where = (array)$where;
            $id = (int)$where['action_id = ?'];
            if (!isset($this->actionRows[$id]) || $this->actionRows[$id]['status'] !== ($where['status = ?'] ?? '')) {
                return 0;
            }
            unset($this->actionRows[$id]);
            return 1;
        });
        $connection->method('beginTransaction')->willReturnCallback(function () use ($connection) {
            $this->snapshot = [$this->recs, $this->actionRows];
            return $connection;
        });
        $connection->method('commit')->willReturnCallback(function () use ($connection) {
            $this->snapshot = null;
            return $connection;
        });
        $connection->method('rollBack')->willReturnCallback(function () use ($connection) {
            $this->rollbacks++;
            if ($this->snapshot !== null) {
                [$this->recs, $this->actionRows] = $this->snapshot;
                $this->snapshot = null;
            }
            return $connection;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        return $resource;
    }
}
