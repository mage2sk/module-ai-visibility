<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Console\Command;

use Panth\AiVisibility\Api\AutoActionRunnerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * panth:aivisibility:auto [--dry-run]
 *
 * Runs the selected auto-actions now. The command has no way around the global kill switch: the runner
 * checks it before the run and before every action, so with auto-actions switched off nothing happens
 * (a dry run included). Exit code 1 when an action failed. The constructor parameter $runner is bound
 * to a Proxy in di.xml.
 */
class AutoCommand extends Command
{
    public const NAME = 'panth:aivisibility:auto';

    /**
     * @param AutoActionRunnerInterface $runner
     * @param string|null $name
     */
    public function __construct(
        private readonly AutoActionRunnerInterface $runner,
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
            ->setDescription('Run the AI Visibility auto-actions selected in the configuration now.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Plan and print only; change nothing');
        parent::configure();
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool)$input->getOption('dry-run');
        if ($dryRun) {
            $output->writeln('<comment>Dry run: nothing is changed.</comment>');
        }
        $result = $this->runner->run($dryRun);
        foreach ((array)($result['actions'] ?? []) as $action) {
            if (is_array($action)) {
                $output->writeln(sprintf(
                    '  %s, store %d, recommendation #%d: %d item(s)%s',
                    (string)($action['rule_code'] ?? ''),
                    (int)($action['store_id'] ?? 0),
                    (int)($action['rec_id'] ?? 0),
                    (int)($action['items'] ?? 0),
                    !empty($action['action_id']) ? ' (action #' . (int)$action['action_id'] . ')' : ''
                ));
            }
        }
        $output->writeln((string)($result['message'] ?? ''));
        $errors = array_filter((array)($result['errors'] ?? []), 'is_string');
        foreach ($errors as $error) {
            $output->writeln('<error>' . OutputFormatter::escape($error) . '</error>');
        }
        return $errors === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
