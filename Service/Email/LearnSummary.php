<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Email;

use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\AlertRepositoryInterface;
use Panth\AiVisibility\Api\HiddenTrafficEstimatorInterface;
use Panth\AiVisibility\Api\LearnerInterface;
use Panth\AiVisibility\Api\ReadinessModelInterface;
use Panth\AiVisibility\Service\Report\CatalogLookup;
use Panth\AiVisibility\ViewModel\Learn\LearnPresenter;

/**
 * The 1.2 sections of the weekly summary: open alerts (with the store view name when there are several),
 * the hidden AI traffic estimate of the email week (kept apart from confirmed visits) and AI readiness
 * (lowest-scoring products, what matters). Real data only, all store views.
 *
 * Returns raw text; WeeklySummaryFormatter escapes it.
 */
class LearnSummary
{
    public const MAX_ALERTS = 5;
    public const MAX_PRODUCTS = 3;

    /**
     * Products read per store view to find the lowest scores over all store views
     */
    private const PRODUCTS_PER_STORE = 3;

    /**
     * @param AlertRepositoryInterface $alerts
     * @param HiddenTrafficEstimatorInterface $hidden
     * @param ReadinessModelInterface $readiness
     * @param StoreManagerInterface $storeManager
     * @param CatalogLookup $catalogLookup
     * @param LearnPresenter $presenter
     */
    public function __construct(
        private readonly AlertRepositoryInterface $alerts,
        private readonly HiddenTrafficEstimatorInterface $hidden,
        private readonly ReadinessModelInterface $readiness,
        private readonly StoreManagerInterface $storeManager,
        private readonly CatalogLookup $catalogLookup,
        private readonly LearnPresenter $presenter
    ) {
    }

    /**
     * Open (and acknowledged) alerts: count and the newest ones in plain words
     *
     * @return array{open: int, items: array<int, array{title: string, text: string, status: string}>}
     */
    public function alerts(): array
    {
        $counts = $this->alerts->counts();
        $names = $this->storeNames();
        $items = [];
        foreach ($this->alerts->listOpen(null, self::MAX_ALERTS) as $alert) {
            if (!is_array($alert)) {
                continue;
            }
            $title = $this->presenter->alertTitle($alert);
            $store = count($names) > 1 ? ($names[(int)($alert['store_id'] ?? 0)] ?? '') : '';
            $items[] = [
                'title' => $store !== '' ? (string)__('%1 (%2)', $title, $store) : $title,
                'text' => $this->presenter->alertSentence($alert),
                'status' => $this->presenter->alertStatusLabel((string)($alert['status'] ?? '')),
            ];
        }
        return [
            'open' => max(0, (int)($counts[AlertRepositoryInterface::STATUS_OPEN] ?? 0))
                + max(0, (int)($counts[AlertRepositoryInterface::STATUS_ACKNOWLEDGED] ?? 0)),
            'items' => $items,
        ];
    }

    /**
     * Confirmed AI visits and the separate hidden estimate of the last N complete days (the email week),
     * summed over store views (the estimate only from store views whose model is active). covered = whether
     * any active store view has an estimate for those days. has_range = a likely range exists for exactly this
     * estimate (one store view has estimate rows and its model has a range for those days; ranges of several
     * store views or model versions cannot be added up); without it low = high = estimated.
     *
     * @param int $days
     * @return array{active: bool, needed: int, confirmed: int, estimated: int, low: int, high: int, covered: bool,
     *     has_range: bool, reliable: bool, covered_days: int, days: int}
     */
    public function hidden(int $days): array
    {
        $result = ['active' => false, 'needed' => 0, 'confirmed' => 0, 'estimated' => 0.0, 'low' => 0.0, 'high' => 0.0,
            'covered' => false, 'has_range' => false, 'reliable' => true, 'covered_days' => 0,
            'days' => max(1, min(90, $days))];
        $needed = [];
        $estimates = [];
        foreach ($this->storeIds() as $storeId) {
            $row = $this->hidden->latest($storeId, max(1, min(90, $days)));
            $result['confirmed'] += max(0, (int)($row['confirmed'] ?? 0));
            if ((string)($row['status'] ?? '') !== LearnerInterface::STATUS_ACTIVE) {
                if ((int)($row['needed'] ?? 0) > 0) {
                    $needed[] = (int)$row['needed'];
                }
                continue;
            }
            $result['active'] = true;
            if ((int)($row['covered_days'] ?? 1) > 0) {
                $result['covered'] = true;
                $result['covered_days'] = max($result['covered_days'], (int)($row['covered_days'] ?? $result['days']));
                $estimates[] = $row;
                $result['reliable'] = $result['reliable'] && ($row['reliable'] ?? true) !== false;
            }
            $result['estimated'] += max(0.0, (float)($row['estimated'] ?? 0));
        }
        $result['needed'] = $result['active'] || $needed === [] ? 0 : min($needed);
        $estimated = (int)round($result['estimated']);
        $result['estimated'] = $estimated;
        $result['low'] = $estimated;
        $result['high'] = $estimated;
        if (count($estimates) === 1 && !empty($estimates[0]['has_range']) && $result['reliable']) {
            $result['has_range'] = true;
            $result['low'] = min((int)floor(max(0.0, (float)($estimates[0]['low'] ?? 0))), $estimated);
            $result['high'] = max((int)ceil((float)($estimates[0]['high'] ?? 0)), $estimated);
        }
        return $result;
    }

    /**
     * Lowest-scoring products over all store views and the strongest "what matters" finding
     *
     * @return array{products: array<int, array{name: string, score: int, missing: string}>, matters: string}
     */
    public function readiness(): array
    {
        $scores = [];
        $matters = '';
        foreach ($this->storeIds() as $storeId) {
            foreach ($this->readiness->lowest($storeId, self::PRODUCTS_PER_STORE) as $row) {
                if (is_array($row) && (int)($row['product_id'] ?? 0) > 0) {
                    $scores[] = $row + ['store_id' => $storeId];
                }
            }
            if ($matters === '') {
                foreach ($this->readiness->whatMatters($storeId) as $item) {
                    if (is_array($item) && trim((string)($item['text'] ?? '')) !== '') {
                        $matters = trim((string)$item['text']);
                        break;
                    }
                }
            }
        }
        usort($scores, static fn (array $a, array $b): int => (int)$a['score'] <=> (int)$b['score']);
        $scores = array_slice($scores, 0, self::MAX_PRODUCTS);
        $products = [];
        foreach ($scores as $row) {
            $id = (int)$row['product_id'];
            $names = $this->catalogLookup->entityNames(
                [['entity_type' => 'product', 'entity_id' => $id]],
                (int)$row['store_id']
            );
            $products[] = [
                'name' => (string)($names['product:' . $id] ?? __('Product #%1', $id)),
                'score' => max(0, min(100, (int)($row['score'] ?? 0))),
                'missing' => implode(', ', $this->presenter->featureLabels(
                    is_array($row['missing'] ?? null) ? $row['missing'] : []
                )),
            ];
        }
        return ['products' => $products, 'matters' => $matters];
    }

    /**
     * Store view names by id
     *
     * @return array<int, string>
     */
    private function storeNames(): array
    {
        $names = [];
        foreach ($this->storeManager->getStores() as $store) {
            $names[(int)$store->getId()] = (string)$store->getName();
        }
        return $names;
    }

    /**
     * Every store view id
     *
     * @return int[]
     */
    private function storeIds(): array
    {
        $ids = [];
        foreach ($this->storeManager->getStores() as $store) {
            $ids[] = (int)$store->getId();
        }
        sort($ids);
        return $ids;
    }
}
