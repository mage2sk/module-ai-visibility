<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\IpVerify;

/**
 * Address and CIDR arithmetic on packed (inet_pton) addresses.
 *
 * IPv4 addresses are 4 bytes, IPv6 addresses 16 bytes. An IPv4-mapped IPv6 address (::ffff:a.b.c.d) is
 * always treated as the IPv4 address it carries, so a bot that connects over a dual-stack socket is
 * still matched against the IPv4 ranges. Packed addresses of one family have the same length, so
 * strcmp() orders them numerically.
 */
class IpMath
{
    public const FAMILY_V4 = 4;
    public const FAMILY_V6 = 6;

    /**
     * Prefix of an IPv4-mapped IPv6 address (80 zero bits, 16 one bits)
     */
    private const MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xFF\xFF";

    /**
     * Addresses a bot on the internet cannot have (IANA IPv4 / IPv6 special-purpose address registries,
     * the blocks that are not globally reachable, plus multicast and the future-use space; the RFC 1918
     * private blocks are left to PHP's FILTER_FLAG_NO_PRIV_RANGE check in isInternal()). A shop that
     * sees one of them sees its own proxy, load balancer, carrier-grade NAT or tunnel, so the hit is not
     * checked (NULL) instead of being counted as spoofed.
     */
    public const SPECIAL_RANGES = [
        '0.0.0.0/8',          // "this network"
        '100.64.0.0/10',      // shared address space: carrier-grade NAT, cloud load balancers, VPN overlays
        '127.0.0.0/8',        // loopback
        '169.254.0.0/16',     // link-local
        '192.0.0.0/24',       // IETF protocol assignments
        '192.0.2.0/24',       // documentation (TEST-NET-1)
        '192.88.99.0/24',     // deprecated 6to4 relay anycast
        '198.18.0.0/15',      // benchmarking
        '198.51.100.0/24',    // documentation (TEST-NET-2)
        '203.0.113.0/24',     // documentation (TEST-NET-3)
        '224.0.0.0/4',        // multicast
        '240.0.0.0/4',        // reserved for future use, incl. limited broadcast 255.255.255.255
        '::/96',              // unspecified, loopback, IPv4-compatible (deprecated)
        '64:ff9b::/96',       // NAT64 well-known prefix: the shop sees the translator
        '64:ff9b:1::/48',     // NAT64 local use
        '100::/64',           // discard-only
        '2001::/23',          // IETF protocol assignments (incl. Teredo tunnels)
        '2001:db8::/32',      // documentation
        '2002::/16',          // 6to4 tunnels
        '3fff::/20',          // documentation
        '5f00::/16',          // segment routing (SRv6) SIDs
        'fc00::/7',           // unique local
        'fe80::/10',          // link-local
        'fec0::/10',          // site-local (deprecated)
        'ff00::/8',           // multicast
    ];

    /**
     * @var array<int, array{0: int, 1: string, 2: string}>|null Compiled SPECIAL_RANGES
     */
    private static ?array $special = null;

    /**
     * Packed address (4 or 16 bytes) of a textual IPv4 / IPv6 address, or null when invalid
     *
     * @param string $address
     * @return string|null
     */
    public static function pack(string $address): ?string
    {
        $address = trim($address);
        if ($address === '' || strlen($address) > 45 || filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = inet_pton($address);
        if (!is_string($packed) || (strlen($packed) !== 4 && strlen($packed) !== 16)) {
            return null;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, self::MAPPED_PREFIX)) {
            return substr($packed, 12);
        }
        return $packed;
    }

    /**
     * Family (4 or 6) of a packed address
     *
     * @param string $packed
     * @return int
     */
    public static function ipFamily(string $packed): int
    {
        return strlen($packed) === 4 ? self::FAMILY_V4 : self::FAMILY_V6;
    }

    /**
     * Whether an address is one a bot on the internet cannot connect from (SPECIAL_RANGES, plus whatever
     * PHP counts as private or reserved): the shop then sees a proxy, load balancer or NAT, not the bot
     *
     * @param string $address
     * @return bool
     */
    public static function isInternal(string $address): bool
    {
        $packed = self::pack($address);
        if ($packed === null) {
            return true;
        }
        $family = self::ipFamily($packed);
        foreach (self::specialRanges() as [$rangeFamily, $from, $to]) {
            if ($rangeFamily === $family && strcmp($from, $packed) <= 0 && strcmp($packed, $to) <= 0) {
                return true;
            }
        }
        $plain = (string)inet_ntop($packed);
        return filter_var($plain, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /**
     * Special-purpose ranges as [family, from, to] (compiled once per process)
     *
     * @return array<int, array{0: int, 1: string, 2: string}>
     */
    private static function specialRanges(): array
    {
        if (self::$special === null) {
            $ranges = [];
            foreach (self::SPECIAL_RANGES as $cidr) {
                $range = self::cidrRange($cidr);
                if ($range !== null) {
                    $ranges[] = [$range[0], $range[1], $range[2]];
                }
            }
            self::$special = $ranges;
        }
        return self::$special;
    }

    /**
     * First and last packed address of a CIDR block ("192.0.2.5/24" -> 192.0.2.0 - 192.0.2.255)
     *
     * A bare address is a single-address block (/32 or /128). An IPv4-mapped IPv6 block with a prefix of
     * at least 96 becomes the IPv4 block it covers. Returns [family, from, to, prefix] or null when invalid.
     *
     * @param string $cidr
     * @return array{0: int, 1: string, 2: string, 3: int}|null
     */
    public static function cidrRange(string $cidr): ?array
    {
        $cidr = trim($cidr);
        $parts = explode('/', $cidr);
        if (count($parts) > 2 || $parts[0] === '') {
            return null;
        }
        $address = trim($parts[0]);
        if (strlen($address) > 45 || filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = inet_pton($address);
        if (!is_string($packed) || (strlen($packed) !== 4 && strlen($packed) !== 16)) {
            return null;
        }
        $bits = strlen($packed) * 8;
        $prefix = $bits;
        if (count($parts) === 2) {
            $text = trim($parts[1]);
            if ($text === '' || strlen($text) > 3 || !ctype_digit($text) || (int)$text > $bits) {
                return null;
            }
            $prefix = (int)$text;
        }
        if ($bits === 128 && $prefix >= 96 && str_starts_with($packed, self::MAPPED_PREFIX)) {
            $packed = substr($packed, 12);
            $prefix -= 96;
        }
        [$from, $to] = self::blockBounds($packed, $prefix);
        return [self::ipFamily($packed), $from, $to, $prefix];
    }

    /**
     * First and last address of the block of $prefix bits around a packed address
     *
     * @param string $packed
     * @param int $prefix
     * @return array{0: string, 1: string}
     */
    public static function blockBounds(string $packed, int $prefix): array
    {
        $from = '';
        $to = '';
        $length = strlen($packed);
        for ($i = 0; $i < $length; $i++) {
            $keep = max(0, min(8, $prefix - 8 * $i));
            $mask = $keep === 0 ? 0 : (0xFF << (8 - $keep)) & 0xFF;
            $byte = ord($packed[$i]) & $mask;
            $from .= chr($byte);
            $to .= chr($byte | (~$mask & 0xFF));
        }
        return [$from, $to];
    }

    /**
     * The packed address right after $packed, or null after the last address of the family
     *
     * @param string $packed
     * @return string|null
     */
    public static function next(string $packed): ?string
    {
        for ($i = strlen($packed) - 1; $i >= 0; $i--) {
            $byte = ord($packed[$i]);
            if ($byte < 0xFF) {
                return substr($packed, 0, $i) . chr($byte + 1) . str_repeat("\0", strlen($packed) - $i - 1);
            }
        }
        return null;
    }

    /**
     * Sort ranges and merge overlapping or adjacent ones (per family)
     *
     * @param array<int, array{0: int, 1: string, 2: string}> $ranges [family, from, to]
     * @return array<int, array{0: int, 1: string, 2: string}>
     */
    public static function merge(array $ranges): array
    {
        usort($ranges, static function (array $a, array $b): int {
            // strcmp, never <=>: packed addresses can look like numeric strings.
            return ($a[0] <=> $b[0]) ?: strcmp($a[1], $b[1]);
        });
        $merged = [];
        $current = null;
        foreach ($ranges as $range) {
            if ($current !== null && $current[0] === $range[0]) {
                $after = self::next($current[2]);
                if ($after === null || strcmp($range[1], $after) <= 0) {
                    if (strcmp($range[2], $current[2]) > 0) {
                        $current[2] = $range[2];
                    }
                    continue;
                }
            }
            if ($current !== null) {
                $merged[] = $current;
            }
            $current = [$range[0], $range[1], $range[2]];
        }
        if ($current !== null) {
            $merged[] = $current;
        }
        return $merged;
    }
}
