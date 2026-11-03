<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\ActionLogInterface;
use Panth\AiVisibility\Api\EffectivenessInterface;
use Panth\AiVisibility\Api\ImpactCalculatorInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Model\Config;
use Psr\Log\LoggerInterface;

/**
 * Effectiveness of each recommendation rule on a store view, learned from verified fixes.
 *
 * Every verified action (manual or auto) of the store view counts with its final verdict; "insufficient"
 * verdicts, pending and undone actions are ignored. With a Beta(2, 2) prior the share of fixes that
 * helped is p = (helped + 2) / (helped + no_effect + worse + 4), so "worse" counts against the rule like
 * "no effect". The ranking multiplier is clamp(2p, 0.5, 1.5): 1.0 without verdicts, 1.2 after one fix
 * that helped, 0.8 after one that did not, 1.25 for 3 helped / 1 no effect, 0.5 at the earliest after 4
 * fixes that did not help.
 *
 * learn() stores the verdict counts per rule as model "effectiveness" (ModelStore, versioned). A run whose
 * counts equal the active version writes nothing, so nightly runs do not use up the rollback history.
 * multiplier() reads the ACTIVE version only: after a Reset (or before the first run) every rule is 1.0
 * again, a Rollback restores the previous counts. stats() always shows the current verdict counts (the
 * facts behind "Worked on this store: X of Y verified fixes") next to the multiplier in use.
 * Both return the neutral 1.0 when ranking/learn_from_verdicts is off. Real rows only, except for
 * learn(simulated: true), which reads and writes the simulated slice (CLI previews and tests).
 */
class Effectiveness implements EffectivenessInterface
{
    /**
     * Beta prior: pseudo-counts of "helped" and of "did not help"
     */
    public const PRIOR_HELPED = 2;
    public const PRIOR_NOT_HELPED = 2;

    /**
     * Verified fixes a store view needs before the model is active
     */
    public const MIN_VERDICTS = 1;

    /**
     * Verdicts that count (insufficient never does)
     */
    public const COUNTED_VERDICTS = [
        ImpactCalculatorInterface::VERDICT_HELPED,
        ImpactCalculatorInterface::VERDICT_NO_EFFECT,
        ImpactCalculatorInterface::VERDICT_WORSE,
    ];

    /**
     * Verdict counts per store view and slice: "storeId|sim" => rule code => counts
     *
     * @var array<string, array<string, array{helped: int, no_effect: int, worse: int}>>
     */
    private array $counts = [];

    /**
     * @param ResourceConnection $resource
     * @param ModelStoreInterface $modelStore
     * @param Config $config
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ModelStoreInterface $modelStore,
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Ranking multiplier for verdict counts (Beta(2, 2) prior, clamped to 0.5-1.5)
     *
     * @param int $helped
     * @param int $noEffect
     * @param int $worse
     * @return float
     */
    public static function multiplierFor(int $helped, int $noEffect, int $worse): float
    {
        $helped = max(0, $helped);
        $total = $helped + max(0, $noEffect) + max(0, $worse);
        if ($total === 0) {
            return 1.0;
        }
        $p = ($helped + self::PRIOR_HELPED) / ($total + self::PRIOR_HELPED + self::PRIOR_NOT_HELPED);
        return max(self::MIN_MULTIPLIER, min(self::MAX_MULTIPLIER, 2 * $p));
    }

    /**
     * @inheritdoc
     */
    public function learn(?int $storeId = null, bool $dryRun = false, bool $simulated = false): array
    {
        $summary = [];
        foreach ($this->storeIds($storeId, $simulated) as $id) {
            try {
                $summary[$id] = $this->learnStore($id, $dryRun, $simulated);
            } catch (\Throwable $e) {
                $this->logger->warning(sprintf(
                    'Panth AI Visibility: effectiveness learning failed for store %d: %s',
                    $id,
                    $e->getMessage()
                ));
                $summary[$id] = [
                    'store_id' => $id,
                    'status' => self::STATUS_SKIPPED,
                    'version' => null,
                    'data_points' => 0,
                    'needed' => 0,
                    'message' => (string)__('Skipped - the verdicts could not be read.'),
                    'details' => [],
                ];
            }
        }
        return $summary;
    }

    /**
     * @inheritdoc
     */
    public function multiplier(string $ruleCode, int $storeId): float
    {
        try {
            if (!$this->config->rankingLearnFromVerdicts()) {
                return 1.0;
            }
            $model = $this->modelStore->active(ModelStoreInterface::MODEL_EFFECTIVENESS, $storeId);
            $rule = $model['params']['rules'][$ruleCode] ?? null;
            if (!is_array($rule)) {
                return 1.0;
            }
            return self::multiplierFor(
                (int)($rule['helped'] ?? 0),
                (int)($rule['no_effect'] ?? 0),
                (int)($rule['worse'] ?? 0)
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Panth AI Visibility: effectiveness multiplier failed: ' . $e->getMessage());
            return 1.0;
        }
    }

    /**
     * @inheritdoc
     */
    public function stats(string $ruleCode, int $storeId): array
    {
        $counts = ['helped' => 0, 'no_effect' => 0, 'worse' => 0];
        try {
            $counts = $this->verdictCounts($storeId, false)[$ruleCode] ?? $counts;
        } catch (\Throwable $e) {
            $this->logger->warning('Panth AI Visibility: effectiveness stats failed: ' . $e->getMessage());
        }
        return [
            'helped' => $counts['helped'],
            'no_effect' => $counts['no_effect'],
            'worse' => $counts['worse'],
            'verified' => $counts['helped'] + $counts['no_effect'] + $counts['worse'],
            'multiplier' => $this->multiplier($ruleCode, $storeId),
        ];
    }

    /**
     * Learn one store view
     *
     * @param int $storeId
     * @param bool $dryRun
     * @param bool $simulated
     * @return array
     */
    private function learnStore(int $storeId, bool $dryRun, bool $simulated): array
    {
        unset($this->counts[$storeId . '|' . (int)$simulated]);
        $rules = [];
        $verified = 0;
        foreach ($this->verdictCounts($storeId, $simulated) as $code => $counts) {
            $total = $counts['helped'] + $counts['no_effect'] + $counts['worse'];
            $rules[$code] = $counts + [
                'verified' => $total,
                'multiplier' => round(
                    self::multiplierFor($counts['helped'], $counts['no_effect'], $counts['worse']),
                    4
                ),
            ];
            $verified += $total;
        }
        ksort($rules);
        $params = ['prior' => [self::PRIOR_HELPED, self::PRIOR_NOT_HELPED], 'rules' => $rules];
        $active = $verified >= self::MIN_VERDICTS;
        $needed = $active ? 0 : self::MIN_VERDICTS - $verified;
        $result = [
            'store_id' => $storeId,
            'status' => $active ? self::STATUS_ACTIVE : self::STATUS_LEARNING,
            'version' => null,
            'data_points' => $verified,
            'needed' => $needed,
            'message' => $active
                ? (string)__('Active - %1 verified fix(es) across %2 rule(s)', $verified, count($rules))
                : (string)__('Learning - needs %1 more verified fix(es); every rule keeps its normal rank', $needed),
            'details' => ['rules' => $rules],
        ];
        if ($dryRun) {
            return $result;
        }
        $code = ModelStoreInterface::MODEL_EFFECTIVENESS;
        $current = $this->modelStore->current($code, $storeId, $simulated);
        $held = ModelStore::holdEnd(
            $this->modelStore->list($code, $storeId, $simulated, ModelStoreInterface::KEEP_VERSIONS + 1),
            gmdate('Y-m-d H:i:s')
        );
        if ($held !== null) {
            // A merchant Reset / Rollback is kept until the hold ends; nothing new is stored meanwhile.
            $result['version'] = $current !== null ? (int)($current['version'] ?? 0) : null;
            $result['message'] = (string)__(
                'Kept as set by the reset or rollback until %1 UTC; the nightly run learns again after that.',
                $held
            );
            return $result;
        }
        if ($current !== null
            && ($current['status'] ?? '') === ($active ? self::STATUS_ACTIVE : self::STATUS_LEARNING)
            && ($current['params']['rules'] ?? null) == $rules
        ) {
            // Nothing new since the version in use: keep it (and the rollback history).
            $result['version'] = (int)($current['version'] ?? 0);
            $result['message'] .= ' ' . __('(no new verdicts)');
            return $result;
        }
        $result['version'] = $this->modelStore->save(
            $code,
            $storeId,
            $active ? self::STATUS_ACTIVE : self::STATUS_LEARNING,
            $params,
            ['verified' => $verified, 'rules' => count($rules), 'needed' => $needed],
            $verified,
            $needed,
            $simulated
        );
        return $result;
    }

    /**
     * Verdict counts per rule of verified actions on a store view (cached per process)
     *
     * @param int $storeId
     * @param bool $simulated
     * @return array<string, array{helped: int, no_effect: int, worse: int}>
     */
    private function verdictCounts(int $storeId, bool $simulated): array
    {
        $key = $storeId . '|' . (int)$simulated;
        if (isset($this->counts[$key])) {
            return $this->counts[$key];
        }
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(
                ['a' => $this->resource->getTableName(ActionLogInterface::TABLE)],
                ['rule_code' => 'a.rule_code']
            )
            ->join(
                ['i' => $this->resource->getTableName(ImpactCalculatorInterface::TABLE)],
                'i.action_id = a.action_id',
                ['verdict' => 'i.verdict', 'n' => new Expression('COUNT(*)')]
            )
            ->where('a.store_id = ?', $storeId)
            ->where('a.status = ?', ActionLogInterface::STATUS_VERIFIED)
            ->where('a.undone_at IS NULL')
            ->where('a.is_simulated = ?', $simulated ? 1 : 0)
            ->where('i.verdict IN (?)', self::COUNTED_VERDICTS)
            ->group(['a.rule_code', 'i.verdict']);
        $out = [];
        foreach ($connection->fetchAll($select) as $row) {
            $code = (string)($row['rule_code'] ?? '');
            $verdict = (string)($row['verdict'] ?? '');
            if ($code === '' || !in_array($verdict, self::COUNTED_VERDICTS, true)) {
                continue;
            }
            $out[$code] ??= ['helped' => 0, 'no_effect' => 0, 'worse' => 0];
            $out[$code][$verdict] += (int)($row['n'] ?? 0);
        }
        ksort($out);
        return $this->counts[$key] = $out;
    }

    /**
     * Store views to learn: the requested one, else every active store view with the module enabled
     * plus any store view that has verified actions in the slice
     *
     * @param int|null $storeId
     * @param bool $simulated
     * @return int[]
     */
    private function storeIds(?int $storeId, bool $simulated): array
    {
        if ($storeId !== null) {
            return [max(0, $storeId)];
        }
        $ids = [];
        foreach ($this->storeManager->getStores(false) as $store) {
            $id = (int)$store->getId();
            if ($id > 0 && (bool)$store->getIsActive() && $this->config->isEnabled($id)) {
                $ids[$id] = true;
            }
        }
        $connection = $this->resource->getConnection();
        $withVerdicts = $connection->fetchCol(
            $connection->select()
                ->distinct(true)
                ->from(['a' => $this->resource->getTableName(ActionLogInterface::TABLE)], ['a.store_id'])
                ->where('a.status = ?', ActionLogInterface::STATUS_VERIFIED)
                ->where('a.is_simulated = ?', $simulated ? 1 : 0)
        );
        foreach ($withVerdicts as $id) {
            $ids[(int)$id] = true;
        }
        $ids = array_keys($ids);
        sort($ids);
        return $ids;
    }
}
