<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Block\Adminhtml\Learn;

use Magento\Backend\Block\Template\Context;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Service\Learning\ModelStore;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\ViewModel\Learn\LearnPresenter;

/**
 * "Learning status" card on the dashboard (layout block panth_aiv.learning_status).
 *
 * One row per learned model of a store view: state, "Learning - needs N more ...", version, last trained,
 * and Reset / Roll back forms (POST, form key) for admins with Panth_AiVisibility::learning.
 * Real models only (is_simulated = 0).
 */
class LearningStatus extends AbstractCard
{
    public const ACL_MANAGE = 'Panth_AiVisibility::learning';

    /**
     * Versions read to find a roll-back target
     */
    private const HISTORY_LIMIT = 50;

    /**
     * @var string
     */
    protected $_template = 'Panth_AiVisibility::learn/learning_status.phtml';

    /**
     * @param Context $context
     * @param LearnPresenter $presenter
     * @param ModelStoreInterface $modelStore
     * @param Config $config
     * @param array $data
     */
    public function __construct(
        Context $context,
        LearnPresenter $presenter,
        private readonly ModelStoreInterface $modelStore,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $presenter, $data);
    }

    /**
     * Rows of the card, in ModelStoreInterface::MODEL_CODES order
     *
     * @return array<int, array{code: string, label: string, purpose: string, state: string, text: string,
     *     version: int|null, trained_at: string, can_reset: bool, can_rollback: bool}>
     */
    public function getModels(): array
    {
        return $this->memo(__FUNCTION__, function (): array {
            $storeId = $this->getModelStoreId();
            $rows = [];
            foreach (ModelStoreInterface::MODEL_CODES as $code) {
                $rows[] = $this->modelRow($code, $storeId);
            }
            return $rows;
        });
    }

    /**
     * Whether the admin may reset and roll back models
     *
     * @return bool
     */
    public function canManage(): bool
    {
        return $this->isAllowed(self::ACL_MANAGE);
    }

    /**
     * Whether learning as a whole is switched on
     *
     * @return bool
     */
    public function isLearningEnabled(): bool
    {
        return $this->memo(__FUNCTION__, fn (): bool => $this->config->learningEnabled(), false);
    }

    /**
     * URL of the reset / rollback action
     *
     * @param string $action reset | rollback
     * @return string
     */
    public function getPostUrl(string $action): string
    {
        return $this->getUrl('panth_aivisibility/model/' . ($action === 'rollback' ? 'rollback' : 'reset'));
    }

    /**
     * URL of the module configuration
     *
     * @return string
     */
    public function getConfigUrl(): string
    {
        return $this->getUrl('adminhtml/system_config/edit', ['section' => Config::SECTION]);
    }

    /**
     * One card row; a failing read shows the model as not trained
     *
     * @param string $code
     * @param int $storeId
     * @return array
     */
    private function modelRow(string $code, int $storeId): array
    {
        $enabled = $this->isModelEnabled($code);
        $current = null;
        $canRollback = false;
        $held = '';
        try {
            $current = $this->modelStore->current($code, $storeId);
            $canRollback = $this->hasRollbackTarget($code, $storeId, $current);
            $until = ModelStore::holdEnd(
                $this->modelStore->list($code, $storeId, false, ModelStoreInterface::KEEP_VERSIONS + 1),
                gmdate('Y-m-d H:i:s')
            );
            $held = $until !== null ? $this->formatUtc($until) : '';
        } catch (\Throwable $e) {
            $this->_logger->warning('[Panth_AiVisibility] model status of ' . $code . ': ' . $e->getMessage());
        }
        return [
            'code' => $code,
            'label' => $this->presenter->modelLabel($code),
            'purpose' => $this->presenter->modelPurpose($code),
            'state' => $this->presenter->modelState($current, $enabled),
            'text' => $this->presenter->modelStatusText($code, $current, $enabled, $held),
            'version' => $current !== null ? (int)($current['version'] ?? 0) : null,
            'trained_at' => $current !== null ? $this->formatUtc($current['trained_at'] ?? null) : '',
            // A model that is still learning already uses the built-in defaults: Reset would only delay it
            'can_reset' => $current !== null
                && (string)($current['status'] ?? '') === ModelStoreInterface::STATUS_ACTIVE,
            'can_rollback' => $canRollback,
        ];
    }

    /**
     * Whether an earlier, once-active version exists that Rollback would re-activate
     *
     * @param string $code
     * @param int $storeId
     * @param array|null $current
     * @return bool
     */
    private function hasRollbackTarget(string $code, int $storeId, ?array $current): bool
    {
        $currentVersion = $current !== null ? (int)($current['version'] ?? 0) : PHP_INT_MAX;
        foreach ($this->modelStore->list($code, $storeId, false, self::HISTORY_LIMIT) as $row) {
            if ((string)($row['status'] ?? '') === ModelStoreInterface::STATUS_RETIRED
                && !empty($row['activated_at'])
                && (int)($row['version'] ?? 0) < $currentVersion
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a model is switched on (learning/enabled and the model's own switch)
     *
     * @param string $code
     * @return bool
     */
    private function isModelEnabled(string $code): bool
    {
        try {
            if (!$this->config->learningEnabled()) {
                return false;
            }
            switch ($code) {
                case ModelStoreInterface::MODEL_HIDDEN:
                    return $this->config->hiddenEnabled();
                case ModelStoreInterface::MODEL_READINESS:
                    return $this->config->readinessEnabled();
                case ModelStoreInterface::MODEL_EFFECTIVENESS:
                    return $this->config->rankingLearnFromVerdicts();
                default:
                    return true;
            }
        } catch (\Throwable $e) {
            return false;
        }
    }
}
