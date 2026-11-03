<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Api;

/**
 * Checks a bot hit's IP address against the bot's published ranges.
 *
 * O(log n) per call from a compiled, cached range list (Magento cache, tag IpListUpdaterInterface::CACHE_TAG).
 * The IP address is only compared in memory: never logged, never stored.
 */
interface IpVerifierInterface
{
    /**
     * 1 = in the bot's published ranges, 0 = not in them, null = not checked
     *
     * Null also when the feature is off, the bot has no list, the list is stale or unreadable, or the
     * address is invalid.
     *
     * @param string $botCode
     * @param string $remoteIp
     * @return int|null
     */
    public function verify(string $botCode, string $remoteIp): ?int;
}
