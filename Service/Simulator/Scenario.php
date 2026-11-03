<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Simulator;

use Panth\AiVisibility\Api\MetricProviderInterface;
use Panth\AiVisibility\Service\Recommendation\Rule\NeverCrawledProducts;

/**
 * Everything the simulator generates, as data: rates, rhythms, lags and shares.
 *
 * Later releases plant known effects for the learning models (hidden AI share, a bot that
 * stops crawling, a fix that raises crawl rate) by deriving a scenario with with() instead
 * of changing the generator. All numbers are integers (per mille, seconds, milliseconds),
 * so no float formatting can leak into stored values.
 *
 * Bot profile keys: name, company, category, per_day, hours (profile name), source (AI source
 * code its live fetches lead to, or null), click_permille (share of page fetches followed by a
 * shopper click), status (HTTP code => per mille; the rest is 200), ms ([min, max]),
 * mix (robots|llms|sitemap|home => per mille; the rest are store pages), types
 * (product|category|cms => weight), query_permille.
 * Source profile keys: name, host, utm_permille (share of visits tagged with utm_source),
 * direct_per_day (visits that do not follow a simulated live fetch).
 */
class Scenario
{
    /**
     * Planted-fix scenarios (--scenario): name => effect on the treated subjects' bot hits after
     * the applied day, in per mille (500 = +50 %, 0 = no change)
     */
    public const FIX_HELPED = 'fix-helped';
    public const FIX_NO_EFFECT = 'fix-no-effect';
    public const FIX_EFFECTS = [
        self::FIX_HELPED => 500,
        self::FIX_NO_EFFECT => 0,
    ];

    /**
     * Treated products of a planted fix (the same number of neighbours stay untreated as controls)
     */
    public const FIX_TREATED = 10;

    /**
     * Scenario where the busiest crawler stops at STOP_HOUR UTC on the last simulated day (alert tests)
     */
    public const BOT_STOPS = 'bot-stops';
    public const STOP_HOUR = 14;

    /**
     * Every --scenario name
     */
    public const SCENARIOS = [self::FIX_HELPED, self::FIX_NO_EFFECT, self::BOT_STOPS];

    /**
     * Planted readiness effects (--plant). "none" only shuffles product popularity per seed (the control
     * run of the readiness gate); "sd-2x" also doubles the live and search fetches of products with complete
     * structured data.
     */
    public const PLANT_NONE = 'none';
    public const PLANT_SD_2X = 'sd-2x';
    public const PLANTS = [
        self::PLANT_NONE => ['factor' => 1, 'categories' => []],
        self::PLANT_SD_2X => ['factor' => 2, 'categories' => ['live', 'search']],
    ];

    /**
     * Simulated bots: code => profile. Codes, names, companies and categories match the
     * built-in bot catalogue.
     */
    private const BOTS = [
        'gptbot' => ['GPTBot', 'OpenAI', 'training', 220, null, 0],
        'oai_searchbot' => ['OAI-SearchBot', 'OpenAI', 'search', 90, null, 0],
        'chatgpt_user' => ['ChatGPT-User', 'OpenAI', 'live', 120, 'chatgpt', 150],
        'claudebot' => ['ClaudeBot', 'Anthropic', 'training', 160, null, 0],
        'claude_searchbot' => ['Claude-SearchBot', 'Anthropic', 'search', 40, null, 0],
        'claude_user' => ['Claude-User', 'Anthropic', 'live', 45, 'claude', 150],
        'anthropic_ai' => ['anthropic-ai', 'Anthropic', 'training', 6, null, 0],
        'claude_web' => ['Claude-Web', 'Anthropic', 'live', 4, 'claude', 100],
        'perplexitybot' => ['PerplexityBot', 'Perplexity', 'search', 70, null, 0],
        'perplexity_user' => ['Perplexity-User', 'Perplexity', 'live', 55, 'perplexity', 180],
        'meta_externalagent' => ['Meta External Agent', 'Meta', 'training', 110, null, 0],
        'meta_externalfetcher' => ['Meta External Fetcher', 'Meta', 'live', 15, 'meta_ai', 80],
        'amazonbot' => ['Amazonbot', 'Amazon', 'search', 80, null, 0],
        'applebot' => ['Applebot', 'Apple', 'search', 60, null, 0],
        'duckassistbot' => ['DuckAssistBot', 'DuckDuckGo', 'live', 10, null, 0],
        'mistralai_user' => ['MistralAI-User', 'Mistral', 'live', 8, 'mistral', 120],
        'youbot' => ['YouBot', 'You.com', 'search', 10, null, 0],
        'bytespider' => ['Bytespider', 'ByteDance', 'training', 90, null, 0],
        'ccbot' => ['CCBot', 'Common Crawl', 'training', 40, null, 0],
        'cohere_ai' => ['cohere-ai', 'Cohere', 'training', 5, null, 0],
        'cohere_crawler' => ['Cohere Training Crawler', 'Cohere', 'training', 8, null, 0],
        'diffbot' => ['Diffbot', 'Diffbot', 'other', 5, null, 0],
    ];

    /**
     * Simulated AI sources: code => [name, host, utm_permille, direct_per_day]. Match the
     * built-in source catalogue.
     */
    private const SOURCES = [
        'chatgpt' => ['ChatGPT', 'chatgpt.com', 600, 6],
        'perplexity' => ['Perplexity', 'perplexity.ai', 100, 3],
        'gemini' => ['Gemini', 'gemini.google.com', 50, 5],
        'copilot' => ['Microsoft Copilot', 'copilot.microsoft.com', 50, 3],
        'claude' => ['Claude', 'claude.ai', 50, 2],
        'meta_ai' => ['Meta AI', 'meta.ai', 0, 1],
        'mistral' => ['Le Chat (Mistral)', 'chat.mistral.ai', 0, 1],
        'deepseek' => ['DeepSeek', 'chat.deepseek.com', 0, 2],
        'grok' => ['Grok', 'grok.com', 0, 1],
        'you' => ['You.com', 'you.com', 0, 1],
    ];

    /**
     * Per-category defaults applied to every bot profile
     */
    private const CATEGORY_DEFAULTS = [
        'training' => [
            'hours' => 'crawler',
            'status' => [301 => 15, 404 => 25, 500 => 4, 503 => 6],
            'ms' => [80, 1400],
            'mix' => ['robots' => 20, 'llms' => 10, 'sitemap' => 25, 'home' => 25],
            'types' => ['product' => 650, 'category' => 250, 'cms' => 100],
            'query_permille' => 30,
        ],
        'search' => [
            'hours' => 'crawler',
            'status' => [301 => 12, 404 => 20, 500 => 3, 503 => 3],
            'ms' => [70, 1100],
            'mix' => ['robots' => 30, 'llms' => 10, 'sitemap' => 40, 'home' => 30],
            'types' => ['product' => 650, 'category' => 250, 'cms' => 100],
            'query_permille' => 30,
        ],
        'live' => [
            'hours' => 'human',
            'status' => [301 => 5, 404 => 8, 500 => 3, 503 => 2],
            'ms' => [60, 900],
            'mix' => ['robots' => 0, 'llms' => 15, 'sitemap' => 0, 'home' => 10],
            'types' => ['product' => 800, 'category' => 150, 'cms' => 50],
            'query_permille' => 10,
        ],
        'other' => [
            'hours' => 'flat',
            'status' => [301 => 15, 404 => 25, 500 => 4, 503 => 6],
            'ms' => [80, 1400],
            'mix' => ['robots' => 20, 'llms' => 10, 'sitemap' => 25, 'home' => 25],
            'types' => ['product' => 650, 'category' => 250, 'cms' => 100],
            'query_permille' => 30,
        ],
    ];

    /**
     * Relative weight per UTC hour (index 0-23)
     */
    private const HOURS = [
        'flat' => [10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 10],
        'crawler' => [12, 12, 13, 13, 12, 11, 10, 9, 9, 9, 9, 9, 9, 9, 9, 9, 9, 9, 10, 10, 11, 11, 12, 12],
        'human' => [3, 2, 1, 1, 1, 2, 4, 7, 9, 10, 11, 12, 12, 12, 11, 11, 12, 13, 15, 17, 18, 16, 11, 6],
    ];

    /**
     * @var array<string, mixed>
     */
    private array $data;

    /**
     * @param array<string, mixed> $data Normalised scenario data (see standard())
     */
    public function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * The default scenario shipped with 1.0
     *
     * @param int $scalePermille Volume multiplier in per mille (1000 = scale 1)
     * @return self
     */
    public static function standard(int $scalePermille = 1000): self
    {
        $bots = [];
        foreach (self::BOTS as $code => [$name, $company, $category, $perDay, $source, $click]) {
            $bots[$code] = [
                'name' => $name,
                'company' => $company,
                'category' => $category,
                'per_day' => $perDay,
                'source' => $source,
                'click_permille' => $click,
            ] + self::CATEGORY_DEFAULTS[$category];
        }
        $sources = [];
        foreach (self::SOURCES as $code => [$name, $host, $utm, $direct]) {
            $sources[$code] = [
                'name' => $name,
                'host' => $host,
                'utm_permille' => $utm,
                'direct_per_day' => $direct,
            ];
        }
        return new self([
            'scale_permille' => self::clampScale($scalePermille),
            'bots' => $bots,
            'sources' => $sources,
            'hours' => self::HOURS,
            // ISO weekday 1 (Monday) .. 7 (Sunday) => per mille of the base rate.
            'weekday_permille' => [1 => 1040, 2 => 1060, 3 => 1050, 4 => 1030, 5 => 1000, 6 => 900, 7 => 920],
            'growth_permille_per_day' => 4,
            'noise_percent' => 15,
            // Seconds between a live-answer fetch and the shopper's click.
            'lag' => ['min' => 4, 'max' => 900],
            // Share of AI clicks that arrive without a referrer (seen only as direct landings).
            'hidden_permille' => 300,
            // Collector landing sample rate (config collector/landing_sample_rate, 25 %).
            'landing_sample_permille' => 250,
            // Ordinary direct deep landings per day, before sampling.
            'direct_landings_per_day' => 120,
            'status_404_paths' => 400,
            // Planted discovery candidates. Counts are exact (not scaled).
            'bot_candidate' => [
                'user_agent' => 'SimAgent/1.0 (+https://example.invalid/bot)',
                'last_days' => 21,
                'llms_per_day' => 2,
                'robots_per_day' => 1,
                'pages_per_day' => 24,
                'ms' => [90, 1200],
            ],
            'source_candidate' => [
                'host' => 'assistant.example.invalid',
                'last_days' => 14,
                'visits_per_day' => 3,
            ],
            // Orders attributed by --with-orders: lag between first touch and the order.
            'order_lag' => ['min' => 600, 'max' => 259200],
            // Source weights for attributed orders, and the share whose last touch differs.
            'order_sources' => [
                'chatgpt' => 50, 'perplexity' => 15, 'gemini' => 10, 'copilot' => 8, 'claude' => 10,
                'meta_ai' => 2, 'mistral' => 1, 'deepseek' => 2, 'grok' => 1, 'you' => 1,
            ],
            'order_switch_permille' => 200,
            // Planted applied fix (see withFix()), null for plain traffic.
            'fix' => null,
            // Exact share (percent) of AI visits that arrive without a referrer (see withHiddenShare()),
            // null for the 1.0 behaviour (hidden_permille of the clicks after a live fetch).
            'hidden_share' => null,
            // Crawler that stops on the last day (see withBotStop()), null for none.
            'stop' => null,
            // Planted readiness effect (see withPlant()), null for none.
            'plant' => null,
        ]);
    }

    /**
     * Copy with some top-level values replaced (planting effects for later models)
     *
     * @param array<string, mixed> $changes
     * @return self
     */
    public function with(array $changes): self
    {
        $data = array_replace($this->data, $changes);
        $data['scale_permille'] = self::clampScale((int) $data['scale_permille']);
        return new self($data);
    }

    /**
     * Copy that plants an applied fix with a known effect, for testing verification
     *
     * Growth is switched off so untreated (control) subjects stay flat; the treated subjects
     * get effect_permille extra bot hits after the applied day. The fix is a "products never
     * fetched by AI bots" action verified on bot hits.
     *
     * @param string $name One of the FIX_EFFECTS keys
     * @param int $windowDays Verification window (days before and after the applied day)
     * @return self
     * @throws \InvalidArgumentException unknown scenario name
     */
    public function withFix(string $name, int $windowDays): self
    {
        if (!isset(self::FIX_EFFECTS[$name])) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown scenario "%s". Use one of: %s.',
                $name,
                implode(', ', array_keys(self::FIX_EFFECTS))
            ));
        }
        return $this->with([
            'growth_permille_per_day' => 0,
            'fix' => [
                'name' => $name,
                'effect_permille' => self::FIX_EFFECTS[$name],
                'window_days' => max(1, $windowDays),
                'treated' => self::FIX_TREATED,
                'rule_code' => NeverCrawledProducts::CODE,
                'metric' => MetricProviderInterface::METRIC_BOT_HITS,
                'subject_type' => 'product',
            ],
        ]);
    }

    /**
     * Copy where exactly $percent % of each day's AI visits arrive without a referrer
     *
     * The hidden visits are clicks after a live fetch (the only AI visits a referrer-less landing can be
     * traced to), so the reachable share is capped by the share of clicks among all AI visits; the
     * simulator records the share it actually reached.
     *
     * @param int $percent 0-100
     * @return self
     * @throws \InvalidArgumentException out of range
     */
    public function withHiddenShare(int $percent): self
    {
        if ($percent < 0 || $percent > 100) {
            throw new \InvalidArgumentException('The hidden share must be from 0 to 100.');
        }
        return $this->with(['hidden_share' => $percent]);
    }

    /**
     * Copy where a crawler stops at STOP_HOUR:00 UTC on the last simulated day
     *
     * @param string|null $botCode Null for the busiest training or search crawler
     * @return self
     * @throws \InvalidArgumentException unknown bot or a live-answer bot
     */
    public function withBotStop(?string $botCode = null): self
    {
        $botCode = $botCode ?? $this->busiestCrawler();
        $bot = $this->bots()[$botCode] ?? null;
        if ($bot === null || $bot['category'] === 'live') {
            throw new \InvalidArgumentException(sprintf('"%s" is not a simulated crawler.', $botCode));
        }
        return $this->with(['stop' => ['bot' => $botCode, 'hour' => self::STOP_HOUR]]);
    }

    /**
     * Copy with a planted readiness effect
     *
     * @param string $name One of the PLANTS keys
     * @return self
     * @throws \InvalidArgumentException unknown plant
     */
    public function withPlant(string $name): self
    {
        if (!isset(self::PLANTS[$name])) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown plant "%s". Use one of: %s.',
                $name,
                implode(', ', array_keys(self::PLANTS))
            ));
        }
        return $this->with(['plant' => ['name' => $name] + self::PLANTS[$name]]);
    }

    /**
     * Code of the training or search crawler with the highest base rate (ties: first code)
     *
     * @return string
     */
    public function busiestCrawler(): string
    {
        $best = '';
        $bestRate = -1;
        $codes = array_keys($this->bots());
        sort($codes, SORT_STRING);
        foreach ($codes as $code) {
            $bot = $this->bots()[$code];
            if ($bot['category'] !== 'live' && (int) $bot['per_day'] > $bestRate) {
                $best = (string) $code;
                $bestRate = (int) $bot['per_day'];
            }
        }
        return $best;
    }

    /**
     * Planted hidden share in percent, null for the 1.0 behaviour
     *
     * @return int|null
     */
    public function hiddenShare(): ?int
    {
        $share = $this->data['hidden_share'] ?? null;
        return $share === null ? null : (int) $share;
    }

    /**
     * Stopping crawler {bot, hour}, null when none stops
     *
     * @return array{bot: string, hour: int}|null
     */
    public function stop(): ?array
    {
        $stop = $this->data['stop'] ?? null;
        return is_array($stop) ? $stop : null;
    }

    /**
     * Planted readiness effect {name, factor, categories}, null when none
     *
     * @return array{name: string, factor: int, categories: string[]}|null
     */
    public function plant(): ?array
    {
        $plant = $this->data['plant'] ?? null;
        return is_array($plant) ? $plant : null;
    }

    /**
     * Planted fix settings, null when the scenario plants none
     *
     * @return array<string, mixed>|null
     */
    public function fix(): ?array
    {
        $fix = $this->data['fix'] ?? null;
        return is_array($fix) ? $fix : null;
    }

    /**
     * Raw value of a top-level key
     *
     * @param string $key
     * @return mixed
     */
    public function get(string $key)
    {
        if (!array_key_exists($key, $this->data)) {
            throw new \InvalidArgumentException(sprintf('Unknown scenario key "%s".', $key));
        }
        return $this->data[$key];
    }

    /**
     * Volume multiplier in per mille
     *
     * @return int
     */
    public function scalePermille(): int
    {
        return (int) $this->data['scale_permille'];
    }

    /**
     * Bot profiles, code => profile
     *
     * @return array<string, array<string, mixed>>
     */
    public function bots(): array
    {
        return $this->data['bots'];
    }

    /**
     * Source profiles, code => profile
     *
     * @return array<string, array<string, mixed>>
     */
    public function sources(): array
    {
        return $this->data['sources'];
    }

    /**
     * Hour weights of a rhythm profile
     *
     * @param string $profile
     * @return int[]
     */
    public function hourWeights(string $profile): array
    {
        return $this->data['hours'][$profile] ?? $this->data['hours']['flat'];
    }

    /**
     * Expected count for a base daily rate on a day, as an exact fraction
     *
     * Returns [whole, remainder] where the true value is whole + remainder / denominator().
     * Applies scale, weekday rhythm and linear growth.
     *
     * @param int $perDay Base rate at scale 1
     * @param int $dayIndex 0 for the first simulated day
     * @param int $isoWeekday 1 (Monday) .. 7 (Sunday)
     * @return int[]
     */
    public function expected(int $perDay, int $dayIndex, int $isoWeekday): array
    {
        $weekday = (int) ($this->data['weekday_permille'][$isoWeekday] ?? 1000);
        $growth = 1000 + (int) $this->data['growth_permille_per_day'] * max(0, $dayIndex);
        $numerator = max(0, $perDay) * $this->scalePermille() * $weekday * max(0, $growth);
        return [intdiv($numerator, self::denominator()), $numerator % self::denominator()];
    }

    /**
     * Denominator of expected()
     *
     * @return int
     */
    public static function denominator(): int
    {
        return 1000000000;
    }

    /**
     * Clamp a scale to 0.01 .. 100
     *
     * @param int $permille
     * @return int
     */
    private static function clampScale(int $permille): int
    {
        return max(10, min(100000, $permille));
    }
}
