<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\IpVerify;

use Panth\AiVisibility\Service\IpVerify\IpMath;
use PHPUnit\Framework\TestCase;

class IpMathTest extends TestCase
{
    /**
     * @dataProvider addresses
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('addresses')]
    public function testPack(string $address, ?string $expected): void
    {
        $packed = IpMath::pack($address);
        $this->assertSame($expected, $packed === null ? null : inet_ntop($packed));
    }

    public static function addresses(): array
    {
        return [
            'ipv4' => ['20.171.207.5', '20.171.207.5'],
            'ipv4 with spaces' => [' 20.171.207.5 ', '20.171.207.5'],
            'ipv6' => ['2600:1F28:365:8000::5', '2600:1f28:365:8000::5'],
            'ipv4-mapped ipv6 is ipv4' => ['::ffff:20.171.207.5', '20.171.207.5'],
            'ipv4-mapped ipv6 in hex' => ['::ffff:14ab:cf05', '20.171.207.5'],
            'empty' => ['', null],
            'octet too big' => ['256.1.1.1', null],
            'three octets' => ['20.171.207', null],
            'text' => ['localhost', null],
            'zone id' => ['fe80::1%eth0', null],
            'cidr is not an address' => ['20.171.207.0/24', null],
            'two addresses' => ['20.171.207.5, 1.1.1.1', null],
        ];
    }

    public function testFamily(): void
    {
        $this->assertSame(4, IpMath::ipFamily((string)IpMath::pack('8.8.8.8')));
        $this->assertSame(6, IpMath::ipFamily((string)IpMath::pack('2606:4700::1111')));
        $this->assertSame(4, IpMath::ipFamily((string)IpMath::pack('::ffff:8.8.8.8')));
    }

    /**
     * @dataProvider internalAddresses
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('internalAddresses')]
    public function testIsInternal(string $address, bool $expected): void
    {
        $this->assertSame($expected, IpMath::isInternal($address));
    }

    public static function internalAddresses(): array
    {
        return [
            'public ipv4' => ['20.171.207.5', false],
            'public ipv6' => ['2600:1f28:365:8000::5', false],
            'mapped public ipv4' => ['::ffff:20.171.207.5', false],
            'private 10/8' => ['10.1.2.3', true],
            'private 192.168/16' => ['192.168.65.1', true],
            'private 172.16/12' => ['172.20.0.1', true],
            'mapped private' => ['::ffff:172.20.0.1', true],
            'loopback' => ['127.0.0.1', true],
            'ipv6 loopback' => ['::1', true],
            'link-local ipv6' => ['fe80::1', true],
            'unique local ipv6' => ['fd00::1', true],
            'invalid' => ['nope', true],
            // IANA special-purpose blocks that PHP's filter does not flag
            'shared/CGNAT first' => ['100.64.0.0', true],
            'shared/CGNAT last' => ['100.127.255.255', true],
            'just below CGNAT' => ['100.63.255.255', false],
            'just above CGNAT' => ['100.128.0.0', false],
            'mapped CGNAT' => ['::ffff:100.64.3.4', true],
            'IETF protocol assignments' => ['192.0.0.8', true],
            'documentation 192.0.2/24' => ['192.0.2.10', true],
            '6to4 relay anycast' => ['192.88.99.1', true],
            'benchmarking first' => ['198.18.0.0', true],
            'benchmarking last' => ['198.19.255.255', true],
            'just above benchmarking' => ['198.20.0.0', false],
            'documentation 198.51.100/24' => ['198.51.100.7', true],
            'documentation 203.0.113/24' => ['203.0.113.7', true],
            'multicast' => ['224.0.0.251', true],
            'reserved 240/4' => ['250.1.2.3', true],
            'broadcast' => ['255.255.255.255', true],
            'this network' => ['0.1.2.3', true],
            'link-local ipv4' => ['169.254.10.1', true],
            'NAT64' => ['64:ff9b::1406:cf05', true],
            'discard-only' => ['100::1', true],
            'teredo' => ['2001:0:4136:e378::1', true],
            'ipv6 documentation' => ['2001:db8::1', true],
            'ipv6 documentation 3fff' => ['3fff:1::1', true],
            '6to4' => ['2002:c000:204::1', true],
            'site-local' => ['fec0::1', true],
            'ipv6 multicast' => ['ff02::1', true],
            'ipv4-compatible' => ['::20.171.207.5', true],
            'google ipv6 (outside 2001::/23)' => ['2001:4860:4801:10::1', false],
            'public 2001:200::' => ['2001:200::1', false],
        ];
    }

    /**
     * @dataProvider cidrs
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('cidrs')]
    public function testCidrRange(string $cidr, ?array $expected): void
    {
        $range = IpMath::cidrRange($cidr);
        if ($expected === null) {
            $this->assertNull($range);
            return;
        }
        $this->assertNotNull($range);
        $this->assertSame($expected, [$range[0], inet_ntop($range[1]), inet_ntop($range[2]), $range[3]]);
    }

    public static function cidrs(): array
    {
        return [
            'aligned /24' => ['20.171.207.0/24', [4, '20.171.207.0', '20.171.207.255', 24]],
            'host bits cleared' => ['10.0.0.5/24', [4, '10.0.0.0', '10.0.0.255', 24]],
            'non byte-aligned /12' => ['10.17.2.3/12', [4, '10.16.0.0', '10.31.255.255', 12]],
            'non byte-aligned /27' => ['17.241.208.170/27', [4, '17.241.208.160', '17.241.208.191', 27]],
            '/31' => ['52.230.152.9/31', [4, '52.230.152.8', '52.230.152.9', 31]],
            '/32' => ['52.230.152.9/32', [4, '52.230.152.9', '52.230.152.9', 32]],
            'bare ipv4 is /32' => ['52.230.152.9', [4, '52.230.152.9', '52.230.152.9', 32]],
            '/0' => ['1.2.3.4/0', [4, '0.0.0.0', '255.255.255.255', 0]],
            '/1' => ['200.0.0.1/1', [4, '128.0.0.0', '255.255.255.255', 1]],
            'ipv6 /56' => [
                '2600:1f28:365:8000::/56',
                [6, '2600:1f28:365:8000::', '2600:1f28:365:80ff:ffff:ffff:ffff:ffff', 56],
            ],
            'ipv6 /50 not aligned' => [
                '2001:db8:abcd:1234::7/50',
                [6, '2001:db8:abcd::', '2001:db8:abcd:3fff:ffff:ffff:ffff:ffff', 50],
            ],
            'ipv6 /128' => ['2600:1f28:365:8000::5/128', [6, '2600:1f28:365:8000::5', '2600:1f28:365:8000::5', 128]],
            'bare ipv6 is /128' => [
                '2600:1f28:365:8000::5',
                [6, '2600:1f28:365:8000::5', '2600:1f28:365:8000::5', 128],
            ],
            'ipv6 /0' => ['2600::1/0', [6, '::', 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', 0]],
            'mapped /120 is ipv4 /24' => ['::ffff:20.171.207.9/120', [4, '20.171.207.0', '20.171.207.255', 24]],
            'mapped /80 stays ipv6' => ['::ffff:20.171.207.9/80', [6, '::', '::ffff:255.255.255.255', 80]],
            'spaces around' => [' 20.171.207.0/24 ', [4, '20.171.207.0', '20.171.207.255', 24]],
            'prefix too long ipv4' => ['10.0.0.0/33', null],
            'prefix too long ipv6' => ['2600::/129', null],
            'negative prefix' => ['10.0.0.0/-1', null],
            'empty prefix' => ['10.0.0.0/', null],
            'two slashes' => ['10.0.0.0/8/9', null],
            'letters in prefix' => ['10.0.0.0/2a', null],
            'no address' => ['/24', null],
            'bad address' => ['10.0.0/24', null],
            'empty' => ['', null],
        ];
    }

    public function testNext(): void
    {
        $this->assertSame('10.0.1.0', inet_ntop((string)IpMath::next((string)inet_pton('10.0.0.255'))));
        $this->assertSame('11.0.0.0', inet_ntop((string)IpMath::next((string)inet_pton('10.255.255.255'))));
        $this->assertSame('0.0.0.1', inet_ntop((string)IpMath::next((string)inet_pton('0.0.0.0'))));
        $this->assertNull(IpMath::next((string)inet_pton('255.255.255.255')));
        $this->assertSame('2600::1:0', inet_ntop((string)IpMath::next((string)inet_pton('2600::ffff'))));
        $this->assertNull(IpMath::next((string)inet_pton('ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff')));
    }

    public function testMergeJoinsOverlappingAndAdjacentRangesPerFamily(): void
    {
        $ranges = [
            self::range('10.0.2.0/24'),
            self::range('2600:1f28:365:8000::/57'),
            self::range('10.0.0.0/24'),
            self::range('10.0.0.128/25'),     // inside 10.0.0.0/24
            self::range('10.0.1.0/24'),       // adjacent to 10.0.0.0/24
            self::range('2600:1f28:365:8080::/57'), // adjacent to the first ipv6 block
            self::range('10.0.4.0/24'),       // gap at 10.0.3.x
            self::range('10.0.4.10/32'),      // inside 10.0.4.0/24
        ];
        $merged = array_map(
            static fn (array $r): string => $r[0] . ' ' . inet_ntop($r[1]) . '-' . inet_ntop($r[2]),
            IpMath::merge($ranges)
        );
        $this->assertSame([
            '4 10.0.0.0-10.0.2.255',
            '4 10.0.4.0-10.0.4.255',
            '6 2600:1f28:365:8000::-2600:1f28:365:80ff:ffff:ffff:ffff:ffff',
        ], $merged);
    }

    public function testMergeKeepsRangesThatOnlyTouchAfterAGapApart(): void
    {
        $merged = IpMath::merge([self::range('10.0.0.0/32'), self::range('10.0.0.2/32')]);
        $this->assertCount(2, $merged);
    }

    public function testMergeHandlesTheLastAddressOfTheFamily(): void
    {
        $merged = IpMath::merge([
            self::range('255.255.255.0/24'),
            self::range('255.255.255.255/32'),
            self::range('0.0.0.0/0'),
        ]);
        $this->assertSame([[4, inet_pton('0.0.0.0'), inet_pton('255.255.255.255')]], $merged);
    }

    public function testMergeOrdersBytesNotNumbers(): void
    {
        // 4-byte strings that <=> would compare as numbers (1e10 > 2000); byte order puts "1e10" first.
        $merged = IpMath::merge([[4, '2000', '2000'], [4, '1e10', '1e10']]);
        $this->assertSame(['1e10', '2000'], array_column($merged, 1));
    }

    public function testMergeOfNothingIsNothing(): void
    {
        $this->assertSame([], IpMath::merge([]));
    }

    /**
     * [family, from, to] of a CIDR block
     *
     * @param string $cidr
     * @return array
     */
    private static function range(string $cidr): array
    {
        $range = IpMath::cidrRange($cidr);
        return [$range[0], $range[1], $range[2]];
    }
}
