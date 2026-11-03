<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Api;

/**
 * Hourly series (panth_aiv_hourly) rolled up from the raw hit and visit rows.
 *
 * Idempotent per (hour, store, is_simulated) slice: the slice is deleted and inserted again. The first run
 * backfills every complete hour still in the raw tables. Never runs on a page request.
 *
 * Series keys (value = count in the hour unless noted):
 *   bot:CODE      hits of one bot           cat:CATEGORY  hits per bot category (training|search|live|other)
 *   src:SOURCE    AI visits of one source   bots:all      all bot hits
 *   e4xx:bots     value = 4xx answers, aux_den = bot hits
 *   e5xx:bots     value = 5xx answers, aux_den = bot hits
 *   ms:bots       value = timed hits, aux_num = total ms, aux_den = timed hits
 *   visits:all    all AI visits
 */
interface HourlyRollupInterface
{
    public const TABLE = 'panth_aiv_hourly';

    /**
     * Days of hourly rows kept by the retention cron
     */
    public const RETENTION_DAYS = 70;

    public const SERIES_BOT_PREFIX = 'bot:';
    public const SERIES_CATEGORY_PREFIX = 'cat:';
    public const SERIES_SOURCE_PREFIX = 'src:';
    public const SERIES_BOTS_ALL = 'bots:all';
    public const SERIES_4XX = 'e4xx:bots';
    public const SERIES_5XX = 'e5xx:bots';
    public const SERIES_MS = 'ms:bots';
    public const SERIES_VISITS_ALL = 'visits:all';

    /**
     * Max length of a series key (column length)
     */
    public const MAX_SERIES_LENGTH = 64;

    /**
     * Roll up complete UTC hours
     *
     * @param string|null $fromHour 'Y-m-d H:00:00' (UTC), null = first hour after the last rolled-up hour
     *                              (on the first run: the oldest hour still in the raw tables)
     * @param string|null $toHour 'Y-m-d H:00:00' (UTC, inclusive), null = the latest complete hour
     * @param bool $simulated Roll up the simulated slice instead of the real one
     * @return int Hours written
     */
    public function rollHours(?string $fromHour = null, ?string $toHour = null, bool $simulated = false): int;
}
