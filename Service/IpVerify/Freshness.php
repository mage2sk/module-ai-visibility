<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\IpVerify;

/**
 * The one definition of a "fresh" bot IP list, used by the verifier (tracking), the health check and
 * rule R11 (spoofed_bots), so a list never counts as fresh in one place and stale in another.
 *
 * A bot's list is as old as its OLDEST stored range (fetched_at, UTC). It is fresh at time $now while
 * now - fetched_at <= ip_verification/stale_days x 86400 seconds, measured from the current time (not
 * from midnight). A missing or invalid fetch time is never fresh.
 */
class Freshness
{
    /**
     * Longest age of a fresh list in seconds
     *
     * @param int $staleDays
     * @return int
     */
    public static function maxAge(int $staleDays): int
    {
        return max(1, $staleDays) * 86400;
    }

    /**
     * Oldest fetch time (unix, UTC) that is still fresh at $now
     *
     * @param int $now
     * @param int $staleDays
     * @return int
     */
    public static function cutoff(int $now, int $staleDays): int
    {
        return $now - self::maxAge($staleDays);
    }

    /**
     * Whether a list fetched at $fetchedAt (unix, UTC; null or 0 = unknown) is fresh at $now
     *
     * @param int|null $fetchedAt
     * @param int $now
     * @param int $staleDays
     * @return bool
     */
    public static function isFresh(?int $fetchedAt, int $now, int $staleDays): bool
    {
        return $fetchedAt !== null && $fetchedAt > 0 && $fetchedAt >= self::cutoff($now, $staleDays);
    }
}
