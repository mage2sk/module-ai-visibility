<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Block\Adminhtml\Learn;

use Magento\Backend\Block\Template\Context;
use Panth\AiVisibility\Api\AlertRepositoryInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\ViewModel\Learn\LearnPresenter;

/**
 * "Alerts" card on the dashboard (layout block panth_aiv.alerts_card).
 *
 * Open alert count and the newest open alerts of the selected store view, with a link to the Alerts page.
 * Prints nothing for admins without Panth_AiVisibility::alerts.
 */
class AlertsCard extends AbstractCard
{
    public const ACL_RESOURCE = 'Panth_AiVisibility::alerts';
    public const LIMIT = 3;

    /**
     * @var string
     */
    protected $_template = 'Panth_AiVisibility::learn/alerts_card.phtml';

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
     * Newest open and acknowledged alerts of the selected store view (all store views for 0)
     *
     * @return array[]
     */
    public function getOpenAlerts(): array
    {
        return $this->memo(__FUNCTION__, function (): array {
            $storeId = $this->getStoreId();
            $rows = $this->alerts->listOpen($storeId > 0 ? $storeId : null, self::LIMIT);
            return array_values(array_filter($rows, 'is_array'));
        });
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
     * Why there are no alerts yet: switched off, learning (with what is needed) or '' when watching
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
            if ($state === LearnPresenter::STATE_UNTRAINED) {
                return (string)__('Alerts start once normal levels are learned. Nothing has been learned yet.');
            }
            return (string)__(
                'Alerts start once normal levels are learned. %1.',
                rtrim($this->presenter->modelStatusText(ModelStoreInterface::MODEL_BASELINES, $current, true), '.')
            );
        }, '');
    }

    /**
     * URL of the Alerts page
     *
     * @return string
     */
    public function getAlertsUrl(): string
    {
        return $this->getUrl('panth_aivisibility/alert/index');
    }

    /**
     * @inheritdoc
     */
    protected function _toHtml()
    {
        if (!$this->isAllowed(self::ACL_RESOURCE)) {
            return '';
        }
        return parent::_toHtml();
    }
}
