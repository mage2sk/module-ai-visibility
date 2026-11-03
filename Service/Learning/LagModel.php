<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Panth\AiVisibility\Service\Verification\Bootstrap;

/**
 * Lag between a live fetch and the visit it leads to (pure, no I/O).
 *
 * A confirmed visit (referrer or utm) is matched with the latest live fetch of the same path by a bot linked to
 * the visit's source (BotCatalogue::LIVE_BOT_SOURCES) in the MAX_LOOKBACK seconds before it. The fetch window L
 * is the 90th percentile of the matched lags (type 7 quantile), rounded to whole seconds and clamped to
 * MIN_WINDOW - MAX_WINDOW. "capture" is the share of matched lags that fall inside L: the share of hidden visits
 * a window of length L is expected to catch.
 */
class LagModel
{
    /**
     * Seconds before a visit in which its live fetch is looked for
     */
    public const MAX_LOOKBACK = 1800;

    public const MIN_WINDOW = 30;
    public const MAX_WINDOW = 1800;
    public const PERCENTILE = 0.9;

    /**
     * Lags in seconds of every visit that has a matching fetch
     *
     * @param array $visits [unix time, path hash, source code]
     * @param array $fetches path hash => source code => fetch unix times (ascending)
     * @return int[] One lag per matched visit, in visit order
     */
    public function lags(array $visits, array $fetches): array
    {
        $lags = [];
        foreach ($visits as [$at, $pathHash, $source]) {
            $times = $fetches[$pathHash][$source] ?? [];
            if ($times === []) {
                continue;
            }
            $latest = self::latestAtOrBefore($times, (int)$at);
            if ($latest !== null && (int)$at - $latest <= self::MAX_LOOKBACK) {
                $lags[] = (int)$at - $latest;
            }
        }
        return $lags;
    }

    /**
     * Fetch window and capture share from matched lags
     *
     * @param array $lags
     * @return array{window: int, capture: float, matched: int, p90: float|null}
     */
    public function window(array $lags): array
    {
        $matched = count($lags);
        if ($matched === 0) {
            return ['window' => self::MIN_WINDOW, 'capture' => 1.0, 'matched' => 0, 'p90' => null];
        }
        sort($lags);
        $p90 = Bootstrap::quantile($lags, self::PERCENTILE);
        $window = (int)max(self::MIN_WINDOW, min(self::MAX_WINDOW, (int)round($p90)));
        $inside = 0;
        foreach ($lags as $lag) {
            if ($lag <= $window) {
                $inside++;
            }
        }
        return ['window' => $window, 'capture' => (float)$inside / $matched, 'matched' => $matched, 'p90' => $p90];
    }

    /**
     * Largest value <= $at in an ascending list (binary search), or null
     *
     * @param array $times
     * @param int $at
     * @return int|null
     */
    public static function latestAtOrBefore(array $times, int $at): ?int
    {
        $low = 0;
        $high = count($times) - 1;
        $found = null;
        while ($low <= $high) {
            $mid = ($low + $high) >> 1;
            if ($times[$mid] <= $at) {
                $found = $times[$mid];
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }
        return $found;
    }
}
