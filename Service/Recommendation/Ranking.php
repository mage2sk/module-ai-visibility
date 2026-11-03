<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Recommendation;

use Magento\Framework\App\ResourceConnection;
use Panth\AiVisibility\Api\EffectivenessInterface;
use Panth\AiVisibility\Api\RecommendationRepositoryInterface;
use Psr\Log\LoggerInterface;

/**
 * The one ranking of open recommendations, used by every list: the recommendations page and dashboard card
 * (Repository::listOpen()), the weekly email and the auto-action candidates (Runner).
 *
 * rank = impact_score
 *        x feedback factor (Repository::FEEDBACK_FACTOR while the merchant marked a recommendation of the
 *          same rule and store view "not useful" in the last Repository::FEEDBACK_DAYS days, else 1)
 *        x effectiveness multiplier of the rule on the store view (0.5-1.5 from verified fixes, see
 *          EffectivenessInterface::multiplier(); always 1.0 when ranking/learn_from_verdicts is off)
 * Engine::runStore() computes the same product in PHP to decide which findings are kept.
 *
 * expression() returns the rank as SQL on the recommendation alias "r". The multipliers live in the
 * versioned effectiveness model, not in a table, so they are looked up for the (rule, store view) pairs
 * of the open rows and inlined as a CASE: numbers are formatted, rule codes are bound. When the lookup
 * fails every multiplier counts as 1.0 (logged), so the lists still work.
 */
class Ranking
{
    /**
     * Bind name of the feedback window start
     */
    public const BIND_SINCE = 'since';

    /**
     * Prefix of the bound rule codes of the multiplier CASE
     */
    private const BIND_RULE = 'rank_rule';

    /**
     * @param ResourceConnection $resource
     * @param EffectivenessInterface $effectiveness
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EffectivenessInterface $effectiveness,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * SQL expression of the rank of row alias "r"; adds its bind values to $bind
     *
     * @param array $bind
     * @param int|null $storeId only open rows of this store view need multipliers (null = all)
     * @param bool $simulated slice of the ranked rows
     * @param int|null $now UTC timestamp (default: now)
     * @return string
     */
    public function expression(array &$bind, ?int $storeId = null, bool $simulated = false, ?int $now = null): string
    {
        $bind[self::BIND_SINCE] = gmdate(
            'Y-m-d H:i:s',
            ($now ?? time()) - Repository::FEEDBACK_DAYS * 86400
        );
        $feedback = 'CASE WHEN EXISTS (SELECT 1 FROM ' . $this->table() . ' AS f'
            . ' WHERE f.rule_code = r.rule_code AND f.store_id = r.store_id AND f.feedback = '
            . RecommendationRepositoryInterface::FEEDBACK_NOT_USEFUL . ' AND f.is_simulated = 0'
            . ' AND COALESCE(f.feedback_at, f.status_changed_at, f.last_seen_at) >= :' . self::BIND_SINCE . ') THEN '
            . Repository::FEEDBACK_FACTOR . ' ELSE 1 END';
        $multiplier = $this->multiplierCase($bind, $storeId, $simulated);
        return '(r.impact_score * ' . $feedback . ($multiplier === '' ? '' : ' * ' . $multiplier) . ')';
    }

    /**
     * Effectiveness multipliers per (rule, store view): rule|store => multiplier, only those other than 1.0
     *
     * @param int|null $storeId
     * @param bool $simulated
     * @return array<string, array{rule: string, store: int, multiplier: float}>
     */
    public function multipliers(?int $storeId = null, bool $simulated = false): array
    {
        $out = [];
        try {
            $bind = [
                'rank_status' => RecommendationRepositoryInterface::STATUS_OPEN,
                'rank_simulated' => $simulated ? 1 : 0,
            ];
            $sql = 'SELECT DISTINCT rule_code, store_id FROM ' . $this->table()
                . ' WHERE status = :rank_status AND is_simulated = :rank_simulated';
            if ($storeId !== null) {
                $sql .= ' AND store_id = :rank_store';
                $bind['rank_store'] = $storeId;
            }
            foreach ($this->resource->getConnection()->fetchAll($sql, $bind) as $row) {
                $rule = (string)($row['rule_code'] ?? '');
                $store = (int)($row['store_id'] ?? 0);
                if ($rule === '' || isset($out[$rule . '|' . $store])) {
                    continue;
                }
                $multiplier = max(
                    EffectivenessInterface::MIN_MULTIPLIER,
                    min(EffectivenessInterface::MAX_MULTIPLIER, $this->effectiveness->multiplier($rule, $store))
                );
                if (abs($multiplier - 1.0) > 1e-9) {
                    $out[$rule . '|' . $store] = ['rule' => $rule, 'store' => $store, 'multiplier' => $multiplier];
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Panth AI Visibility: ranking multipliers could not be read, using 1.0: ' . $e->getMessage()
            );
            return [];
        }
        ksort($out);
        return $out;
    }

    /**
     * CASE of the multipliers other than 1.0 ('' when all are 1.0)
     *
     * @param array $bind
     * @param int|null $storeId
     * @param bool $simulated
     * @return string
     */
    private function multiplierCase(array &$bind, ?int $storeId, bool $simulated): string
    {
        $whens = [];
        foreach (array_values($this->multipliers($storeId, $simulated)) as $i => $entry) {
            $bind[self::BIND_RULE . $i] = $entry['rule'];
            $whens[] = sprintf(
                'WHEN r.store_id = %d AND r.rule_code = :%s%d THEN %.6F',
                $entry['store'],
                self::BIND_RULE,
                $i,
                $entry['multiplier']
            );
        }
        return $whens === [] ? '' : 'CASE ' . implode(' ', $whens) . ' ELSE 1 END';
    }

    /**
     * Recommendation table (prefixed)
     *
     * @return string
     */
    private function table(): string
    {
        return $this->resource->getTableName(RecommendationRepositoryInterface::TABLE);
    }
}
