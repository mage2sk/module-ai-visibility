<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Simulator;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;
use Panth\AiVisibility\Api\ActionLogInterface;
use Panth\AiVisibility\Api\AlertRepositoryInterface;
use Panth\AiVisibility\Api\BaselineLearnerInterface;
use Panth\AiVisibility\Api\HiddenTrafficEstimatorInterface;
use Panth\AiVisibility\Api\HourlyRollupInterface;
use Panth\AiVisibility\Api\ImpactCalculatorInterface;
use Panth\AiVisibility\Api\IpListUpdaterInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Api\ProductFeatureExtractorInterface;
use Panth\AiVisibility\Service\Readiness\SimulatedOverlay;
use Panth\AiVisibility\Api\ReadinessModelInterface;
use Panth\AiVisibility\Api\RecommendationRepositoryInterface;
use Panth\AiVisibility\Api\RollupInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\Finding;
use Panth\AiVisibility\Model\RuleProvider;
use Panth\AiVisibility\Model\RuleWriter;
use Panth\AiVisibility\Service\Agent\AgentWriter;
use Panth\AiVisibility\Service\Recommendation\Rule\NeverCrawledProducts;
use Panth\AiVisibility\Service\VisitWriter;

/**
 * Writes deterministic simulated AI traffic for testing, and removes it again.
 *
 * Every row it writes has is_simulated = 1 (hits also origin 'sim'). Rows come from
 * TrafficGenerator (pure, seeded) and are bulk inserted in chunks; the daily tables are then
 * rebuilt through RollupInterface and the simulated hourly slice through HourlyRollupInterface.
 * A day is not re-rolled when it has real daily rows but its real raw rows were already pruned by
 * retention, because the rollup would otherwise replace those real daily rows with nothing.
 * The planted truth of each run (see TruthStore) is written to var/ for the release-gate harness.
 * With webmcp_sessions > 0 (--webmcp-sessions) simulated browser agent (WebMCP) tool calls are written
 * to panth_aiv_agent_daily (AgentGenerator) and a small share of --with-orders orders gets channel webmcp;
 * without it none of that runs, so the rows, summary and truth of other runs stay the same.
 */
class Simulator
{
    public const T_HIT = 'panth_aiv_hit';
    public const T_OVERFLOW = 'panth_aiv_overflow_daily';
    public const T_OVERFLOW_HOURLY = 'panth_aiv_overflow_hourly';
    public const T_CRAWL_DAILY = 'panth_aiv_crawl_daily';
    public const T_PATH_DAILY = 'panth_aiv_path_daily';
    public const T_ENTITY_DAILY = 'panth_aiv_entity_daily';
    public const T_VISIT = 'panth_aiv_visit';
    public const T_VISIT_DAILY = 'panth_aiv_visit_daily';
    public const T_VISIT_PATH_DAILY = 'panth_aiv_visit_path_daily';
    public const T_LANDING = 'panth_aiv_landing';
    public const T_ORDER = 'panth_aiv_order';
    public const T_CANDIDATE = 'panth_aiv_candidate';
    public const T_RECOMMENDATION = RecommendationRepositoryInterface::TABLE;
    public const T_ACTION = ActionLogInterface::TABLE;
    public const T_IMPACT = ImpactCalculatorInterface::TABLE;
    public const T_HOURLY = HourlyRollupInterface::TABLE;
    public const T_AGENT_DAILY = AgentWriter::TABLE;

    /**
     * Every module table with an is_simulated column (impacts before actions before recommendations)
     */
    public const SIMULATED_TABLES = [
        self::T_IMPACT, self::T_ACTION, self::T_RECOMMENDATION,
        self::T_ORDER, self::T_HIT,self::T_VISIT, self::T_LANDING, self::T_OVERFLOW, self::T_OVERFLOW_HOURLY,
        self::T_CRAWL_DAILY, self::T_PATH_DAILY, self::T_ENTITY_DAILY, self::T_VISIT_DAILY, self::T_VISIT_PATH_DAILY,
        self::T_CANDIDATE, self::T_HOURLY, ModelStoreInterface::TABLE, BaselineLearnerInterface::TABLE,
        AlertRepositoryInterface::TABLE, AlertRepositoryInterface::TUNING_TABLE, HiddenTrafficEstimatorInterface::TABLE,
        ReadinessModelInterface::TABLE, IpListUpdaterInterface::TABLE, self::T_AGENT_DAILY,
    ];

    /**
     * Simulated tables without a store_id column, handled apart by a store-scoped purge: impacts go with
     * their actions, orders by sales_order.store_id, the rest only when no store keeps simulated data
     */
    public const GLOBAL_TABLES = [self::T_CANDIDATE, IpListUpdaterInterface::TABLE];
    private const UNSCOPED_TABLES = [self::T_IMPACT, self::T_ORDER, self::T_CANDIDATE, IpListUpdaterInterface::TABLE];

    /**
     * Products whose feature values are read per call of the feature extractor (--plant)
     */
    public const FEATURE_CHUNK = 500;

    /**
     * sd_complete value from which a product counts as having complete structured data
     */
    public const SD_COMPLETE_MIN = 0.999;

    /**
     * Raw tables (created_at) and daily tables (day)
     */
    private const RAW_TABLES = [self::T_HIT, self::T_VISIT, self::T_LANDING];
    private const DAILY_TABLES = [
        self::T_OVERFLOW, self::T_CRAWL_DAILY, self::T_PATH_DAILY, self::T_ENTITY_DAILY, self::T_VISIT_DAILY,
        self::T_VISIT_PATH_DAILY,
    ];

    /**
     * subject_ref prefix of planted recommendations ("sim:fix-helped")
     */
    public const PLANTED_REF_PREFIX = 'sim:';

    /**
     * Attempts per day when the rollup hits a deadlock / lock wait timeout
     */
    public const ROLLUP_ATTEMPTS = 3;

    public const CHUNK_SIZE = 1000;
    public const MAX_DAYS = 400;
    public const MAX_ORDERS = 10000;

    /**
     * @param ResourceConnection $resource
     * @param RollupInterface $rollup
     * @param RuleWriter $ruleWriter
     * @param Config $config
     * @param HourlyRollupInterface $hourlyRollup
     * @param ProductFeatureExtractorInterface $featureExtractor
     * @param TruthStore $truthStore
     * @param SimulatedOverlay $simulatedOverlay
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly RollupInterface $rollup,
        private readonly RuleWriter $ruleWriter,
        private readonly Config $config,
        private readonly HourlyRollupInterface $hourlyRollup,
        private readonly ProductFeatureExtractorInterface $featureExtractor,
        private readonly TruthStore $truthStore,
        private readonly SimulatedOverlay $simulatedOverlay
    ) {
    }

    /**
     * Module tables that do not exist (empty when the module schema is installed)
     *
     * @return string[]
     */
    public function missingTables(): array
    {
        $connection = $this->resource->getConnection();
        $missing = [];
        foreach (array_merge(self::SIMULATED_TABLES, [RuleProvider::TABLE]) as $table) {
            if (!$connection->isTableExists($this->resource->getTableName($table))) {
                $missing[] = $table;
            }
        }
        return $missing;
    }

    /**
     * Generate simulated traffic
     *
     * @param array{days: int, seed: int, store: int, scale_permille: int, with_orders: int, force: bool,
     *     until: string, scenario?: string, hidden_share?: int|null, plant?: string, webmcp_sessions?: int} $options
     * @param Scenario|null $scenario Null for Scenario::standard() at the given scale
     * @param callable|null $progress Receives progress lines
     * @return array<string, mixed> Summary
     * @throws LocalizedException
     */
    public function simulate(array $options, ?Scenario $scenario = null, ?callable $progress = null): array
    {
        $this->assertTables();
        $days = (int) $options['days'];
        $seed = (int) $options['seed'];
        $storeId = (int) $options['store'];
        $withOrders = (int) $options['with_orders'];
        $agentSessions = (int) ($options['webmcp_sessions'] ?? 0);
        if ($days < 1 || $days > self::MAX_DAYS || $withOrders < 0 || $withOrders > self::MAX_ORDERS
            || $agentSessions < 0 || $agentSessions > AgentGenerator::MAX_SESSIONS
        ) {
            throw new LocalizedException(__('Invalid simulator options.'));
        }
        $scenario = $this->resolveScenario($options, $scenario);
        $fix = $scenario->fix();
        if ($fix !== null && $days < 2 * (int) $fix['window_days'] + 1) {
            throw new LocalizedException(__(
                'Scenario %1 needs at least %2 days (a verification window of %3 days before and after '
                . 'the applied day). Run with --days=%2 or more.',
                (string) $fix['name'],
                2 * (int) $fix['window_days'] + 1,
                (int) $fix['window_days']
            ));
        }
        $connection = $this->resource->getConnection();
        $this->assertStore($connection, $storeId);

        $lastDayStart = TrafficGenerator::dayStart((string) $options['until']);
        $firstDayStart = $lastDayStart - ($days - 1) * 86400;
        $periodEnd = $lastDayStart + 86399;
        $period = [
            'from' => gmdate('Y-m-d H:i:s', $firstDayStart),
            'to' => gmdate('Y-m-d H:i:s', $periodEnd),
            'first_day' => gmdate('Y-m-d', $firstDayStart),
            'last_day' => gmdate('Y-m-d', $lastDayStart),
        ];

        $existing = $this->countSimulated($connection, $storeId, $period);
        $replaced = [];
        if ($existing > 0) {
            if (empty($options['force'])) {
                throw new LocalizedException(__(
                    'Simulated data already exists for store %1 between %2 and %3 (%4 raw rows). '
                    . 'Run again with --force to replace it, or with --purge to remove all simulated data.',
                    $storeId,
                    $period['first_day'],
                    $period['last_day'],
                    $existing
                ));
            }
            $replaced = $this->deletePeriod($connection, $storeId, $period);
            $this->say($progress, sprintf('Removed %d earlier simulated raw row(s) for the period.', $existing));
        }

        $paths = $this->loadPaths($connection, $storeId);
        if (!$paths['product'] && !$paths['category'] && !$paths['cms']) {
            throw new LocalizedException(__(
                'Store %1 has no product, category or CMS URL rewrites to simulate traffic on.',
                $storeId
            ));
        }

        $plantPlan = null;
        if ($scenario->plant() !== null) {
            // Product popularity follows the path order: shuffle it per seed so it cannot line up with features.
            $paths['product'] = TrafficGenerator::shuffledPaths($paths['product'], $seed);
            $plantPlan = $this->planPlant($connection, $storeId, $paths['product'], $scenario->plant(), $seed);
        } else {
            try {
                $this->simulatedOverlay->clear($storeId);
            } catch (\Throwable $e) {
                $this->say($progress, 'The simulated structured-data overlay could not be removed: ' . $e->getMessage());
            }
        }

        // Pick the treated products first, so a store without enough products fails before any write.
        $plan = $fix !== null ? $this->planFix($connection, $storeId, $paths, $fix, $period['last_day']) : null;

        $botCandidate = $scenario->get('bot_candidate');
        $sourceCandidate = $scenario->get('source_candidate');
        $botCandidateId = $this->ensureCandidate(
            $connection,
            RuleProvider::TYPE_BOT,
            (string) $botCandidate['user_agent'],
            sha1(strtolower((string) $botCandidate['user_agent'])),
            $period['from']
        );
        $sourceKey = VisitWriter::hostCandidateKey((string) $sourceCandidate['host']);
        $sourceCandidateId = $this->ensureCandidate(
            $connection,
            RuleProvider::TYPE_SOURCE,
            $sourceKey,
            VisitWriter::candidateKeyHash($sourceKey),
            $period['from']
        );

        $treatment = $plan !== null ? ['paths' => $plan['paths'], 'applied_day' => $plan['applied_day']] : [];
        if ($plantPlan !== null) {
            $treatment['boost_paths'] = $plantPlan['boost_paths'];
        }
        $generator = new TrafficGenerator($scenario, $seed, $storeId, $paths, $periodEnd, $treatment);
        $totals = [
            'hits' => 0, 'live_fetches' => 0, 'clicks' => 0, 'hidden' => 0, 'hidden_sampled' => 0,
            'visits' => 0, 'landings' => 0, 'candidate_hits' => 0, 'candidate_visits' => 0,
        ];
        $buffers = [self::T_HIT => [], self::T_VISIT => [], self::T_LANDING => []];
        $generatedDays = [];
        $truthDays = [];
        for ($index = 0; $index < $days; $index++) {
            $day = gmdate('Y-m-d', $firstDayStart + $index * 86400);
            $generatedDays[] = $day;
            $result = $generator->generateDay($day, $index, $days, $botCandidateId, $sourceCandidateId);
            foreach ($result['stats'] as $key => $value) {
                $totals[$key] = ($totals[$key] ?? 0) + $value;
            }
            $truthDays[$day] = self::dayTruth($result['stats']);
            foreach ([self::T_HIT => 'hits', self::T_VISIT => 'visits', self::T_LANDING => 'landings'] as $t => $k) {
                foreach ($result[$k] as $row) {
                    $buffers[$t][] = $row;
                }
                $this->flush($connection, $t, $buffers[$t], false);
            }
        }
        foreach (array_keys($buffers) as $table) {
            $this->flush($connection, $table, $buffers[$table], true);
        }
        $this->say($progress, sprintf('Generated %d day(s) of simulated traffic.', $days));

        $agents = $agentSessions > 0 ? new AgentGenerator($seed, $storeId, $agentSessions) : null;
        $agentTotals = $agents !== null ? $this->writeAgentRows($connection, $agents, $generatedDays) : null;
        if ($agentTotals !== null) {
            $this->say($progress, sprintf('Generated %d simulated agent session(s).', $agentTotals['sessions']));
        }
        $agentOrders = 0;
        $orders = $withOrders > 0
            ? $this->attributeOrders($connection, $generator, $storeId, $withOrders, $agents, $agentOrders)
            : 0;
        $planted = null;
        if ($fix !== null && $plan !== null) {
            $planted = $this->plantFix($connection, $storeId, $fix, $plan) + [
                'treated_before' => (int) ($totals['fix_treated_before'] ?? 0),
                'treated_after' => (int) ($totals['fix_treated_after'] ?? 0),
                'untreated_before' => (int) ($totals['fix_control_before'] ?? 0),
                'untreated_after' => (int) ($totals['fix_control_after'] ?? 0),
                'extra_hits' => (int) ($totals['fix_extra_hits'] ?? 0),
            ];
            $this->say($progress, sprintf('Planted applied action #%d (%s).', $planted['action_id'], $fix['name']));
        }
        $candidates = [
            'bot' => $botCandidateId === null ? null : $this->refreshCandidate($connection, $botCandidateId, true),
            'source' => $sourceCandidateId === null
                ? null
                : $this->refreshCandidate($connection, $sourceCandidateId, false),
        ];

        $rolled = $this->rollupDays($connection, $generatedDays, $storeId, $progress);
        $hourly = $this->rollupHours($period['from'], gmdate('Y-m-d H:i:s', $lastDayStart + 23 * 3600), $progress);

        $stopAt = $generator->stopAt();
        $stop = $scenario->stop();
        $botStop = $stop === null || $stopAt === null ? null : [
            'bot_code' => $stop['bot'],
            'series' => HourlyRollupInterface::SERIES_BOT_PREFIX . $stop['bot'],
            'stop_at' => gmdate('Y-m-d H:i:s', $stopAt),
            'removed_hits' => (int) ($totals['stopped_hits'] ?? 0),
        ];
        if ($plantPlan !== null) {
            $plantPlan['extra_fetches'] = (int) ($totals['plant_extra_fetches'] ?? 0);
            unset($plantPlan['boost_paths']);
        }
        $truth = [
            'store' => $storeId,
            'seed' => $seed,
            'first_day' => $period['first_day'],
            'last_day' => $period['last_day'],
            'days' => $days,
            'scale_permille' => $scenario->scalePermille(),
            'landing_sample_permille' => (int) $scenario->get('landing_sample_permille'),
            'hidden' => self::hiddenTruth($scenario->hiddenShare(), $truthDays),
            'bot_stop' => $botStop,
            'plant' => $plantPlan,
            'fix' => $planted,
        ];
        if ($agentTotals !== null) {
            $truth['webmcp'] = $agentTotals + ['orders' => $agentOrders];
        }
        $truthFile = null;
        $truthError = null;
        try {
            $truthFile = $this->truthStore->save($storeId, $truth);
        } catch (\Throwable $e) {
            $truthError = $e->getMessage();
        }

        $summary = [
            'store' => $storeId,
            'seed' => $seed,
            'scale_permille' => $scenario->scalePermille(),
            'first_day' => $period['first_day'],
            'last_day' => $period['last_day'],
            'days' => $days,
            'replaced' => $replaced,
            'hits' => $totals['hits'],
            'live_fetches' => $totals['live_fetches'],
            'visits' => $totals['visits'],
            'landings' => $totals['landings'],
            'ai_clicks' => $totals['clicks'],
            'hidden_clicks' => $totals['hidden'],
            'hidden_landings' => $totals['hidden_sampled'],
            'candidate_hits' => $totals['candidate_hits'],
            'candidate_visits' => $totals['candidate_visits'],
            'bot_candidate' => $candidates['bot'],
            'source_candidate' => $candidates['source'],
            'bot_candidate_ua' => (string) $botCandidate['user_agent'],
            'source_candidate_host' => (string) $sourceCandidate['host'],
            'orders' => $orders,
            'fix' => $planted,
            'rolled_up' => $rolled['rolled'],
            'rollup_skipped' => $rolled['skipped'],
            'rollup_failed' => $rolled['failed'],
            'hourly_rolled' => $hourly['rolled'],
            'hourly_failed' => $hourly['failed'],
            'hidden_share' => $scenario->hiddenShare(),
            'true_hidden_share_permille' => $truth['hidden']['true_share_permille'],
            'bot_stop' => $botStop,
            'plant' => $plantPlan,
            'truth' => $truth,
            'truth_file' => $truthFile,
            'truth_error' => $truthError,
        ];
        if ($agentTotals !== null) {
            // Only runs with --webmcp-sessions get this key: other runs keep their exact summary.
            $summary['webmcp'] = $truth['webmcp'];
        }
        return $summary;
    }

    /**
     * Write the simulated agent (WebMCP) rows of the generated days
     *
     * insertOnDuplicate replaces the counts of a day that is simulated again; real rows (is_simulated = 0)
     * have another primary key and are never touched.
     *
     * @param AdapterInterface $connection
     * @param AgentGenerator $agents
     * @param string[] $days
     * @return array{sessions: int, calls: int, errors: int, rows: int, tools: array<string, array<string, int>>}
     */
    private function writeAgentRows(AdapterInterface $connection, AgentGenerator $agents, array $days): array
    {
        $totals = ['sessions' => 0, 'calls' => 0, 'errors' => 0, 'rows' => 0, 'tools' => []];
        $buffer = [];
        foreach ($agents->sessionsPerDay($days) as $day => $sessions) {
            foreach ($agents->dayRows((string) $day, $sessions) as $row) {
                $buffer[] = $row;
                $totals['sessions'] += $row['sessions'];
                $totals['calls'] += $row['calls'];
                $totals['errors'] += $row['errors'];
                $totals['rows']++;
                $tool = $row['tool'];
                $totals['tools'][$tool] = [
                    'calls' => ($totals['tools'][$tool]['calls'] ?? 0) + $row['calls'],
                    'errors' => ($totals['tools'][$tool]['errors'] ?? 0) + $row['errors'],
                    'sessions' => ($totals['tools'][$tool]['sessions'] ?? 0) + $row['sessions'],
                ];
            }
        }
        foreach (array_chunk($buffer, self::CHUNK_SIZE) as $chunk) {
            $connection->insertOnDuplicate(
                $this->table(self::T_AGENT_DAILY),
                $chunk,
                ['calls', 'errors', 'sessions']
            );
        }
        return $totals;
    }

    /**
     * Planted truth of one generated day (what the hidden-traffic estimator should find)
     *
     * Confirmed = catalogue-source AI visits (referrer or utm; planted discovery candidates left out),
     * direct_visits = the confirmed visits that do not follow a live fetch.
     *
     * @param array<string, int> $stats TrafficGenerator::generateDay() stats
     * @return array<string, int>
     */
    public static function dayTruth(array $stats): array
    {
        $confirmed = (int) $stats['visits'] - (int) $stats['candidate_visits'];
        return [
            'ai_clicks' => (int) $stats['clicks'],
            'hidden' => (int) $stats['hidden'],
            'hidden_sampled' => (int) $stats['hidden_sampled'],
            'confirmed' => $confirmed,
            'direct_visits' => $confirmed - ((int) $stats['clicks'] - (int) $stats['hidden']),
            'candidate_visits' => (int) $stats['candidate_visits'],
            'landings' => (int) $stats['landings'],
        ];
    }

    /**
     * Hidden-traffic truth of a run: per day, totals and the share actually reached
     *
     * @param int|null $plannedShare Percent from --hidden-share, null for the 1.0 behaviour
     * @param array<string, array<string, int>> $days day => dayTruth()
     * @return array<string, mixed>
     */
    public static function hiddenTruth(?int $plannedShare, array $days): array
    {
        $totals = ['ai_clicks' => 0, 'hidden' => 0, 'hidden_sampled' => 0, 'confirmed' => 0, 'direct_visits' => 0];
        foreach ($days as $day) {
            foreach (array_keys($totals) as $key) {
                $totals[$key] += (int) $day[$key];
            }
        }
        $all = $totals['confirmed'] + $totals['hidden'];
        return [
            'mode' => $plannedShare === null ? 'legacy' : 'share',
            'planned_share_percent' => $plannedShare,
            'true_share_permille' => $all > 0 ? intdiv($totals['hidden'] * 1000 * 2 + $all, 2 * $all) : 0,
            'totals' => $totals,
            'days' => $days,
        ];
    }

    /**
     * Pick the products a planted readiness effect boosts (complete structured data)
     *
     * Reads the real sd_complete through ProductFeatureExtractorInterface. Every plant (also "none", the
     * control) records a deterministic ~40% of the products with a feature value as a simulated-only
     * structured-data overlay (SimulatedOverlay; the extractor reports sd_complete = 1.0 for them in
     * simulated mode only), so the gate also works on catalogues where every product has the same real
     * value. Boosted = overlay products plus products whose real value is already complete. Without
     * feature values (extractor not available, or no product qualifies) nothing is boosted and the warning
     * says why.
     *
     * @param AdapterInterface $connection
     * @param int $storeId
     * @param string[] $productPaths
     * @param array{name: string, factor: int, categories: string[]} $plant
     * @param int $seed
     * @return array{name: string, factor: int, categories: string[], products: int, with_feature: int,
     *     overlay: int[], complete: int[], boost_paths: string[], warning: string|null}
     */
    private function planPlant(
        AdapterInterface $connection,
        int $storeId,
        array $productPaths,
        array $plant,
        int $seed
    ): array {
        $result = [
            'name' => (string) $plant['name'],
            'factor' => (int) $plant['factor'],
            'categories' => array_values($plant['categories']),
            'products' => 0,
            'with_feature' => 0,
            'overlay' => [],
            'complete' => [],
            'boost_paths' => [],
            'warning' => null,
        ];
        $byProduct = $this->productPaths($connection, $storeId, $productPaths);
        $result['products'] = count($byProduct);
        $features = [];
        try {
            foreach (array_chunk(array_keys($byProduct), self::FEATURE_CHUNK) as $chunk) {
                foreach ($this->featureExtractor->features($storeId, $chunk, false) as $id => $values) {
                    $features[(int) $id] = $values;
                }
            }
        } catch (\Throwable $e) {
            $result['warning'] = 'The readiness feature extractor failed (' . $e->getMessage() . '): nothing planted.';
            return $result;
        }
        $code = ProductFeatureExtractorInterface::FEATURE_SD_COMPLETE;
        $eligible = [];
        foreach (array_keys($byProduct) as $id) {
            if (isset($features[$id][$code]) && is_numeric($features[$id][$code])) {
                $eligible[] = $id;
            }
        }
        $result['with_feature'] = count($eligible);
        $overlay = SimulatedOverlay::select($eligible, $seed);
        try {
            $this->simulatedOverlay->save($storeId, $seed, $overlay);
        } catch (\Throwable $e) {
            $result['warning'] = 'The simulated structured-data overlay could not be written ('
                . $e->getMessage() . '): nothing planted.';
            return $result;
        }
        $result['overlay'] = $overlay;
        if ($result['factor'] <= 1) {
            return $result;
        }
        $inOverlay = array_flip($overlay);
        foreach ($eligible as $id) {
            if (isset($inOverlay[$id]) || (float) $features[$id][$code] >= self::SD_COMPLETE_MIN) {
                $result['complete'][] = $id;
                $list = $byProduct[$id];
                foreach ($list as $path) {
                    $result['boost_paths'][] = $path;
                }
            }
        }
        if ($result['with_feature'] === 0) {
            $result['warning'] = 'No product has a structured-data feature value (feature extractor not available '
                . 'or the structured-data attributes are missing): nothing planted.';
        } elseif (!$result['complete']) {
            $result['warning'] = 'No product has complete structured data: nothing planted.';
        } elseif (count($result['complete']) === $result['with_feature']) {
            $result['warning'] = 'Every product has complete structured data, so there is no contrast to learn from.';
        }
        return $result;
    }

    /**
     * Product IDs of the store's product paths: product_id => paths (sorted by ID)
     *
     * @param AdapterInterface $connection
     * @param int $storeId
     * @param string[] $productPaths
     * @return array<int, string[]>
     */
    private function productPaths(AdapterInterface $connection, int $storeId, array $productPaths): array
    {
        $known = array_flip($productPaths);
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->table('url_rewrite'), ['entity_id', 'request_path'])
                ->where('store_id = ?', $storeId)
                ->where('redirect_type = ?', 0)
                ->where('entity_type = ?', 'product')
        );
        $byProduct = [];
        foreach ($rows as $row) {
            $path = '/' . ltrim((string) $row['request_path'], '/');
            $id = (int) ($row['entity_id'] ?? 0);
            if ($id > 0 && isset($known[$path])) {
                $byProduct[$id][$path] = $path;
            }
        }
        ksort($byProduct);
        return array_map(static function (array $list): array {
            ksort($list, SORT_STRING);
            return array_values($list);
        }, $byProduct);
    }

    /**
     * Rebuild the simulated hourly slice of the period (alerts and baselines read it)
     *
     * @param string $fromHour
     * @param string $toHour
     * @param callable|null $progress
     * @return array{rolled: int, failed: string|null}
     */
    private function rollupHours(string $fromHour, string $toHour, ?callable $progress): array
    {
        try {
            $rolled = $this->hourlyRollup->rollHours($fromHour, $toHour, true);
        } catch (\Throwable $e) {
            return ['rolled' => 0, 'failed' => $e->getMessage()];
        }
        $this->say($progress, sprintf('Rolled up %d simulated hour slice(s).', $rolled));
        return ['rolled' => $rolled, 'failed' => null];
    }

    /**
     * Remove every simulated row from every module table and re-roll the affected days
     *
     * Rules confirmed in Discovery from a simulated candidate, the truth files and the structured-data
     * overlays are removed as well.
     *
     * @param callable|null $progress
     * @return array<string, mixed> Summary: deleted (table => rows), rules, rolled_up, rollup_skipped, rollup_failed
     * @throws LocalizedException
     */
    public function purge(?callable $progress = null): array
    {
        return $this->purgeScope(null, $progress);
    }

    /**
     * Remove the simulated rows of one store view and re-roll its affected days
     *
     * Only that store view's simulated rows (store_id tables, its simulated order attributions; impacts go
     * with their actions), its truth file and overlay. Simulated candidates, the rules confirmed from them
     * and simulated IP ranges have no store, so they are removed only when no other store keeps simulated
     * raw rows.
     *
     * @param int $storeId
     * @param callable|null $progress
     * @return array<string, mixed> Same summary as purge()
     * @throws LocalizedException
     */
    public function purgeStore(int $storeId, ?callable $progress = null): array
    {
        return $this->purgeScope($storeId, $progress);
    }

    /**
     * Purge every store (null) or one store view
     *
     * @param int|null $storeId
     * @param callable|null $progress
     * @return array<string, mixed>
     * @throws LocalizedException
     */
    private function purgeScope(?int $storeId, ?callable $progress): array
    {
        $this->assertTables();
        $connection = $this->resource->getConnection();
        $affected = $this->affectedDays($connection);
        if ($storeId !== null) {
            $affected = isset($affected[$storeId]) ? [$storeId => $affected[$storeId]] : [];
        }

        $deleted = $storeId === null ? [] : $this->deleteStore($connection, $storeId);
        $rules = 0;
        if ($storeId === null || !$this->hasSimulatedRaw($connection)) {
            $rules = $this->removeSimulatedRules($connection);
            $tables = $storeId === null ? self::SIMULATED_TABLES : self::GLOBAL_TABLES;
            foreach ($tables as $table) {
                $deleted[$table] = (int) $connection->delete($this->table($table), ['is_simulated = ?' => 1]);
            }
        }
        $this->say($progress, sprintf('Deleted %d simulated row(s).', array_sum($deleted)));
        $truthRemoved = false;
        try {
            if ($storeId === null) {
                $truthRemoved = $this->truthStore->clear();
            } else {
                $truthRemoved = $this->truthStore->clearStore($storeId);
                $this->simulatedOverlay->clear($storeId);
            }
        } catch (\Throwable $e) {
            $this->say($progress, 'Could not remove the simulator truth files: ' . $e->getMessage());
        }

        $rolled = 0;
        $skipped = [];
        $failed = [];
        foreach ($affected as $store => $days) {
            $result = $this->rollupDays($connection, $days, (int) $store, $progress);
            $rolled += $result['rolled'];
            $skipped = array_merge($skipped, $result['skipped']);
            $failed = array_merge($failed, $result['failed']);
        }

        return [
            'deleted' => $deleted,
            'rules' => $rules,
            'rolled_up' => $rolled,
            'rollup_skipped' => $skipped,
            'rollup_failed' => $failed,
            'truth_removed' => $truthRemoved,
        ];
    }

    /**
     * Delete the simulated rows of one store view (store-scoped purge; global tables are left alone)
     *
     * @param AdapterInterface $connection
     * @param int $storeId
     * @return array<string, int> table => deleted rows
     */
    private function deleteStore(AdapterInterface $connection, int $storeId): array
    {
        $deleted = [];
        $actionIds = array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->table(self::T_ACTION), ['action_id'])
                ->where('is_simulated = ?', 1)
                ->where('store_id = ?', $storeId)
        ));
        $deleted[self::T_IMPACT] = 0;
        foreach (array_chunk($actionIds, self::CHUNK_SIZE) as $chunk) {
            $deleted[self::T_IMPACT] += (int) $connection->delete($this->table(self::T_IMPACT), [
                'is_simulated = ?' => 1,
                'action_id IN (?)' => $chunk,
            ]);
        }
        $orderIds = array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from(['a' => $this->table(self::T_ORDER)], ['order_id'])
                ->join(['o' => $this->table('sales_order')], 'o.entity_id = a.order_id', [])
                ->where('a.is_simulated = ?', 1)
                ->where('o.store_id = ?', $storeId)
        ));
        $deleted[self::T_ORDER] = 0;
        foreach (array_chunk($orderIds, self::CHUNK_SIZE) as $chunk) {
            $deleted[self::T_ORDER] += (int) $connection->delete($this->table(self::T_ORDER), [
                'is_simulated = ?' => 1,
                'order_id IN (?)' => $chunk,
            ]);
        }
        foreach (self::SIMULATED_TABLES as $table) {
            if (in_array($table, self::UNSCOPED_TABLES, true)) {
                continue;
            }
            $deleted[$table] = (int) $connection->delete($this->table($table), [
                'is_simulated = ?' => 1,
                'store_id = ?' => $storeId,
            ]);
        }
        return $deleted;
    }

    /**
     * Whether any store still has simulated raw rows
     *
     * @param AdapterInterface $connection
     * @return bool
     */
    private function hasSimulatedRaw(AdapterInterface $connection): bool
    {
        foreach (self::RAW_TABLES as $table) {
            $found = $connection->fetchOne(
                $connection->select()
                    ->from($this->table($table), ['n' => new Expression('1')])
                    ->where('is_simulated = ?', 1)
                    ->limit(1)
            );
            if ((int) $found > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Delete the rules confirmed in Discovery from a simulated candidate
     *
     * @param AdapterInterface $connection
     * @return int Rules removed
     */
    private function removeSimulatedRules(AdapterInterface $connection): int
    {
        $candidateIds = array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->table(self::T_CANDIDATE), ['candidate_id'])
                ->where('is_simulated = ?', 1)
        ));
        $rules = 0;
        if ($candidateIds) {
            $ruleIds = $connection->fetchCol(
                $connection->select()
                    ->from($this->table(RuleProvider::TABLE), ['rule_id'])
                    ->where('candidate_id IN (?)', $candidateIds)
            );
            foreach ($ruleIds as $ruleId) {
                $this->ruleWriter->delete((int) $ruleId);
                $rules++;
            }
        }
        return $rules;
    }

    /**
     * Throw when the module schema is not installed
     *
     * @return void
     * @throws LocalizedException
     */
    private function assertTables(): void
    {
        $missing = $this->missingTables();
        if ($missing) {
            throw new LocalizedException(__(
                'The AI Visibility tables do not exist (%1). Install the module with bin/magento setup:upgrade first.',
                implode(', ', $missing)
            ));
        }
    }

    /**
     * Throw unless the store view exists (and is not the admin store)
     *
     * @param AdapterInterface $connection
     * @param int $storeId
     * @return void
     * @throws LocalizedException
     */
    private function assertStore(AdapterInterface $connection, int $storeId): void
    {
        $found = $storeId > 0 ? $connection->fetchOne(
            $connection->select()
                ->from($this->table('store'), ['store_id'])
                ->where('store_id = ?', $storeId)
        ) : false;
        if ($found === false || $found === null) {
            throw new LocalizedException(__('Store view %1 does not exist.', $storeId));
        }
    }

    /**
     * Simulated raw rows of a store in a period
     *
     * @param AdapterInterface $connection
     * @param int $storeId
     * @param array<string, string> $period
     * @return int
     */
    private function countSimulated(AdapterInterface $connection, int $storeId, array $period): int
    {
        $total = 0;
        foreach (self::RAW_TABLES as $table) {
            $total += (int) $connection->fetchOne(
                $connection->select()
                    ->from($this->table($table), ['n' => new Expression('COUNT(*)')])
                    ->where('is_simulated = ?', 1)
                    ->where('store_id = ?', $storeId)
                    ->where('created_at >= ?', $period['from'])
                    ->where('created_at <= ?', $period['to'])
            );
        }
        return $total;
    }

    /**
     * Delete the simulated rows of a store in a period (--force)
     *
     * Simulated order attributions of the store are removed too, so --with-orders can pick again.
     * Candidates are kept (their counters are recomputed after the run).
     *
     * @param AdapterInterface $connection
     * @param int $storeId
     * @param array<string, string> $period
     * @return array<string, int> table => deleted rows
     */
    private function deletePeriod(AdapterInterface $connection, int $storeId, array $period): array
    {
        $deleted = [];
        foreach (self::RAW_TABLES as $table) {
            $deleted[$table] = (int) $connection->delete($this->table($table), [
                'is_simulated = ?' => 1,
                'store_id = ?' => $storeId,
                'created_at >= ?' => $period['from'],
                'created_at <= ?' => $period['to'],
            ]);
        }
        foreach (self::DAILY_TABLES as $table) {
            $deleted[$table] = (int) $connection->delete($this->table($table), [
                'is_simulated = ?' => 1,
                'store_id = ?' => $storeId,
                'day >= ?' => $period['first_day'],
                'day <= ?' => $period['last_day'],
            ]);
        }
        foreach ([self::T_HOURLY, self::T_OVERFLOW_HOURLY] as $table) {
            $deleted[$table] = (int) $connection->delete($this->table($table), [
                'is_simulated = ?' => 1,
                'store_id = ?' => $storeId,
                'hour >= ?' => $period['from'],
                'hour <= ?' => $period['to'],
            ]);
        }
        $agentRows = (int) $connection->delete($this->table(self::T_AGENT_DAILY), [
            'is_simulated = ?' => 1,
            'store_id = ?' => $storeId,
            'day >= ?' => $period['first_day'],
            'day <= ?' => $period['last_day'],
        ]);
        if ($agentRows > 0) {
            // Listed only when there were any, so runs without agent rows report what they always did.
            $deleted[self::T_AGENT_DAILY] = $agentRows;
        }
        $orderIds = $connection->fetchCol(
            $connection->select()
                ->from(['a' => $this->table(self::T_ORDER)], ['order_id'])
                ->join(['o' => $this->table('sales_order')], 'o.entity_id = a.order_id', [])
                ->where('a.is_simulated = ?', 1)
                ->where('o.store_id = ?', $storeId)
        );
        $deleted[self::T_ORDER] = 0;
        foreach (array_chunk($orderIds, self::CHUNK_SIZE) as $chunk) {
            $deleted[self::T_ORDER] += (int) $connection->delete($this->table(self::T_ORDER), [
                'is_simulated = ?' => 1,
                'order_id IN (?)' => array_map('intval', $chunk),
            ]);
        }
        $deleted[self::T_ACTION] = $this->removePlanted($connection, $storeId);
        return $deleted;
    }

    /**
     * Scenario for a run: the given one, else the standard one with the collector's landing sample rate;
     * --scenario plants a fix or a stopping crawler, --hidden-share and --plant their effects
     *
     * @param array<string, mixed> $options
     * @param Scenario|null $scenario
     * @return Scenario
     * @throws LocalizedException unknown scenario or plant name, hidden share out of range
     */
    private function resolveScenario(array $options, ?Scenario $scenario): Scenario
    {
        if ($scenario === null) {
            // Landings are sampled like the collector does it, with the configured rate.
            $rate = max(0, min(100, $this->config->landingSampleRate()));
            $scenario = Scenario::standard((int) $options['scale_permille'])
                ->with(['landing_sample_permille' => 10 * $rate]);
        }
        $name = (string) ($options['scenario'] ?? '');
        if ($name !== '' && $scenario->fix() === null && $scenario->stop() === null) {
            if ($name === Scenario::BOT_STOPS) {
                $scenario = $scenario->withBotStop();
            } elseif (isset(Scenario::FIX_EFFECTS[$name])) {
                $scenario = $scenario->withFix($name, $this->config->verifyWindowDays());
            } else {
                throw new LocalizedException(__(
                    'Unknown scenario "%1". Use one of: %2.',
                    $name,
                    implode(', ', Scenario::SCENARIOS)
                ));
            }
        }
        $share = $options['hidden_share'] ?? null;
        if ($share !== null && $scenario->hiddenShare() === null) {
            if ((int) $share < 0 || (int) $share > 100) {
                throw new LocalizedException(__('The hidden share must be from 0 to 100.'));
            }
            $scenario = $scenario->withHiddenShare((int) $share);
        }
        $plant = (string) ($options['plant'] ?? '');
        if ($plant !== '' && $scenario->plant() === null) {
            if (!isset(Scenario::PLANTS[$plant])) {
                throw new LocalizedException(__(
                    'Unknown plant "%1". Use one of: %2.',
                    $plant,
                    implode(', ', array_keys(Scenario::PLANTS))
                ));
            }
            $scenario = $scenario->withPlant($plant);
        }
        return $scenario;
    }

    /**
     * Pick the treated products of a planted fix and its applied day
     *
     * Products are ranked by how often the generator picks their paths (the first paths of the
     * sorted list form the popular head). Of the 2 x N most popular products every other one is
     * treated, so each treated product has an untreated neighbour with a similar crawl rate that
     * the verification can match as a control.
     *
     * @param AdapterInterface $connection
     * @param int $storeId
     * @param array<string, string[]> $paths
     * @param array<string, mixed> $fix
     * @param string $lastDay
     * @return array{treated: int[], controls: int[], paths: string[], applied_day: string, verify_after: string,
     *     before_from: string}
     * @throws LocalizedException fewer than 6 products with a URL
     */
    private function planFix(AdapterInterface $connection, int $storeId, array $paths, array $fix, string $lastDay): array
    {
        $rank = array_flip($paths['product']);
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->table('url_rewrite'), ['entity_id', 'request_path'])
                ->where('store_id = ?', $storeId)
                ->where('redirect_type = ?', 0)
                ->where('entity_type = ?', 'product')
        );
        $products = [];
        foreach ($rows as $row) {
            $path = '/' . ltrim((string) $row['request_path'], '/');
            $id = (int) $row['entity_id'];
            if ($id <= 0 || !isset($rank[$path])) {
                continue;
            }
            $products[$id]['rank'] = min($products[$id]['rank'] ?? PHP_INT_MAX, $rank[$path]);
            $products[$id]['paths'][$path] = $path;
        }
        $pairs = min((int) $fix['treated'], intdiv(count($products), 2));
        if ($pairs < 3) {
            throw new LocalizedException(__(
                'Scenario %1 needs at least 6 products with a URL in store %2.',
                (string) $fix['name'],
                $storeId
            ));
        }
        uksort($products, static function (int $a, int $b) use ($products): int {
            return [$products[$a]['rank'], $a] <=> [$products[$b]['rank'], $b];
        });
        $treated = [];
        $controls = [];
        $treatedPaths = [];
        $position = 0;
        foreach ($products as $id => $product) {
            if ($position >= 2 * $pairs) {
                break;
            }
            if ($position % 2 === 0) {
                $treated[] = $id;
                foreach ($product['paths'] as $path) {
                    $treatedPaths[] = $path;
                }
            } else {
                $controls[] = $id;
            }
            $position++;
        }
        $window = (int) $fix['window_days'];
        $last = TrafficGenerator::dayStart($lastDay);
        $applied = $last - $window * 86400;
        return [
            'treated' => $treated,
            'controls' => $controls,
            'paths' => $treatedPaths,
            'applied_day' => gmdate('Y-m-d', $applied),
            'verify_after' => gmdate('Y-m-d', $applied + ($window + 1) * 86400),
            'before_from' => gmdate('Y-m-d', $applied - $window * 86400),
        ];
    }

    /**
     * Insert the planted (applied) recommendation and its pending action, flagged as simulated
     *
     * @param AdapterInterface $connection
     * @param int $storeId
     * @param array<string, mixed> $fix
     * @param array<string, mixed> $plan
     * @return array<string, mixed> scenario, effect_permille, rec_id, action_id, applied_day, verify_after,
     *     window_days, treated, controls
     */
    private function plantFix(AdapterInterface $connection, int $storeId, array $fix, array $plan): array
    {
        $this->removePlanted($connection, $storeId);
        $name = (string) $fix['name'];
        $effect = (int) $fix['effect_permille'];
        $subjects = array_map('strval', $plan['treated']);
        $finding = new Finding(
            (string) $fix['rule_code'],
            $storeId,
            (string) $fix['subject_type'],
            self::PLANTED_REF_PREFIX . $name,
            sprintf('Simulated fix (%s): %d products made visible to AI crawlers', $name, count($subjects)),
            [
                'scenario' => $name,
                'planted_effect' => round(1 + $effect / 1000, 3),
                'controls' => array_map('strval', $plan['controls']),
                'simulated' => true,
            ],
            count($subjects),
            50,
            (string) $fix['metric'],
            $subjects
        );
        $evidence = $finding->evidence;
        $evidence[RecommendationRepositoryInterface::EVIDENCE_SUBJECTS] = $finding->subjects;
        $appliedAt = $plan['applied_day'] . ' 12:00:00';
        $recTable = $this->table(self::T_RECOMMENDATION);
        $connection->insert($recTable, [
            'fingerprint' => $finding->fingerprint(),
            'rule_code' => $finding->ruleCode,
            'store_id' => $storeId,
            'subject_type' => $finding->subjectType,
            'subject_ref' => $finding->subjectRef,
            'title' => $finding->title,
            'evidence' => json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'affected_count' => $finding->affectedCount,
            'impact_score' => $finding->impactScore,
            'metric' => $finding->metric,
            'status' => RecommendationRepositoryInterface::STATUS_APPLIED,
            'feedback' => null,
            'first_seen_at' => $plan['before_from'] . ' 04:20:00',
            'last_seen_at' => $appliedAt,
            'status_changed_at' => $appliedAt,
            'is_simulated' => 1,
        ]);
        $recId = (int) $connection->fetchOne(
            $connection->select()
                ->from($recTable, ['rec_id'])
                ->where('fingerprint = ?', $finding->fingerprint())
        );
        $actionTable = $this->table(self::T_ACTION);
        $connection->insert($actionTable, [
            'rec_id' => $recId > 0 ? $recId : null,
            'rule_code' => $finding->ruleCode,
            'store_id' => $storeId,
            'metric' => $finding->metric,
            'subjects' => json_encode($finding->subjects, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'note' => sprintf(
                'Planted by %s --scenario=%s: treated products get %+d%% AI bot hits after the applied day.',
                'panth:aivisibility:simulate',
                $name,
                intdiv($effect, 10)
            ),
            'applied_by' => null,
            'applied_at' => $appliedAt,
            'undone_at' => null,
            'verify_after' => $plan['verify_after'],
            'status' => ActionLogInterface::STATUS_PENDING,
            'is_simulated' => 1,
        ]);
        return [
            'scenario' => $name,
            'effect_permille' => $effect,
            'rec_id' => $recId,
            'action_id' => (int) $connection->fetchOne(
                $connection->select()
                    ->from($actionTable, ['action_id'])
                    ->where('rec_id = ?', $recId)
                    ->where('is_simulated = ?', 1)
                    ->order('action_id DESC')
                    ->limit(1)
            ),
            'applied_day' => $plan['applied_day'],
            'verify_after' => $plan['verify_after'],
            'window_days' => (int) $fix['window_days'],
            'treated' => $plan['treated'],
            'controls' => $plan['controls'],
        ];
    }

    /**
     * Delete the planted recommendations of a store and their simulated actions (impacts cascade)
     *
     * Only simulated rows with a planted fingerprint are touched.
     *
     * @param AdapterInterface $connection
     * @param int $storeId
     * @return int Actions deleted
     */
    private function removePlanted(AdapterInterface $connection, int $storeId): int
    {
        $fingerprints = [];
        foreach (array_keys(Scenario::FIX_EFFECTS) as $name) {
            $fingerprints[] = self::plantedFingerprint($name, $storeId);
        }
        $recIds = array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->table(self::T_RECOMMENDATION), ['rec_id'])
                ->where('is_simulated = ?', 1)
                ->where('fingerprint IN (?)', $fingerprints)
        ));
        if (!$recIds) {
            return 0;
        }
        $actions = (int) $connection->delete($this->table(self::T_ACTION), [
            'is_simulated = ?' => 1,
            'rec_id IN (?)' => $recIds,
        ]);
        $connection->delete($this->table(self::T_RECOMMENDATION), [
            'is_simulated = ?' => 1,
            'rec_id IN (?)' => $recIds,
        ]);
        return $actions;
    }

    /**
     * Fingerprint of the planted recommendation of a scenario (same formula as Finding::fingerprint())
     *
     * @param string $scenario
     * @param int $storeId
     * @return string
     */
    public static function plantedFingerprint(string $scenario, int $storeId): string
    {
        return sha1(NeverCrawledProducts::CODE . '|' . $storeId . '|' . self::PLANTED_REF_PREFIX . $scenario);
    }

    /**
     * Product, category and CMS paths of the store from url_rewrite (direct rewrites only)
     *
     * @param AdapterInterface $connection
     * @param int $storeId
     * @return array<string, string[]> product|category|cms => ['/path', ...] sorted by path
     */
    private function loadPaths(AdapterInterface $connection, int $storeId): array
    {
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->table('url_rewrite'), ['request_path', 'entity_type'])
                ->where('store_id = ?', $storeId)
                ->where('redirect_type = ?', 0)
                ->where('entity_type IN (?)', ['product', 'category', 'cms-page'])
                ->order('request_path ASC')
        );
        $paths = ['product' => [], 'category' => [], 'cms' => []];
        foreach ($rows as $row) {
            $path = '/' . ltrim((string) $row['request_path'], '/');
            if ($path === '/' || strlen($path) > 512 || strpos($path, '?') !== false) {
                continue;
            }
            $kind = $row['entity_type'] === 'cms-page' ? 'cms' : (string) $row['entity_type'];
            $paths[$kind][$path] = $path;
        }
        foreach ($paths as $kind => $list) {
            ksort($list, SORT_STRING);
            $paths[$kind] = array_values($list);
        }
        return $paths;
    }

    /**
     * Candidate ID for a planted candidate, inserting it when missing
     *
     * Returns null (planted candidate skipped) when a real, non-simulated candidate already
     * has the same key, so real discovery data is never changed.
     *
     * @param AdapterInterface $connection
     * @param string $type
     * @param string $keyValue
     * @param string $keyHash
     * @param string $seenAt
     * @return int|null
     */
    private function ensureCandidate(
        AdapterInterface $connection,
        string $type,
        string $keyValue,
        string $keyHash,
        string $seenAt
    ): ?int {
        $table = $this->table(self::T_CANDIDATE);
        $find = $connection->select()
            ->from($table, ['candidate_id', 'is_simulated'])
            ->where('type = ?', $type)
            ->where('key_hash = ?', $keyHash);
        $row = $connection->fetchRow($find);
        if (!$row) {
            $connection->insert($table, [
                'type' => $type,
                'key_hash' => $keyHash,
                'key_value' => substr($keyValue, 0, 512),
                'first_seen' => $seenAt,
                'last_seen' => $seenAt,
                'hits' => 0,
                'llms_fetches' => 0,
                'robots_fetches' => 0,
                'evidence' => 0,
                'status' => 'new',
                'is_simulated' => 1,
            ]);
            $row = $connection->fetchRow($find);
        }
        if (!$row || (int) $row['is_simulated'] !== 1) {
            return null;
        }
        return (int) $row['candidate_id'];
    }

    /**
     * Recompute a planted candidate's counters from all its simulated rows
     *
     * @param AdapterInterface $connection
     * @param int $candidateId
     * @param bool $isBot
     * @return int Candidate ID
     */
    private function refreshCandidate(AdapterInterface $connection, int $candidateId, bool $isBot): int
    {
        $code = \Panth\AiVisibility\Api\HitWriterInterface::CANDIDATE_PREFIX . $candidateId;
        if ($isBot) {
            $stats = $connection->fetchRow(
                $connection->select()
                    ->from($this->table(self::T_HIT), [
                        'hits' => new Expression('COUNT(*)'),
                        'llms' => new Expression("SUM(path = '/llms.txt')"),
                        'robots' => new Expression("SUM(path = '/robots.txt')"),
                        'first_seen' => new Expression('MIN(created_at)'),
                        'last_seen' => new Expression('MAX(created_at)'),
                    ])
                    ->where('bot_code = ?', $code)
                    ->where('is_simulated = ?', 1)
            );
        } else {
            $stats = $connection->fetchRow(
                $connection->select()
                    ->from($this->table(self::T_VISIT), [
                        'hits' => new Expression('COUNT(*)'),
                        'first_seen' => new Expression('MIN(created_at)'),
                        'last_seen' => new Expression('MAX(created_at)'),
                    ])
                    ->where('source_code = ?', $code)
                    ->where('is_simulated = ?', 1)
            );
        }
        $data = [
            'hits' => (int) ($stats['hits'] ?? 0),
            'llms_fetches' => (int) ($stats['llms'] ?? 0),
            'robots_fetches' => (int) ($stats['robots'] ?? 0),
        ];
        if (!empty($stats['first_seen'])) {
            $data['first_seen'] = (string) $stats['first_seen'];
            $data['last_seen'] = (string) $stats['last_seen'];
        }
        $connection->update(
            $this->table(self::T_CANDIDATE),
            $data,
            ['candidate_id = ?' => $candidateId, 'is_simulated = ?' => 1]
        );
        return $candidateId;
    }

    /**
     * Attribute up to $limit of the store's newest orders that have no attribution row yet
     *
     * With simulated agent sessions a small, per-order seeded share (never more orders than sessions)
     * gets channel webmcp instead of a referral; the referral rows of the other orders stay the same.
     *
     * @param AdapterInterface $connection
     * @param TrafficGenerator $generator
     * @param int $storeId
     * @param int $limit
     * @param AgentGenerator|null $agents Null without --webmcp-sessions
     * @param int $agentOrders Set to the number of webmcp rows
     * @return int Orders attributed
     */
    private function attributeOrders(
        AdapterInterface $connection,
        TrafficGenerator $generator,
        int $storeId,
        int $limit,
        ?AgentGenerator $agents = null,
        int &$agentOrders = 0
    ): int {
        $orders = $connection->fetchAll(
            $connection->select()
                ->from(['o' => $this->table('sales_order')], ['entity_id', 'created_at'])
                ->joinLeft(['a' => $this->table(self::T_ORDER)], 'a.order_id = o.entity_id', [])
                ->where('a.order_id IS NULL')
                ->where('o.store_id = ?', $storeId)
                ->order(['o.created_at DESC', 'o.entity_id DESC'])
                ->limit($limit)
        );
        $rows = [];
        foreach ($orders as $order) {
            $orderTs = (new \DateTimeImmutable((string) $order['created_at'], new \DateTimeZone('UTC')))
                ->getTimestamp();
            $orderId = (int) $order['entity_id'];
            if ($agents !== null && $agentOrders < $agents->sessions() && $agents->isAgentOrder($orderId)) {
                $rows[] = $agents->orderAttribution($orderId, $orderTs);
                $agentOrders++;
                continue;
            }
            $rows[] = $generator->orderAttribution($orderId, $orderTs);
        }
        foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
            // ON DUPLICATE KEY UPDATE order_id = order_id: a real row written meanwhile stays untouched.
            $connection->insertOnDuplicate($this->table(self::T_ORDER), $chunk, ['order_id']);
        }
        return count($rows);
    }

    /**
     * Re-roll days through RollupInterface, skipping days where that would lose real data
     *
     * @param AdapterInterface $connection
     * @param string[] $days
     * @param int|null $storeId
     * @param callable|null $progress
     * @return array{rolled: int, skipped: string[], failed: string[]}
     */
    private function rollupDays(AdapterInterface $connection, array $days, ?int $storeId, ?callable $progress): array
    {
        sort($days, SORT_STRING);
        $days = array_values(array_unique($days));
        // RollupInterface::rollupDay() works per (store, is_simulated) slice and never rebuilds real rows
        // whose raw rows were pruned, so every day can be rolled up; "skipped" stays for the output format.
        $rolled = 0;
        $skipped = [];
        $failed = [];
        foreach ($days as $day) {
            $attempt = 0;
            while (true) {
                try {
                    $this->rollup->rollupDay($day, $storeId);
                    $rolled++;
                    break;
                } catch (\Throwable $e) {
                    // A concurrent rollup (cron) can deadlock on the same day: retry a few times.
                    if (++$attempt < self::ROLLUP_ATTEMPTS && self::isRetryable($e)) {
                        continue;
                    }
                    $failed[] = $day . ': ' . $e->getMessage();
                    break;
                }
            }
        }
        $this->say($progress, sprintf('Rolled up %d day(s).', $rolled));
        return ['rolled' => $rolled, 'skipped' => $skipped, 'failed' => $failed];
    }

    /**
     * Whether a database error is a deadlock or lock wait timeout (safe to retry the whole day)
     *
     * @param \Throwable $e
     * @return bool
     */
    public static function isRetryable(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $message = $current->getMessage();
            if (stripos($message, 'deadlock') !== false
                || stripos($message, 'lock wait timeout') !== false
                || str_contains($message, '1213')
                || str_contains($message, '1205')
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Days that have real daily rows but no real raw rows any more (raw rows pruned); informational
     *
     * @param AdapterInterface $connection
     * @param string[] $days Sorted
     * @param int|null $storeId
     * @return array<string, true>
     */
    public function unsafeDays(AdapterInterface $connection, array $days, ?int $storeId): array
    {
        $first = reset($days);
        $last = end($days);
        $pairs = [
            [self::T_CRAWL_DAILY, self::T_HIT],
            [self::T_VISIT_DAILY, self::T_VISIT],
        ];
        $unsafe = [];
        foreach ($pairs as [$dailyTable, $rawTable]) {
            $daily = $connection->select()
                ->distinct()
                ->from($this->table($dailyTable), ['day'])
                ->where('is_simulated = ?', 0)
                ->where('day >= ?', $first)
                ->where('day <= ?', $last);
            $raw = $connection->select()
                ->distinct()
                ->from($this->table($rawTable), ['d' => new Expression('DATE(created_at)')])
                ->where('is_simulated = ?', 0)
                ->where('created_at >= ?', $first . ' 00:00:00')
                ->where('created_at <= ?', $last . ' 23:59:59');
            if ($storeId !== null) {
                $daily->where('store_id = ?', $storeId);
                $raw->where('store_id = ?', $storeId);
            }
            $withRaw = array_flip(array_map('strval', $connection->fetchCol($raw)));
            foreach ($connection->fetchCol($daily) as $day) {
                $day = (string) $day;
                if (!isset($withRaw[$day]) && in_array($day, $days, true)) {
                    $unsafe[$day] = true;
                }
            }
        }
        return $unsafe;
    }

    /**
     * Days with simulated rows, per store: store_id => ['Y-m-d', ...]
     *
     * @param AdapterInterface $connection
     * @return array<int, string[]>
     */
    private function affectedDays(AdapterInterface $connection): array
    {
        $affected = [];
        $selects = [];
        foreach (self::RAW_TABLES as $table) {
            $selects[] = $connection->select()
                ->distinct()
                ->from($this->table($table), ['store_id', 'day' => new Expression('DATE(created_at)')])
                ->where('is_simulated = ?', 1);
        }
        foreach (self::DAILY_TABLES as $table) {
            $selects[] = $connection->select()
                ->distinct()
                ->from($this->table($table), ['store_id', 'day'])
                ->where('is_simulated = ?', 1);
        }
        foreach ($selects as $select) {
            foreach ($connection->fetchAll($select) as $row) {
                $affected[(int) $row['store_id']][(string) $row['day']] = (string) $row['day'];
            }
        }
        ksort($affected);
        return array_map('array_values', $affected);
    }

    /**
     * Insert buffered rows in chunks of CHUNK_SIZE (all of them when $all)
     *
     * @param AdapterInterface $connection
     * @param string $table
     * @param array $buffer Emptied as rows are written
     * @param bool $all
     * @return void
     */
    private function flush(AdapterInterface $connection, string $table, array &$buffer, bool $all): void
    {
        while (count($buffer) >= self::CHUNK_SIZE || ($all && $buffer)) {
            $chunk = array_splice($buffer, 0, self::CHUNK_SIZE);
            $connection->insertMultiple($this->table($table), $chunk);
        }
    }

    /**
     * Resolved table name
     *
     * @param string $name
     * @return string
     */
    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }

    /**
     * Send a progress line
     *
     * @param callable|null $progress
     * @param string $line
     * @return void
     */
    private function say(?callable $progress, string $line): void
    {
        if ($progress !== null) {
            $progress($line);
        }
    }
}
