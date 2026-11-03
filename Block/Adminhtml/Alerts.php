<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Block\Adminhtml;

use Magento\Backend\Block\Template\Context;
use Panth\AiVisibility\Api\AlertRepositoryInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Block\Adminhtml\Learn\AbstractCard;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\ViewModel\Learn\LearnPresenter;

/**
 * Alerts page (layout block panth_aiv.alerts): open and acknowledged alerts with Acknowledge and
 * Useful / Not useful forms, then the latest resolved ones. Real alerts only.
 */
class Alerts extends AbstractCard
{
    public const OPEN_LIMIT = 100;
    public const RECENT_LIMIT = 100;
    public const RESOLVED_SHOWN = 30;

    /**
     * @var string
     */
    protected $_template = 'Panth_AiVisibility::alert/index.phtml';

    /**
     * @param Context $context
     * @param LearnPresenter $presenter
     * @param AlertRepositoryInterface $alerts
     * @param ModelStoreInterface $modelStore
     * @param Config $config
     * @param array $data
     */
    public function __construct(
        Context $context,
        LearnPresenter $presenter,
        private readonly AlertRepositoryInterface $alerts,
        private readonly ModelStoreInterface $modelStore,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $presenter, $data);
    }

    /**
     * Alerts per status of the selected store view (all store views for 0), every status present.
     * Counted with the same store filter as the list below them.
     *
     * @return array<string, int>
     */
    public function getCounts(): array
    {
        return $this->memo(__FUNCTION__, function (): array {
            $counts = array_fill_keys(AlertRepositoryInterface::STATUSES, 0);
            $storeId = $this->getStoreId();
            foreach ($this->alerts->counts($storeId > 0 ? $storeId : null) as $status => $count) {
                if (isset($counts[$status])) {
                    $counts[$status] = max(0, (int)$count);
                }
            }
            return $counts;
        }, array_fill_keys(AlertRepositoryInterface::STATUSES, 0));
    }

    /**
     * Open and acknowledged alerts of the selected store view, newest first
     *
     * @return array[]
     */
    public function getOpenAlerts(): array
    {
        return $this->memo(__FUNCTION__, function (): array {
            $storeId = $this->getStoreId();
            return array_values(array_filter(
                $this->alerts->listOpen($storeId > 0 ? $storeId : null, self::OPEN_LIMIT),
                static fn ($row): bool => is_array($row) && (int)($row['alert_id'] ?? 0) > 0
            ));
        });
    }

    /**
     * Latest resolved alerts of the selected store view
     *
     * @return array[]
     */
    public function getResolvedAlerts(): array
    {
        return $this->memo(__FUNCTION__, function (): array {
            $storeId = $this->getStoreId();
            $rows = [];
            foreach ($this->alerts->listRecent(self::RECENT_LIMIT) as $row) {
                if (!is_array($row) || (int)($row['alert_id'] ?? 0) <= 0
                    || (string)($row['status'] ?? '') !== AlertRepositoryInterface::STATUS_RESOLVED
                    || ($storeId > 0 && (int)($row['store_id'] ?? 0) !== $storeId)
                ) {
                    continue;
                }
                $rows[] = $row;
                if (count($rows) >= self::RESOLVED_SHOWN) {
                    break;
                }
            }
            return $rows;
        });
    }

    /**
     * Why the page is empty: switched off, learning, or '' when the detector is watching
     *
     * @return string
     */
    public function getQuietReason(): string
    {
        return $this->memo(__FUNCTION__, function (): string {
            if (!$this->config->alertsEnabled() || !$this->config->learningEnabled()) {
                return (string)__('Alerts are switched off in the configuration.');
            }
            $current = $this->modelStore->current(ModelStoreInterface::MODEL_BASELINES, $this->getModelStoreId());
            $state = $this->presenter->modelState($current, true);
            if ($state === LearnPresenter::STATE_ACTIVE) {
                return '';
            }
            return (string)__(
                'Alerts start once normal levels are learned. %1.',
                rtrim($this->presenter->modelStatusText(ModelStoreInterface::MODEL_BASELINES, $current, true), '.')
            );
        }, '');
    }

    /**
     * Whether an alert can still be acknowledged
     *
     * @param array $alert
     * @return bool
     */
    public function canAcknowledge(array $alert): bool
    {
        return (string)($alert['status'] ?? '') === AlertRepositoryInterface::STATUS_OPEN;
    }

    /**
     * Stored feedback as int (0 = none)
     *
     * @param array $alert
     * @return int
     */
    public function getFeedback(array $alert): int
    {
        $value = $alert['feedback'] ?? null;
        return is_numeric($value) ? (int)$value : 0;
    }

    /**
     * URL of a POST action of this page
     *
     * @param string $action acknowledge | feedback
     * @return string
     */
    public function getPostUrl(string $action): string
    {
        return $this->getUrl('panth_aivisibility/alert/' . ($action === 'feedback' ? 'feedback' : 'acknowledge'));
    }

    /**
     * Form action of the store view filter (GET)
     *
     * @return string
     */
    public function getFilterUrl(): string
    {
        return $this->getUrl('panth_aivisibility/alert/index');
    }

    /**
     * URL of the module configuration (alert sensitivity, email)
     *
     * @return string
     */
    public function getConfigUrl(): string
    {
        return $this->getUrl('adminhtml/system_config/edit', ['section' => Config::SECTION]);
    }
}
