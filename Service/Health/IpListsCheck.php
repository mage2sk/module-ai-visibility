<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Health;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\IpListUpdaterInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\HealthResult;
use Panth\AiVisibility\Service\IpVerify\Freshness;

/**
 * When bot IP verification is on, every configured IP list must be fresh (Freshness: refreshed within
 * ip_verification/stale_days, the same rule the verifier and R11 use), and every source line must be
 * valid: an invalid line (for example http://) is named, and its bot keeps the ranges it already had.
 * Reads the stored ranges only; never downloads anything.
 */
class IpListsCheck extends AbstractCheck
{
    public const CODE = 'ip_lists';

    /**
     * @param Config $config
     * @param IpListUpdaterInterface $updater
     * @param DateTime $dateTime
     */
    public function __construct(
        private readonly Config $config,
        private readonly IpListUpdaterInterface $updater,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * @inheritdoc
     */
    public function code(): string
    {
        return self::CODE;
    }

    /**
     * @inheritdoc
     */
    protected function execute(): HealthResult
    {
        if (!$this->config->ipVerificationEnabled()) {
            return new HealthResult(
                HealthResult::STATUS_OK,
                (string)__('Bot IP verification is off, so no IP list is downloaded and no bot hit is checked.')
            );
        }
        $bots = array_values(array_unique(array_column($this->config->ipVerificationSources(), 'bot_code')));
        $invalidLines = [];
        foreach ($this->config->ipVerificationInvalidSources() as $line) {
            $invalidLines[] = trim(($line['bot_code'] !== '' ? $line['bot_code'] . ' | ' : '') . $line['url'])
                . ' (' . $line['reason'] . ')';
        }
        if ($bots === [] && $invalidLines !== []) {
            return new HealthResult(
                HealthResult::STATUS_ERROR,
                (string)__(
                    'Bot IP verification is on, but no IP list line is valid: %1. Fix: in the AI Visibility '
                    . 'configuration (Bot IP Verification) use one line per list: "bot_code | https://...".',
                    implode('; ', $invalidLines)
                )
            );
        }
        if ($bots === []) {
            return new HealthResult(
                HealthResult::STATUS_ERROR,
                (string)__(
                    'Bot IP verification is on, but no valid IP list is configured. Fix: in the AI Visibility '
                    . 'configuration (Bot IP Verification) add one line per list: "bot_code | https://...".'
                )
            );
        }

        $status = $this->updater->status();
        $now = (int)$this->dateTime->gmtTimestamp();
        $staleDays = $this->config->ipVerificationStaleDays();
        $missing = [];
        $stale = [];
        $details = [];
        foreach ($bots as $bot) {
            $row = $status[$bot] ?? null;
            $fetched = is_array($row) ? $this->utcTimestamp($row['fetched_at'] ?? null) : null;
            $details[] = [
                'bot_code' => $bot,
                'ranges' => is_array($row) ? (int)($row['ranges'] ?? 0) : 0,
                'fetched_at' => is_array($row) ? ($row['fetched_at'] ?? null) : null,
            ];
            if ($fetched === null) {
                $missing[] = $bot;
            } elseif (!Freshness::isFresh($fetched, $now, $staleDays)) {
                $stale[] = (string)__('%1 (fetched %2 ago)', $bot, $this->ago($now - $fetched));
            }
        }
        if ($invalidLines !== []) {
            return new HealthResult(
                HealthResult::STATUS_WARN,
                (string)__(
                    'Invalid IP list line(s) are ignored: %1. Their bots keep the ranges they already had, but '
                    . 'those lists are not refreshed. Fix: in the AI Visibility configuration (Bot IP '
                    . 'Verification) use "bot_code | https://..." for every line.',
                    implode('; ', $invalidLines)
                ),
                ['lists' => $details, 'invalid_lines' => $invalidLines]
            );
        }
        if ($missing !== [] || $stale !== []) {
            $parts = [];
            if ($missing !== []) {
                $parts[] = (string)__('never downloaded: %1', implode(', ', $missing));
            }
            if ($stale !== []) {
                $parts[] = (string)__('older than %1 days: %2', $staleDays, implode(', ', $stale));
            }
            return new HealthResult(
                HealthResult::STATUS_WARN,
                (string)__(
                    'IP lists stale - hits of these bots are not checked until their list is refreshed (%1). '
                    . 'Fix: make sure Magento cron runs (job panth_aiv_ip_lists, daily) or run '
                    . 'bin/magento panth:aivisibility:ip-lists and read its output.',
                    implode('; ', $parts)
                ),
                ['lists' => $details]
            );
        }
        return new HealthResult(
            HealthResult::STATUS_OK,
            (string)__('All %1 configured bot IP list(s) were refreshed within %2 days.', count($bots), $staleDays),
            ['lists' => $details]
        );
    }
}
