<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Console\Command;

use Panth\AiVisibility\Api\BaselineLearnerInterface;
use Panth\AiVisibility\Api\EffectivenessInterface;
use Panth\AiVisibility\Api\HiddenTrafficEstimatorInterface;
use Panth\AiVisibility\Api\LearnerInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Api\ReadinessModelInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * panth:aivisibility:learn [--model=baselines|hidden|readiness|effectiveness|all] [--store=] [--dry-run] [--simulated]
 *     [--json]
 *
 * Trains the chosen models now, whatever weekday it is, and prints one line per store view. --simulated
 * reads simulator rows and is only allowed together with --dry-run. --json prints one JSON object per model
 * and line instead ({model, dry_run, simulated, results, error}; results = the learner's summaries as returned,
 * details included), for scripts such as the gate harness. The learners are bound to Proxies.
 */
class LearnCommand extends Command
{
    public const NAME = 'panth:aivisibility:learn';

    public const MODEL_ALL = 'all';

    /**
     * json_encode() flags of --json (invalid UTF-8 or NAN never turn a line into "false")
     */
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR
        | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * @param BaselineLearnerInterface $baselines
     * @param HiddenTrafficEstimatorInterface $hidden
     * @param ReadinessModelInterface $readiness
     * @param EffectivenessInterface $effectiveness
     * @param string|null $name
     */
    public function __construct(
        private readonly BaselineLearnerInterface $baselines,
        private readonly HiddenTrafficEstimatorInterface $hidden,
        private readonly ReadinessModelInterface $readiness,
        private readonly EffectivenessInterface $effectiveness,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName(self::NAME)
            ->setDescription(
                'Train the AI Visibility models (normal levels, hidden traffic, readiness, effectiveness) now.'
            )
            ->addOption(
                'model',
                null,
                InputOption::VALUE_REQUIRED,
                'baselines, hidden, readiness, effectiveness or all',
                self::MODEL_ALL
            )
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view ID (default: every store view)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Train and print only; write nothing')
            ->addOption('simulated', null, InputOption::VALUE_NONE, 'Use simulator rows (requires --dry-run)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print one JSON object per model (for scripts)');
        parent::configure();
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool)$input->getOption('dry-run');
        $simulated = (bool)$input->getOption('simulated');
        if ($simulated && !$dryRun) {
            $output->writeln('<error>--simulated is only allowed together with --dry-run.</error>');
            return Command::FAILURE;
        }
        $model = strtolower(trim((string)$input->getOption('model')));
        $learners = $this->learners();
        if ($model !== self::MODEL_ALL && !isset($learners[$model])) {
            $output->writeln('<error>--model must be one of: ' . implode(', ', array_keys($learners))
                . ', ' . self::MODEL_ALL . '.</error>');
            return Command::FAILURE;
        }
        $store = $input->getOption('store');
        if ($store !== null && $store !== '' && !ctype_digit((string)$store)) {
            $output->writeln('<error>--store must be a store view ID.</error>');
            return Command::FAILURE;
        }
        $storeId = $store === null || $store === '' ? null : (int)$store;
        if ((bool)$input->getOption('json')) {
            return $this->executeJson($output, $model, $storeId, $dryRun, $simulated);
        }
        if ($dryRun) {
            $output->writeln('<comment>Dry run: nothing is written.</comment>');
        }

        $failed = 0;
        foreach ($learners as $code => $learner) {
            if ($model !== self::MODEL_ALL && $model !== $code) {
                continue;
            }
            try {
                $summaries = $learner->learn($storeId, $dryRun, $simulated);
            } catch (\Throwable $e) {
                $failed++;
                $output->writeln(sprintf('<error>%s: %s</error>', $code, $e->getMessage()));
                continue;
            }
            if ($summaries === []) {
                $output->writeln(sprintf('<info>%s</info>: nothing to learn.', $code));
                continue;
            }
            foreach ($summaries as $summary) {
                $output->writeln(self::summaryLine($code, is_array($summary) ? $summary : []));
            }
        }
        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Run the chosen learners and print one JSON object per model and line
     *
     * @param OutputInterface $output
     * @param string $model
     * @param int|null $storeId
     * @param bool $dryRun
     * @param bool $simulated
     * @return int
     */
    private function executeJson(
        OutputInterface $output,
        string $model,
        ?int $storeId,
        bool $dryRun,
        bool $simulated
    ): int {
        $failed = 0;
        foreach ($this->learners() as $code => $learner) {
            if ($model !== self::MODEL_ALL && $model !== $code) {
                continue;
            }
            $line = [
                'model' => $code,
                'dry_run' => $dryRun,
                'simulated' => $simulated,
                'results' => [],
                'error' => null,
            ];
            try {
                $line['results'] = array_values($learner->learn($storeId, $dryRun, $simulated));
            } catch (\Throwable $e) {
                $failed++;
                $line['error'] = $e->getMessage();
            }
            $json = json_encode($line, self::JSON_FLAGS);
            $output->writeln((string)$json, OutputInterface::OUTPUT_RAW);
        }
        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * One output line of a store summary
     *
     * @param string $code
     * @param array $summary
     * @return string
     */
    public static function summaryLine(string $code, array $summary): string
    {
        $status = (string)($summary['status'] ?? LearnerInterface::STATUS_SKIPPED);
        $parts = [sprintf('<info>%s</info> store %d: %s', $code, (int)($summary['store_id'] ?? 0), $status)];
        if (isset($summary['version'])) {
            $parts[] = 'version ' . (int)$summary['version'];
        }
        $parts[] = (int)($summary['data_points'] ?? 0) . ' data points';
        if ((int)($summary['needed'] ?? 0) > 0) {
            $parts[] = (int)$summary['needed'] . ' more needed';
        }
        $line = implode(', ', $parts);
        $message = trim((string)($summary['message'] ?? ''));
        return $message === '' ? $line : $line . ' - ' . $message;
    }

    /**
     * Learners by model code
     *
     * @return array<string, LearnerInterface>
     */
    private function learners(): array
    {
        return [
            ModelStoreInterface::MODEL_BASELINES => $this->baselines,
            ModelStoreInterface::MODEL_HIDDEN => $this->hidden,
            ModelStoreInterface::MODEL_READINESS => $this->readiness,
            ModelStoreInterface::MODEL_EFFECTIVENESS => $this->effectiveness,
        ];
    }
}
