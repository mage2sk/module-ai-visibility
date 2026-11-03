<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\DeepTest;

use Magento\Framework\HTTP\ClientFactory;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\IpVerify\IpMath;
use Panth\AiVisibility\Service\IpVerify\ListParser;
use Panth\AiVisibility\Service\IpVerify\ListUpdater;
use Panth\AiVisibility\Service\IpVerify\RangeStore;
use Panth\AiVisibility\Service\IpVerify\Verifier;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Deep test F3 (1.2): IP verification. No test makes a network request.
 */
class V12F3Test extends TestCase
{
    private const NOW = 1793610000; // 2026-11-02 09:00:00 UTC

    /**
     * Addresses a bot on the internet cannot have: a shop that sees one is behind a proxy / NAT
     *
     * @dataProvider internalAddresses
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('internalAddresses')]
    public function testSharedAndSpecialRangesAreInternal(string $ip): void
    {
        $this->assertTrue(IpMath::isInternal($ip), $ip . ' must count as internal (not checkable)');
    }

    public static function internalAddresses(): array
    {
        return [
            'carrier-grade NAT / cloud LB 100.64/10' => ['100.64.3.4'],
            'carrier-grade NAT upper end' => ['100.127.255.254'],
            'IETF protocol assignments 192.0.0/24' => ['192.0.0.8'],
            'benchmarking 198.18/15' => ['198.18.0.1'],
        ];
    }

    /**
     * A real bot hit seen through a CGNAT / 100.64/10 load balancer must be NULL (not checked), not 0
     */
    public function testVerifierDoesNotMarkCgnatProxyAddressUnverified(): void
    {
        $this->assertNull($this->verifier("20.171.206.0/24\n")->verify('gptbot', '100.64.3.4'));
    }

    /**
     * @dataProvider boundaries
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('boundaries')]
    public function testRangeBoundaries(string $ip, ?int $expected): void
    {
        $list = "132.196.86.0/24\n20.125.66.80/28\n20.171.206.0/24\n20.171.207.0/24\n2600:1f28:365:80b0::/60\n";
        $this->assertSame($expected, $this->verifier($list)->verify('gptbot', $ip));
    }

    public static function boundaries(): array
    {
        return [
            'first of /28' => ['20.125.66.80', 1],
            'last of /28' => ['20.125.66.95', 1],
            'one before /28' => ['20.125.66.79', 0],
            'one after /28' => ['20.125.66.96', 0],
            'merged adjacent /24s end' => ['20.171.207.255', 1],
            'after merged block' => ['20.171.208.0', 0],
            'mapped v4' => ['::ffff:20.171.206.1', 1],
            'v6 inside /60' => ['2600:1f28:365:80bf:ffff:ffff:ffff:ffff', 1],
            'v6 after /60' => ['2600:1f28:365:80c0::', 0],
            'private' => ['10.1.2.3', null],
            'garbage' => ['20.171.206.1, 8.8.8.8', null],
        ];
    }

    /**
     * ListParser promises that a broken or tampered list "cannot mark every address as verified"
     */
    public function testListOfEveryV4SlashEightIsNotAccepted(): void
    {
        $body = implode("\n", array_map(static fn (int $i): string => $i . '.0.0.0/8', range(1, 223)));
        try {
            $parsed = (new ListParser())->parse($body);
        } catch (\InvalidArgumentException $e) {
            $this->addToAssertionCount(1);
            return;
        }
        $covered = 0;
        foreach ($parsed['ranges'] as [$family, $from, $to]) {
            $covered += RangeStore::key($to) - RangeStore::key($from) + 1;
        }
        $this->assertLessThan(1 << 24, $covered, 'a single list must not verify more than a /8 worth of IPv4 space');
    }

    /**
     * The Magento client reports the FIRST status of a followed redirect chain (parseHeaders only reads the
     * first status line), so a list served behind a 301/302 is never stored although its body arrived.
     */
    public function testListBehindRedirectIsStored(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('ipVerificationEnabled')->willReturn(true);
        $config->method('ipVerificationSources')->willReturn([
            ['bot_code' => 'gptbot', 'url' => 'https://example.com/old-gptbot.json'],
        ]);
        $factory = $this->createStub(ClientFactory::class);
        $factory->method('create')->willReturnCallback(static fn () => new V12F3RedirectingCurl());
        $store = $this->createMock(RangeStore::class);
        $store->expects($this->once())->method('replace');
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(self::NOW);
        $updater = new ListUpdater(
            $config,
            $factory,
            new ListParser(),
            $store,
            $dateTime,
            $this->createStub(LoggerInterface::class)
        );
        $result = $updater->refresh();
        $this->assertTrue($result['lists'][0]['ok'], (string)$result['lists'][0]['error']);
    }

    /**
     * Verifier over one bot's list fetched an hour ago
     *
     * @param string $list
     * @return Verifier
     */
    private function verifier(string $list): Verifier
    {
        $rows = [];
        foreach ((new ListParser())->parse($list)['ranges'] as [$family, $from, $to]) {
            $rows[] = [
                'bot_code' => 'gptbot',
                'family' => $family,
                'ip_from' => $from,
                'ip_to' => $to,
                'fetched_at' => gmdate('Y-m-d H:i:s', self::NOW - 3600),
            ];
        }
        $compiled = RangeStore::compile($rows);
        $config = $this->createStub(Config::class);
        $config->method('ipVerificationEnabled')->willReturn(true);
        $config->method('ipVerificationStaleDays')->willReturn(7);
        $store = $this->createStub(RangeStore::class);
        $store->method('compiled')->willReturn($compiled);
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(self::NOW);
        return new Verifier($config, $store, $dateTime);
    }
}
