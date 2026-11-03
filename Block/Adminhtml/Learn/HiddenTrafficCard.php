<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Block\Adminhtml\Learn;

use Magento\Backend\Block\Template\Context;
use Panth\AiVisibility\Api\HiddenTrafficEstimatorInterface;
use Panth\AiVisibility\Api\LearnerInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Learning\HiddenTrafficSummary;
use Panth\AiVisibility\Service\Report\DateRange;
use Panth\AiVisibility\ViewModel\Learn\LearnPresenter;

/**
 * "Hidden AI traffic" card on the dashboard (layout block panth_aiv.hidden_traffic_card).
 *
 * Shows confirmed AI visits and the estimate of referrer-less AI visits SIDE BY SIDE: the estimate is never
 * added to the confirmed number. Both follow the dashboard date range: confirmed visits are the confirmed AI
 * visits of the range (like the dashboard), the estimate sums the stored estimate rows inside the range and
 * says "no estimate for this range" when the model never covered it. "All store views" sums the store views
 * (an estimate only from store views whose model is active).
 */
class HiddenTrafficCard extends AbstractCard
{
    public const SOURCE_LIMIT = 3;

    /**
     * @var string
     */
    protected $_template = 'Panth_AiVisibility::learn/hidden_traffic_card.phtml';

    /**
     * @param Context $context
     * @param LearnPresenter $presenter
     * @param HiddenTrafficSummary $hiddenSummary
     * @param Config $config
     * @param array $data
     */
    public function __construct(
        Context $context,
        LearnPresenter $presenter,
        private readonly HiddenTrafficSummary $hiddenSummary,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $presenter, $data);
    }

    /**
     * The dashboard date range (same filters and normalisation as the dashboard)
     *
     * @return DateRange
     */
    public function getRange(): DateRange
    {
        return $this->memo(__FUNCTION__, function (): DateRange {
            $request = $this->getRequest();
            return DateRange::fromInput(
                $request->getParam('period'),
                $request->getParam('from'),
                $request->getParam('to')
            );
        }, DateRange::fromInput(DateRange::DEFAULT_PERIOD));
    }

    /**
     * Days in the dashboard date range
     *
     * @return int
     */
    public function getDays(): int
    {
        return $this->getRange()->dayCount();
    }

    /**
     * The range as text, e.g. "2026-10-01 to 2026-10-10 (UTC)"
     *
     * @return string
     */
    public function getRangeLabel(): string
    {
        $range = $this->getRange();
        return (string)__('%1 to %2 (UTC)', $range->from(), $range->to());
    }

    /**
     * Whether the estimate is switched on
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        return $this->memo(
            __FUNCTION__,
            fn (): bool => $this->config->learningEnabled() && $this->config->hiddenEnabled(),
            false
        );
    }

    /**
     * Confirmed visits and the separate estimate
     *
     * covered_days = the most days of the range any active store view has an estimate for (0 = no estimate
     * for this range), range_days = days in the range. has_range = a likely range exists for exactly this
     * estimate: one store view has estimate rows in the range and its model has a range for those days (ranges
     * of several store views or model versions cannot be added up). Without it low = high = estimated.
     * Sources show estimates only. reliable = false when a store view's model found direct landings arriving in
     * bursts together with the AI fetches: the card then shows no number.
     *
     * @return array{status: string, needed: int, confirmed: int, estimated: int, low: int, high: int,
     *     has_range: bool, reliable: bool, covered_days: int, range_days: int,
     *     sources: array<int, array{name: string, confirmed: int, estimated: int}>}
     */
    public function getSummary(): array
    {
        return $this->memo(__FUNCTION__, function (): array {
            $result = self::emptySummary();
            $result['range_days'] = $this->getDays();
            $needed = [];
            $sources = [];
            $estimates = [];
            foreach ($this->getScopeStoreIds() as $storeId) {
                $row = $this->hiddenSummary->forRange($storeId, $this->getRange());
                $result['confirmed'] += max(0, (int)($row['confirmed'] ?? 0));
                if ((string)($row['status'] ?? '') !== LearnerInterface::STATUS_ACTIVE) {
                    if ((int)($row['needed'] ?? 0) > 0) {
                        $needed[] = (int)$row['needed'];
                    }
                    continue;
                }
                $result['status'] = LearnerInterface::STATUS_ACTIVE;
                $covered = min($result['range_days'], max(0, (int)($row['covered_days'] ?? $result['range_days'])));
                $result['covered_days'] = max($result['covered_days'], $covered);
                if ($covered > 0) {
                    $estimates[] = $row;
                    $result['reliable'] = $result['reliable'] && ($row['reliable'] ?? true) !== false;
                }
                $result['estimated'] += max(0.0, (float)($row['estimated'] ?? 0));
                foreach (is_array($row['sources'] ?? null) ? $row['sources'] : [] as $key => $source) {
                    $this->addSource($sources, $key, $source);
                }
            }
            if ($result['status'] !== LearnerInterface::STATUS_ACTIVE) {
                $result['needed'] = $needed === [] ? 0 : min($needed);
            }
            $result['estimated'] = (int)round($result['estimated']);
            $result['low'] = $result['estimated'];
            $result['high'] = $result['estimated'];
            if (count($estimates) === 1 && !empty($estimates[0]['has_range']) && $result['reliable']) {
                $result['has_range'] = true;
                $result['low'] = min((int)floor(max(0.0, (float)($estimates[0]['low'] ?? 0))), $result['estimated']);
                $result['high'] = max((int)ceil((float)($estimates[0]['high'] ?? 0)), $result['estimated']);
            }
            usort($sources, static fn (array $a, array $b): int => $b['estimated'] <=> $a['estimated']);
            $result['sources'] = array_slice($this->roundSources($sources), 0, self::SOURCE_LIMIT);
            return $result;
        }, self::emptySummary());
    }

    /**
     * "Learning - needs N more matched AI visits" while no store view has an active model
     *
     * @return string
     */
    public function getLearningText(): string
    {
        $needed = (int)$this->getSummary()['needed'];
        return $needed > 0
            ? $this->presenter->neededText(ModelStoreInterface::MODEL_HIDDEN, $needed)
            : (string)__('Learning. The estimate appears once enough AI visits can be matched to live AI fetches.');
    }

    /**
     * Summary without any data
     *
     * @return array
     */
    private static function emptySummary(): array
    {
        return [
            'status' => LearnerInterface::STATUS_LEARNING,
            'needed' => 0,
            'confirmed' => 0,
            'estimated' => 0.0,
            'low' => 0.0,
            'high' => 0.0,
            'has_range' => false,
            'reliable' => true,
            'covered_days' => 0,
            'range_days' => 0,
            'sources' => [],
        ];
    }

    /**
     * Add one per-source total (confirmed visits and the estimate; sources have no range)
     *
     * @param array $sources
     * @param int|string $key
     * @param mixed $source
     * @return void
     */
    private function addSource(array &$sources, $key, $source): void
    {
        if (!is_array($source)) {
            return;
        }
        $code = (string)($source['source_code'] ?? (is_string($key) ? $key : ''));
        if ($code === '' || $code === HiddenTrafficEstimatorInterface::SOURCE_ALL) {
            return;
        }
        if (!isset($sources[$code])) {
            $sources[$code] = ['name' => $this->presenter->sourceName($code), 'confirmed' => 0, 'estimated' => 0.0];
        }
        $sources[$code]['confirmed'] += max(0, (int)($source['confirmed'] ?? 0));
        $sources[$code]['estimated'] += max(0.0, (float)($source['estimated'] ?? 0));
    }

    /**
     * Round source figures for display
     *
     * @param array $sources
     * @return array
     */
    private function roundSources(array $sources): array
    {
        $result = [];
        foreach ($sources as $source) {
            $result[] = [
                'name' => $source['name'],
                'confirmed' => (int)$source['confirmed'],
                'estimated' => (int)round($source['estimated']),
            ];
        }
        return $result;
    }
}
