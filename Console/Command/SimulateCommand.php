<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Console\Command;

use Panth\AiVisibility\Service\Simulator\AgentGenerator;
use Panth\AiVisibility\Service\Simulator\Scenario;
use Panth\AiVisibility\Service\Simulator\Simulator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * panth:aivisibility:simulate - deterministic simulated AI traffic for testing.
 */
class SimulateCommand extends Command
{
    public const NAME = 'panth:aivisibility:simulate';

    private const OPT_DAYS = 'days';
    private const OPT_SEED = 'seed';
    private const OPT_STORE = 'store';
    private const OPT_SCALE = 'scale';
    private const OPT_ORDERS = 'with-orders';
    private const OPT_UNTIL = 'until';
    private const OPT_FORCE = 'force';
    private const OPT_PURGE = 'purge';
    private const OPT_SCENARIO = 'scenario';
    private const OPT_HIDDEN_SHARE = 'hidden-share';
    private const OPT_PLANT = 'plant';
    private const OPT_JSON = 'json';
    private const OPT_WEBMCP = 'webmcp-sessions';

    /**
     * @param Simulator $simulator
     * @param string|null $name
     */
    public function __construct(
        private readonly Simulator $simulator,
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
                'Generate deterministic simulated AI crawler hits, AI visits and landings for testing '
                . '(all rows are flagged as simulated), or remove them with --purge.'
            )
            ->addOption(self::OPT_DAYS, null, InputOption::VALUE_REQUIRED, 'Days to simulate (1-400)', '60')
            ->addOption(self::OPT_SEED, null, InputOption::VALUE_REQUIRED, 'Random seed (same seed, same data)', '7')
            ->addOption(self::OPT_STORE, null, InputOption::VALUE_REQUIRED, 'Store view ID', '1')
            ->addOption(self::OPT_SCALE, null, InputOption::VALUE_REQUIRED, 'Volume multiplier (0.01-100)', '1')
            ->addOption(
                self::OPT_ORDERS,
                null,
                InputOption::VALUE_REQUIRED,
                'Attribute up to N existing orders of the store that have no AI attribution yet (0-10000)',
                '0'
            )
            ->addOption(
                self::OPT_UNTIL,
                null,
                InputOption::VALUE_REQUIRED,
                'Last simulated UTC day, Y-m-d (default: yesterday)'
            )
            ->addOption(self::OPT_FORCE, null, InputOption::VALUE_NONE, 'Replace simulated data already in the period')
            ->addOption(
                self::OPT_SCENARIO,
                null,
                InputOption::VALUE_REQUIRED,
                'Plant an applied fix with a known effect for testing verification: '
                . implode(' (treated products +50% AI bot hits) | ', array_keys(Scenario::FIX_EFFECTS))
                . ' (no change); needs --days of at least twice the verification window plus one. Or '
                . Scenario::BOT_STOPS . ': the busiest crawler stops at ' . Scenario::STOP_HOUR
                . ':00 UTC on the last simulated day (alert testing).'
            )
            ->addOption(
                self::OPT_HIDDEN_SHARE,
                null,
                InputOption::VALUE_REQUIRED,
                'Percent of AI visits (0-100) that arrive without a referrer: direct landings shortly after a '
                . 'live-answer fetch of the same page, sampled like the collector samples landings'
            )
            ->addOption(
                self::OPT_PLANT,
                null,
                InputOption::VALUE_REQUIRED,
                'Plant a readiness effect: ' . Scenario::PLANT_SD_2X . ' (products with complete structured data '
                . 'get 2x live and search fetches) or ' . Scenario::PLANT_NONE . ' (control run). Both shuffle '
                . 'product popularity per seed.'
            )
            ->addOption(
                self::OPT_WEBMCP,
                null,
                InputOption::VALUE_REQUIRED,
                'Plant N simulated browser agent (WebMCP) sessions over the simulated days (tool calls with a '
                . 'realistic mix and a few errors); with --with-orders a small share of the orders gets channel '
                . 'webmcp (0-' . AgentGenerator::MAX_SESSIONS . ', 0 = off)',
                '0'
            )
            ->addOption(
                self::OPT_JSON,
                null,
                InputOption::VALUE_NONE,
                'Print the summary, including the planted truth, as one JSON object'
            )
            ->addOption(
                self::OPT_PURGE,
                null,
                InputOption::VALUE_NONE,
                'Delete every simulated row from every module table and re-roll the affected days '
                . '(with an explicit --store: only the simulated rows of that store view)'
            );
        parent::configure();
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $options = $this->parseOptions($input, time());
        } catch (\InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::INVALID;
        }

        $missing = $this->simulator->missingTables();
        if ($missing) {
            $output->writeln(sprintf(
                '<error>The AI Visibility tables do not exist (%s). Run bin/magento setup:upgrade first.</error>',
                implode(', ', $missing)
            ));
            return Command::FAILURE;
        }

        $json = (bool) $input->getOption(self::OPT_JSON);
        $progress = static function (string $line) use ($output, $json): void {
            if (!$json) {
                $output->writeln($line, OutputInterface::VERBOSITY_VERBOSE);
            }
        };
        try {
            if (!$options['purge']) {
                $summary = $this->simulator->simulate($options, null, $progress);
            } elseif ($input->hasParameterOption('--' . self::OPT_STORE)) {
                // An explicit --store keeps the purge inside that store view
                $summary = $this->simulator->purgeStore($options['store'], $progress);
            } else {
                $summary = $this->simulator->purge($progress);
            }
        } catch (\Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        if ($json) {
            $output->writeln(
                (string) json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                OutputInterface::OUTPUT_RAW
            );
        } elseif ($options['purge']) {
            $this->printPurge($output, $summary);
        } else {
            $this->printSummary($output, $summary);
        }
        return Command::SUCCESS;
    }

    /**
     * Validate and normalise the command options
     *
     * @param InputInterface $input
     * @param int $now Unix time used for the default and the upper bound of --until
     * @return array{days: int, seed: int, store: int, scale_permille: int, with_orders: int, force: bool,
     *     purge: bool, until: string, scenario: string, hidden_share: int|null, plant: string,
     *     webmcp_sessions: int}
     * @throws \InvalidArgumentException
     */
    public function parseOptions(InputInterface $input, int $now): array
    {
        $purge = (bool) $input->getOption(self::OPT_PURGE);
        $force = (bool) $input->getOption(self::OPT_FORCE);
        $orders = $this->intOption($input, self::OPT_ORDERS, 0, Simulator::MAX_ORDERS);
        $scenario = trim((string) $input->getOption(self::OPT_SCENARIO));
        $rawShare = $input->getOption(self::OPT_HIDDEN_SHARE);
        $hiddenShare = $rawShare === null || trim((string) $rawShare) === ''
            ? null
            : $this->intOption($input, self::OPT_HIDDEN_SHARE, 0, 100);
        $plant = trim((string) $input->getOption(self::OPT_PLANT));
        $agentSessions = $this->intOption($input, self::OPT_WEBMCP, 0, AgentGenerator::MAX_SESSIONS);
        if ($purge && ($force || $orders > 0 || $scenario !== '' || $hiddenShare !== null || $plant !== '')) {
            throw new \InvalidArgumentException(
                '--purge cannot be combined with --force, --with-orders, --scenario, --hidden-share or --plant.'
            );
        }
        if ($purge && $agentSessions > 0) {
            throw new \InvalidArgumentException('--purge cannot be combined with --webmcp-sessions.');
        }
        if ($scenario !== '' && !in_array($scenario, Scenario::SCENARIOS, true)) {
            throw new \InvalidArgumentException(
                '--scenario must be one of: ' . implode(', ', Scenario::SCENARIOS) . '.'
            );
        }
        if ($plant !== '' && !isset(Scenario::PLANTS[$plant])) {
            throw new \InvalidArgumentException(
                '--plant must be one of: ' . implode(', ', array_keys(Scenario::PLANTS)) . '.'
            );
        }

        $today = gmdate('Y-m-d', $now);
        $until = $input->getOption(self::OPT_UNTIL);
        if ($until === null || $until === '') {
            $until = gmdate('Y-m-d', $now - 86400);
        }
        $until = (string) $until;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $until, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $until) {
            throw new \InvalidArgumentException('--until must be a date in the form Y-m-d.');
        }
        if ($until > $today) {
            throw new \InvalidArgumentException('--until cannot be in the future.');
        }

        return [
            'days' => $this->intOption($input, self::OPT_DAYS, 1, Simulator::MAX_DAYS),
            'seed' => $this->intOption($input, self::OPT_SEED, 0, 2147483647),
            'store' => $this->intOption($input, self::OPT_STORE, 1, 65535),
            'scale_permille' => $this->scaleOption($input),
            'with_orders' => $orders,
            'force' => $force,
            'purge' => $purge,
            'until' => $until,
            'scenario' => $scenario,
            'hidden_share' => $hiddenShare,
            'plant' => $plant,
            'webmcp_sessions' => $agentSessions,
        ];
    }

    /**
     * Whole-number option within bounds
     *
     * @param InputInterface $input
     * @param string $name
     * @param int $min
     * @param int $max
     * @return int
     */
    private function intOption(InputInterface $input, string $name, int $min, int $max): int
    {
        $value = trim((string) $input->getOption($name));
        if ($value === '' || !ctype_digit($value) || strlen($value) > 10 || (int) $value < $min || (int) $value > $max) {
            throw new \InvalidArgumentException(sprintf('--%s must be a whole number from %d to %d.', $name, $min, $max));
        }
        return (int) $value;
    }

    /**
     * --scale as per mille, parsed from the string (no float rounding)
     *
     * @param InputInterface $input
     * @return int
     */
    private function scaleOption(InputInterface $input): int
    {
        $value = trim((string) $input->getOption(self::OPT_SCALE));
        if (!preg_match('/^(\d{1,3})(?:\.(\d{1,3}))?$/', $value, $match)) {
            throw new \InvalidArgumentException('--scale must be a number from 0.01 to 100 (up to 3 decimals).');
        }
        $permille = (int) $match[1] * 1000 + (int) str_pad($match[2] ?? '', 3, '0');
        if ($permille < 10 || $permille > 100000) {
            throw new \InvalidArgumentException('--scale must be a number from 0.01 to 100 (up to 3 decimals).');
        }
        return $permille;
    }

    /**
     * Print the simulation summary
     *
     * @param OutputInterface $output
     * @param array<string, mixed> $summary
     * @return void
     */
    private function printSummary(OutputInterface $output, array $summary): void
    {
        $scale = (int) $summary['scale_permille'];
        $output->writeln(sprintf(
            '<info>Simulated %d day(s) for store %d (%s to %s), seed %d, scale %d.%03d.</info>',
            $summary['days'],
            $summary['store'],
            $summary['first_day'],
            $summary['last_day'],
            $summary['seed'],
            intdiv($scale, 1000),
            $scale % 1000
        ));
        if (!empty($summary['replaced'])) {
            $output->writeln(sprintf('Replaced %d earlier simulated row(s).', array_sum($summary['replaced'])));
        }
        $lines = [
            // Raw hit rows include the planted candidate; the dashboard counts confirmed bots only.
            'AI crawler hits (as counted on the dashboard)' => max(0, $summary['hits'] - $summary['candidate_hits']),
            '  of which live-answer page fetches' => $summary['live_fetches'],
            'Unknown-bot candidate hits (shown in Discovery)' => $summary['candidate_hits'],
            'AI visits (referrer or utm)' => $summary['visits'],
            'Direct landings (sampled)' => $summary['landings'],
            'AI clicks after a live fetch' => $summary['ai_clicks'],
            '  arriving without referrer (planted truth)' => $summary['hidden_clicks'],
            '  of those kept as sampled landings' => $summary['hidden_landings'],
            'Orders attributed' => $summary['orders'],
            'Days rolled up' => $summary['rolled_up'],
        ];
        foreach ($lines as $label => $value) {
            $output->writeln(sprintf('  %-46s %d', $label, $value));
        }
        $output->writeln($summary['bot_candidate'] === null
            ? '  Planted bot candidate skipped: a real candidate with the same User-Agent exists.'
            : sprintf(
                '  Planted bot candidate #%d "%s": %d hit(s)',
                $summary['bot_candidate'],
                $summary['bot_candidate_ua'],
                $summary['candidate_hits']
            ));
        $output->writeln($summary['source_candidate'] === null
            ? '  Planted source candidate skipped: a real candidate with the same host exists.'
            : sprintf(
                '  Planted source candidate #%d "%s": %d visit(s)',
                $summary['source_candidate'],
                $summary['source_candidate_host'],
                $summary['candidate_visits']
            ));
        $this->printFix($output, $summary['fix'] ?? null);
        $this->printAgents($output, $summary['webmcp'] ?? null);
        $this->printPlanted($output, $summary);
        $this->printRollupProblems($output, $summary);
        $output->writeln('All rows are flagged as simulated. Remove them with: bin/magento ' . self::NAME . ' --purge');
    }

    /**
     * Print the planted fix of a --scenario run
     *
     * @param OutputInterface $output
     * @param array<string, mixed>|null $fix
     * @return void
     */
    private function printFix(OutputInterface $output, ?array $fix): void
    {
        if (!$fix) {
            return;
        }
        $output->writeln(sprintf(
            '  Planted applied action #%d (%s, expected effect %+d%%) on %d product(s), applied %s, '
            . 'verifiable from %s (window %d days).',
            $fix['action_id'],
            $fix['scenario'],
            intdiv((int) $fix['effect_permille'], 10),
            count($fix['treated']),
            $fix['applied_day'],
            $fix['verify_after'],
            $fix['window_days']
        ));
        $output->writeln(sprintf(
            '    Treated product hits before / after: %d / %d; untreated product hits: %d / %d.',
            $fix['treated_before'] ?? 0,
            $fix['treated_after'] ?? 0,
            $fix['untreated_before'] ?? 0,
            $fix['untreated_after'] ?? 0
        ));
        $output->writeln(sprintf(
            '    Treated product IDs: %s; matched neighbours: %s',
            implode(', ', $fix['treated']),
            implode(', ', $fix['controls'])
        ));
        $output->writeln(sprintf(
            '    Verify it with: bin/magento panth:aivisibility:verify --action=%d',
            $fix['action_id']
        ));
    }

    /**
     * Print the simulated browser agent (WebMCP) sessions of a --webmcp-sessions run
     *
     * @param OutputInterface $output
     * @param array<string, mixed>|null $agents
     * @return void
     */
    private function printAgents(OutputInterface $output, ?array $agents): void
    {
        if (!$agents) {
            return;
        }
        $output->writeln(sprintf(
            '  Simulated browser agent (WebMCP) sessions: %d, tool calls: %d (%d error(s)), orders: %d',
            $agents['sessions'],
            $agents['calls'],
            $agents['errors'],
            $agents['orders'] ?? 0
        ));
        $parts = [];
        foreach ($agents['tools'] ?? [] as $tool => $counts) {
            $parts[] = sprintf('%s %d', $tool, $counts['calls']);
        }
        if ($parts) {
            $output->writeln('    Calls per tool: ' . implode(', ', $parts));
        }
    }

    /**
     * Print the planted hidden share, stopping crawler and readiness effect, and where the truth is kept
     *
     * @param OutputInterface $output
     * @param array<string, mixed> $summary
     * @return void
     */
    private function printPlanted(OutputInterface $output, array $summary): void
    {
        $share = $summary['hidden_share'] ?? null;
        if ($share !== null) {
            $reached = (int) ($summary['true_hidden_share_permille'] ?? 0);
            $output->writeln(sprintf(
                '  Planted hidden share %d%% of AI visits; reached %d.%d%%.',
                $share,
                intdiv($reached, 10),
                $reached % 10
            ));
            if (abs($reached - 10 * (int) $share) > 10) {
                $output->writeln(
                    '<comment>    Not every AI visit follows a live fetch, so this share cannot be reached '
                    . 'exactly; the truth file has the share used.</comment>'
                );
            }
        }
        $stop = $summary['bot_stop'] ?? null;
        if (is_array($stop)) {
            $output->writeln(sprintf(
                '  Planted stop: %s sends nothing from %s UTC (%d hit(s) left out); series %s.',
                $stop['bot_code'],
                $stop['stop_at'],
                $stop['removed_hits'],
                $stop['series']
            ));
        }
        $plant = $summary['plant'] ?? null;
        if (is_array($plant)) {
            $output->writeln(sprintf(
                '  Planted readiness effect %s: %d of %d product(s) with complete structured data (%d with a '
                . 'value), %d extra fetch(es).',
                $plant['name'],
                count($plant['complete']),
                $plant['products'],
                $plant['with_feature'],
                $plant['extra_fetches'] ?? 0
            ));
            if (!empty($plant['warning'])) {
                $output->writeln('<comment>    ' . $plant['warning'] . '</comment>');
            }
        }
        if (!empty($summary['hourly_failed'])) {
            $output->writeln('<error>Hourly rollup failed: ' . $summary['hourly_failed'] . '</error>');
        }
        if (!empty($summary['truth_file'])) {
            $output->writeln('  Planted truth written to ' . $summary['truth_file']);
        } elseif (!empty($summary['truth_error'])) {
            $output->writeln(
                '<comment>Could not write the planted truth file: ' . $summary['truth_error'] . '</comment>'
            );
        }
    }

    /**
     * Print the purge summary
     *
     * @param OutputInterface $output
     * @param array<string, mixed> $summary
     * @return void
     */
    private function printPurge(OutputInterface $output, array $summary): void
    {
        $output->writeln(sprintf(
            '<info>Deleted %d simulated row(s); re-rolled %d day(s).</info>',
            array_sum($summary['deleted']),
            $summary['rolled_up']
        ));
        foreach ($summary['deleted'] as $table => $rows) {
            $output->writeln(sprintf('  %-28s %d', $table, $rows));
        }
        if ($summary['rules'] > 0) {
            $output->writeln(sprintf('  Removed %d rule(s) confirmed from simulated candidates.', $summary['rules']));
        }
        $this->printRollupProblems($output, $summary);
    }

    /**
     * Print skipped / failed rollup days
     *
     * @param OutputInterface $output
     * @param array<string, mixed> $summary
     * @return void
     */
    private function printRollupProblems(OutputInterface $output, array $summary): void
    {
        if (!empty($summary['rollup_skipped'])) {
            $output->writeln(sprintf(
                '<comment>Not re-rolled (real raw rows already pruned, re-rolling would drop real daily totals): '
                . '%s</comment>',
                implode(', ', $summary['rollup_skipped'])
            ));
        }
        foreach ($summary['rollup_failed'] ?? [] as $failure) {
            $output->writeln('<error>Rollup failed for ' . $failure . '</error>');
        }
    }
}
