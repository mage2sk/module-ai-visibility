<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Recommendation\Rule;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\MetricProviderInterface;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\Finding;
use Panth\AiVisibility\Service\DataScope;
use Panth\AiVisibility\Service\IpVerify\Freshness;
use Panth\AiVisibility\Service\Recommendation\Rule\SpoofedBots;
use Panth\AiVisibility\Service\Recommendation\Rule\Support\RuleSupport;
use Panth\AiVisibility\Service\Report\BotDirectory;
use PHPUnit\Framework\TestCase;

class SpoofedBotsTest extends TestCase
{
    use RuleDbTrait;

    private bool $verification = true;

    private int $staleDays = 7;

    protected function setUp(): void
    {
        $this->queries = [];
        $this->routes = [];
        $this->verification = true;
        $this->staleDays = 7;
    }

    public function testNothingAndNoQueryWhenIpVerificationIsOff(): void
    {
        $this->verification = false;
        $this->lists(['gptbot' => '2026-10-29 03:15:00']);
        $this->crawl([['bot_code' => 'gptbot', 'checked' => '500', 'unverified' => '400']]);

        $this->assertSame([], $this->rule()->evaluate(1, self::today()));
        $this->assertSame([], $this->queries);
    }

    public function testNothingWhenNoListIsFresh(): void
    {
        $this->crawl([['bot_code' => 'gptbot', 'checked' => '500', 'unverified' => '400']]);

        $this->assertSame([], $this->rule()->evaluate(1, self::today()));
        $this->assertCount(1, $this->queries, 'only the list freshness is read');
        // now 2026-10-30 04:20 UTC, stale_days 7 -> the oldest range of the list fetched since 2026-10-23 04:20 UTC
        // (measured from now like the verifier and the health check, not from midnight)
        $this->assertSame(['2026-10-23 04:20:00'], $this->queries[0]['bind']);
        $this->assertStringContainsString('HAVING MIN(r.fetched_at) >= ?', $this->queries[0]['sql']);
        $this->assertStringContainsString('r.is_simulated = 0', $this->queries[0]['sql']);
    }

    public function testStaleDaysSettingMovesTheCutOff(): void
    {
        $this->staleDays = 1;
        $this->rule()->evaluate(1, self::today());
        $this->assertSame(['2026-10-29 04:20:00'], $this->queries[0]['bind']);
    }

    public function testFreshnessCutOffIsTheOneTheVerifierAndHealthUse(): void
    {
        $now = (int)strtotime('2026-10-30 04:20:00 UTC');
        $this->rule()->evaluate(1, self::today());
        $cutoff = (int)strtotime($this->queries[0]['bind'][0] . ' UTC');

        $this->assertSame(Freshness::cutoff($now, 7), $cutoff);
        $this->assertTrue(Freshness::isFresh($cutoff, $now, 7), 'a list fetched exactly at the cut-off is fresh');
        $this->assertFalse(Freshness::isFresh($cutoff - 1, $now, 7), 'one second older is stale everywhere');
    }

    public function testBotWithMoreThanTwentyPercentUnverifiedHitsIsReported(): void
    {
        $this->lists(['gptbot' => '2026-10-29 03:15:00', 'ccbot' => '2026-10-28 03:15:00']);
        $this->crawl([
            ['bot_code' => 'gptbot', 'checked' => '160', 'unverified' => '40'], // 25% -> reported
            ['bot_code' => 'ccbot', 'checked' => '100', 'unverified' => '20'],  // exactly 20% -> not
        ]);

        $findings = $this->rule()->evaluate(1, self::today());

        $this->assertCount(1, $findings);
        $finding = $findings[0];
        $this->assertSame('spoofed_bots', $finding->ruleCode);
        $this->assertSame(Finding::SUBJECT_BOT, $finding->subjectType);
        $this->assertSame('gptbot', $finding->subjectRef);
        $this->assertSame(['gptbot'], $finding->subjects);
        $this->assertSame(MetricProviderInterface::METRIC_UNVERIFIED_SHARE, $finding->metric);
        $this->assertSame(40, $finding->affectedCount);
        // weight 2 x 10 x log10(41) = 32.26
        $this->assertSame(32, $finding->impactScore);
        $this->assertSame(RuleSupport::impactScore(2.0, 40), $finding->impactScore);
        $this->assertSame(25.0, $finding->evidence['share_percent']);
        $this->assertSame(160, $finding->evidence['checked_hits']);
        $this->assertSame(40, $finding->evidence['unverified_hits']);
        $this->assertSame(20, $finding->evidence['threshold_percent']);
        $this->assertSame('2026-10-29 03:15:00', $finding->evidence['list_fetched_at']);
        $this->assertSame(['2026-10-23', '2026-10-29'], [$finding->evidence['from'], $finding->evidence['to']]);
        $this->assertSame('GPTBOT', $finding->evidence['name']);
        $this->assertStringStartsWith('25.0% of the requests that claim to be GPTBOT', $finding->title);
        $this->assertStringContainsString('(40 of 160 checked', $finding->title);
    }

    public function testBelowMinimumVolumeIsIgnoredEvenIfTheQueryReturnsIt(): void
    {
        $this->lists(['gptbot' => '2026-10-29 03:15:00']);
        $this->crawl([['bot_code' => 'gptbot', 'checked' => '19', 'unverified' => '19']]);

        $this->assertSame([], $this->rule(20)->evaluate(1, self::today()));
    }

    public function testUnverifiedNeverExceedsChecked(): void
    {
        $this->lists(['gptbot' => '2026-10-29 03:15:00']);
        $this->crawl([['bot_code' => 'gptbot', 'checked' => '50', 'unverified' => '80']]);

        $finding = $this->rule()->evaluate(1, self::today())[0];
        $this->assertSame(50, $finding->affectedCount);
        $this->assertSame(100.0, $finding->evidence['share_percent']);
    }

    public function testQueryReadsCheckedRowsOfFreshBotsInTheLastSevenCompleteDays(): void
    {
        $this->lists(['gptbot' => '2026-10-29 03:15:00', 'ccbot' => '2026-10-28 03:15:00']);
        $this->rule(25)->evaluate(2, self::today());

        $this->assertRealRowsOnly(['panth_aiv_crawl_daily', 'panth_aiv_ip_range']);
        $crawl = $this->queriesWith('panth_aiv_crawl_daily');
        $this->assertCount(1, $crawl);
        $this->assertSame(['2026-10-23', '2026-10-29', 'ccbot', 'gptbot', 2, 25], $crawl[0]['bind']);
        $this->assertStringContainsString('d.checked_hits IS NOT NULL', $crawl[0]['sql']);
        $this->assertStringContainsString('d.store_id = ?', $crawl[0]['sql']);
        $this->assertStringContainsString('HAVING SUM(d.checked_hits) >= ?', $crawl[0]['sql']);
        $this->assertStringContainsString('LIMIT ' . RuleSupport::SCAN_LIMIT, $crawl[0]['sql']);
    }

    public function testAllStoreViewsHaveNoStoreFilter(): void
    {
        $this->lists(['gptbot' => '2026-10-29 03:15:00']);
        $this->rule()->evaluate(0, self::today());

        $crawl = $this->queriesWith('panth_aiv_crawl_daily');
        $this->assertStringNotContainsString('store_id', $crawl[0]['sql']);
        $this->assertSame(['2026-10-23', '2026-10-29', 'gptbot', 20], $crawl[0]['bind']);
    }

    public function testCodeLabelAndMetric(): void
    {
        $rule = $this->rule();
        $this->assertSame(SpoofedBots::CODE, $rule->code());
        $this->assertSame('Bot names used by other clients', $rule->label());
        $this->assertSame('unverified_share', $rule->metric());
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param array<string, string> $pairs bot code => last fetch
     * @return void
     */
    private function lists(array $pairs): void
    {
        $this->route('fetchPairs', 'FROM `panth_aiv_ip_range`', $pairs);
    }

    /**
     * @param array $rows
     * @return void
     */
    private function crawl(array $rows): void
    {
        $this->route('fetchAll', 'FROM `panth_aiv_crawl_daily`', $rows);
    }

    /**
     * Rule with a config that has the IP verification settings
     *
     * @param int $minVolume
     * @return SpoofedBots
     */
    private function rule(int $minVolume = 20): SpoofedBots
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('quoteIdentifier')->willReturnCallback(static fn ($name): string => '`' . $name . '`');
        foreach (['fetchAll' => [], 'fetchPairs' => []] as $method => $empty) {
            $connection->method($method)->willReturnCallback(function ($sql, $bind = []) use ($method, $empty) {
                $this->queries[] = ['method' => $method, 'sql' => (string)$sql, 'bind' => (array)$bind];
                foreach ($this->routes as [$routeMethod, $fragment, $result]) {
                    if ($routeMethod === $method && str_contains((string)$sql, $fragment)) {
                        return $result;
                    }
                }
                return $empty;
            });
        }
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $config = $this->createStub(Config::class);
        $config->method('recommendationsMinVolume')->willReturn($minVolume);
        $config->method('ipVerificationEnabled')->willReturnCallback(fn (): bool => $this->verification);
        $config->method('ipVerificationStaleDays')->willReturnCallback(fn (): int => $this->staleDays);
        $bots = $this->createStub(BotDirectory::class);
        $bots->method('describe')->willReturnCallback(
            static fn (string $code): array => ['name' => strtoupper($code), 'company' => 'Co', 'category' => 'training']
        );
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn((int)strtotime('2026-10-30 04:20:00 UTC'));
        return new SpoofedBots(
            new RuleSupport($resource, $config, new DataScope()),
            $this->logger(),
            $bots,
            $dateTime
        );
    }
}
