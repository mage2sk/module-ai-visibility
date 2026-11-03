<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Learning;

use Panth\AiVisibility\Service\Simulator\Prng;
use Panth\AiVisibility\Service\Verification\Bootstrap;

/**
 * Excess of direct landings inside live fetch windows (pure, no I/O).
 *
 * Per path, the fetch windows [t, t + L] are merged (overlapping windows never count a landing or a second
 * twice) and clipped to the period. "Exposure" is time weighted by the store's direct landing profile:
 * a product of a day factor and an hour-of-day factor fitted on all sampled landings of the period (+1
 * smoothing), so a window in a busy afternoon expects more background landings than one at night.
 *
 * The background rate is estimated per path AND per day: a page whose direct popularity and AI fetches rise and
 * fall together from day to day gets more fetch windows exactly on its busy days, and one rate pooled over the
 * whole period would then under-estimate the background inside the windows (false hidden traffic). A quiet
 * path has too few landings for a rate of its own every day, so the day rate is pooled towards the path's
 * period rate r = out / Eout (empirical Bayes):
 *     r_d = r + lambda_d x (out_d / Eout_d - r),   lambda_d = c r Eout_d / (c r Eout_d + 1)
 * where c is the squared coefficient of variation of the paths' true day rates, measured on the out-of-window
 * landings of all paths (variance beyond Poisson noise; 0 when popularity does not move, then every path uses
 * its period rate exactly as before). Busy paths, where hidden visits concentrate, get lambda close to 1.
 *
 * The same happens inside a day: a newsletter or a social post can lift a page's direct landings AND its AI
 * fetches for an hour, so its windows sit in the busy hour and the day rate under-estimates the background
 * there. Windows of a path less than 2 x S apart form a cluster (S = localSpan(): LOCAL_SPAN, at least 2 L);
 * its neighbourhood is the time from S before the first window to S after the last one, without the windows.
 * Whether landings bunch in hours is measured over all clusters (localVariation(): the variance of the
 * neighbourhood counts beyond Poisson noise around the day rates, as a z score). When it is significant
 * (z >= LOCAL_Z) every cluster uses the rate of the gaps between its own windows when those gaps have at least
 * MIN_LOCAL_RATIO x its window exposure (they lie inside a burst that spans the cluster), else its whole
 * neighbourhood when that is long enough: r_c = loc_c / Eloc_c and rho_c = Ein_c / Eloc_c; otherwise (and for the
 * other clusters) the
 * day rate r_d and rho_d (the day's mix of Ein / Eout and Ein_d / Eout_d) apply exactly as before. A pooled
 * (shrunk) neighbourhood rate was tried and rejected: bursts are rare and large, so shrinking towards the day
 * rate left most of each burst in the estimate; the plain neighbourhood rate costs little extra noise because
 * the neighbourhood is several times longer than the windows.
 * For a window piece with in-window exposure Ein_c, sampled landings inside obs_c and capture share q of the
 * lag model:
 *     hidden_c = (obs_c - r_c x Ein_c) / (q - (1 - q) x rho_c)
 * obs_c - r_c x Ein_c is the excess over the background; the divisor corrects for the hidden landings that
 * arrive after the window (1 - q of them), which land outside and raise the background estimate. A day
 * whose windows cover more than half of the path's exposure that day (Ein_d > Eout_d) uses the period rate
 * (lambda_d = 0). Per-path values are never clamped (that would bias the sum upwards); only the total is.
 *
 * Paths whose windows cover more than half of their exposure over the period (rho > MAX_RHO) have no reliable
 * background rate of their own. They are left out, and the sum of the other paths is divided by (1 - s), s = the share of
 * confirmed visits that landed on the left-out paths (hidden visits are assumed to spread over paths like
 * confirmed ones; s is capped at MAX_EXCLUDED_SHARE).
 *     estimate = max(0, sum hidden_p / (1 - s) / sample rate)
 *
 * Reliability: co-movement of direct landings and fetches inside the window cannot always be told apart from
 * hidden visits. burstScore() (scatter of in-window counts beyond Poisson noise) and trendScore() (excess that
 * grows with the page's direct traffic) mark the estimate not reliable (reliable = false) at BURST_Z / TREND_Z;
 * the admin then shows no number and probable tagging stays off.
 *
 * Range of the whole period: a deterministic percentile bootstrap over days (days resampled with replacement,
 * every per-path rate re-estimated per resample). With only n days (14) a plain percentile interval is too
 * narrow, so both sides are widened by sqrt(n / (n - 1)) x t(n - 1) / z (Student t against normal quantile of
 * the level). The lower end of the window precision comes from the same resamples.
 *
 * Ranges of shorter periods: resampling days cannot say anything about one day, and shrinking the period's
 * range in proportion to the days is wrong (it is far too narrow for a single day). A second, Poisson
 * bootstrap therefore redraws every count (landings inside each window piece, inside each neighbourhood and
 * elsewhere, per path and day) around its observed value and re-estimates everything; each resample gives one
 * value per day. Every run of consecutive days gets the percentile range of its resampled sums (sub_ranges,
 * key "first:last" day index), kept only for runs of at least MIN_RANGE_DAYS days with MIN_RANGE_LANDINGS
 * in-window landings; the whole period keeps the wider of the two ranges.
 */
class ExcessEstimator
{
    public const DAY = 86400;
    public const HOUR = 3600;

    /**
     * Largest in-window / out-of-window exposure ratio for a path's own background rate
     */
    public const MAX_RHO = 1.0;

    /**
     * Largest share of confirmed visits on left-out paths that is scaled up
     */
    public const MAX_EXCLUDED_SHARE = 0.5;

    /**
     * Shortest neighbourhood of a window cluster on each side, in seconds (at least 2 x L is used)
     */
    public const LOCAL_SPAN = 600;

    /**
     * Fewest clusters with an expected background before hour-level bunching is measured
     */
    public const MIN_LOCAL_CLUSTERS = 20;

    /**
     * Bunching counts as present when k is this many standard errors above 0 (Poisson null)
     */
    public const LOCAL_Z = 2.5;

    /**
     * Burst diagnostic (burstScore()) at or above this z score: the estimate is not reliable
     */
    public const BURST_Z = 4.0;

    /**
     * Trend diagnostic (trendScore()) at or above this z score: the estimate is not reliable
     */
    public const TREND_Z = 3.0;

    /**
     * A cluster uses its neighbourhood rate only when the neighbourhood has at least this many times the
     * window exposure (else the day rate)
     */
    public const MIN_LOCAL_RATIO = 2.0;

    /**
     * Confidence level of the range (T_95 holds the matching t quantiles). A calibrated 90% range holds the
     * true value in only 9 of 10 periods on average; 95% keeps "true value inside the range" reliable over a
     * handful of periods (see the gate test).
     */
    public const LEVEL = 0.95;

    /**
     * Two-sided 95% quantiles: normal and Student t by degrees of freedom (1-30; more = normal)
     */
    private const Z_95 = 1.959964;
    private const T_95 = [
        1 => 12.706, 2 => 4.303, 3 => 3.182, 4 => 2.776, 5 => 2.571, 6 => 2.447, 7 => 2.365, 8 => 2.306,
        9 => 2.262, 10 => 2.228, 11 => 2.201, 12 => 2.179, 13 => 2.160, 14 => 2.145, 15 => 2.131, 16 => 2.120,
        17 => 2.110, 18 => 2.101, 19 => 2.093, 20 => 2.086, 21 => 2.080, 22 => 2.074, 23 => 2.069, 24 => 2.064,
        25 => 2.060, 26 => 2.056, 27 => 2.052, 28 => 2.048, 29 => 2.045, 30 => 2.042,
    ];

    public const RESAMPLES = 500;

    /**
     * Poisson resamples for the sub-period ranges (each redraws every count, so fewer than RESAMPLES; 200 keep the
     * 2.5% and 97.5% points stable to about one count in the tests)
     */
    public const SUB_RESAMPLES = 200;
    public const STREAM = 'hidden-bootstrap';
    public const DAY_STREAM = 'hidden-days';

    /**
     * Counts above this are redrawn from the normal approximation of the Poisson distribution
     */
    private const POISSON_NORMAL_FROM = 30;

    /**
     * Cumulative Poisson probabilities by mean (process cache)
     *
     * @var array<int, float[]>
     */
    private static array $poissonCdf = [];

    /**
     * @param int $subResamples Poisson resamples for the sub-period ranges (0 = none, e.g. in tests that only
     *        judge the range of the whole period)
     */
    public function __construct(
        private readonly int $subResamples = self::SUB_RESAMPLES
    ) {
    }

    /**
     * Stop when the time budget of a fit is used up (the caller keeps the previous model)
     *
     * @param float|null $deadline microtime(true) limit, null = none
     * @return void
     * @throws \RuntimeException
     */
    private static function checkDeadline(?float $deadline): void
    {
        if ($deadline !== null && microtime(true) > $deadline) {
            throw new \RuntimeException('time budget of the hidden traffic fit used up');
        }
    }

    /**
     * Fewest sampled in-window landings in a run of days for it to get a range of its own: with fewer, many
     * counts are 0 or 1 and redrawing them says little about the noise (measured: a single day with about one
     * in-window landing held the truth in only 5-11 of 20 runs)
     */
    public const MIN_RANGE_LANDINGS = 10;

    /**
     * Shortest run of days with a range of its own. Shorter runs that pass the landing gate are exactly the ones
     * with chance-high counts, and the redraw centres on them (re-verifier: share 0, 3 days held the truth in 47
     * of 100, single days 48-64): they show the estimate without a range
     */
    public const MIN_RANGE_DAYS = 7;

    /**
     * Keep only the sub-period ranges of at least MIN_RANGE_DAYS days whose days hold at least MIN_RANGE_LANDINGS
     * in-window landings
     *
     * @param array $ranges "first:last" => [low, high]
     * @param array[] $paths Result of prepare()
     * @param int $days
     * @return array
     */
    private static function withEnoughLandings(array $ranges, array $paths, int $days): array
    {
        $prefix = [0];
        for ($d = 0; $d < $days; $d++) {
            $sum = 0;
            foreach ($paths as $path) {
                $sum += $path['obs'][$d];
            }
            $prefix[] = $prefix[$d] + $sum;
        }
        $result = [];
        foreach ($ranges as $key => $range) {
            [$first, $last] = array_map('intval', explode(':', (string)$key));
            $landings = $prefix[$last + 1] - $prefix[$first];
            if ($last - $first + 1 >= self::MIN_RANGE_DAYS && $landings >= self::MIN_RANGE_LANDINGS) {
                $result[$key] = $range;
            }
        }
        return $result;
    }

    /**
     * Estimate with its range
     *
     * @param array $fetches path hash => live fetch unix times (any order)
     * @param array $landings path hash => sampled direct landing unix times (any order)
     * @param array $confirmed path hash => confirmed visit unix times (any order)
     * @param int $from Period start (UTC midnight)
     * @param int $days Period length in days
     * @param int $window Fetch window L in seconds
     * @param float $capture Share of hidden visits inside L (0.5-1)
     * @param float $sampleRate Landing sample rate (0-1]
     * @param array $weights Exposure weight per hour cell (day x 24 + hour); missing = flat
     * @param int $seed Bootstrap seed
     * @param int $resamples 0 = point estimate only
     * @param float|null $deadline microtime(true) after which the fit stops with a RuntimeException
     * @return array{raw: float, estimated: float, low: float, high: float, observed: int, expected: float,
     *               precision: float, precision_low: float, paths: int, excluded: string[],
     *               excluded_share: float, days: float[], day_raw: float[], day_variation: float,
     *               local_variation: float, local_z: float, local: bool, burst_score: float, trend_score: float, reliable: bool, sub_ranges: array<string, array{0: float, 1: float}>}
     */
    public function estimate(
        array $fetches,
        array $landings,
        array $confirmed,
        int $from,
        int $days,
        int $window,
        float $capture,
        float $sampleRate,
        array $weights,
        int $seed,
        int $resamples = self::RESAMPLES,
        ?float $deadline = null
    ): array {
        $days = max(1, $days);
        $capture = max(0.5, min(1.0, $capture));
        $sampleRate = max(0.0001, min(1.0, $sampleRate));
        $cumulative = $this->cumulative($weights, $days);
        $dayExposure = [];
        for ($d = 0; $d < $days; $d++) {
            $dayExposure[$d] = $cumulative[($d + 1) * 24] - $cumulative[$d * 24];
        }
        $confirmedDays = array_fill(0, $days, 0);
        foreach ($confirmed as $times) {
            foreach ($this->perDay($times, $from, $days) as $day => $count) {
                $confirmedDays[$day] += $count;
            }
        }
        $span = self::localSpan($window);
        $paths = $this->prepare($fetches, $landings, $confirmed, $from, $days, $window, $cumulative, $span);

        $variation = self::dayVariation($paths, $dayExposure);
        $bunching = self::localVariation($paths, $dayExposure, $variation);
        $local = $bunching['z'] >= self::LOCAL_Z;
        $ones = array_fill(0, $days, 1);
        $diagnostic = [];
        $point = $this->compute(
            $paths,
            $ones,
            $dayExposure,
            $confirmedDays,
            $capture,
            $sampleRate,
            $variation,
            $local,
            $diagnostic
        );
        $burst = self::burstScore($diagnostic);
        $trend = self::trendScore($diagnostic);
        $raw = $point['raw'];

        $replicates = [];
        $precisions = [];
        if ($resamples > 0 && $days > 1) {
            $prng = new Prng($seed, self::STREAM);
            for ($b = 0; $b < $resamples; $b++) {
                self::checkDeadline($deadline);
                $multiplicity = array_fill(0, $days, 0);
                for ($i = 0; $i < $days; $i++) {
                    $multiplicity[$prng->int(0, $days - 1)]++;
                }
                $replicate = $this->compute(
                    $paths,
                    $multiplicity,
                    $dayExposure,
                    $confirmedDays,
                    $capture,
                    $sampleRate,
                    $variation,
                    $local
                );
                $replicates[] = $replicate['raw'];
                $precisions[] = $replicate['precision'];
            }
            sort($replicates);
            sort($precisions);
        }
        $low = $raw;
        $high = $raw;
        $precisionLow = $point['precision'];
        $tail = (1.0 - self::LEVEL) / 2;
        if ($replicates !== []) {
            $widen = self::widening($days);
            $low = $raw - $widen * ($raw - Bootstrap::quantile($replicates, $tail));
            $high = $raw + $widen * (Bootstrap::quantile($replicates, 1.0 - $tail) - $raw);
            $precisionLow = $point['precision']
                - $widen * ($point['precision'] - Bootstrap::quantile($precisions, $tail));
        }
        $estimated = max(0.0, $raw);
        $dayRaw = $this->dayRaw($point, $sampleRate, $days);

        $subRanges = [];
        if ($resamples > 0 && $days > 1 && $this->subResamples > 0) {
            $subRanges = $this->subRanges(
                $paths,
                $dayExposure,
                $confirmedDays,
                $capture,
                $sampleRate,
                $variation,
                $local,
                $seed,
                min($resamples, $this->subResamples),
                $deadline
            );
            // The whole period: the wider of the day bootstrap and the Poisson bootstrap
            $whole = '0:' . ($days - 1);
            $low = min($low, $subRanges[$whole][0]);
            $high = max($high, $subRanges[$whole][1]);
        }
        $low = min($estimated, max(0.0, $low));
        $high = max($estimated, $high);
        if ($subRanges !== []) {
            $subRanges = self::withEnoughLandings($subRanges, $paths, $days);
            $subRanges['0:' . ($days - 1)] = [$low, $high];
        }

        return [
            'raw' => $raw,
            'estimated' => $estimated,
            'low' => $low,
            'high' => $high,
            'observed' => $point['observed'],
            'expected' => $point['expected'],
            'precision' => $point['precision'],
            'precision_low' => max(0.0, min($point['precision'], $precisionLow)),
            'paths' => count($paths),
            'excluded' => array_map('strval', array_keys($point['excluded'])),
            'excluded_share' => $point['excluded_share'],
            'days' => self::allocate($dayRaw, $estimated),
            'day_raw' => $dayRaw,
            'day_variation' => $variation,
            'local_variation' => $bunching['k'],
            'local_z' => $bunching['z'],
            'burst_score' => $burst,
            'trend_score' => $trend,
            'reliable' => $burst < self::BURST_Z && $trend < self::TREND_Z,
            'local' => $local,
            'sub_ranges' => $subRanges,
        ];
    }

    /**
     * Unclamped point estimate only (no range), e.g. for the windows of one source
     *
     * @param array $fetches array<string, int[]>
     * @param array $landings array<string, int[]>
     * @param array $confirmed array<string, int[]>
     * @param int $from
     * @param int $days
     * @param int $window
     * @param float $capture
     * @param float $sampleRate
     * @param array $weights array<int, float>
     * @return float
     */
    public function pointEstimate(
        array $fetches,
        array $landings,
        array $confirmed,
        int $from,
        int $days,
        int $window,
        float $capture,
        float $sampleRate,
        array $weights
    ): float {
        return $this->estimate(
            $fetches,
            $landings,
            $confirmed,
            $from,
            $days,
            $window,
            $capture,
            $sampleRate,
            $weights,
            0,
            0
        )['raw'];
    }

    /**
     * Exposure weights per hour cell from sampled landing counts per cell (day factor x hour factor, +1 smoothing)
     *
     * @param array $counts hour cell (day x 24 + hour) => landings
     * @param int $days
     * @return array<int, float>
     */
    public static function hourWeights(array $counts, int $days): array
    {
        $days = max(1, $days);
        $dayTotals = array_fill(0, $days, 0);
        $hourTotals = array_fill(0, 24, 0);
        foreach ($counts as $cell => $count) {
            $cell = (int)$cell;
            if ($cell < 0 || $cell >= $days * 24) {
                continue;
            }
            $dayTotals[intdiv($cell, 24)] += (int)$count;
            $hourTotals[$cell % 24] += (int)$count;
        }
        $weights = [];
        for ($cell = 0; $cell < $days * 24; $cell++) {
            $weights[$cell] = (float)(($dayTotals[intdiv($cell, 24)] + 1) * ($hourTotals[$cell % 24] + 1));
        }
        return $weights;
    }

    /**
     * Merged windows [t, t + L] of a path clipped to [from, to), ascending
     *
     * @param array $times
     * @param int $window
     * @param int $from
     * @param int $to
     * @return array<int, array{0: int, 1: int}>
     */
    public static function mergeWindows(array $times, int $window, int $from, int $to): array
    {
        sort($times);
        $merged = [];
        foreach ($times as $start) {
            $start = (int)$start;
            $end = $start + $window;
            if ($end < $from || $start >= $to) {
                continue;
            }
            $start = max($start, $from);
            $end = min($end, $to);
            $last = count($merged) - 1;
            if ($last >= 0 && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }
        return $merged;
    }

    /**
     * Small-sample widening of the bootstrap range: sqrt(n / (n - 1)) x t(n - 1) / z
     *
     * @param int $days
     * @return float
     */
    public static function widening(int $days): float
    {
        if ($days < 2) {
            return 1.0;
        }
        $t = self::T_95[$days - 1] ?? self::Z_95;
        return sqrt($days / ($days - 1)) * $t / self::Z_95;
    }

    /**
     * Squared coefficient of variation of the paths' true day rates beyond Poisson noise (0 = no day effect)
     *
     * Method of moments on the out-of-window landings of every path that has its own period rate: with
     * e_d = r x Eout_d the count expected that day under one rate for the whole period,
     *     c = max(0, sum (out_d - e_d)^2 - e_d) / sum e_d^2   (all paths and days)
     * The store-wide day and hour profile is already in the exposure, so c measures how much single pages
     * move against the store, for example a page that is popular on some days and quiet on others.
     *
     * @param array[] $paths Result of prepare()
     * @param float[] $dayExposure
     * @return float
     */
    public static function dayVariation(array $paths, array $dayExposure): float
    {
        $total = array_sum($dayExposure);
        $excess = 0.0;
        $scale = 0.0;
        foreach ($paths as $path) {
            $ein = array_sum($path['ein']);
            $eout = $total - $ein;
            if ($ein <= 0.0 || $eout <= 0.0 || $ein / $eout > self::MAX_RHO) {
                continue;
            }
            $rate = array_sum($path['out']) / $eout;
            foreach ($dayExposure as $day => $exposure) {
                $expected = $rate * ($exposure - $path['ein'][$day]);
                $excess += ($path['out'][$day] - $expected) ** 2 - $expected;
                $scale += $expected * $expected;
            }
        }
        return $scale > 0.0 ? max(0.0, $excess / $scale) : 0.0;
    }

    /**
     * Hour-level bunching: squared coefficient of variation k of the true neighbourhood rates around the day
     * rates, and how many standard errors z it lies above 0
     *
     * Method of moments over the window clusters of every path that has its own period rate: with
     * e_c = r_d x Eloc_c the neighbourhood count expected from the path's (pooled) rate on the cluster's day,
     *     k = sum ((loc_c - e_c)^2 - e_c) / sum e_c^2,   z = sum ((loc_c - e_c)^2 - e_c) / sqrt(sum (2 e_c^2 + e_c))
     * (for a Poisson count X with mean e, (X - e)^2 - e has mean 0 and variance 2 e^2 + e). Fewer than
     * MIN_LOCAL_CLUSTERS clusters with e_c > 0 give k = 0 and z = 0 (too little data to tell).
     *
     * @param array[] $paths Result of prepare()
     * @param float[] $dayExposure
     * @param float $variation dayVariation()
     * @return array{k: float, z: float}
     */
    public static function localVariation(array $paths, array $dayExposure, float $variation): array
    {
        $total = array_sum($dayExposure);
        $excess = 0.0;
        $scale = 0.0;
        $noise = 0.0;
        $clusters = 0;
        foreach ($paths as $path) {
            $ein = array_sum($path['ein']);
            $eout = $total - $ein;
            if ($ein <= 0.0 || $eout <= 0.0 || $ein / $eout > self::MAX_RHO) {
                continue;
            }
            $rate = array_sum($path['out']) / $eout;
            foreach ($path['clusters'] as $cluster) {
                $day = $cluster['day'];
                $dayRate = self::dayRate($rate, $path['out'][$day], $path['ein'][$day], $dayExposure[$day], $variation);
                $expected = $dayRate * $cluster['eloc'];
                if ($expected <= 0.0) {
                    continue;
                }
                $clusters++;
                $excess += ($cluster['loc'] - $expected) ** 2 - $expected;
                $scale += $expected * $expected;
                $noise += 2.0 * $expected * $expected + $expected;
            }
        }
        if ($clusters < self::MIN_LOCAL_CLUSTERS || $scale <= 0.0) {
            return ['k' => 0.0, 'z' => 0.0];
        }
        return ['k' => max(0.0, $excess / $scale), 'z' => $excess / sqrt($noise)];
    }

    /**
     * Neighbourhood of a window cluster on each side: LOCAL_SPAN, at least 2 x the window
     *
     * @param int $window
     * @return int
     */
    public static function localSpan(int $window): int
    {
        return max(self::LOCAL_SPAN, 2 * $window);
    }

    /**
     * Spread a total over days in proportion to the positive day contributions (sums to the total)
     *
     * @param array $dayRaw
     * @param float $total
     * @return float[]
     */
    public static function allocate(array $dayRaw, float $total): array
    {
        $positive = array_map(static fn ($v): float => max(0.0, (float)$v), $dayRaw);
        $sum = array_sum($positive);
        if ($sum <= 0.0 || $total <= 0.0) {
            return array_fill(0, count($dayRaw), 0.0);
        }
        return array_map(static fn (float $v): float => $total * $v / $sum, $positive);
    }

    /**
     * Pooled day rate of a path (see the class comment; lambda_d = 0 when the day has no reliable rate)
     *
     * @param float $rate Period rate of the path
     * @param int|float $out Out-of-window landings of the day
     * @param float $dayEin In-window exposure of the day
     * @param float $exposure Exposure of the day
     * @param float $variation dayVariation()
     * @return float
     */
    private static function dayRate(float $rate, $out, float $dayEin, float $exposure, float $variation): float
    {
        $dayEout = $exposure - $dayEin;
        if ($variation <= 0.0 || $dayEin <= 0.0 || $dayEout <= 0.0 || $dayEin > self::MAX_RHO * $dayEout) {
            return $rate;
        }
        $prior = $variation * $rate * $dayEout;
        return $rate + $prior / ($prior + 1.0) * ($out / $dayEout - $rate);
    }

    /**
     * Cumulative exposure at every hour boundary (index 0 .. days x 24)
     *
     * @param array $weights array<int, float>
     * @param int $days
     * @return float[]
     */
    private function cumulative(array $weights, int $days): array
    {
        $cumulative = [0.0];
        $sum = 0.0;
        for ($cell = 0; $cell < $days * 24; $cell++) {
            $sum += max(0.0, (float)($weights[$cell] ?? 1.0));
            $cumulative[] = $sum;
        }
        return $cumulative;
    }

    /**
     * Exposure from the period start to an offset in seconds (linear inside an hour cell)
     *
     * @param array $cumulative
     * @param int $offset
     * @return float
     */
    private function exposureAt(array $cumulative, int $offset): float
    {
        $cells = count($cumulative) - 1;
        if ($offset <= 0) {
            return 0.0;
        }
        if ($offset >= $cells * self::HOUR) {
            return $cumulative[$cells];
        }
        $cell = intdiv($offset, self::HOUR);
        $part = ($offset - $cell * self::HOUR) / self::HOUR;
        return $cumulative[$cell] + $part * ($cumulative[$cell + 1] - $cumulative[$cell]);
    }

    /**
     * Count of times per day index inside the period
     *
     * @param array $times
     * @param int $from
     * @param int $days
     * @return array<int, int>
     */
    private function perDay(array $times, int $from, int $days): array
    {
        $counts = [];
        $to = $from + $days * self::DAY;
        foreach ($times as $at) {
            $at = (int)$at;
            if ($at >= $from && $at < $to) {
                $day = intdiv($at - $from, self::DAY);
                $counts[$day] = ($counts[$day] ?? 0) + 1;
            }
        }
        return $counts;
    }

    /**
     * Per path and day: sampled landings inside / outside the windows, in-window exposure, confirmed visits,
     * plus the window clusters (neighbourhood landings and exposure) and the window pieces of every day
     *
     * Only paths with at least one window and one landing in the period contribute. "rest" = out-of-window
     * landings of the day outside every neighbourhood, so out_d = rest_d + the cluster landings of that day.
     *
     * @param array $fetches array<string, int[]>
     * @param array $landings array<string, int[]>
     * @param array $confirmed array<string, int[]>
     * @param int $from
     * @param int $days
     * @param int $window
     * @param array $cumulative
     * @param int $span Neighbourhood on each side (localSpan())
     * @return array<string, array{obs: int[], out: int[], ein: float[], conf: int[], rest: int[],
     *     clusters: array[], pieces: array<int, array<int, array{0: int, 1: int, 2: float}>>}>
     */
    private function prepare(
        array $fetches,
        array $landings,
        array $confirmed,
        int $from,
        int $days,
        int $window,
        array $cumulative,
        int $span
    ): array {
        $to = $from + $days * self::DAY;
        $paths = [];
        foreach ($fetches as $pathHash => $times) {
            $pathLandings = $this->perDay($landings[$pathHash] ?? [], $from, $days);
            if ($pathLandings === []) {
                continue;
            }
            $windows = self::mergeWindows($times, $window, $from, $to);
            if ($windows === []) {
                continue;
            }
            $obs = array_fill(0, $days, 0);
            $out = array_fill(0, $days, 0);
            $ein = array_fill(0, $days, 0.0);
            $clusters = [];
            $windowCluster = [];
            $pieces = [];
            foreach ($windows as $w => [$start, $end]) {
                $last = count($clusters) - 1;
                if ($last < 0 || $start - $clusters[$last]['end'] > 2 * $span) {
                    $clusters[] = ['start' => $start, 'end' => $end, 'day' => intdiv($start - $from, self::DAY),
                        'ein' => 0.0, 'loc' => 0, 'eloc' => 0.0, 'loc_days' => [], 'iloc' => 0, 'eiloc' => 0.0,
                        'iloc_days' => []];
                    $last++;
                }
                $clusters[$last]['end'] = max($clusters[$last]['end'], $end);
                $windowCluster[$w] = $last;
                // Split at day boundaries so every day gets its own part of the window.
                for ($cut = $start; $cut < $end;) {
                    $day = intdiv($cut - $from, self::DAY);
                    $next = min($end, $from + ($day + 1) * self::DAY);
                    $exposure = $this->exposureAt($cumulative, $next - $from) - $this->exposureAt($cumulative, $cut - $from);
                    $ein[$day] += $exposure;
                    $clusters[$last]['ein'] += $exposure;
                    $pieces[$day][$last] ??= [$last, 0, 0.0];
                    $pieces[$day][$last][2] += $exposure;
                    $cut = $next;
                }
            }
            foreach ($clusters as $c => $cluster) {
                $nbStart = max($from, $cluster['start'] - $span);
                $nbEnd = min($to, $cluster['end'] + $span);
                $clusters[$c]['nb'] = [$nbStart, $nbEnd];
                $clusters[$c]['eloc'] = max(
                    0.0,
                    $this->exposureAt($cumulative, $nbEnd - $from) - $this->exposureAt($cumulative, $nbStart - $from)
                        - $cluster['ein']
                );
                // The gaps between the cluster's own windows (inside a burst when the burst spans the cluster)
                $clusters[$c]['eiloc'] = max(
                    0.0,
                    $this->exposureAt($cumulative, $cluster['end'] - $from)
                        - $this->exposureAt($cumulative, $cluster['start'] - $from) - $cluster['ein']
                );
            }
            $sorted = $landings[$pathHash];
            sort($sorted);
            $index = 0;
            $count = count($windows);
            $cIndex = 0;
            $cCount = count($clusters);
            foreach ($sorted as $at) {
                $at = (int)$at;
                if ($at < $from || $at >= $to) {
                    continue;
                }
                while ($index < $count && $windows[$index][1] < $at) {
                    $index++;
                }
                $day = intdiv($at - $from, self::DAY);
                if ($index < $count && $windows[$index][0] <= $at) {
                    $obs[$day]++;
                    $cluster = $windowCluster[$index];
                    // A landing exactly at the end of a window that crosses midnight belongs to the next day's piece.
                    $pieces[$day][$cluster] ??= [$cluster, 0, 0.0];
                    $pieces[$day][$cluster][1]++;
                    continue;
                }
                $out[$day]++;
                while ($cIndex < $cCount && $clusters[$cIndex]['nb'][1] < $at) {
                    $cIndex++;
                }
                if ($cIndex < $cCount && $clusters[$cIndex]['nb'][0] <= $at) {
                    $clusters[$cIndex]['loc']++;
                    $clusters[$cIndex]['loc_days'][$day] = ($clusters[$cIndex]['loc_days'][$day] ?? 0) + 1;
                    if ($at > $clusters[$cIndex]['start'] && $at < $clusters[$cIndex]['end']) {
                        $clusters[$cIndex]['iloc']++;
                        $clusters[$cIndex]['iloc_days'][$day] = ($clusters[$cIndex]['iloc_days'][$day] ?? 0) + 1;
                    }
                }
            }
            $rest = $out;
            foreach ($clusters as $c => $cluster) {
                unset($clusters[$c]['nb'], $clusters[$c]['start'], $clusters[$c]['end']);
                foreach ($cluster['loc_days'] as $day => $n) {
                    $rest[$day] -= $n;
                }
            }
            $conf = array_fill(0, $days, 0);
            foreach ($this->perDay($confirmed[$pathHash] ?? [], $from, $days) as $day => $n) {
                $conf[$day] = $n;
            }
            $paths[(string)$pathHash] = ['obs' => $obs, 'out' => $out, 'ein' => $ein, 'conf' => $conf,
                'rest' => $rest, 'clusters' => $clusters, 'pieces' => array_map('array_values', $pieces)];
        }
        return $paths;
    }

    /**
     * Unclamped estimate for one set of day multiplicities (all ones = the data as observed)
     *
     * @param array[] $paths
     * @param array $multiplicity
     * @param array $dayExposure
     * @param array $confirmedDays
     * @param float $capture
     * @param float $sampleRate
     * @param float $variation Squared coefficient of variation of true day rates (dayVariation())
     * @param bool $local Whether window clusters use their neighbourhood rate (hour-level bunching found)
     * @param array|null $diagnostic Filled with the burst diagnostic per cluster when an array is passed
     * @return array{raw: float, observed: int, expected: float, precision: float, excluded: array<string, bool>,
     *               excluded_share: float, scale: float, contributions: array<string, array<int, float>>}
     */
    private function compute(
        array $paths,
        array $multiplicity,
        array $dayExposure,
        array $confirmedDays,
        float $capture,
        float $sampleRate,
        float $variation = 0.0,
        bool $local = false,
        ?array &$diagnostic = null
    ): array {
        $total = 0.0;
        $confirmedTotal = 0;
        foreach ($multiplicity as $day => $m) {
            $total += $m * $dayExposure[$day];
            $confirmedTotal += $m * $confirmedDays[$day];
        }
        $hidden = 0.0;
        $observed = 0;
        $expected = 0.0;
        $excludedConfirmed = 0;
        $excluded = [];
        $contributions = [];
        foreach ($paths as $key => $path) {
            $obs = 0;
            $out = 0;
            $ein = 0.0;
            $conf = 0;
            foreach ($multiplicity as $day => $m) {
                if ($m === 0) {
                    continue;
                }
                $obs += $m * $path['obs'][$day];
                $out += $m * $path['out'][$day];
                $ein += $m * $path['ein'][$day];
                $conf += $m * $path['conf'][$day];
            }
            if ($ein <= 0.0) {
                continue;
            }
            $eout = $total - $ein;
            if ($eout <= 0.0 || $ein / $eout > self::MAX_RHO) {
                $excluded[$key] = true;
                $excludedConfirmed += $conf;
                continue;
            }
            // Period rate of the path; each day's rate is pooled towards it (see the class comment)
            $pooledRho = $ein / $eout;
            $pooledRate = $out / $eout;
            $perDay = [];
            foreach ($multiplicity as $day => $m) {
                $dayEin = $path['ein'][$day];
                if ($m === 0 || ($dayEin <= 0.0 && $path['obs'][$day] === 0)) {
                    continue;
                }
                $dayEout = $dayExposure[$day] - $dayEin;
                $lambda = 0.0;
                if ($variation > 0.0 && $dayEin > 0.0 && $dayEout > 0.0 && $dayEin <= self::MAX_RHO * $dayEout) {
                    $prior = $variation * $pooledRate * $dayEout;
                    $lambda = $prior / ($prior + 1.0);
                }
                $rate = $pooledRate;
                $rho = $pooledRho;
                if ($lambda > 0.0) {
                    $rate += $lambda * ($path['out'][$day] / $dayEout - $pooledRate);
                    $rho += $lambda * ($dayEin / $dayEout - $pooledRho);
                }
                if ($local) {
                    [$value, $background] = $this->localDay($path, $day, $rate, $rho, $capture);
                } else {
                    $background = $rate * $dayEin;
                    $value = ($path['obs'][$day] - $background) / ($capture - (1.0 - $capture) * $rho);
                }
                if ($diagnostic !== null) {
                    self::collect($path, (string)$key, $day, $rate, $rho, $local, $diagnostic);
                }
                $perDay[$day] = $value;
                $hidden += $m * $value;
                $expected += $m * $background;
            }
            $contributions[$key] = $perDay;
            $observed += $obs;
        }
        $share = $confirmedTotal > 0 ? min(self::MAX_EXCLUDED_SHARE, $excludedConfirmed / $confirmedTotal) : 0.0;
        $scale = 1.0 / (1.0 - $share);
        return [
            'raw' => $hidden * $scale / $sampleRate,
            'observed' => $observed,
            'expected' => $expected,
            'precision' => $observed > 0 ? max(0.0, min(1.0, $capture * $hidden / $observed)) : 0.0,
            'excluded' => $excluded,
            'excluded_share' => $share,
            'scale' => $scale,
            'contributions' => $contributions,
        ];
    }

    /**
     * Hidden landings of one path and day from its window pieces, each against its cluster's neighbourhood rate
     * (the day rate when the neighbourhood has less than MIN_LOCAL_RATIO x the window exposure)
     *
     * @param array $path
     * @param int $day
     * @param float $rate Pooled day rate
     * @param float $rho Pooled day exposure ratio
     * @param float $capture
     * @return array{0: float, 1: float} hidden (sampled scale), expected background
     */
    private function localDay(array $path, int $day, float $rate, float $rho, float $capture): array
    {
        $value = 0.0;
        $background = 0.0;
        foreach ($path['pieces'][$day] ?? [] as [$c, $pieceObs, $pieceEin]) {
            [$clusterRate, $clusterRho] = self::clusterRate($path['clusters'][$c], $rate, $rho);
            $value += ($pieceObs - $clusterRate * $pieceEin) / ($capture - (1.0 - $capture) * $clusterRho);
            $background += $clusterRate * $pieceEin;
        }
        return [$value, $background];
    }

    /**
     * Background rate, exposure ratio, landings and exposure it rests on for a cluster: the gaps between its
     * windows when they are long enough, else its whole neighbourhood, else the day rate
     *
     * @param array $cluster
     * @param float $rate Pooled day rate
     * @param float $rho Pooled day exposure ratio
     * @return array{0: float, 1: float, 2: int, 3: float} rate, rho, landings, exposure (0 / 0.0 = day rate)
     */
    private static function clusterRate(array $cluster, float $rate, float $rho): array
    {
        $inner = $cluster['eiloc'];
        if ($inner > 0.0 && $inner >= self::MIN_LOCAL_RATIO * $cluster['ein']) {
            return [$cluster['iloc'] / $inner, $cluster['ein'] / $inner, $cluster['iloc'], $inner];
        }
        $eloc = $cluster['eloc'];
        if ($eloc > 0.0 && $eloc >= self::MIN_LOCAL_RATIO * $cluster['ein']) {
            return [$cluster['loc'] / $eloc, $cluster['ein'] / $eloc, $cluster['loc'], $eloc];
        }
        return [$rate, $rho, 0, 0.0];
    }

    /**
     * Add one path-day's window pieces to the diagnostics: cluster => [obs, background, Ein, rate noise,
     * background from the day rate]
     *
     * @param array $path
     * @param string $key
     * @param int $day
     * @param float $rate
     * @param float $rho
     * @param bool $local
     * @param array $diagnostic
     * @return void
     */
    private static function collect(
        array $path,
        string $key,
        int $day,
        float $rate,
        float $rho,
        bool $local,
        array &$diagnostic
    ): void {
        foreach ($path['pieces'][$day] ?? [] as [$c, $pieceObs, $pieceEin]) {
            $used = $local ? self::clusterRate($path['clusters'][$c], $rate, $rho) : [$rate, $rho, 0, 0.0];
            $cell = $key . '|' . $c;
            if (!isset($diagnostic[$cell])) {
                $diagnostic[$cell] = [0, 0.0, 0.0, 0.0, 0.0];
            }
            $diagnostic[$cell][0] += $pieceObs;
            $diagnostic[$cell][1] += $used[0] * $pieceEin;
            $diagnostic[$cell][2] += $pieceEin;
            $diagnostic[$cell][4] += $rate * $pieceEin;
            if ($used[3] > 0.0) {
                $diagnostic[$cell][3] += ($pieceEin / $used[3]) ** 2 * $used[2];
            }
        }
    }

    /**
     * Trend diagnostic: does the excess of a cluster grow with its expected background?
     *
     * With a correct background the residual r_c = obs_c - background_c - theta x Ein_c (theta as in
     * burstScore()) has mean 0 whatever the background level: a hidden visit follows a single fetch, not the
     * page's direct traffic. When direct landings arrive in bursts together with the fetches, the background is
     * too low exactly where it is high, so the residuals grow with it. x_c = the background expected from the
     * page's day rate (not the neighbourhood count itself, whose noise would correlate with r_c); v_c = the
     * Poisson variance (mu_c plus the noise of the background rate):
     *     z = sum r_c (x_c - mean x) / sqrt(sum v_c (x_c - mean x)^2)
     * Fewer than MIN_LOCAL_CLUSTERS clusters with mu_c > 0 give 0.
     *
     * @param array $diagnostic Result of collect()
     * @return float
     */
    public static function trendScore(array $diagnostic): float
    {
        $excess = 0.0;
        $exposure = 0.0;
        $backgrounds = [];
        foreach ($diagnostic as $cell) {
            $excess += $cell[0] - $cell[1];
            $exposure += $cell[2];
        }
        $theta = $exposure > 0.0 ? max(0.0, $excess / $exposure) : 0.0;
        foreach ($diagnostic as $key => $cell) {
            if ($cell[1] + $theta * $cell[2] > 0.0) {
                $backgrounds[$key] = $cell[4];
            }
        }
        if (count($backgrounds) < self::MIN_LOCAL_CLUSTERS) {
            return 0.0;
        }
        $mean = array_sum($backgrounds) / count($backgrounds);
        $sum = 0.0;
        $variance = 0.0;
        foreach ($backgrounds as $key => $background) {
            $cell = $diagnostic[$key];
            $mu = $cell[1] + $theta * $cell[2];
            $sum += ($cell[0] - $mu) * ($background - $mean);
            $variance += ($mu + $cell[3]) * ($background - $mean) ** 2;
        }
        return $variance > 0.0 ? $sum / sqrt($variance) : 0.0;
    }

    /**
     * Burst diagnostic: how far the in-window landings of the clusters scatter beyond Poisson noise around
     * background + hidden visits, as a z score
     *
     * Hidden visits are spread over the clusters in proportion to their window exposure (theta = total excess /
     * total Ein, at least 0), so mu_c = background_c + theta x Ein_c and, with v_c = mu_c + the noise of the
     * background rate,
     *     z = sum ((obs_c - mu_c)^2 - v_c) / sqrt(sum (2 mu_c^2 + mu_c))
     * Hidden visits follow single fetches, so with a correct background the counts scatter like Poisson counts
     * (z near 0). Direct landings that arrive in bursts together with the fetches leave a background that is
     * too low in the busy clusters and a few clusters with far too many landings: z grows. Fewer than
     * MIN_LOCAL_CLUSTERS clusters with mu_c > 0 give 0.
     *
     * @param array $diagnostic Result of collect()
     * @return float
     */
    public static function burstScore(array $diagnostic): float
    {
        $excess = 0.0;
        $exposure = 0.0;
        foreach ($diagnostic as $cell) {
            $excess += $cell[0] - $cell[1];
            $exposure += $cell[2];
        }
        $theta = $exposure > 0.0 ? max(0.0, $excess / $exposure) : 0.0;
        $sum = 0.0;
        $noise = 0.0;
        $clusters = 0;
        foreach ($diagnostic as $cell) {
            $mu = $cell[1] + $theta * $cell[2];
            if ($mu <= 0.0) {
                continue;
            }
            $clusters++;
            $sum += ($cell[0] - $mu) ** 2 - $mu - $cell[3];
            $noise += 2.0 * $mu * $mu + $mu;
        }
        return $clusters < self::MIN_LOCAL_CLUSTERS || $noise <= 0.0 ? 0.0 : $sum / sqrt($noise);
    }

    /**
     * Percentile range of every run of consecutive days from the Poisson bootstrap ("first:last" => [low, high])
     *
     * @param array[] $paths
     * @param array $dayExposure
     * @param array $confirmedDays
     * @param float $capture
     * @param float $sampleRate
     * @param float $variation
     * @param bool $local
     * @param int $seed
     * @param int $resamples
     * @param float|null $deadline
     * @return array<string, array{0: float, 1: float}>
     */
    private function subRanges(
        array $paths,
        array $dayExposure,
        array $confirmedDays,
        float $capture,
        float $sampleRate,
        float $variation,
        bool $local,
        int $seed,
        int $resamples,
        ?float $deadline = null
    ): array {
        $days = count($dayExposure);
        $ones = array_fill(0, $days, 1);
        $prng = new Prng($seed, self::DAY_STREAM);
        $sums = [];
        for ($b = 0; $b < $resamples; $b++) {
            self::checkDeadline($deadline);
            $redrawn = [];
            foreach ($paths as $key => $path) {
                $redrawn[$key] = $this->redraw($path, $prng);
            }
            $values = $this->dayRaw(
                $this->compute($redrawn, $ones, $dayExposure, $confirmedDays, $capture, $sampleRate, $variation, $local),
                $sampleRate,
                $days
            );
            for ($i = 0; $i < $days; $i++) {
                $sum = 0.0;
                for ($j = $i; $j < $days; $j++) {
                    $sum += $values[$j];
                    $sums[$i . ':' . $j][] = $sum;
                }
            }
        }
        $tail = (1.0 - self::LEVEL) / 2;
        $ranges = [];
        foreach ($sums as $key => $values) {
            sort($values);
            $ranges[$key] = [Bootstrap::quantile($values, $tail), Bootstrap::quantile($values, 1.0 - $tail)];
        }
        return $ranges;
    }

    /**
     * One Poisson resample of a path's counts (exposures, confirmed visits and clusters' shape unchanged)
     *
     * @param array $path
     * @param Prng $prng
     * @return array
     */
    private function redraw(array $path, Prng $prng): array
    {
        $obs = array_fill(0, count($path['obs']), 0);
        foreach ($path['pieces'] as $day => $pieces) {
            foreach ($pieces as $p => $piece) {
                $n = $this->poisson($prng, $piece[1]);
                $path['pieces'][$day][$p][1] = $n;
                $obs[$day] += $n;
            }
        }
        $out = [];
        foreach ($path['rest'] as $day => $n) {
            $out[$day] = $this->poisson($prng, $n);
        }
        foreach ($path['clusters'] as $c => $cluster) {
            $loc = 0;
            $inner = 0;
            foreach ($cluster['loc_days'] as $day => $n) {
                $innerDay = $this->poisson($prng, $cluster['iloc_days'][$day] ?? 0);
                $n = $innerDay + $this->poisson($prng, $n - ($cluster['iloc_days'][$day] ?? 0));
                $out[$day] += $n;
                $loc += $n;
                $inner += $innerDay;
            }
            $path['clusters'][$c]['loc'] = $loc;
            $path['clusters'][$c]['iloc'] = $inner;
        }
        $path['obs'] = $obs;
        $path['out'] = $out;
        return $path;
    }

    /**
     * Poisson draw with the given (observed) count as mean; normal approximation for large counts
     *
     * @param Prng $prng
     * @param int $mean
     * @return int
     */
    private function poisson(Prng $prng, int $mean): int
    {
        if ($mean <= 0) {
            return 0;
        }
        if ($mean > self::POISSON_NORMAL_FROM) {
            $u1 = ($prng->nextInt32() + 0.5) / 4294967296;
            $u2 = ($prng->nextInt32() + 0.5) / 4294967296;
            $normal = sqrt(-2.0 * log($u1)) * cos(2 * M_PI * $u2);
            return max(0, (int)round($mean + sqrt($mean) * $normal));
        }
        // Inversion with one uniform against the cumulative Poisson probabilities of this mean
        $cdf = self::$poissonCdf[$mean] ??= self::poissonCdf($mean);
        $u = ($prng->nextInt32() + 0.5) / 4294967296;
        $k = 0;
        $last = count($cdf) - 1;
        while ($k < $last && $u > $cdf[$k]) {
            $k++;
        }
        return $k;
    }

    /**
     * Cumulative Poisson probabilities P(X <= k) for k = 0 .. until 1 - 1e-12 is reached
     *
     * @param int $mean
     * @return float[]
     */
    private static function poissonCdf(int $mean): array
    {
        $p = exp(-$mean);
        $sum = $p;
        $cdf = [$sum];
        for ($k = 1; $sum < 1.0 - 1e-12 && $k < 200; $k++) {
            $p *= $mean / $k;
            $sum += $p;
            $cdf[] = $sum;
        }
        return $cdf;
    }

    /**
     * Unclamped contribution of every day to an estimate (sums to its raw value)
     *
     * @param array $point Result of compute()
     * @param float $sampleRate
     * @param int $days
     * @return float[]
     */
    private function dayRaw(array $point, float $sampleRate, int $days): array
    {
        $result = array_fill(0, $days, 0.0);
        foreach ($point['contributions'] as $perDay) {
            foreach ($perDay as $day => $value) {
                $result[$day] += $value * $point['scale'] / $sampleRate;
            }
        }
        return $result;
    }
}
