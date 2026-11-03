<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Console\Command;

use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Service\Learning\ModelChangeEffects;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * panth:aivisibility:model [--reset=<code>] [--rollback=<code>] [--store=]
 *
 * Without options: lists the stored model versions (real data). --reset retires every version of a model
 * (built-in defaults apply again); --rollback re-activates the previous active version. Without --store
 * both act on every store view that has rows of that model. $models is bound to a Proxy in di.xml.
 * After a reset or rollback, $effects (a Proxy bound in di.xml; optional so the command never loads the
 * learners on its own) drops the probable-AI cache and recalculates the readiness scores at once.
 */
class ModelCommand extends Command
{
    public const NAME = 'panth:aivisibility:model';

    /**
     * Rows listed without options
     */
    private const LIST_LIMIT = 200;

    /**
     * @param ModelStoreInterface $models
     * @param string|null $name
     * @param ModelChangeEffects|null $effects
     */
    public function __construct(
        private readonly ModelStoreInterface $models,
        ?string $name = null,
        private readonly ?ModelChangeEffects $effects = null
    ) {
        parent::__construct($name);
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $codes = implode('|', ModelStoreInterface::MODEL_CODES);
        $this->setName(self::NAME)
            ->setDescription('List, reset or roll back the learned AI Visibility models.')
            ->addOption('reset', null, InputOption::VALUE_REQUIRED, 'Retire every version of a model (' . $codes . ')')
            ->addOption(
                'rollback',
                null,
                InputOption::VALUE_REQUIRED,
                'Re-activate the previous version (' . $codes . ')'
            )
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view ID (default: every store view)');
        parent::configure();
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $reset = $input->getOption('reset');
        $rollback = $input->getOption('rollback');
        $store = $input->getOption('store');
        if ($store !== null && $store !== '' && !ctype_digit((string)$store)) {
            $output->writeln('<error>--store must be a store view ID.</error>');
            return Command::FAILURE;
        }
        $storeId = $store === null || $store === '' ? null : (int)$store;
        if ($reset !== null && $rollback !== null) {
            $output->writeln('<error>Use either --reset or --rollback, not both.</error>');
            return Command::FAILURE;
        }
        if ($reset === null && $rollback === null) {
            $this->printList($output, $storeId);
            return Command::SUCCESS;
        }
        $code = strtolower(trim((string)($reset ?? $rollback)));
        if (!in_array($code, ModelStoreInterface::MODEL_CODES, true)) {
            $output->writeln(
                '<error>Model must be one of: ' . implode(', ', ModelStoreInterface::MODEL_CODES) . '.</error>'
            );
            return Command::FAILURE;
        }
        $storeIds = $storeId !== null ? [$storeId] : $this->storesWithModel($code);
        if ($storeIds === []) {
            $output->writeln(sprintf('The %s model has no stored versions.', $code));
            return Command::SUCCESS;
        }
        $failed = 0;
        foreach ($storeIds as $id) {
            try {
                $failed += $reset !== null
                    ? $this->resetStore($output, $code, $id)
                    : $this->rollbackStore($output, $code, $id);
            } catch (\Throwable $e) {
                $failed++;
                $output->writeln(sprintf('<error>Store %d: %s failed: %s</error>', $id, $code, $e->getMessage()));
            }
        }
        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Reset one store view's model; returns the number of failures (0)
     *
     * @param OutputInterface $output
     * @param string $code
     * @param int $storeId
     * @return int
     */
    private function resetStore(OutputInterface $output, string $code, int $storeId): int
    {
        $count = $this->models->reset($code, $storeId);
        $output->writeln(sprintf(
            'Store %d: %s reset (%d version(s) retired); built-in defaults apply again.',
            $storeId,
            $code,
            $count
        ));
        if ($count > 0) {
            $this->writeEffects($output, $code, $storeId);
        }
        return 0;
    }

    /**
     * Apply and print the follow-up of a changed model (probable-AI cache, readiness scores)
     *
     * @param OutputInterface $output
     * @param string $code
     * @param int $storeId
     * @return void
     */
    private function writeEffects(OutputInterface $output, string $code, int $storeId): void
    {
        $note = $this->effects !== null ? $this->effects->apply($code, $storeId) : '';
        if ($note !== '') {
            $output->writeln(sprintf('Store %d: %s', $storeId, $note));
        }
    }

    /**
     * Roll one store view's model back; returns the number of failures (0 or 1)
     *
     * @param OutputInterface $output
     * @param string $code
     * @param int $storeId
     * @return int
     */
    private function rollbackStore(OutputInterface $output, string $code, int $storeId): int
    {
        if (!$this->models->rollback($code, $storeId)) {
            $output->writeln(sprintf('Store %d: %s has no earlier version to roll back to.', $storeId, $code));
            return 1;
        }
        $active = $this->models->active($code, $storeId);
        $output->writeln(sprintf(
            'Store %d: %s rolled back to version %d.',
            $storeId,
            $code,
            (int)($active['version'] ?? 0)
        ));
        $this->writeEffects($output, $code, $storeId);
        return 0;
    }

    /**
     * Print the stored versions
     *
     * @param OutputInterface $output
     * @param int|null $storeId
     * @return void
     */
    private function printList(OutputInterface $output, ?int $storeId): void
    {
        $rows = $this->models->list(null, $storeId, false, self::LIST_LIMIT);
        if ($rows === []) {
            $output->writeln('No model has been trained yet; built-in defaults are used everywhere.');
            return;
        }
        $output->writeln(sprintf(
            '%-14s %5s %7s %-9s %11s %7s %-19s %-19s',
            'model',
            'store',
            'version',
            'status',
            'data points',
            'needed',
            'trained (UTC)',
            'activated (UTC)'
        ));
        foreach ($rows as $row) {
            $output->writeln(sprintf(
                '%-14s %5d %7d %-9s %11d %7d %-19s %-19s',
                (string)$row['model_code'],
                (int)$row['store_id'],
                (int)$row['version'],
                (string)$row['status'],
                (int)$row['data_points'],
                (int)$row['needed'],
                (string)($row['trained_at'] ?? '-'),
                (string)($row['activated_at'] ?? '-')
            ));
        }
    }

    /**
     * Store view IDs that have rows of a model
     *
     * @param string $code
     * @return int[]
     */
    private function storesWithModel(string $code): array
    {
        $ids = [];
        foreach ($this->models->list($code, null, false, 500) as $row) {
            $ids[(int)$row['store_id']] = (int)$row['store_id'];
        }
        sort($ids);
        return array_values($ids);
    }
}
