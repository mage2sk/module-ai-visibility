<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\IpVerify;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\IpVerify\IpMath;
use Panth\AiVisibility\Service\IpVerify\ListParser;
use Panth\AiVisibility\Service\IpVerify\RangeStore;
use Panth\AiVisibility\Service\IpVerify\Verifier;
use PHPUnit\Framework\TestCase;

class VerifierTest extends TestCase
{
    private const NOW = 1793934900; // 2026-11-06 03:15:00 UTC

    /**
     * @var bool ip_verification/enabled
     */
    private bool $enabled = true;

    /**
     * @var int ip_verification/stale_days
     */
    private int $staleDays = 7;

    /**
     * @var array<string, array> Compiled ranges served by the range store
     */
    private array $compiled = [];

    /**
     * @var int Calls of RangeStore::compiled()
     */
    private int $compiledCalls = 0;

    protected function setUp(): void
    {
        $this->enabled = true;
        $this->staleDays = 7;
        $this->compiledCalls = 0;
        $fetched = gmdate('Y-m-d H:i:s', self::NOW - 86400);
        $this->compiled = RangeStore::compile(array_merge(
            self::rows('gptbot', "20.171.207.0/24\n52.230.152.0/24\n", $fetched),
            self::rows('ccbot', self::fixture('ccbot.json'), $fetched),
            self::rows('chatgpt_user', self::fixture('chatgpt-user.json'), $fetched)
        ));
    }

    /**
     * @dataProvider checks
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('checks')]
    public function testVerify(string $bot, string $ip, ?int $expected): void
    {
        $this->assertSame($expected, $this->verifier()->verify($bot, $ip));
    }

    public static function checks(): array
    {
        return [
            'inside' => ['gptbot', '20.171.207.77', 1],
            'first address' => ['gptbot', '20.171.207.0', 1],
            'last address' => ['gptbot', '20.171.207.255', 1],
            'second block' => ['gptbot', '52.230.152.4', 1],
            'just before' => ['gptbot', '20.171.206.255', 0],
            'just after' => ['gptbot', '20.171.208.0', 0],
            'between blocks' => ['gptbot', '40.0.0.1', 0],
            'below every block' => ['gptbot', '1.1.1.1', 0],
            'above every block' => ['gptbot', '223.255.255.1', 0],
            'other bot\'s range' => ['gptbot', '3.41.188.33', 0],
            'ipv4-mapped ipv6' => ['gptbot', '::ffff:20.171.207.77', 1],
            'ipv4-mapped ipv6 outside' => ['gptbot', '::ffff:8.8.8.8', 0],
            'ipv6 when the list has only ipv4' => ['gptbot', '2606:4700::1111', 0],
            'ipv6 inside' => ['ccbot', '2600:1f28:365:80ab::1', 1],
            'ipv6 first address' => ['ccbot', '2600:1f28:365:8000::', 1],
            'ipv6 last address' => ['ccbot', '2600:1f28:365:80ff:ffff:ffff:ffff:ffff', 1],
            'ipv6 just after' => ['ccbot', '2600:1f28:365:8100::', 0],
            'ipv6 just before' => ['ccbot', '2600:1f28:365:7fff:ffff:ffff:ffff:ffff', 0],
            'merged adjacent ccbot blocks' => ['ccbot', '18.97.14.90', 1],
            'published list fixture' => ['chatgpt_user', '104.210.139.200', 1],
            'published list fixture miss' => ['chatgpt_user', '104.210.139.210', 0],
            'bot without a list' => ['claudebot', '20.171.207.77', null],
            'empty bot code' => ['', '20.171.207.77', null],
            'invalid address' => ['gptbot', 'unknown', null],
            'empty address' => ['gptbot', '', null],
            'private address (proxy)' => ['gptbot', '10.0.0.8', null],
            'loopback' => ['gptbot', '127.0.0.1', null],
            'ipv6 loopback' => ['gptbot', '::1', null],
            'docker network' => ['gptbot', '172.18.0.1', null],
        ];
    }

    public function testFeatureOffChecksNothingAndReadsNoCache(): void
    {
        $this->enabled = false;
        $this->assertNull($this->verifier()->verify('gptbot', '20.171.207.77'));
        $this->assertSame(0, $this->compiledCalls);
    }

    public function testStaleListIsNotCheckedRatherThanUnverified(): void
    {
        $this->compiled['gptbot']['fetched'] = self::NOW - 7 * 86400;
        $this->assertSame(1, $this->verifier()->verify('gptbot', '20.171.207.77'), 'Exactly 7 days is still fresh');
        $this->assertSame(0, $this->verifier()->verify('gptbot', '8.8.8.8'));

        $this->compiled['gptbot']['fetched'] = self::NOW - 7 * 86400 - 1;
        $this->assertNull($this->verifier()->verify('gptbot', '20.171.207.77'));
        $this->assertNull($this->verifier()->verify('gptbot', '8.8.8.8'));

        $this->staleDays = 30;
        $this->assertSame(1, $this->verifier()->verify('gptbot', '20.171.207.77'));
    }

    public function testListWithoutAFetchTimeIsStale(): void
    {
        unset($this->compiled['gptbot']['fetched']);
        $this->assertNull($this->verifier()->verify('gptbot', '20.171.207.77'));
    }

    public function testMalformedCompiledEntryIsNotChecked(): void
    {
        $this->compiled['gptbot'] = 'broken';
        $this->assertNull($this->verifier()->verify('gptbot', '20.171.207.77'));
    }

    public function testBinarySearchAgreesWithALinearScan(): void
    {
        // Deterministic pseudo-random 32-bit numbers from sha1 (no global random state)
        $number = static fn (string $seed): int => (int)hexdec(substr(sha1($seed), 0, 8));
        for ($round = 0; $round < 20; $round++) {
            $lines = [];
            for ($i = 0; $i < 300; $i++) {
                $lines[] = long2ip($number("a$round-$i")) . '/' . (8 + $number("p$round-$i") % 25);
            }
            // Merged like ListParser does, but without its coverage cap (wide random blocks on purpose)
            $ranges = IpMath::merge(array_map(static function (string $cidr): array {
                $range = IpMath::cidrRange($cidr);
                return [$range[0], $range[1], $range[2]];
            }, $lines));
            $starts = array_map(static fn (array $r) => RangeStore::key($r[1]), $ranges);
            $ends = array_map(static fn (array $r) => RangeStore::key($r[2]), $ranges);
            for ($probe = 0; $probe < 200; $probe++) {
                $key = $probe % 4 === 0
                    ? $starts[$number("s$round-$probe") % count($starts)] + ($number("d$round-$probe") % 3) - 1
                    : $number("k$round-$probe");
                $linear = false;
                foreach (array_keys($ranges) as $index) {
                    if ($starts[$index] <= $key && $key <= $ends[$index]) {
                        $linear = true;
                        break;
                    }
                }
                $this->assertSame($linear, Verifier::contains($starts, $ends, $key), 'key ' . $key);
            }
        }
    }

    public function testContainsWithIpv6HexKeys(): void
    {
        $range = IpMath::cidrRange('2600:1f28:365:8000::/56');
        $starts = [RangeStore::key($range[1])];
        $ends = [RangeStore::key($range[2])];
        $inside = RangeStore::key((string)inet_pton('2600:1f28:365:8042::9'));
        $outside = RangeStore::key((string)inet_pton('2600:1f28:365:9000::'));
        $this->assertTrue(Verifier::contains($starts, $ends, $inside));
        $this->assertFalse(Verifier::contains($starts, $ends, $outside));
        $this->assertFalse(Verifier::contains([], [], RangeStore::key((string)inet_pton('2600::'))));
    }

    public function testManyChecksReadTheCompiledListThroughTheStoreOnly(): void
    {
        $verifier = $this->verifier();
        for ($i = 0; $i < 1000; $i++) {
            $verifier->verify('chatgpt_user', long2ip(1755000000 + $i));
        }
        // The store memoises its cache read; the verifier keeps no copy and never touches the database.
        $this->assertSame(1000, $this->compiledCalls);
    }

    /**
     * Verifier with stubbed config, store and clock
     *
     * @return Verifier
     */
    private function verifier(): Verifier
    {
        $config = $this->createStub(Config::class);
        $config->method('ipVerificationEnabled')->willReturnCallback(fn (): bool => $this->enabled);
        $config->method('ipVerificationStaleDays')->willReturnCallback(fn (): int => $this->staleDays);
        $store = $this->createStub(RangeStore::class);
        $store->method('compiled')->willReturnCallback(function (): array {
            $this->compiledCalls++;
            return $this->compiled;
        });
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(self::NOW);
        return new Verifier($config, $store, $dateTime);
    }

    /**
     * Stored rows of a parsed list
     *
     * @param string $bot
     * @param string $body
     * @param string $fetchedAt
     * @return array
     */
    private static function rows(string $bot, string $body, string $fetchedAt): array
    {
        $rows = [];
        foreach ((new ListParser())->parse($body)['ranges'] as [$family, $from, $to]) {
            $rows[] = ['bot_code' => $bot, 'family' => $family, 'ip_from' => $from, 'ip_to' => $to,
                'fetched_at' => $fetchedAt];
        }
        return $rows;
    }

    /**
     * Fixture body
     *
     * @param string $file
     * @return string
     */
    private static function fixture(string $file): string
    {
        return (string)file_get_contents(__DIR__ . '/_files/' . $file);
    }
}
