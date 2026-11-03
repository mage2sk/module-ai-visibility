<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Console\Command;

use Panth\AiVisibility\Api\AlertDetectorInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * panth:aivisibility:alerts [--store=] [--dry-run] [--simulated] [--at="YYYY-mm-dd HH:00"] [--json]
 *
 * Runs the alert detection as of an hour. --at is the START of the last complete UTC hour that is checked
 * (the cron run at 15:05 checks --at="... 14:00"); default: the latest complete hour. --simulated reads simulator
 * rows and is only allowed together with --dry-run (normal levels are then learned in memory from the simulated
 * rows up to the end of the day before). --json prints one JSON object instead of text (for scripts).
 * The constructor parameter $detector is bound to a Proxy.
 */
class AlertsCommand extends Command
{
    public const NAME = 'panth:aivisibility:alerts';

    /**
     * @param AlertDetectorInterface $detector
     * @param string|null $name
     */
    public function __construct(
        private readonly AlertDetectorInterface $detector,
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
            ->setDescription('Detect unusual AI crawler and AI visit changes against the learned normal levels.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view ID (default: every store view)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Detect and print only; write and send nothing')
            ->addOption('simulated', null, InputOption::VALUE_NONE, 'Use simulator rows (requires --dry-run)')
            ->addOption(
                'at',
                null,
                InputOption::VALUE_REQUIRED,
                'Start of the last complete UTC hour to check, "YYYY-mm-dd HH:00" (the 15:05 run checks 14:00)'
            )
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the result as one JSON object');
        parent::configure();
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool)$input->getOption('dry-run');
        $simulated = (bool)$input->getOption('simulated');
        $json = (bool)$input->getOption('json');
        if ($simulated && !$dryRun) {
            $output->writeln('<error>--simulated is only allowed together with --dry-run.</error>');
            return Command::FAILURE;
        }
        $store = $input->getOption('store');
        if ($store !== null && $store !== '' && !ctype_digit((string)$store)) {
            $output->writeln('<error>--store must be a store view ID.</error>');
            return Command::FAILURE;
        }
        $at = null;
        $rawAt = $input->getOption('at');
        if ($rawAt !== null && $rawAt !== '') {
            $at = self::normaliseHour((string)$rawAt);
            if ($at === null) {
                $output->writeln('<error>--at must be a UTC hour like "2026-10-30 14:00".</error>');
                return Command::FAILURE;
            }
        }
        if ($dryRun && !$json) {
            $output->writeln('<comment>Dry run: nothing is written or sent.</comment>');
        }
        $result = $this->detector->detect(
            $at,
            $store === null || $store === '' ? null : (int)$store,
            $dryRun,
            $simulated
        );
        if ($json) {
            $output->writeln(
                (string)json_encode(self::jsonResult($result, $at, $dryRun, $simulated), JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
                OutputInterface::OUTPUT_RAW
            );
            return Command::SUCCESS;
        }
        $output->writeln(sprintf(
            'Checked %d series: %d alert(s) opened, %d updated, %d resolved.',
            (int)($result['checked'] ?? 0),
            (int)($result['opened'] ?? 0),
            (int)($result['updated'] ?? 0),
            (int)($result['resolved'] ?? 0)
        ));
        if (!empty($result['reason'])) {
            $output->writeln('Note: ' . str_replace('_', ' ', (string)$result['reason']));
        }
        foreach ((array)($result['alerts'] ?? []) as $alert) {
            if (!is_array($alert)) {
                continue;
            }
            $output->writeln(sprintf(
                '  [%s] store %d %s at %s: observed %s, expected %s (normal %s-%s, %dh window, p=%s)',
                (string)($alert['alert_type'] ?? ''),
                (int)($alert['store_id'] ?? 0),
                (string)($alert['series'] ?? ''),
                (string)($alert['last_at'] ?? '-'),
                self::number($alert['observed'] ?? null),
                self::number($alert['expected'] ?? null),
                self::number($alert['expected_low'] ?? null),
                self::number($alert['expected_high'] ?? null),
                (int)($alert['window_hours'] ?? 0),
                isset($alert['p_value']) ? sprintf('%.2e', (float)$alert['p_value']) : '-'
            ));
        }
        return Command::SUCCESS;
    }

    /**
     * JSON shape of a detection result
     *
     * @param array $result
     * @param string|null $at
     * @param bool $dryRun
     * @param bool $simulated
     * @return array
     */
    public static function jsonResult(array $result, ?string $at, bool $dryRun, bool $simulated): array
    {
        $alerts = [];
        foreach ((array)($result['alerts'] ?? []) as $alert) {
            if (!is_array($alert)) {
                continue;
            }
            $alerts[] = [
                'store_id' => (int)($alert['store_id'] ?? 0),
                'series' => (string)($alert['series'] ?? ''),
                'type' => (string)($alert['alert_type'] ?? ''),
                'status' => (string)($alert['status'] ?? ''),
                'window_hours' => (int)($alert['window_hours'] ?? 0),
                'observed' => isset($alert['observed']) ? (float)$alert['observed'] : null,
                'expected' => isset($alert['expected']) ? (float)$alert['expected'] : null,
                'expected_low' => isset($alert['expected_low']) ? (float)$alert['expected_low'] : null,
                'expected_high' => isset($alert['expected_high']) ? (float)$alert['expected_high'] : null,
                'p_value' => isset($alert['p_value']) ? (float)$alert['p_value'] : null,
                'hour' => (string)($alert['last_at'] ?? ''),
                'first_at' => (string)($alert['first_at'] ?? ''),
            ];
        }
        return [
            'at' => $at,
            'dry_run' => $dryRun,
            'simulated' => $simulated,
            'checked' => (int)($result['checked'] ?? 0),
            'opened' => (int)($result['opened'] ?? 0),
            'updated' => (int)($result['updated'] ?? 0),
            'resolved' => (int)($result['resolved'] ?? 0),
            'reason' => (string)($result['reason'] ?? ''),
            'alerts' => $alerts,
        ];
    }

    /**
     * 'Y-m-d H:00:00' from "YYYY-mm-dd HH" with optional ":00" / ":00:00", or null when invalid
     *
     * @param string $value
     * @return string|null
     */
    public static function normaliseHour(string $value): ?string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2})(:00(:00)?)?$/', trim($value), $m)) {
            return null;
        }
        if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[4] > 23) {
            return null;
        }
        return sprintf('%s-%s-%s %s:00:00', $m[1], $m[2], $m[3], $m[4]);
    }

    /**
     * Short number for text output
     *
     * @param mixed $value
     * @return string
     */
    private static function number($value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }
        return rtrim(rtrim(number_format((float)$value, 2, '.', ''), '0'), '.');
    }
}
