<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Api;

/**
 * Refreshes the published IP lists of AI bots (panth_aiv_ip_range).
 *
 * The only outbound request of the module: no request at all unless ip_verification/enabled = 1.
 * HTTPS only, 10 s timeout, max 2 MB per list, max 20 lists. Ranges of a bot are replaced atomically on
 * success; on failure the previous ranges are kept. The compiled verifier cache is rebuilt after a refresh.
 */
interface IpListUpdaterInterface
{
    public const TABLE = 'panth_aiv_ip_range';

    /**
     * Magento cache tag of the compiled range lists
     */
    public const CACHE_TAG = 'PANTH_AIV_IP_RANGES';

    /**
     * Fetch every configured list; one "lists" entry per list: [bot_code, url, ok (bool), ranges (int), error]
     *
     * @param bool $dryRun Fetch and parse, write nothing (still makes requests; never used by tests on real URLs)
     * @return array{enabled: bool, lists: array[], message: string}
     */
    public function refresh(bool $dryRun = false): array;

    /**
     * Stored ranges per bot without any request: bot_code => counts and age
     *
     * @return array<string, array{ranges: int, ipv4: int, ipv6: int, fetched_at: string|null}>
     */
    public function status(): array;
}
