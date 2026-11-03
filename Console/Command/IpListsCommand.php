<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Console\Command;

use Panth\AiVisibility\Api\IpListUpdaterInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * panth:aivisibility:ip-lists [--dry-run] [--show]
 *
 * Refreshes the published bot IP lists now (only when bot IP verification is on). --show prints the stored
 * ranges per bot and never fetches. The constructor parameter $updater is bound to a Proxy in di.xml.
 */
class IpListsCommand extends Command
{
    public const NAME = 'panth:aivisibility:ip-lists';

    /**
     * @param IpListUpdaterInterface $updater
     * @param string|null $name
     */
    public function __construct(
        private readonly IpListUpdaterInterface $updater,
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
            ->setDescription('Refresh or show the published AI bot IP lists used for bot IP verification.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Fetch and parse, store nothing')
            ->addOption('show', null, InputOption::VALUE_NONE, 'Show the stored ranges per bot; never fetches');
        parent::configure();
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('show')) {
            $status = $this->updater->status();
            if ($status === []) {
                $output->writeln('No IP ranges are stored.');
                return Command::SUCCESS;
            }
            foreach ($status as $botCode => $row) {
                $output->writeln(sprintf(
                    '%s: %d range(s) (%d IPv4, %d IPv6), fetched %s',
                    (string)$botCode,
                    (int)($row['ranges'] ?? 0),
                    (int)($row['ipv4'] ?? 0),
                    (int)($row['ipv6'] ?? 0),
                    (string)($row['fetched_at'] ?? 'never')
                ));
            }
            return Command::SUCCESS;
        }
        $dryRun = (bool)$input->getOption('dry-run');
        if ($dryRun) {
            $output->writeln('<comment>Dry run: nothing is stored.</comment>');
        }
        $result = $this->updater->refresh($dryRun);
        $failed = 0;
        foreach ((array)($result['lists'] ?? []) as $list) {
            if (!is_array($list)) {
                continue;
            }
            $ok = !empty($list['ok']);
            $failed += $ok ? 0 : 1;
            $output->writeln(sprintf(
                '  %s %s: %s',
                (string)($list['bot_code'] ?? ''),
                (string)($list['url'] ?? ''),
                $ok ? (int)($list['ranges'] ?? 0) . ' range(s)' : 'failed - ' . (string)($list['error'] ?? '')
            ));
        }
        $output->writeln((string)($result['message'] ?? ''));
        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
