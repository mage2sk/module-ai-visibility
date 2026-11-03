<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Recommendation\Rule;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\IpListUpdaterInterface;
use Panth\AiVisibility\Api\MetricProviderInterface;
use Panth\AiVisibility\Model\Finding;
use Panth\AiVisibility\Service\IpVerify\Freshness;
use Panth\AiVisibility\Service\Recommendation\Rule\Support\GuardedRule;
use Panth\AiVisibility\Service\Recommendation\Rule\Support\RuleSupport;
use Panth\AiVisibility\Service\Report\BotDirectory;
use Panth\AiVisibility\Service\Verification\MetricProvider;
use Psr\Log\LoggerInterface;

/**
 * Rule R11 (spoofed_bots): bot names used by other clients.
 *
 * Only when ip_verification/enabled is on, and only for bots whose published IP list is fresh right now
 * (Freshness: the bot's oldest stored range fetched within ip_verification/stale_days of the current time,
 * the same rule the verifier and the health check use): otherwise "not in the list" may just mean an
 * outdated list. Reads
 * panth_aiv_crawl_daily checked_hits / unverified_hits of the last 7 complete UTC days (rows where nothing
 * was checked are NULL and left out). A bot with at least recommendations/min_volume checked hits of which
 * more than 20% came from addresses outside its list is one finding (subject: the bot), verified with
 * unverified_share (less is better).
 */
class SpoofedBots extends GuardedRule
{
    public const CODE = 'spoofed_bots';

    /**
     * Look-back window on the daily rows (complete UTC days, ending yesterday)
     */
    public const WINDOW_DAYS = 7;

    /**
     * Share of checked hits from outside the list (percent) above which the rule fires
     */
    public const MAX_UNVERIFIED_PERCENT = 20;

    private const WEIGHT = 2.0;

    /**
     * @param RuleSupport $support
     * @param LoggerInterface $logger
     * @param BotDirectory $botDirectory
     * @param DateTime $dateTime
     */
    public function __construct(
        RuleSupport $support,
        LoggerInterface $logger,
        private readonly BotDirectory $botDirectory,
        private readonly DateTime $dateTime
    ) {
        parent::__construct($support, $logger);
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
    public function label(): string
    {
        return (string)__('Bot names used by other clients');
    }

    /**
     * @inheritdoc
     */
    public function metric(): string
    {
        return MetricProviderInterface::METRIC_UNVERIFIED_SHARE;
    }

    /**
     * @inheritdoc
     */
    protected function find(int $storeId, \DateTimeImmutable $today): array
    {
        $config = $this->support->config();
        if (!$config->ipVerificationEnabled()) {
            return [];
        }
        $day = $today->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
        $cutoff = Freshness::cutoff((int)$this->dateTime->gmtTimestamp(), $config->ipVerificationStaleDays());
        $lists = $this->freshLists(gmdate('Y-m-d H:i:s', $cutoff));
        if ($lists === []) {
            return [];
        }

        $yesterday = $day->modify('-1 day');
        $from = RuleSupport::fromDay($yesterday, self::WINDOW_DAYS);
        $to = RuleSupport::toDay($yesterday);
        $codes = array_keys($lists);
        $minVolume = $this->support->minVolume();
        $bind = array_merge([$from, $to], $codes);
        $sql = 'SELECT d.bot_code, SUM(d.checked_hits) AS checked, SUM(COALESCE(d.unverified_hits, 0)) AS unverified'
            . ' FROM ' . $this->support->table(MetricProvider::CRAWL_TABLE) . ' AS d'
            . ' WHERE d.day >= ? AND d.day <= ? AND d.checked_hits IS NOT NULL'
            . ' AND d.bot_code IN (' . RuleSupport::placeholders(count($codes)) . ')'
            . ' AND ' . $this->support->simulatedCondition('d.is_simulated')
            . RuleSupport::storeSql('d.store_id', $storeId, $bind)
            . ' GROUP BY d.bot_code HAVING SUM(d.checked_hits) >= ?'
            . ' ORDER BY unverified DESC, d.bot_code ASC LIMIT ' . RuleSupport::SCAN_LIMIT;
        $bind[] = $minVolume;

        $findings = [];
        foreach ($this->support->connection()->fetchAll($sql, $bind) as $row) {
            $code = (string)($row['bot_code'] ?? '');
            $checked = (int)($row['checked'] ?? 0);
            $unverified = min($checked, (int)($row['unverified'] ?? 0));
            if ($code === '' || $checked <= 0 || $checked < $minVolume
                || $unverified * 100 <= $checked * self::MAX_UNVERIFIED_PERCENT
            ) {
                continue;
            }
            $findings[] = $this->finding($storeId, $code, $checked, $unverified, $from, $to, (string)$lists[$code]);
        }
        return $findings;
    }

    /**
     * Bots whose list is fresh (oldest stored range fetched at or after the cut-off): bot code => fetch time (UTC)
     *
     * @param string $since 'Y-m-d H:i:s' UTC
     * @return array<string, string>
     */
    private function freshLists(string $since): array
    {
        $pairs = $this->support->connection()->fetchPairs(
            'SELECT r.bot_code, MIN(r.fetched_at) AS fetched_at FROM '
            . $this->support->table(IpListUpdaterInterface::TABLE) . ' AS r'
            . ' WHERE r.is_simulated = 0 GROUP BY r.bot_code HAVING MIN(r.fetched_at) >= ?',
            [$since]
        );
        $out = [];
        foreach ($pairs as $code => $fetchedAt) {
            if ((string)$code !== '') {
                $out[(string)$code] = (string)$fetchedAt;
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Finding for one bot
     *
     * @param int $storeId
     * @param string $code
     * @param int $checked
     * @param int $unverified
     * @param string $from
     * @param string $to
     * @param string $fetchedAt
     * @return Finding
     */
    private function finding(
        int $storeId,
        string $code,
        int $checked,
        int $unverified,
        string $from,
        string $to,
        string $fetchedAt
    ): Finding {
        $bot = $this->botDirectory->describe($code);
        $share = round($unverified * 100 / $checked, 1);
        return new Finding(
            self::CODE,
            $storeId,
            Finding::SUBJECT_BOT,
            $code,
            (string)__(
                '%1% of the requests that claim to be %2 came from addresses outside its published list '
                . '(%3 of %4 checked in the last 7 days)',
                number_format($share, 1),
                $bot['name'],
                number_format($unverified),
                number_format($checked)
            ),
            [
                'window_days' => self::WINDOW_DAYS,
                'from' => $from,
                'to' => $to,
                'bot' => $code,
                'name' => $bot['name'],
                'company' => $bot['company'],
                'checked_hits' => $checked,
                'unverified_hits' => $unverified,
                'share_percent' => $share,
                'threshold_percent' => self::MAX_UNVERIFIED_PERCENT,
                'list_fetched_at' => $fetchedAt,
                'how_to_fix' => (string)__(
                    'Requests that use this bot name from other addresses are usually scrapers hiding behind a '
                    . 'well-known name. Block or rate-limit those addresses at the firewall or CDN and allow the '
                    . 'published ranges; do not block the bot name itself, or the real bot is blocked too.'
                ),
            ],
            $unverified,
            RuleSupport::impactScore(self::WEIGHT, $unverified),
            $this->metric(),
            [$code]
        );
    }
}
