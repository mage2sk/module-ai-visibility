<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Panth\AiVisibility\Service\Simulator\Prng;

/**
 * Deterministic synthetic event streams for the hidden traffic gate tests.
 *
 * Paths with skewed popularity; direct background landings and AI visits share one afternoon-peaked hour
 * profile and lower weekends (so windows fall in busy hours: the exposure weighting must handle that).
 * Every AI visit follows a live fetch of a linked bot on the same path after a log-normal lag (plus a small
 * tail of 5-60 minute lags); a share of them arrives without referrer as a direct landing (hidden), the rest
 * are confirmed visits. Extra fetches lead to no visit. Landings are sampled like the storefront snippet.
 * Optional hour-level bursts (newsletter / social post): a path picked by direct popularity gets extra direct
 * landings AND extra live fetches inside one hour, without any AI visit (like the re-verifier's scenarios).
 */
class HiddenTrafficFixture
{
    public const FROM = 1790035200; // 2026-09-22 00:00:00 UTC

    private const SOURCES = ['chatgpt' => 60, 'perplexity' => 25, 'claude' => 15];

    /**
     * @var Prng
     */
    private Prng $prng;

    /**
     * Generate one stream
     *
     * @param int $seed
     * @param array $options
     * @return array{from: int, days: int, sample_rate: float, visits: array, fetches: array, landings: array,
     *               cells: array, hidden: int, hidden_days: int[], confirmed: int}
     */
    public function generate(int $seed, array $options = []): array
    {
        $o = array_merge([
            'days' => 14,
            'paths' => 200,
            'background_per_day' => 1500.0,
            'ai_per_day' => 40.0,
            'hidden_share' => 0.3,
            'sample_rate' => 0.25,
            'extra_fetches' => 1.0,
            'lag_median' => 45.0,
            'lag_sigma' => 0.9,
            'long_tail' => 0.03,
            'hot_path_fetch_every' => 0,
            'lag_uniform_max' => 0,
            'popularity_swing' => 0.0,
            'bursts' => 0,
            'burst_landings' => 0.0,
            'burst_fetches' => 0.0,
            'burst_sigma' => 0.0,
        ], $options);
        $this->prng = new Prng($seed, 'hidden-fixture');
        $from = self::FROM;
        $days = (int)$o['days'];
        $to = $from + $days * 86400;

        $paths = [];
        $popularity = [];
        $aiWeights = [];
        for ($i = 1; $i <= $o['paths']; $i++) {
            $paths[] = sha1('/product-' . $i . '.html');
            $popularity[] = 1.0 / ($i ** 0.8);
            $aiWeights[] = (1.0 / ($i ** 0.8)) * (0.3 + 1.4 * $this->uniform());
        }
        $popularCum = $this->cumulative($popularity);
        $aiCum = $this->cumulative($aiWeights);

        $landings = [];
        $cells = [];
        $visits = [];
        $fetches = [];
        $hidden = 0;
        $hiddenDays = array_fill(0, $days, 0);
        $confirmed = 0;
        $addLanding = function (string $path, int $at) use (&$landings, &$cells, $from, $to, $o): void {
            if ($at < $from || $at >= $to || $this->uniform() >= $o['sample_rate']) {
                return;
            }
            $landings[$path][] = $at;
            $cell = intdiv($at - $from, 3600);
            $cells[$cell] = ($cells[$cell] ?? 0) + 1;
        };

        // Day-to-day popularity of every path (optional): one log-normal multiplier per path and day (mean 1,
        // log standard deviation = swing), applied to its direct landings AND to its AI fetches that day, so
        // the two co-vary. Drawn from a separate stream: without a swing every other draw stays the same.
        $swing = max(0.0, min(2.0, (float)$o['popularity_swing']));
        $swingPrng = $swing > 0.0 ? new Prng($seed, 'hidden-fixture-swing') : null;

        for ($d = -1; $d < $days; $d++) {
            if ($swingPrng !== null) {
                $dayPopularity = [];
                $dayAi = [];
                foreach ($popularity as $i => $weight) {
                    $u1 = max(1e-12, $swingPrng->nextInt32() / 4294967296);
                    $normal = sqrt(-2.0 * log($u1)) * cos(2 * M_PI * $swingPrng->nextInt32() / 4294967296);
                    $factor = exp($swing * $normal - $swing * $swing / 2.0);
                    $dayPopularity[] = $weight * $factor;
                    $dayAi[] = $aiWeights[$i] * $factor;
                }
                $popularCum = $this->cumulative($dayPopularity);
                $aiCum = $this->cumulative($dayAi);
            }
            $dayFactor = (($d % 7 + 7) % 7) >= 5 ? 0.75 : 1.0;
            for ($h = 0; $h < 24; $h++) {
                $profile = (1.0 + 0.8 * cos(2 * M_PI * ($h - 14) / 24)) * $dayFactor;
                $hourStart = $from + $d * 86400 + $h * 3600;
                if ($d >= 0) {
                    $n = $this->poisson($o['background_per_day'] / 24 * $profile);
                    for ($k = 0; $k < $n; $k++) {
                        $addLanding($paths[$this->pick($popularCum)], $hourStart + $this->prng->int(0, 3599));
                    }
                }
                $n = $this->poisson($o['ai_per_day'] / 24 * $profile);
                for ($k = 0; $k < $n; $k++) {
                    $path = $paths[$this->pick($aiCum)];
                    $source = $this->source();
                    $fetchAt = $hourStart + $this->prng->int(0, 3599);
                    $fetches[$path][$source][] = $fetchAt;
                    $visitAt = $fetchAt + $this->lag($o);
                    $inPeriod = $visitAt >= $from && $visitAt < $to;
                    if ($this->uniform() < $o['hidden_share']) {
                        if ($inPeriod) {
                            $hidden++;
                            $hiddenDays[intdiv($visitAt - $from, 86400)]++;
                        }
                        $addLanding($path, $visitAt);
                    } elseif ($inPeriod) {
                        $confirmed++;
                        $visits[] = [$visitAt, $path, $source];
                    }
                }
                $n = $this->poisson($o['ai_per_day'] * $o['extra_fetches'] / 24 * $profile);
                for ($k = 0; $k < $n; $k++) {
                    $fetches[$paths[$this->pick($aiCum)]][$this->source()][] = $hourStart + $this->prng->int(0, 3599);
                }
            }
        }
        if ($o['bursts'] > 0) {
            // Separate stream: without bursts every other draw stays the same
            $burstPrng = new Prng($seed, 'hidden-fixture-bursts');
            $main = $this->prng;
            $this->prng = $burstPrng;
            $popularCum = $this->cumulative($popularity);
            for ($d = 0; $d < $days; $d++) {
                for ($b = 0; $b < (int)$o['bursts']; $b++) {
                    $path = $paths[$this->pick($popularCum)];
                    $hour = $from + $d * 86400 + $this->prng->int(0, 23) * 3600 + $this->prng->int(0, 3599);
                    $size = 1.0;
                    if ($o['burst_sigma'] > 0) {
                        // Bursts of varying size: log-normal multiplier with mean 1 for landings and fetches alike
                        $u1 = max(1e-12, $this->uniform());
                        $normal = sqrt(-2.0 * log($u1)) * cos(2 * M_PI * $this->uniform());
                        $size = exp($o['burst_sigma'] * $normal - $o['burst_sigma'] ** 2 / 2.0);
                    }
                    $n = $this->poisson((float)$o['burst_landings'] * $size);
                    for ($k = 0; $k < $n; $k++) {
                        $addLanding($path, $hour + $this->prng->int(0, 3599));
                    }
                    $n = $this->poisson((float)$o['burst_fetches'] * $size);
                    for ($k = 0; $k < $n; $k++) {
                        $fetches[$path]['chatgpt'][] = $hour + $this->prng->int(0, 3599);
                    }
                }
            }
            $this->prng = $main;
        }
        if ($o['hot_path_fetch_every'] > 0) {
            // One popular path fetched around the clock: almost no time outside its windows.
            for ($at = $from - 1800; $at < $to; $at += (int)$o['hot_path_fetch_every']) {
                $fetches[$paths[0]]['chatgpt'][] = $at;
            }
        }
        foreach ($fetches as &$bySource) {
            foreach ($bySource as &$times) {
                sort($times);
            }
        }
        unset($bySource, $times);
        usort($visits, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return [
            'from' => $from,
            'days' => $days,
            'sample_rate' => (float)$o['sample_rate'],
            'visits' => $visits,
            'fetches' => $fetches,
            'landings' => $landings,
            'cells' => $cells,
            'hidden' => $hidden,
            'hidden_days' => $hiddenDays,
            'confirmed' => $confirmed,
        ];
    }

    private function uniform(): float
    {
        return $this->prng->nextInt32() / 4294967296;
    }

    private function poisson(float $lambda): int
    {
        if ($lambda <= 0.0) {
            return 0;
        }
        $limit = exp(-$lambda);
        $k = 0;
        $p = $this->uniform();
        while ($p > $limit) {
            $k++;
            $p *= $this->uniform();
        }
        return $k;
    }

    private function lag(array $o): int
    {
        if ($o['lag_uniform_max'] > 0) {
            // Like the store simulator: 4 s up to the given maximum, uniform.
            return $this->prng->int(4, (int)$o['lag_uniform_max']);
        }
        if ($this->uniform() < $o['long_tail']) {
            return 300 + (int)($this->uniform() * 3300);
        }
        $u1 = max(1e-12, $this->uniform());
        $normal = sqrt(-2.0 * log($u1)) * cos(2 * M_PI * $this->uniform());
        return max(1, (int)round($o['lag_median'] * exp($o['lag_sigma'] * $normal)));
    }

    private function source(): string
    {
        $roll = $this->prng->int(1, 100);
        foreach (self::SOURCES as $source => $share) {
            if ($roll <= $share) {
                return $source;
            }
            $roll -= $share;
        }
        return 'chatgpt';
    }

    private function cumulative(array $weights): array
    {
        $sum = 0.0;
        $result = [];
        foreach ($weights as $weight) {
            $sum += $weight;
            $result[] = $sum;
        }
        return $result;
    }

    private function pick(array $cumulative): int
    {
        $target = $this->uniform() * $cumulative[count($cumulative) - 1];
        $low = 0;
        $high = count($cumulative) - 1;
        while ($low < $high) {
            $mid = ($low + $high) >> 1;
            if ($cumulative[$mid] < $target) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }
        return $low;
    }
}
