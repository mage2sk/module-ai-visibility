<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Model\Source\AttributionModel;
use Panth\AiVisibility\Model\Source\Category;
use Panth\AiVisibility\Model\Source\WebmcpTools;

/**
 * Typed access to the panth_aivisibility configuration section.
 *
 * Only general/enabled and webmcp/origin_trial_token (a Chrome origin trial token is valid for one
 * origin) are read per store view; every other value is global (default scope).
 * Values that are not whole numbers fall back to the default; numbers outside the allowed
 * range are clamped to the nearest bound.
 */
class Config
{
    public const SECTION = 'panth_aivisibility';

    public const XML_PATH_ENABLED = 'panth_aivisibility/general/enabled';
    public const XML_PATH_TRACK_CRAWLERS = 'panth_aivisibility/general/track_crawlers';
    public const XML_PATH_TRACK_VISITS = 'panth_aivisibility/general/track_visits';
    public const XML_PATH_ATTRIBUTION_WINDOW_DAYS = 'panth_aivisibility/general/attribution_window_days';
    public const XML_PATH_ATTRIBUTION_MODEL = 'panth_aivisibility/general/attribution_model';
    public const XML_PATH_DISCOVERY_ENABLED = 'panth_aivisibility/bots/discovery_enabled';
    public const XML_PATH_CUSTOM_BOT_PATTERNS = 'panth_aivisibility/bots/custom_patterns';
    public const XML_PATH_RAW_DAILY_CAP = 'panth_aivisibility/bots/raw_daily_cap';
    public const XML_PATH_CUSTOM_HOSTS = 'panth_aivisibility/sources/custom_hosts';
    public const XML_PATH_CUSTOM_UTM = 'panth_aivisibility/sources/custom_utm';
    public const XML_PATH_RATE_LIMIT_PER_MINUTE = 'panth_aivisibility/collector/rate_limit_per_minute';
    public const XML_PATH_LANDING_SAMPLE_RATE = 'panth_aivisibility/collector/landing_sample_rate';
    public const XML_PATH_RESPECT_COOKIE_CONSENT = 'panth_aivisibility/privacy/respect_cookie_consent';
    public const XML_PATH_HIT_RETENTION_DAYS = 'panth_aivisibility/privacy/hit_retention_days';
    public const XML_PATH_RAW_VISIT_RETENTION_DAYS = 'panth_aivisibility/privacy/raw_visit_retention_days';
    public const XML_PATH_LANDING_RETENTION_DAYS = 'panth_aivisibility/privacy/landing_retention_days';
    public const XML_PATH_DAILY_RETENTION_MONTHS = 'panth_aivisibility/privacy/daily_retention_months';
    public const XML_PATH_LOG_IMPORT_ENABLED = 'panth_aivisibility/log_import/enabled';
    public const XML_PATH_LOG_IMPORT_FILES = 'panth_aivisibility/log_import/files';
    public const XML_PATH_LOG_IMPORT_MAX_LINES = 'panth_aivisibility/log_import/max_lines_per_run';
    public const XML_PATH_RECOMMENDATIONS_ENABLED = 'panth_aivisibility/recommendations/enabled';
    public const XML_PATH_RECOMMENDATIONS_MIN_VOLUME = 'panth_aivisibility/recommendations/min_volume';
    public const XML_PATH_RECOMMENDATIONS_MAX_OPEN = 'panth_aivisibility/recommendations/max_open';
    public const XML_PATH_VERIFY_WINDOW_DAYS = 'panth_aivisibility/verify/window_days';
    public const XML_PATH_VERIFY_MIN_EVENTS = 'panth_aivisibility/verify/min_events';
    public const XML_PATH_VERIFY_MAX_CONTROLS = 'panth_aivisibility/verify/max_controls';
    public const XML_PATH_EMAIL_ENABLED = 'panth_aivisibility/email/enabled';
    public const XML_PATH_EMAIL_RECIPIENTS = 'panth_aivisibility/email/recipients';
    public const XML_PATH_EMAIL_SENDER = 'panth_aivisibility/email/sender';
    public const XML_PATH_EMAIL_WEEKDAY = 'panth_aivisibility/email/weekday';
    public const XML_PATH_EMAIL_HOUR = 'panth_aivisibility/email/hour';
    public const XML_PATH_LEARNING_ENABLED = 'panth_aivisibility/learning/enabled';
    public const XML_PATH_LEARNING_BASELINE_WEEKS = 'panth_aivisibility/learning/baseline_weeks';
    public const XML_PATH_LEARNING_MIN_WEEKS = 'panth_aivisibility/learning/min_weeks';
    public const XML_PATH_ALERTS_ENABLED = 'panth_aivisibility/alerts/enabled';
    public const XML_PATH_ALERTS_SENSITIVITY = 'panth_aivisibility/alerts/sensitivity';
    public const XML_PATH_ALERTS_EMAIL_IMMEDIATELY = 'panth_aivisibility/alerts/email_immediately';
    public const XML_PATH_ALERTS_EMAIL_THROTTLE_HOURS = 'panth_aivisibility/alerts/email_throttle_hours';
    public const XML_PATH_HIDDEN_ENABLED = 'panth_aivisibility/hidden/enabled';
    public const XML_PATH_HIDDEN_MIN_CONFIRMED = 'panth_aivisibility/hidden/min_confirmed';
    public const XML_PATH_HIDDEN_PROBABLE_THRESHOLD = 'panth_aivisibility/hidden/probable_threshold';
    public const XML_PATH_READINESS_ENABLED = 'panth_aivisibility/readiness/enabled';
    public const XML_PATH_READINESS_MIN_PRODUCTS = 'panth_aivisibility/readiness/min_products';
    public const XML_PATH_READINESS_MIN_VISIBLE = 'panth_aivisibility/readiness/min_visible';
    public const XML_PATH_READINESS_MAX_WEEKLY_CHANGE = 'panth_aivisibility/readiness/max_weekly_change';
    public const XML_PATH_RANKING_LEARN_FROM_VERDICTS = 'panth_aivisibility/ranking/learn_from_verdicts';
    public const XML_PATH_AUTO_ACTIONS_ENABLED = 'panth_aivisibility/auto_actions/enabled';
    public const XML_PATH_AUTO_ACTIONS_RULES = 'panth_aivisibility/auto_actions/rules';
    public const XML_PATH_AUTO_ACTIONS_DAILY_LIMIT = 'panth_aivisibility/auto_actions/daily_limit';
    public const XML_PATH_IP_VERIFICATION_ENABLED = 'panth_aivisibility/ip_verification/enabled';
    public const XML_PATH_IP_VERIFICATION_SOURCES = 'panth_aivisibility/ip_verification/sources';
    public const XML_PATH_IP_VERIFICATION_STALE_DAYS = 'panth_aivisibility/ip_verification/stale_days';
    public const XML_PATH_WEBMCP_ENABLED = 'panth_aivisibility/webmcp/enabled';
    public const XML_PATH_WEBMCP_TOOLS = 'panth_aivisibility/webmcp/tools';
    public const XML_PATH_WEBMCP_MAX_RESULTS = 'panth_aivisibility/webmcp/max_results';
    public const XML_PATH_WEBMCP_ORIGIN_TRIAL_TOKEN = 'panth_aivisibility/webmcp/origin_trial_token';
    public const XML_PATH_WEBMCP_TRACK_CALLS = 'panth_aivisibility/webmcp/track_calls';

    /**
     * Magento's "Add Store Code to Urls" setting (web/url/use_store)
     */
    public const XML_PATH_STORE_CODE_IN_URL = 'web/url/use_store';

    public const CRAWLER_SOURCE_MAGENTO = 'magento';
    public const CRAWLER_SOURCE_LOG = 'log';

    /**
     * Minimum length of a custom User-Agent token, so a typo cannot match every browser
     */
    public const MIN_BOT_TOKEN_LENGTH = 3;

    /**
     * Email template of the weekly summary (etc/email_templates.xml)
     */
    public const EMAIL_TEMPLATE_WEEKLY_SUMMARY = 'panth_aivisibility_weekly_summary';

    /**
     * Email template of an immediate alert (etc/email_templates.xml, alerts/email_immediately)
     */
    public const EMAIL_TEMPLATE_ALERT = 'panth_aivisibility_alert';

    /**
     * Max recipients of the weekly summary
     */
    public const EMAIL_MAX_RECIPIENTS = 20;

    /**
     * Magento store email identities (Stores > Configuration > General > Store Email Addresses)
     */
    public const EMAIL_IDENTITIES = ['general', 'sales', 'support', 'custom1', 'custom2'];
    public const EMAIL_DEFAULT_IDENTITY = 'general';

    /**
     * Max published IP lists read by the IP verification
     */
    public const IP_MAX_SOURCES = 20;

    /**
     * Longest accepted Chrome origin trial token (real tokens are a few hundred base64 characters)
     */
    public const WEBMCP_TOKEN_MAX_LENGTH = 2048;

    /**
     * Integer settings: path => [default, min, max]
     */
    private const INT_LIMITS = [
        self::XML_PATH_ATTRIBUTION_WINDOW_DAYS => [30, 1, 365],
        self::XML_PATH_RAW_DAILY_CAP => [200000, 1000, 10000000],
        self::XML_PATH_RATE_LIMIT_PER_MINUTE => [20, 1, 600],
        self::XML_PATH_LANDING_SAMPLE_RATE => [25, 0, 100],
        self::XML_PATH_HIT_RETENTION_DAYS => [14, 1, 365],
        self::XML_PATH_RAW_VISIT_RETENTION_DAYS => [30, 1, 730],
        self::XML_PATH_LANDING_RETENTION_DAYS => [30, 1, 365],
        self::XML_PATH_DAILY_RETENTION_MONTHS => [13, 1, 60],
        self::XML_PATH_LOG_IMPORT_MAX_LINES => [200000, 1000, 5000000],
        self::XML_PATH_RECOMMENDATIONS_MIN_VOLUME => [20, 1, 1000000],
        self::XML_PATH_RECOMMENDATIONS_MAX_OPEN => [50, 1, 500],
        self::XML_PATH_VERIFY_WINDOW_DAYS => [14, 7, 56],
        self::XML_PATH_VERIFY_MIN_EVENTS => [30, 1, 1000000],
        self::XML_PATH_VERIFY_MAX_CONTROLS => [50, 3, 500],
        self::XML_PATH_EMAIL_WEEKDAY => [1, 1, 7],
        self::XML_PATH_EMAIL_HOUR => [7, 0, 23],
        self::XML_PATH_LEARNING_BASELINE_WEEKS => [8, 4, 10],
        self::XML_PATH_LEARNING_MIN_WEEKS => [3, 1, 12],
        self::XML_PATH_ALERTS_EMAIL_THROTTLE_HOURS => [24, 1, 168],
        self::XML_PATH_HIDDEN_MIN_CONFIRMED => [30, 5, 100000],
        self::XML_PATH_HIDDEN_PROBABLE_THRESHOLD => [80, 50, 99],
        self::XML_PATH_READINESS_MIN_PRODUCTS => [200, 20, 1000000],
        self::XML_PATH_READINESS_MIN_VISIBLE => [30, 5, 1000000],
        self::XML_PATH_AUTO_ACTIONS_DAILY_LIMIT => [100, 1, 10000],
        self::XML_PATH_IP_VERIFICATION_STALE_DAYS => [7, 1, 90],
        self::XML_PATH_WEBMCP_MAX_RESULTS => [10, 1, 25],
    ];

    /**
     * Decimal settings: path => [default, min, max]
     */
    private const FLOAT_LIMITS = [
        self::XML_PATH_ALERTS_SENSITIVITY => [1.0, 0.5, 2.0],
        self::XML_PATH_READINESS_MAX_WEEKLY_CHANGE => [0.05, 0.01, 0.5],
    ];

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Master switch for a store view (null = current store)
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Whether AI crawler hits are recorded
     *
     * @return bool
     */
    public function trackCrawlers(): bool
    {
        return $this->flag(self::XML_PATH_TRACK_CRAWLERS);
    }

    /**
     * Whether AI assistant visits are recorded (storefront collector)
     *
     * @return bool
     */
    public function trackVisits(): bool
    {
        return $this->flag(self::XML_PATH_TRACK_VISITS);
    }

    /**
     * Attribution window in days (1-365, default 30)
     *
     * @return int
     */
    public function attributionWindowDays(): int
    {
        return $this->intValue(self::XML_PATH_ATTRIBUTION_WINDOW_DAYS);
    }

    /**
     * Attribution model: first | last (default first)
     *
     * @return string
     */
    public function attributionModel(): string
    {
        $value = strtolower(trim((string)$this->scopeConfig->getValue(self::XML_PATH_ATTRIBUTION_MODEL)));
        return $value === AttributionModel::LAST ? AttributionModel::LAST : AttributionModel::FIRST;
    }

    /**
     * Whether unknown bots and sources are collected as discovery candidates
     *
     * @return bool
     */
    public function discoveryEnabled(): bool
    {
        return $this->flag(self::XML_PATH_DISCOVERY_ENABLED);
    }

    /**
     * Custom AI bots from "Name | ua-token | category[ | company]" lines
     *
     * Invalid lines are skipped; unknown categories become "other"; a missing company
     * defaults to the name. The first line wins when a token is listed twice.
     *
     * @return array<int, array{name: string, token: string, category: string, company: string}>
     */
    public function customBotPatterns(): array
    {
        $result = [];
        $seen = [];
        foreach ($this->lines(self::XML_PATH_CUSTOM_BOT_PATTERNS) as $parts) {
            $name = $this->cut($parts[0], 128);
            $token = $this->cut($parts[1] ?? '', 512);
            if ($name === '' || strlen($token) < self::MIN_BOT_TOKEN_LENGTH) {
                continue;
            }
            $key = strtolower($token);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $category = strtolower($parts[2] ?? '');
            $company = $this->cut($parts[3] ?? '', 64);
            $result[] = [
                'name' => $name,
                'token' => $token,
                'category' => Category::isValid($category) ? $category : Category::OTHER,
                'company' => $company !== '' ? $company : $this->cut($name, 64),
            ];
        }
        return $result;
    }

    /**
     * Daily cap of raw hit rows (1000-10000000, default 200000)
     *
     * @return int
     */
    public function rawDailyCap(): int
    {
        return $this->intValue(self::XML_PATH_RAW_DAILY_CAP);
    }

    /**
     * Custom AI referrer hosts from "host | Source Name" lines: host => name
     *
     * Hosts are lower-cased; a pasted scheme, port or path is removed. A missing name defaults to the host.
     *
     * @return array<string, string>
     */
    public function customSourceHosts(): array
    {
        $result = [];
        foreach ($this->lines(self::XML_PATH_CUSTOM_HOSTS) as $parts) {
            $host = $this->normalizeHost($parts[0]);
            if ($host === null || isset($result[$host])) {
                continue;
            }
            $name = $this->cut($parts[1] ?? '', 128);
            $result[$host] = $name !== '' ? $name : $host;
        }
        return $result;
    }

    /**
     * Custom AI utm_source values from "utm_value | Source Name" lines: utm => name
     *
     * Values are lower-cased and must match [a-z0-9._-]{1,64}. A missing name defaults to the value.
     *
     * @return array<string, string>
     */
    public function customUtm(): array
    {
        $result = [];
        foreach ($this->lines(self::XML_PATH_CUSTOM_UTM) as $parts) {
            $utm = strtolower($parts[0]);
            if (!preg_match('/^[a-z0-9._-]{1,64}$/', $utm) || isset($result[$utm])) {
                continue;
            }
            $name = $this->cut($parts[1] ?? '', 128);
            $result[$utm] = $name !== '' ? $name : $utm;
        }
        return $result;
    }

    /**
     * Collector rate limit per IP and minute (1-600, default 20)
     *
     * @return int
     */
    public function rateLimitPerMinute(): int
    {
        return $this->intValue(self::XML_PATH_RATE_LIMIT_PER_MINUTE);
    }

    /**
     * Direct landing sample rate in percent (0-100, default 25)
     *
     * @return int
     */
    public function landingSampleRate(): int
    {
        return $this->intValue(self::XML_PATH_LANDING_SAMPLE_RATE);
    }

    /**
     * Whether Magento cookie restriction mode is honoured for the attribution cookie
     *
     * @return bool
     */
    public function respectCookieConsent(): bool
    {
        return $this->flag(self::XML_PATH_RESPECT_COOKIE_CONSENT);
    }

    /**
     * Days to keep raw hit rows (1-365, default 14)
     *
     * @return int
     */
    public function hitRetentionDays(): int
    {
        return $this->intValue(self::XML_PATH_HIT_RETENTION_DAYS);
    }

    /**
     * Days to keep raw visit rows (1-730, default 30)
     *
     * @return int
     */
    public function rawVisitRetentionDays(): int
    {
        return $this->intValue(self::XML_PATH_RAW_VISIT_RETENTION_DAYS);
    }

    /**
     * Days to keep direct landing rows (1-365, default 30)
     *
     * @return int
     */
    public function landingRetentionDays(): int
    {
        return $this->intValue(self::XML_PATH_LANDING_RETENTION_DAYS);
    }

    /**
     * Months to keep the daily summary tables (1-60, default 13)
     *
     * @return int
     */
    public function dailyRetentionMonths(): int
    {
        return $this->intValue(self::XML_PATH_DAILY_RETENTION_MONTHS);
    }

    /**
     * Whether the access log import is enabled
     *
     * @return bool
     */
    public function logImportEnabled(): bool
    {
        return $this->flag(self::XML_PATH_LOG_IMPORT_ENABLED);
    }

    /**
     * Log files from "/abs/path/access.log | store_code" lines
     *
     * Paths must be absolute (max 1024 characters). The store code is lower-cased and
     * defaults to "default". The first line wins when a path is listed twice.
     *
     * @return array<int, array{path: string, store_code: string}>
     */
    public function logImportFiles(): array
    {
        $result = [];
        $seen = [];
        foreach ($this->lines(self::XML_PATH_LOG_IMPORT_FILES) as $parts) {
            $path = $parts[0];
            if (!str_starts_with($path, '/') || strlen($path) > 1024 || str_contains($path, "\0")) {
                continue;
            }
            $storeCode = strtolower($parts[1] ?? '');
            if ($storeCode === '') {
                $storeCode = 'default';
            }
            if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', $storeCode) || isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;
            $result[] = ['path' => $path, 'store_code' => $storeCode];
        }
        return $result;
    }

    /**
     * Max log lines per import run (1000-5000000, default 200000)
     *
     * @return int
     */
    public function logImportMaxLines(): int
    {
        return $this->intValue(self::XML_PATH_LOG_IMPORT_MAX_LINES);
    }

    /**
     * Where crawler hits of a store view come from: "log" or "magento"
     *
     * "log" when the access log import is enabled and the store's code is mapped to a log file;
     * TrackRequest then skips the store so no hit is counted twice.
     *
     * @param int $storeId
     * @return string
     */
    public function crawlerSource(int $storeId): string
    {
        if (!$this->logImportEnabled()) {
            return self::CRAWLER_SOURCE_MAGENTO;
        }
        $codes = array_column($this->logImportFiles(), 'store_code');
        if ($codes === []) {
            return self::CRAWLER_SOURCE_MAGENTO;
        }
        try {
            $code = strtolower((string)$this->storeManager->getStore($storeId)->getCode());
        } catch (\Throwable $e) {
            return self::CRAWLER_SOURCE_MAGENTO;
        }
        return in_array($code, $codes, true) ? self::CRAWLER_SOURCE_LOG : self::CRAWLER_SOURCE_MAGENTO;
    }

    /**
     * Whether the daily recommendation engine runs
     *
     * @return bool
     */
    public function recommendationsEnabled(): bool
    {
        return $this->flag(self::XML_PATH_RECOMMENDATIONS_ENABLED);
    }

    /**
     * Minimum number of events behind a finding; smaller findings are ignored (1-1000000, default 20)
     *
     * @return int
     */
    public function recommendationsMinVolume(): int
    {
        return $this->intValue(self::XML_PATH_RECOMMENDATIONS_MIN_VOLUME);
    }

    /**
     * Max open recommendations kept per store view (1-500, default 50)
     *
     * @return int
     */
    public function recommendationsMaxOpen(): int
    {
        return $this->intValue(self::XML_PATH_RECOMMENDATIONS_MAX_OPEN);
    }

    /**
     * Verification window in days before and after a fix (7-56, default 14)
     *
     * @return int
     */
    public function verifyWindowDays(): int
    {
        return $this->intValue(self::XML_PATH_VERIFY_WINDOW_DAYS);
    }

    /**
     * Minimum events needed for a verdict; fewer give "insufficient" (1-1000000, default 30)
     *
     * @return int
     */
    public function verifyMinEvents(): int
    {
        return $this->intValue(self::XML_PATH_VERIFY_MIN_EVENTS);
    }

    /**
     * Max control subjects matched per verified action (3-500, default 50)
     *
     * @return int
     */
    public function verifyMaxControls(): int
    {
        return $this->intValue(self::XML_PATH_VERIFY_MAX_CONTROLS);
    }

    /**
     * Whether the weekly summary email is sent
     *
     * @return bool
     */
    public function emailEnabled(): bool
    {
        return $this->flag(self::XML_PATH_EMAIL_ENABLED);
    }

    /**
     * Valid weekly summary recipients (comma, semicolon or newline separated; invalid addresses skipped)
     *
     * Duplicates (case-insensitive) are removed and at most EMAIL_MAX_RECIPIENTS are returned.
     *
     * @return string[]
     */
    public function emailRecipients(): array
    {
        $raw = $this->scopeConfig->getValue(self::XML_PATH_EMAIL_RECIPIENTS);
        $valid = self::splitEmailList(is_string($raw) ? $raw : '')['valid'];
        return array_slice($valid, 0, self::EMAIL_MAX_RECIPIENTS);
    }

    /**
     * Store email identity used as sender: general | sales | support | custom1 | custom2 (default general)
     *
     * @return string
     */
    public function emailSender(): string
    {
        $value = strtolower(trim((string)$this->scopeConfig->getValue(self::XML_PATH_EMAIL_SENDER)));
        return in_array($value, self::EMAIL_IDENTITIES, true) ? $value : self::EMAIL_DEFAULT_IDENTITY;
    }

    /**
     * ISO weekday the summary is sent on: 1 = Monday ... 7 = Sunday (default 1)
     *
     * @return int
     */
    public function emailWeekday(): int
    {
        return $this->intValue(self::XML_PATH_EMAIL_WEEKDAY);
    }

    /**
     * Hour of the day (UTC, 0-23) the summary is sent at (default 7)
     *
     * @return int
     */
    public function emailHour(): int
    {
        return $this->intValue(self::XML_PATH_EMAIL_HOUR);
    }

    /**
     * Whether the models learn from this store's data (nightly cron panth_aiv_learn)
     *
     * @return bool
     */
    public function learningEnabled(): bool
    {
        return $this->flag(self::XML_PATH_LEARNING_ENABLED);
    }

    /**
     * Weeks of hourly data a normal level is computed from (4-10, default 8; hourly rows are kept 70 days)
     *
     * @return int
     */
    public function learningBaselineWeeks(): int
    {
        return $this->intValue(self::XML_PATH_LEARNING_BASELINE_WEEKS);
    }

    /**
     * Weeks of hourly data needed before normal levels are used (1-12, default 3, never above baseline weeks)
     *
     * @return int
     */
    public function learningMinWeeks(): int
    {
        return min($this->intValue(self::XML_PATH_LEARNING_MIN_WEEKS), $this->learningBaselineWeeks());
    }

    /**
     * Whether hourly anomaly detection opens alerts
     *
     * @return bool
     */
    public function alertsEnabled(): bool
    {
        return $this->flag(self::XML_PATH_ALERTS_ENABLED);
    }

    /**
     * Global alert sensitivity multiplier (0.5-2.0, default 1.0)
     *
     * @return float
     */
    public function alertsSensitivity(): float
    {
        return $this->floatValue(self::XML_PATH_ALERTS_SENSITIVITY);
    }

    /**
     * Whether a new alert is emailed at once to the weekly summary recipients
     *
     * @return bool
     */
    public function alertsEmailImmediately(): bool
    {
        return $this->flag(self::XML_PATH_ALERTS_EMAIL_IMMEDIATELY);
    }

    /**
     * Minimum hours between two emails for the same series and alert type (1-168, default 24)
     *
     * @return int
     */
    public function alertsEmailThrottleHours(): int
    {
        return $this->intValue(self::XML_PATH_ALERTS_EMAIL_THROTTLE_HOURS);
    }

    /**
     * Whether hidden (referrer-less) AI visits are estimated
     *
     * @return bool
     */
    public function hiddenEnabled(): bool
    {
        return $this->flag(self::XML_PATH_HIDDEN_ENABLED);
    }

    /**
     * Matched confirmed visits needed before the hidden traffic estimate is made (5-100000, default 30)
     *
     * @return int
     */
    public function hiddenMinConfirmed(): int
    {
        return $this->intValue(self::XML_PATH_HIDDEN_MIN_CONFIRMED);
    }

    /**
     * Probability in percent from which an order is tagged probable AI (50-99, default 80)
     *
     * @return int
     */
    public function hiddenProbableThreshold(): int
    {
        return $this->intValue(self::XML_PATH_HIDDEN_PROBABLE_THRESHOLD);
    }

    /**
     * Whether products get an AI readiness score
     *
     * @return bool
     */
    public function readinessEnabled(): bool
    {
        return $this->flag(self::XML_PATH_READINESS_ENABLED);
    }

    /**
     * Enabled, visible products needed to learn readiness weights (20-1000000, default 200)
     *
     * @return int
     */
    public function readinessMinProducts(): int
    {
        return $this->intValue(self::XML_PATH_READINESS_MIN_PRODUCTS);
    }

    /**
     * Products fetched by AI search / live bots in 90 days needed to learn weights (5-1000000, default 30)
     *
     * @return int
     */
    public function readinessMinVisible(): int
    {
        return $this->intValue(self::XML_PATH_READINESS_MIN_VISIBLE);
    }

    /**
     * Max change of one readiness weight per weekly run (0.01-0.5, default 0.05)
     *
     * @return float
     */
    public function readinessMaxWeeklyChange(): float
    {
        return $this->floatValue(self::XML_PATH_READINESS_MAX_WEEKLY_CHANGE);
    }

    /**
     * Whether verified outcomes of earlier fixes re-weight the recommendation ranking
     *
     * @return bool
     */
    public function rankingLearnFromVerdicts(): bool
    {
        return $this->flag(self::XML_PATH_RANKING_LEARN_FROM_VERDICTS);
    }

    /**
     * Global kill switch of auto-actions (default off)
     *
     * @return bool
     */
    public function autoActionsEnabled(): bool
    {
        return $this->flag(self::XML_PATH_AUTO_ACTIONS_ENABLED);
    }

    /**
     * Rule codes selected for auto-actions (multiselect, comma separated; invalid codes skipped)
     *
     * @return string[]
     */
    public function autoActionsRules(): array
    {
        $raw = $this->scopeConfig->getValue(self::XML_PATH_AUTO_ACTIONS_RULES);
        if (is_array($raw)) {
            $raw = implode(',', array_filter($raw, 'is_string'));
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $result = [];
        foreach (explode(',', $raw) as $code) {
            $code = strtolower(trim($code));
            if (preg_match('/^[a-z0-9_]{1,32}$/', $code) && !in_array($code, $result, true)) {
                $result[] = $code;
            }
        }
        return $result;
    }

    /**
     * Max items (for example product URLs) auto-actions may touch per UTC day (1-10000, default 100)
     *
     * @return int
     */
    public function autoActionsDailyLimit(): int
    {
        return $this->intValue(self::XML_PATH_AUTO_ACTIONS_DAILY_LIMIT);
    }

    /**
     * Whether bot IP addresses are checked against published lists (the only outbound request; default off)
     *
     * @return bool
     */
    public function ipVerificationEnabled(): bool
    {
        return $this->flag(self::XML_PATH_IP_VERIFICATION_ENABLED);
    }

    /**
     * Published IP lists from "bot_code | https://url" lines
     *
     * Bot codes are lower-cased and must match [a-z0-9_]{1,64}; only absolute https URLs with a host
     * (max 255 characters) are kept. Duplicate code + URL pairs are skipped; at most IP_MAX_SOURCES lines.
     *
     * @return array<int, array{bot_code: string, url: string}>
     */
    public function ipVerificationSources(): array
    {
        return $this->ipSourceLines()['valid'];
    }

    /**
     * Source lines that were not used: bot_code ('' when the code itself is invalid), url, reason
     *
     * The IP list updater keeps the stored ranges of such a bot instead of purging them, and health and the
     * CLI name the line, so a typo (http:// instead of https://) never silently disables a bot's check.
     *
     * @return array<int, array{bot_code: string, url: string, reason: string}>
     */
    public function ipVerificationInvalidSources(): array
    {
        return $this->ipSourceLines()['invalid'];
    }

    /**
     * Valid and invalid "bot_code | https://url" lines of ip_verification/sources
     *
     * @return array{valid: array<int, array{bot_code: string, url: string}>, invalid: array<int, array>}
     */
    private function ipSourceLines(): array
    {
        $valid = [];
        $invalid = [];
        $seen = [];
        foreach ($this->lines(self::XML_PATH_IP_VERIFICATION_SOURCES) as $parts) {
            $code = strtolower($parts[0]);
            $url = $parts[1] ?? '';
            if (!preg_match('/^[a-z0-9_]{1,64}$/', $code)) {
                $invalid[] = [
                    'bot_code' => '',
                    'url' => mb_substr($url, 0, 255),
                    'reason' => 'the bot code must be 1-64 characters a-z, 0-9 or _',
                ];
                continue;
            }
            if (!self::isHttpsUrl($url)) {
                $invalid[] = [
                    'bot_code' => $code,
                    'url' => mb_substr($url, 0, 255),
                    'reason' => 'only absolute https:// URLs (max 255 characters) are fetched',
                ];
                continue;
            }
            $key = $code . '|' . $url;
            if (isset($seen[$key]) || count($valid) >= self::IP_MAX_SOURCES) {
                continue;
            }
            $seen[$key] = true;
            $valid[] = ['bot_code' => $code, 'url' => $url];
        }
        return ['valid' => $valid, 'invalid' => $invalid];
    }

    /**
     * Days after which a published IP list counts as stale (1-90, default 7)
     *
     * @return int
     */
    public function ipVerificationStaleDays(): int
    {
        return $this->intValue(self::XML_PATH_IP_VERIFICATION_STALE_DAYS);
    }

    /**
     * Whether shop tools are registered for browser AI agents through WebMCP (experimental, default off)
     *
     * @return bool
     */
    public function webmcpEnabled(): bool
    {
        return $this->flag(self::XML_PATH_WEBMCP_ENABLED);
    }

    /**
     * Tools offered to agents (multiselect, comma separated), in WebmcpTools::TOOLS order
     *
     * Unknown codes are skipped; an empty selection means no tool. Says nothing about webmcp/enabled.
     *
     * @return string[]
     */
    public function webmcpTools(): array
    {
        $raw = $this->scopeConfig->getValue(self::XML_PATH_WEBMCP_TOOLS);
        if (is_array($raw)) {
            $raw = implode(',', array_filter($raw, 'is_string'));
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $selected = array_map(static fn (string $code): string => strtolower(trim($code)), explode(',', $raw));
        return array_values(array_intersect(WebmcpTools::TOOLS, $selected));
    }

    /**
     * Whether one tool is offered (webmcp/enabled on and the tool selected)
     *
     * @param string $tool
     * @return bool
     */
    public function webmcpToolEnabled(string $tool): bool
    {
        return $this->webmcpEnabled() && in_array($tool, $this->webmcpTools(), true);
    }

    /**
     * Most products one search tool call returns (1-25, default 10)
     *
     * @return int
     */
    public function webmcpMaxResults(): int
    {
        return $this->intValue(self::XML_PATH_WEBMCP_MAX_RESULTS);
    }

    /**
     * Chrome origin trial token of a store view (null = current store), '' when empty or not token-shaped
     *
     * The token is public (printed in the page head), so it is a plain text field. Only base64
     * characters are accepted, so the value can never break out of the meta attribute.
     *
     * @param int|null $storeId
     * @return string
     */
    public function webmcpOriginTrialToken(?int $storeId = null): string
    {
        $raw = $this->scopeConfig->getValue(
            self::XML_PATH_WEBMCP_ORIGIN_TRIAL_TOKEN,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        $token = is_string($raw) ? trim($raw) : '';
        if ($token === '' || strlen($token) > self::WEBMCP_TOKEN_MAX_LENGTH
            || !preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $token)
        ) {
            return '';
        }
        return $token;
    }

    /**
     * Whether tool calls, agent sessions and agent orders are counted (default on)
     *
     * @return bool
     */
    public function webmcpTrackCalls(): bool
    {
        return $this->flag(self::XML_PATH_WEBMCP_TRACK_CALLS);
    }

    /**
     * Whether a string is an absolute https URL with a host and no whitespace (max 255 characters)
     *
     * @param string $url
     * @return bool
     */
    public static function isHttpsUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > 255 || preg_match('/\s/', $url)) {
            return false;
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($scheme) && strtolower($scheme) === 'https' && is_string($host) && $host !== ''
            && parse_url($url, PHP_URL_USER) === null;
    }

    /**
     * Split an address list on commas, semicolons, whitespace and new lines into valid and invalid addresses
     *
     * Valid addresses are de-duplicated case-insensitively (first spelling kept), order is kept.
     *
     * @param string $raw
     * @return array{valid: string[], invalid: string[]}
     */
    public static function splitEmailList(string $raw): array
    {
        $valid = [];
        $invalid = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $address) {
            $address = trim($address);
            if ($address === '') {
                continue;
            }
            if (strlen($address) > 254 || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                $invalid[] = $address;
                continue;
            }
            $key = strtolower($address);
            if (!isset($valid[$key])) {
                $valid[$key] = $address;
            }
        }
        return ['valid' => array_values($valid), 'invalid' => $invalid];
    }

    /**
     * Store code that prefixes this store's URLs ("Add Store Code to Urls"), or '' when URLs have none
     *
     * Uses the store's own isUseStoreInUrl() when available (it also honours single-store mode and
     * stores that disable the code in URLs), otherwise the web/url/use_store flag.
     *
     * @param int $storeId
     * @return string
     */
    public function urlStoreCode(int $storeId): string
    {
        try {
            $store = $this->storeManager->getStore($storeId);
            $inUrl = method_exists($store, 'isUseStoreInUrl')
                ? (bool)$store->isUseStoreInUrl()
                : $this->scopeConfig->isSetFlag(self::XML_PATH_STORE_CODE_IN_URL);
            return $inUrl ? strtolower(trim((string)$store->getCode())) : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Read a global yes/no flag
     *
     * @param string $path
     * @return bool
     */
    private function flag(string $path): bool
    {
        return $this->scopeConfig->isSetFlag($path);
    }

    /**
     * Read a global integer setting, falling back to its default and clamping it to its range
     *
     * @param string $path
     * @return int
     */
    private function intValue(string $path): int
    {
        [$default, $min, $max] = self::INT_LIMITS[$path];
        $raw = $this->scopeConfig->getValue($path);
        if (is_int($raw)) {
            $value = $raw;
        } elseif (is_string($raw) && preg_match('/^\s*[+-]?\d{1,18}\s*$/', $raw)) {
            $value = (int)trim($raw);
        } else {
            return $default;
        }
        return max($min, min($max, $value));
    }

    /**
     * Read a global decimal setting, falling back to its default and clamping it to its range
     *
     * Accepts a dot or a comma as decimal separator.
     *
     * @param string $path
     * @return float
     */
    private function floatValue(string $path): float
    {
        [$default, $min, $max] = self::FLOAT_LIMITS[$path];
        $raw = $this->scopeConfig->getValue($path);
        if (is_int($raw) || is_float($raw)) {
            $value = (float)$raw;
        } elseif (is_string($raw) && preg_match('/^\s*[+-]?\d{1,9}([.,]\d{1,9})?\s*$/', $raw)) {
            $value = (float)str_replace(',', '.', trim($raw));
        } else {
            return $default;
        }
        if (!is_finite($value)) {
            return $default;
        }
        return max($min, min($max, $value));
    }

    /**
     * Split a textarea setting into trimmed, pipe-separated parts per non-empty line
     *
     * Lines starting with "#" are comments.
     *
     * @param string $path
     * @return array<int, array<int, string>>
     */
    private function lines(string $path): array
    {
        $raw = $this->scopeConfig->getValue($path);
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $result = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $result[] = array_map('trim', explode('|', $line));
        }
        return $result;
    }

    /**
     * Normalise a host name; null when it is not a valid host
     *
     * @param string $value
     * @return string|null
     */
    private function normalizeHost(string $value): ?string
    {
        $host = strtolower(trim($value));
        $host = (string)preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $host);
        $host = (string)preg_replace('#[/?\#].*$#', '', $host);
        $host = (string)preg_replace('#:\d*$#', '', $host);
        $host = trim($host, '.');
        if ($host === '' || strlen($host) > 255 || str_contains($host, '..')
            || !preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host)
        ) {
            return null;
        }
        return $host;
    }

    /**
     * Trim and cut a string to a maximum number of characters
     *
     * @param string $value
     * @param int $length
     * @return string
     */
    private function cut(string $value, int $length): string
    {
        return trim(mb_substr(trim($value), 0, $length));
    }
}
