<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\IpVerify;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Panth\AiVisibility\Api\IpVerifierInterface;
use Panth\AiVisibility\Model\Config;

/**
 * Checks a bot hit's IP address against the bot's published ranges.
 *
 * Reads the compiled ranges once per process from the Magento cache (RangeStore) and binary-searches the
 * sorted starts, so a check is O(log n) and makes no database query while the cache is warm. Not checked
 * (null): feature off, bot without a list, list not fresh (Freshness), invalid address, or an internal
 * address (private, shared/CGNAT, loopback, link-local, documentation, benchmarking, multicast and the
 * other special-purpose ranges, see IpMath::isInternal()), which means the shop sees a proxy and not the
 * bot. The address is only compared in memory: never logged, never stored.
 */
class Verifier implements IpVerifierInterface
{
    /**
     * @param Config $config
     * @param RangeStore $rangeStore
     * @param DateTime $dateTime
     */
    public function __construct(
        private readonly Config $config,
        private readonly RangeStore $rangeStore,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * @inheritdoc
     */
    public function verify(string $botCode, string $remoteIp): ?int
    {
        if ($botCode === '' || !$this->config->ipVerificationEnabled()) {
            return null;
        }
        $packed = IpMath::pack($remoteIp);
        if ($packed === null || IpMath::isInternal($remoteIp)) {
            return null;
        }
        $entry = $this->rangeStore->compiled()[$botCode] ?? null;
        if (!is_array($entry)) {
            return null;
        }
        $now = (int)$this->dateTime->gmtTimestamp();
        if (!Freshness::isFresh((int)($entry['fetched'] ?? 0), $now, $this->config->ipVerificationStaleDays())) {
            return null;
        }
        $lists = $entry[IpMath::ipFamily($packed)] ?? null;
        if (!is_array($lists) || !is_array($lists[0] ?? null) || !is_array($lists[1] ?? null)) {
            return 0;
        }
        return self::contains($lists[0], $lists[1], RangeStore::key($packed)) ? 1 : 0;
    }

    /**
     * Whether a key falls into one of the sorted, non-overlapping ranges (binary search)
     *
     * @param array<int, int|string> $starts
     * @param array<int, int|string> $ends
     * @param int|string $key
     * @return bool
     */
    public static function contains(array $starts, array $ends, $key): bool
    {
        $low = 0;
        $high = count($starts) - 1;
        $found = -1;
        while ($low <= $high) {
            $middle = ($low + $high) >> 1;
            if (self::compare($starts[$middle], $key) <= 0) {
                $found = $middle;
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }
        return $found >= 0 && isset($ends[$found]) && self::compare($key, $ends[$found]) <= 0;
    }

    /**
     * Compare two keys of one family (integers numerically, hex strings by bytes)
     *
     * @param int|string $a
     * @param int|string $b
     * @return int
     */
    private static function compare($a, $b): int
    {
        if (is_int($a) && is_int($b)) {
            return $a <=> $b;
        }
        return strcmp((string)$a, (string)$b);
    }
}
