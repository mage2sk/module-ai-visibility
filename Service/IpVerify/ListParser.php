<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\IpVerify;

/**
 * Parses a published bot IP list into merged address ranges.
 *
 * Two formats, told apart by the body only (servers send these lists with any content type, even
 * application/octet-stream):
 * - Google-style JSON: {"prefixes": [{"ipv4Prefix": "192.0.2.0/24"}, {"ipv6Prefix": "2001:db8::/32"}]}
 * - plain text: one CIDR block or address per line; "#" starts a comment.
 * Blocks are normalised (host bits cleared), overlapping and adjacent blocks merged. Invalid entries and
 * blocks wider than MIN_PREFIX_V4 / MIN_PREFIX_V6 are skipped and counted. On top of that the merged list
 * may cover at most MAX_ADDRESSES_V4 IPv4 addresses (one /8 worth) and MAX_ADDRESSES_V6 IPv6 addresses
 * (one /16 worth) in total; a wider list is an error, so a broken or tampered list (for example every /8)
 * cannot mark large parts of the internet as verified. Published bot lists cover a few thousand IPv4
 * addresses. A list without one valid block, or over the cap, is an error, so the caller keeps the
 * ranges it already has. The updater applies the same cap to all lists of one bot together.
 */
class ListParser
{
    /**
     * Widest accepted blocks (published bot lists use /16 and narrower)
     */
    public const MIN_PREFIX_V4 = 8;
    public const MIN_PREFIX_V6 = 16;

    /**
     * Most blocks read from one list
     */
    public const MAX_ENTRIES = 50000;

    /**
     * Most addresses one list (or all lists of one bot) may cover in total: as much as the widest single
     * block that is accepted (IPv4 one /8, IPv6 one /16)
     */
    public const MAX_ADDRESSES_V4 = 2 ** (32 - self::MIN_PREFIX_V4);
    public const MAX_ADDRESSES_V6 = 2 ** (128 - self::MIN_PREFIX_V6);

    /**
     * Parse a list body
     *
     * @param string $body
     * @return array{ranges: array<int, array{0: int, 1: string, 2: string}>, invalid: int}
     * @throws \InvalidArgumentException When the body is not a list or holds no valid block
     */
    public function parse(string $body): array
    {
        if (str_starts_with($body, "\xEF\xBB\xBF")) {
            $body = substr($body, 3);
        }
        $trimmed = trim($body);
        if ($trimmed === '') {
            throw new \InvalidArgumentException('The list is empty.');
        }
        $entries = $trimmed[0] === '{' || $trimmed[0] === '['
            ? $this->jsonEntries($trimmed)
            : $this->textEntries($trimmed);
        if (count($entries) > self::MAX_ENTRIES) {
            throw new \InvalidArgumentException(sprintf('The list has more than %d entries.', self::MAX_ENTRIES));
        }

        $ranges = [];
        $invalid = 0;
        foreach ($entries as $entry) {
            $range = is_string($entry) ? IpMath::cidrRange($entry) : null;
            if ($range === null || $range[3] < $this->minPrefix($range[0])) {
                $invalid++;
                continue;
            }
            $ranges[] = [$range[0], $range[1], $range[2]];
        }
        if ($ranges === []) {
            throw new \InvalidArgumentException(sprintf(
                'The list holds no valid IP range (%d invalid entr%s).',
                $invalid,
                $invalid === 1 ? 'y' : 'ies'
            ));
        }
        $merged = IpMath::merge($ranges);
        self::assertCoverage($merged);
        return ['ranges' => $merged, 'invalid' => $invalid];
    }

    /**
     * Addresses covered per family: [4 => count, 6 => count] (floats: IPv6 counts exceed integers)
     *
     * @param array<int, array{0: int, 1: string, 2: string}> $ranges merged [family, from, to]
     * @return array{4: float, 6: float}
     */
    public static function coverage(array $ranges): array
    {
        $covered = [IpMath::FAMILY_V4 => 0.0, IpMath::FAMILY_V6 => 0.0];
        foreach ($ranges as [$family, $from, $to]) {
            if (isset($covered[$family])) {
                $covered[$family] += self::span($from, $to) + 1;
            }
        }
        return $covered;
    }

    /**
     * Throw when merged ranges cover more than MAX_ADDRESSES_V4 / MAX_ADDRESSES_V6 addresses
     *
     * @param array<int, array{0: int, 1: string, 2: string}> $ranges merged [family, from, to]
     * @return void
     * @throws \InvalidArgumentException
     */
    public static function assertCoverage(array $ranges): void
    {
        $covered = self::coverage($ranges);
        if ($covered[IpMath::FAMILY_V4] > self::MAX_ADDRESSES_V4) {
            throw new \InvalidArgumentException(sprintf(
                'The list covers %s IPv4 addresses, more than a bot list can (at most %s, one /8); it is not used.',
                number_format($covered[IpMath::FAMILY_V4], 0, '.', ','),
                number_format(self::MAX_ADDRESSES_V4, 0, '.', ',')
            ));
        }
        if ($covered[IpMath::FAMILY_V6] > self::MAX_ADDRESSES_V6) {
            throw new \InvalidArgumentException(
                'The list covers more IPv6 addresses than a bot list can (at most one /16); it is not used.'
            );
        }
    }

    /**
     * to - from of two packed addresses of one family (exact for IPv4; for IPv6 the byte differences are
     * summed, so small blocks far up the address space are not lost to rounding)
     *
     * @param string $from
     * @param string $to
     * @return float
     */
    private static function span(string $from, string $to): float
    {
        $value = 0.0;
        $length = min(strlen($from), strlen($to));
        for ($i = 0; $i < $length; $i++) {
            $value = $value * 256 + (ord($to[$i]) - ord($from[$i]));
        }
        return $value;
    }

    /**
     * Prefix strings of a JSON list (non-string values are returned as they are and counted invalid)
     *
     * @param string $body
     * @return array<int, mixed>
     * @throws \InvalidArgumentException
     */
    private function jsonEntries(string $body): array
    {
        try {
            $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('The list is not valid JSON: ' . $e->getMessage());
        }
        if (!is_array($data) || !isset($data['prefixes']) || !is_array($data['prefixes'])) {
            throw new \InvalidArgumentException('The JSON list has no "prefixes" array.');
        }
        $entries = [];
        foreach ($data['prefixes'] as $item) {
            if (!is_array($item)) {
                $entries[] = null;
                continue;
            }
            $found = false;
            foreach (['ipv4Prefix', 'ipv6Prefix'] as $key) {
                if (array_key_exists($key, $item)) {
                    $entries[] = $item[$key];
                    $found = true;
                }
            }
            if (!$found) {
                $entries[] = null;
            }
        }
        return $entries;
    }

    /**
     * Non-empty lines of a text list without comments
     *
     * @param string $body
     * @return string[]
     */
    private function textEntries(string $body): array
    {
        $entries = [];
        foreach (preg_split('/\r\n|\r|\n/', $body) ?: [] as $line) {
            $hash = strpos($line, '#');
            if ($hash !== false) {
                $line = substr($line, 0, $hash);
            }
            $line = trim($line);
            if ($line !== '') {
                $entries[] = $line;
            }
        }
        return $entries;
    }

    /**
     * Widest accepted prefix of a family
     *
     * @param int $family
     * @return int
     */
    private function minPrefix(int $family): int
    {
        return $family === IpMath::FAMILY_V4 ? self::MIN_PREFIX_V4 : self::MIN_PREFIX_V6;
    }
}
