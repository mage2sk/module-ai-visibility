<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Service\Readiness\ReadinessModel;
use Psr\Log\LoggerInterface;

/**
 * What must happen right after a merchant Reset or Rollback of a real model, so every screen and the
 * storefront follow the version now in use at once:
 *   - hidden:    the cached probable-AI parameters are dropped (ProbableAi::forget(), cache tag included);
 *   - readiness: the stored product scores are recalculated with the weights now in use (scoring is not
 *                learning: the 7-day hold only stops re-learning).
 * Baselines and effectiveness are read from the model store on every use and need nothing. Never throws.
 */
class ModelChangeEffects
{
    /**
     * @param ProbableAi $probableAi
     * @param ReadinessModel $readiness
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ProbableAi $probableAi,
        private readonly ReadinessModel $readiness,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Apply the follow-up of a changed model
     *
     * @param string $code ModelStoreInterface::MODEL_*
     * @param int $storeId
     * @return string Plain-words note for the merchant ('' when there is nothing to say)
     */
    public function apply(string $code, int $storeId): string
    {
        try {
            switch ($code) {
                case ModelStoreInterface::MODEL_HIDDEN:
                    $this->probableAi->forget($storeId);
                    return '';
                case ModelStoreInterface::MODEL_READINESS:
                    return (string)($this->readiness->rescore($storeId)['message'] ?? '');
                default:
                    return '';
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] after model change of ' . $code . ': ' . $e->getMessage());
            return '';
        }
    }
}
