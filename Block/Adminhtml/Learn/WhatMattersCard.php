<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Block\Adminhtml\Learn;

use Magento\Backend\Block\Template\Context;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Api\ReadinessModelInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\ViewModel\Learn\LearnPresenter;

/**
 * "What matters on your store" (dashboard block panth_aiv.what_matters_card, also used on the AI Readiness page).
 *
 * The product features the readiness model found to go with more AI fetches on this store, strongest first.
 * While the model learns, says what it still needs.
 */
class WhatMattersCard extends AbstractCard
{
    public const LIMIT = 5;
    public const ACL_READINESS = 'Panth_AiVisibility::readiness';

    /**
     * @var string
     */
    protected $_template = 'Panth_AiVisibility::learn/what_matters_card.phtml';

    /**
     * @param Context $context
     * @param LearnPresenter $presenter
     * @param ReadinessModelInterface $readiness
     * @param ModelStoreInterface $modelStore
     * @param Config $config
     * @param array $data
     */
    public function __construct(
        Context $context,
        LearnPresenter $presenter,
        private readonly ReadinessModelInterface $readiness,
        private readonly ModelStoreInterface $modelStore,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $presenter, $data);
    }

    /**
     * Strong features, most important first: text, feature name, direction
     *
     * @return array<int, array{text: string, label: string, positive: bool}>
     */
    public function getItems(): array
    {
        return $this->memo(__FUNCTION__, function (): array {
            $items = [];
            foreach ($this->readiness->whatMatters($this->getModelStoreId()) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $feature = (string)($row['feature'] ?? '');
                $label = $this->presenter->featureLabel($feature);
                $text = trim((string)($row['text'] ?? ''));
                $items[] = [
                    'text' => $text !== '' ? $text : $label,
                    'label' => $label,
                    'positive' => (float)($row['beta'] ?? 0) >= 0,
                ];
                if (count($items) >= self::LIMIT) {
                    break;
                }
            }
            return $items;
        });
    }

    /**
     * Features the active model could not judge because too few products differ on them
     *
     * @return array{labels: string[], min_support: int} Empty labels when every feature could be judged
     */
    public function getUnjudged(): array
    {
        return $this->memo(__FUNCTION__, function (): array {
            $active = $this->modelStore->active(ModelStoreInterface::MODEL_READINESS, $this->getModelStoreId());
            $params = is_array($active['params'] ?? null) ? $active['params'] : [];
            $labels = [];
            foreach ((array)($params['unjudged'] ?? []) as $code) {
                if (is_string($code) && $code !== '') {
                    $labels[] = $this->presenter->featureLabel($code);
                }
            }
            return ['labels' => $labels, 'min_support' => max(0, (int)($params['min_support'] ?? 0))];
        }, ['labels' => [], 'min_support' => 0]);
    }

    /**
     * Status of the readiness model when nothing is listed
     *
     * @return string
     */
    public function getEmptyText(): string
    {
        return $this->memo(__FUNCTION__, function (): string {
            $enabled = $this->config->learningEnabled() && $this->config->readinessEnabled();
            $current = $this->modelStore->current(ModelStoreInterface::MODEL_READINESS, $this->getModelStoreId());
            if ($this->presenter->modelState($current, $enabled) === LearnPresenter::STATE_ACTIVE) {
                return (string)__('No product feature stands out on this store yet. The model checks again every week.');
            }
            return $this->presenter->modelStatusText(ModelStoreInterface::MODEL_READINESS, $current, $enabled);
        }, '');
    }

    /**
     * URL of the AI Readiness page, '' without permission
     *
     * @return string
     */
    public function getReadinessUrl(): string
    {
        if (!$this->isAllowed(self::ACL_READINESS)) {
            return '';
        }
        $storeId = $this->getStoreId();
        return $this->getUrl('panth_aivisibility/readiness/index', $storeId > 0 ? ['store' => $storeId] : []);
    }

    /**
     * Whether the page link is shown (not on the AI Readiness page itself)
     *
     * @return bool
     */
    public function showPageLink(): bool
    {
        return !$this->getData('hide_page_link') && $this->getReadinessUrl() !== '';
    }
}
