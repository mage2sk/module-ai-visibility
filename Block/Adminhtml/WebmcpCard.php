<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Block\Adminhtml;

use Magento\Backend\Block\Template\Context;
use Panth\AiVisibility\Block\Adminhtml\Learn\AbstractCard;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\Source\WebmcpTools;
use Panth\AiVisibility\Service\Report\AgentReport;
use Panth\AiVisibility\Service\Report\DateRange;
use Panth\AiVisibility\ViewModel\Learn\LearnPresenter;

/**
 * Dashboard card "Browser agents (WebMCP)": status, calls per tool, error share, agent sessions,
 * add-to-carts and webmcp orders / revenue for the dashboard date range (Service\Report\AgentReport).
 *
 * Layout: block panth_aiv.webmcp_card (as webmcp_card), last child of container panth_aiv.learn_cards in
 * panth_aivisibility_dashboard_index.xml, template Panth_AiVisibility::webmcp/card.phtml.
 *
 * Follows the dashboard filters: date range (period / from / to), store view (store, 0 = all) and the
 * "include simulated" switch (sim=1). Webmcp orders are their own channel: never added to the confirmed
 * referral or probable AI figures shown elsewhere on the dashboard. Every read is memoised and a failure
 * shows empty figures instead of breaking the dashboard.
 */
class WebmcpCard extends AbstractCard
{
    public const STATUS_OFF = 'off';
    public const STATUS_ON = 'on';

    /**
     * Configuration group of the WebMCP settings (anchor of the admin configuration page)
     */
    public const CONFIG_GROUP_ANCHOR = 'panth_aivisibility_webmcp-link';

    /**
     * @var string
     */
    protected $_template = 'Panth_AiVisibility::webmcp/card.phtml';

    /**
     * @param Context $context
     * @param LearnPresenter $presenter
     * @param AgentReport $agentReport
     * @param Config $config
     * @param WebmcpTools $toolSource
     * @param array $data
     */
    public function __construct(
        Context $context,
        LearnPresenter $presenter,
        private readonly AgentReport $agentReport,
        private readonly Config $config,
        private readonly WebmcpTools $toolSource,
        array $data = []
    ) {
        parent::__construct($context, $presenter, $data);
    }

    /**
     * Whether the card prints anything (always: the off state explains the feature)
     *
     * @return bool
     */
    public function isVisible(): bool
    {
        return true;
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
     * Whether simulated rows are included (?sim=1, like the dashboard)
     *
     * @return bool
     */
    public function includeSimulated(): bool
    {
        $sim = $this->getRequest()->getParam('sim', '');
        return is_scalar($sim) && (string)$sim === '1';
    }

    /**
     * off | on (on = webmcp/enabled, at least one tool selected and the visit collector snippet printed)
     *
     * The storefront loads the tools only through the collector snippet (Block\Collector), which needs the
     * module switched on for the store view and "Track Visits from AI Assistants"; without it the card is off.
     *
     * @return string
     */
    public function getStatus(): string
    {
        return $this->memo(
            __FUNCTION__,
            fn (): string => $this->isSelected() && $this->isCollectorOn() ? self::STATUS_ON : self::STATUS_OFF,
            self::STATUS_OFF
        );
    }

    /**
     * Whether WebMCP is switched on with tools selected but cannot load because the collector snippet is off
     *
     * @return bool
     */
    public function needsCollector(): bool
    {
        return $this->memo(__FUNCTION__, fn (): bool => $this->isSelected() && !$this->isCollectorOn(), false);
    }

    /**
     * webmcp/enabled and at least one tool selected
     *
     * @return bool
     */
    private function isSelected(): bool
    {
        return $this->config->webmcpEnabled() && $this->config->webmcpTools() !== [];
    }

    /**
     * Master switch (for the selected store view, default scope for all) and "Track Visits from AI Assistants"
     *
     * @return bool
     */
    private function isCollectorOn(): bool
    {
        $storeId = $this->getStoreId();
        return $this->config->isEnabled($storeId > 0 ? $storeId : null) && $this->config->trackVisits();
    }

    /**
     * Whether the tools are offered to agents
     *
     * @return bool
     */
    public function isOn(): bool
    {
        return $this->getStatus() === self::STATUS_ON;
    }

    /**
     * Whether tool calls, agent sessions and webmcp orders are counted (webmcp/track_calls)
     *
     * @return bool
     */
    public function isTracking(): bool
    {
        return $this->memo(__FUNCTION__, fn (): bool => $this->config->webmcpTrackCalls(), false);
    }

    /**
     * Labels of the offered tools, in WebmcpTools::TOOLS order (empty while off)
     *
     * @return string[]
     */
    public function getEnabledToolLabels(): array
    {
        if (!$this->isOn()) {
            return [];
        }
        return $this->memo(__FUNCTION__, function (): array {
            $labels = [];
            foreach ($this->config->webmcpTools() as $tool) {
                $labels[] = $this->toolLabel($tool);
            }
            return $labels;
        });
    }

    /**
     * Whether add_to_cart is offered (the only tool that changes anything: the shopper's own cart)
     *
     * @return bool
     */
    public function isAddToCartOn(): bool
    {
        return $this->memo(
            __FUNCTION__,
            fn (): bool => $this->config->webmcpToolEnabled(WebmcpTools::TOOL_ADD_TO_CART),
            false
        );
    }

    /**
     * Display label of a tool code (unknown stored codes are shown as they are; the template escapes)
     *
     * @param string $tool
     * @return string
     */
    public function toolLabel(string $tool): string
    {
        $labels = $this->memo('toolLabels', function (): array {
            $labels = [];
            foreach ($this->toolSource->toOptionArray() as $option) {
                $labels[(string)$option['value']] = (string)$option['label'];
            }
            return $labels;
        });
        return $labels[$tool] ?? $tool;
    }

    /**
     * Calls, errors, error share and sessions per tool for the range (for add_to_cart, "errors" are the adds
     * that did not happen: the template shows them as "not added", see isAddToCartRow())
     *
     * @return array<int, array{tool: string, label: string, calls: int, errors: int, error_share: float,
     *     sessions: int}>
     */
    public function getToolRows(): array
    {
        return $this->memo(__FUNCTION__, function (): array {
            $rows = [];
            foreach ($this->toolStats() as $tool => $stat) {
                $calls = (int)$stat['calls'];
                $rows[] = [
                    'tool' => (string)$tool,
                    'label' => $this->toolLabel((string)$tool),
                    'calls' => $calls,
                    'errors' => (int)$stat['errors'],
                    'error_share' => $calls > 0 ? (int)$stat['errors'] / $calls : 0.0,
                    'sessions' => (int)$stat['sessions'],
                ];
            }
            return $rows;
        });
    }

    /**
     * Whether a tool row is the add_to_cart row (its ok = 0 beacons mean "not added", not a failure)
     *
     * @param array $row
     * @return bool
     */
    public function isAddToCartRow(array $row): bool
    {
        return ($row['tool'] ?? '') === WebmcpTools::TOOL_ADD_TO_CART;
    }

    /**
     * Totals for the range (AgentReport::sumStats(): errors and error_share cover the read tools only;
     * add_to_cart = added, not_added = add_to_cart calls that did not add anything)
     *
     * @return array{calls: int, errors: int, error_share: float, sessions: int, add_to_cart: int, not_added: int}
     */
    public function getTotals(): array
    {
        return $this->memo(__FUNCTION__, fn (): array => AgentReport::sumStats($this->toolStats()), AgentReport::sumStats([]));
    }

    /**
     * Webmcp orders and revenue for the range
     *
     * @return array{orders: int, revenue: float}
     */
    public function getOrderTotals(): array
    {
        return $this->memo(
            __FUNCTION__,
            fn (): array => $this->agentReport->orderTotals($this->getRange(), $this->getStoreId(), $this->includeSimulated()),
            ['orders' => 0, 'revenue' => 0.0]
        );
    }

    /**
     * Whether the range has any tool call or webmcp order
     *
     * @return bool
     */
    public function hasActivity(): bool
    {
        return $this->getTotals()['calls'] > 0 || $this->getOrderTotals()['orders'] > 0;
    }

    /**
     * Admin URL of the WebMCP configuration group (carries the secret key like every admin URL)
     *
     * @return string
     */
    public function getConfigUrl(): string
    {
        return $this->getUrl(
            'adminhtml/system_config/edit',
            ['section' => Config::SECTION, '_fragment' => self::CONFIG_GROUP_ANCHOR]
        );
    }

    /**
     * Whether the admin may open the module configuration
     *
     * @return bool
     */
    public function canConfigure(): bool
    {
        return $this->isAllowed('Panth_AiVisibility::config');
    }

    /**
     * Share as a percentage with one decimal
     *
     * @param float $share 0..1
     * @return string
     */
    public function formatPercent(float $share): string
    {
        return number_format(max(0.0, min(1.0, $share)) * 100, 1) . '%';
    }

    /**
     * Amount in the base currency of the selected store view (default store view for all), like the dashboard
     *
     * @param float $amount
     * @return string
     */
    public function formatMoney(float $amount): string
    {
        try {
            $store = $this->getStoreId() > 0
                ? $this->_storeManager->getStore($this->getStoreId())
                : $this->_storeManager->getDefaultStoreView();
            if ($store !== null && method_exists($store, 'getBaseCurrency')) {
                return (string)$store->getBaseCurrency()->formatPrecision($amount, 2, [], false);
            }
        } catch (\Throwable $e) {
            unset($e);
        }
        return number_format($amount, 2);
    }

    /**
     * Tool figures of the range (one query, shared by the rows and the totals)
     *
     * @return array<string, array{calls: int, errors: int, sessions: int}>
     */
    private function toolStats(): array
    {
        return $this->memo(
            __FUNCTION__,
            fn (): array => $this->agentReport->toolStats($this->getRange(), $this->getStoreId(), $this->includeSimulated())
        );
    }
}
