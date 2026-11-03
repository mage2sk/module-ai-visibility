<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Cron;

use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\BaselineLearnerInterface;
use Panth\AiVisibility\Api\EffectivenessInterface;
use Panth\AiVisibility\Api\HiddenTrafficEstimatorInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Api\ReadinessModelInterface;
use Panth\AiVisibility\Model\Config;
use Psr\Log\LoggerInterface;

/**
 * Nightly training of the learned models (cron job panth_aiv_learn, 04:50 UTC).
 *
 * Baselines every day; hidden traffic and readiness once a week on ISO Monday (UTC), or for a store view
 * that has no model row yet; effectiveness every night. Nothing runs while learning/enabled is off; each
 * model also follows its own switch. A failing model is logged and does not stop the others.
 */
class Learn
{
    /**
     * ISO weekday (UTC) of the weekly models
     */
    public const WEEKLY_DAY = 1;

    /**
     * @param Config $config
     * @param ModelStoreInterface $models
     * @param BaselineLearnerInterface $baselines
     * @param HiddenTrafficEstimatorInterface $hidden
     * @param ReadinessModelInterface $readiness
     * @param EffectivenessInterface $effectiveness
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly ModelStoreInterface $models,
        private readonly BaselineLearnerInterface $baselines,
        private readonly HiddenTrafficEstimatorInterface $hidden,
        private readonly ReadinessModelInterface $readiness,
        private readonly EffectivenessInterface $effectiveness,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Run the job; never throws
     *
     * @return void
     */
    public function execute(): void
    {
        try {
            $this->run();
        } catch (\Throwable $e) {
            $this->logger->warning('Panth AI Visibility: learning cron failed: ' . $e->getMessage());
        }
    }

    /**
     * Train what is due
     *
     * @param int|null $now Unix time, null for now
     * @return array<int, string> What ran: "model" for every store view, "model:ID" for one store view
     */
    public function run(?int $now = null): array
    {
        $now ??= time();
        if (!$this->config->learningEnabled()) {
            return [];
        }
        $ran = [];
        if ($this->step(ModelStoreInterface::MODEL_BASELINES, fn (): array => $this->baselines->learn())) {
            $ran[] = ModelStoreInterface::MODEL_BASELINES;
        }
        $weekly = (int)gmdate('N', $now) === self::WEEKLY_DAY;
        if ($this->config->hiddenEnabled()) {
            $ran = array_merge($ran, $this->weekly(
                ModelStoreInterface::MODEL_HIDDEN,
                $weekly,
                fn (?int $storeId): array => $this->hidden->learn($storeId)
            ));
        }
        if ($this->config->readinessEnabled()) {
            $ran = array_merge($ran, $this->weekly(
                ModelStoreInterface::MODEL_READINESS,
                $weekly,
                fn (?int $storeId): array => $this->readiness->learn($storeId)
            ));
        }
        if ($this->config->rankingLearnFromVerdicts()
            && $this->step(ModelStoreInterface::MODEL_EFFECTIVENESS, fn (): array => $this->effectiveness->learn())
        ) {
            $ran[] = ModelStoreInterface::MODEL_EFFECTIVENESS;
        }
        return $ran;
    }

    /**
     * Run a weekly model: every store view on the weekly day, else only store views without a model row
     *
     * @param string $code
     * @param bool $weekly
     * @param callable $learn fn(?int $storeId): array
     * @return array<int, string>
     */
    private function weekly(string $code, bool $weekly, callable $learn): array
    {
        if ($weekly) {
            return $this->step($code, static fn (): array => $learn(null)) ? [$code] : [];
        }
        $ran = [];
        foreach ($this->storeIds() as $storeId) {
            try {
                $untrained = $this->models->current($code, $storeId) === null;
            } catch (\Throwable $e) {
                $this->logger->warning(sprintf(
                    'Panth AI Visibility: reading the %s model of store %d failed: %s',
                    $code,
                    $storeId,
                    $e->getMessage()
                ));
                continue;
            }
            if ($untrained && $this->step($code, static fn (): array => $learn($storeId))) {
                $ran[] = $code . ':' . $storeId;
            }
        }
        return $ran;
    }

    /**
     * Run one training call; false (and a log line) when it failed
     *
     * @param string $code
     * @param callable $call
     * @return bool
     */
    private function step(string $code, callable $call): bool
    {
        try {
            $call();
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'Panth AI Visibility: learning the %s model failed: %s',
                $code,
                $e->getMessage()
            ));
            return false;
        }
    }

    /**
     * Store view IDs (admin store excluded)
     *
     * @return int[]
     */
    private function storeIds(): array
    {
        $ids = [];
        foreach ($this->storeManager->getStores(false) as $store) {
            $id = (int)$store->getId();
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        sort($ids);
        return $ids;
    }
}
