<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Readiness;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\ScopeInterface;
use Panth\AiVisibility\Api\ProductFeatureExtractorInterface;
use Panth\AiVisibility\Service\Recommendation\Rule\Support\ProductContentLookup;

/**
 * Raw AI readiness features of enabled, visible products in a store view.
 *
 *   desc_words         log1p(words of the description, store value over default)
 *   sd_complete        share of 4 structured-data facts present: positive price, known availability, brand,
 *                      product identifier. With Panth_StructuredData the brand / GTIN / MPN attribute codes,
 *                      the Brand switch and its default-brand fallbacks come from its configuration;
 *                      without it: manufacturer / brand and gtin / ean / upc / mpn when those attributes exist
 *   in_llms            1 when llms.txt (Panth_LlmsTxt) lists the product: priority URL, pinned URL (scored at
 *                      least the minimum score, "/path/*" prefixes allowed) or the featured Yes/No attribute;
 *                      0 when llms.txt is switched off for the store view. Skipped without Panth_LlmsTxt
 *   image_alt          share of enabled gallery images with a label (0 without images)
 *   reviews            log1p(approved reviews shown in the store view)
 *   in_stock           1 when salable (same stock source as the recommendation rules)
 *   bot_ms             log1p(mean bot response time in ms over 90 days, product pages of path_daily); left out
 *                      of a product's row when no timed bot hit exists (the model imputes the median)
 *   url_depth          segments of the product URL path (catalog/product/view/id/N = 5 without a rewrite)
 *   noindex            1 when the robots meta (meta_robots attribute, else the default robots setting) says
 *                      NOINDEX. Skipped without Panth_AdvancedSEO / Panth_RobotsSeo or the attribute
 *   days_since_update  log1p(days since updated_at)
 * Every value depends only on the product and the store view, so results do not depend on how a caller
 * chunks its ID list. Catalogue facts are real data; bot timings read real rows only. In simulated mode
 * only, products of the simulator's structured-data overlay (SimulatedOverlay) report sd_complete = 1.0.
 */
class FeatureExtractor implements ProductFeatureExtractorInterface
{
    public const MODULE_STRUCTURED_DATA = 'Panth_StructuredData';
    public const MODULE_LLMS_TXT = 'Panth_LlmsTxt';
    public const MODULES_ROBOTS = ['Panth_AdvancedSEO', 'Panth_RobotsSeo'];

    public const ROBOTS_ATTRIBUTE = 'meta_robots';
    public const BOT_MS_DAYS = 90;
    public const NO_REWRITE_DEPTH = 5;

    public const FALLBACK_BRAND_ATTRIBUTES = ['manufacturer', 'brand'];
    public const FALLBACK_ID_ATTRIBUTES = ['gtin', 'ean', 'upc', 'mpn'];

    private const SD_PREFIX = 'panth_structured_data/structured_data/';
    private const LLMS_ENABLED = 'panth_llms_txt/llms_txt/enabled';
    private const LLMS_PRIORITY_URLS = 'panth_llms_txt/llms_txt/priority_urls';
    private const LLMS_FEATURED_ATTRIBUTE = 'panth_llms_txt/llms_txt/featured_attribute';
    private const LLMS_PINNED_URLS = 'panth_llms_txt/weighting/pinned_urls';
    private const LLMS_MIN_SCORE = 'panth_llms_txt/weighting/min_score';
    private const ROBOTS_DEFAULT = 'panth_seo/robots/default_robots';

    /**
     * @var string[]|null
     */
    private ?array $codes = null;

    /**
     * @var array<int, array>
     */
    private array $contexts = [];

    /**
     * @param CatalogScope $catalog
     * @param ProductContentLookup $content
     * @param ScopeConfigInterface $scopeConfig
     * @param ModuleManager $moduleManager
     * @param DateTime $dateTime
     * @param SimulatedOverlay $simulatedOverlay
     */
    public function __construct(
        private readonly CatalogScope $catalog,
        private readonly ProductContentLookup $content,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ModuleManager $moduleManager,
        private readonly DateTime $dateTime,
        private readonly SimulatedOverlay $simulatedOverlay
    ) {
    }

    /**
     * @inheritdoc
     */
    public function featureCodes(): array
    {
        if ($this->codes === null) {
            $robots = false;
            foreach (self::MODULES_ROBOTS as $module) {
                $robots = $robots || $this->moduleManager->isEnabled($module);
            }
            $skip = [];
            if (!$this->moduleManager->isEnabled(self::MODULE_LLMS_TXT)) {
                $skip[] = self::FEATURE_IN_LLMS;
            }
            if (!$robots || !$this->catalog->hasAttribute(self::ROBOTS_ATTRIBUTE)) {
                $skip[] = self::FEATURE_NOINDEX;
            }
            $this->codes = array_values(array_diff(self::FEATURES, $skip));
        }
        return $this->codes;
    }

    /**
     * @inheritdoc
     */
    public function features(int $storeId, array $productIds, bool $simulated = false): array
    {
        $ids = [];
        foreach ($productIds as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }
        $codes = array_flip($this->featureCodes());
        $context = $this->context($storeId);
        $now = (int)$this->dateTime->gmtTimestamp();
        $since = gmdate('Y-m-d', $now - self::BOT_MS_DAYS * 86400);
        $result = [];
        foreach (array_chunk(array_values($ids), CatalogScope::CHUNK) as $chunk) {
            $updated = $this->catalog->filterEligible($storeId, $chunk);
            if ($updated === []) {
                continue;
            }
            $eligible = array_keys($updated);
            $words = $this->content->descriptionWords($eligible, $storeId);
            $images = $this->content->imageLabels($eligible, $storeId);
            $inStock = $this->catalog->inStock($storeId, $eligible);
            $known = $this->catalog->stockKnown($storeId, $eligible);
            $priced = $this->catalog->priced($storeId, $eligible);
            $brands = $this->presence($context['brand_attributes'], $storeId, $eligible);
            $identifiers = $this->presence($context['id_attributes'], $storeId, $eligible);
            $reviews = $this->catalog->reviewCounts($storeId, $eligible);
            $paths = $this->catalog->productPaths($storeId, $eligible);
            $botMs = $this->catalog->botMs($storeId, $eligible, $since);
            $featured = isset($codes[self::FEATURE_IN_LLMS]) && $context['featured_attribute'] !== ''
                ? $this->catalog->attributeValues($context['featured_attribute'], $storeId, $eligible)
                : [];
            $robots = isset($codes[self::FEATURE_NOINDEX])
                ? $this->catalog->attributeValues(self::ROBOTS_ATTRIBUTE, $storeId, $eligible)
                : [];
            foreach ($updated as $id => $updatedAt) {
                $path = $paths[$id] ?? null;
                $imageCount = (int)($images[$id]['images'] ?? 0);
                $values = [
                    self::FEATURE_DESC_WORDS => log1p((float)($words[$id] ?? 0)),
                    self::FEATURE_SD_COMPLETE => (
                        (isset($priced[$id]) ? 1 : 0)
                        + (isset($known[$id]) ? 1 : 0)
                        + ($context['brand_always'] || isset($brands[$id]) ? 1 : 0)
                        + (isset($identifiers[$id]) ? 1 : 0)
                    ) / 4,
                    self::FEATURE_IN_LLMS => $context['llms_enabled']
                        && (($featured[$id] ?? '') === '1' || ($path !== null && self::listed($path, $context)))
                        ? 1.0 : 0.0,
                    self::FEATURE_IMAGE_ALT => $imageCount > 0
                        ? ($imageCount - (int)($images[$id]['missing'] ?? 0)) / $imageCount
                        : 0.0,
                    self::FEATURE_REVIEWS => log1p((float)($reviews[$id] ?? 0)),
                    self::FEATURE_IN_STOCK => isset($inStock[$id]) ? 1.0 : 0.0,
                    self::FEATURE_BOT_MS => isset($botMs[$id]) ? log1p($botMs[$id]) : null,
                    self::FEATURE_URL_DEPTH => (float)($path !== null ? self::depth($path) : self::NO_REWRITE_DEPTH),
                    self::FEATURE_NOINDEX => stripos($robots[$id] ?? $context['robots_default'], 'noindex') !== false
                        ? 1.0 : 0.0,
                    self::FEATURE_DAYS_SINCE_UPDATE => log1p(self::daysSince($updatedAt, $now)),
                ];
                $row = [];
                foreach (self::FEATURES as $code) {
                    if (isset($codes[$code]) && $values[$code] !== null) {
                        $row[$code] = (float)$values[$code];
                    }
                }
                $result[$id] = $row;
            }
        }
        return $simulated ? $this->applyOverlay($storeId, $result) : $result;
    }

    /**
     * Simulated mode only: sd_complete = 1.0 for the products of the simulator's overlay
     *
     * @param int $storeId
     * @param array<int, array<string, float>> $rows
     * @return array<int, array<string, float>>
     */
    private function applyOverlay(int $storeId, array $rows): array
    {
        $overlay = $this->simulatedOverlay->products($storeId);
        if ($overlay === []) {
            return $rows;
        }
        foreach ($rows as $id => $row) {
            if (isset($overlay[$id], $row[self::FEATURE_SD_COMPLETE])) {
                $rows[$id][self::FEATURE_SD_COMPLETE] = 1.0;
            }
        }
        return $rows;
    }

    /**
     * Whether a product URL path is listed in the llms.txt priority or pinned URLs
     *
     * @param string $requestPath url_rewrite request_path (no leading slash)
     * @param array $context
     * @return bool
     */
    public static function listed(string $requestPath, array $context): bool
    {
        $path = '/' . ltrim($requestPath, '/');
        if (isset($context['llms_exact'][$path])) {
            return true;
        }
        foreach ($context['llms_prefixes'] as $prefix) {
            if (strncmp($path, $prefix, strlen($prefix)) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Exact paths and prefixes of the llms.txt priority URLs ("Label | /path" or "/path") and pinned URLs
     * ("url_or_prefix=score", kept when score >= the minimum score; "/x/*" is a prefix)
     *
     * @param string $priority
     * @param string $pinned
     * @param float $minScore
     * @return array{exact: array<string, true>, prefixes: string[]}
     */
    public static function parseLlmsUrls(string $priority, string $pinned, float $minScore): array
    {
        $exact = [];
        $prefixes = [];
        foreach (preg_split('/\R/', $priority) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $pos = strrpos($line, '|');
            $path = self::normalisePath($pos === false ? $line : substr($line, $pos + 1));
            if ($path !== null) {
                $exact[$path] = true;
            }
        }
        foreach (preg_split('/\R/', $pinned) ?: [] as $line) {
            $line = trim($line);
            $pos = strrpos($line, '=');
            if ($line === '' || $line[0] === '#' || $pos === false) {
                continue;
            }
            $score = trim(substr($line, $pos + 1));
            if (!is_numeric($score) || (float)$score < $minScore) {
                continue;
            }
            $target = trim(substr($line, 0, $pos));
            $isPrefix = substr($target, -1) === '*';
            $path = self::normalisePath(rtrim($target, '*'));
            if ($path === null) {
                continue;
            }
            if ($isPrefix) {
                $prefixes[] = $path;
            } else {
                $exact[$path] = true;
            }
        }
        return ['exact' => $exact, 'prefixes' => array_values(array_unique($prefixes))];
    }

    /**
     * Path segments of a URL path
     *
     * @param string $path
     * @return int
     */
    public static function depth(string $path): int
    {
        $path = trim($path, '/');
        return $path === '' ? 1 : substr_count($path, '/') + 1;
    }

    /**
     * Whole days between a UTC datetime and now (0 for future or unreadable values)
     *
     * @param string $datetime
     * @param int $now
     * @return float
     */
    public static function daysSince(string $datetime, int $now): float
    {
        $ts = strtotime($datetime . ' UTC');
        return $ts === false ? 0.0 : (float)max(0, intdiv($now - $ts, 86400));
    }

    /**
     * Products with a non-empty value in at least one of the attributes
     *
     * @param string[] $codes
     * @param int $storeId
     * @param int[] $ids
     * @return array<int, true>
     */
    private function presence(array $codes, int $storeId, array $ids): array
    {
        $result = [];
        foreach ($codes as $code) {
            foreach ($this->catalog->attributeValues($code, $storeId, $ids) as $id => $value) {
                $result[$id] = true;
            }
        }
        return $result;
    }

    /**
     * Configuration-dependent facts of a store view, read once per instance
     *
     * @param int $storeId
     * @return array
     */
    private function context(int $storeId): array
    {
        if (isset($this->contexts[$storeId])) {
            return $this->contexts[$storeId];
        }
        $context = [
            'brand_attributes' => [],
            'brand_always' => false,
            'id_attributes' => [],
            'llms_enabled' => false,
            'llms_exact' => [],
            'llms_prefixes' => [],
            'featured_attribute' => '',
            'robots_default' => (string)$this->value(self::ROBOTS_DEFAULT, $storeId),
        ];
        if ($this->moduleManager->isEnabled(self::MODULE_STRUCTURED_DATA)) {
            if ($this->scopeConfig->isSetFlag(self::SD_PREFIX . 'brand', ScopeInterface::SCOPE_STORE, $storeId)) {
                $context['brand_attributes'] = $this->existing(
                    [$this->value(self::SD_PREFIX . 'brand_attribute', $storeId)]
                );
                $context['brand_always'] = $this->value(self::SD_PREFIX . 'default_brand', $storeId) !== ''
                    || $this->scopeConfig->isSetFlag(
                        self::SD_PREFIX . 'brand_use_store_name_fallback',
                        ScopeInterface::SCOPE_STORE,
                        $storeId
                    );
            }
            $context['id_attributes'] = $this->existing([
                $this->value(self::SD_PREFIX . 'gtin_attribute', $storeId),
                $this->value(self::SD_PREFIX . 'mpn_attribute', $storeId),
            ]);
        } else {
            $context['brand_attributes'] = $this->existing(self::FALLBACK_BRAND_ATTRIBUTES);
            $context['id_attributes'] = $this->existing(self::FALLBACK_ID_ATTRIBUTES);
        }
        if (in_array(self::FEATURE_IN_LLMS, $this->featureCodes(), true)) {
            $context['llms_enabled'] = $this->scopeConfig->isSetFlag(
                self::LLMS_ENABLED,
                ScopeInterface::SCOPE_STORE,
                $storeId
            );
            $minScore = $this->value(self::LLMS_MIN_SCORE, $storeId);
            $urls = self::parseLlmsUrls(
                $this->value(self::LLMS_PRIORITY_URLS, $storeId),
                $this->value(self::LLMS_PINNED_URLS, $storeId),
                is_numeric($minScore) ? (float)$minScore : 0.0
            );
            $context['llms_exact'] = $urls['exact'];
            $context['llms_prefixes'] = $urls['prefixes'];
            $featured = $this->existing([$this->value(self::LLMS_FEATURED_ATTRIBUTE, $storeId)]);
            $context['featured_attribute'] = $featured[0] ?? '';
        }
        return $this->contexts[$storeId] = $context;
    }

    /**
     * The attribute codes of the list that exist (non-static product attributes), duplicates removed
     *
     * @param string[] $codes
     * @return string[]
     */
    private function existing(array $codes): array
    {
        $result = [];
        foreach ($codes as $code) {
            $code = trim((string)$code);
            if ($code !== '' && preg_match('/^[a-z][a-z0-9_]{0,59}$/', $code) && $this->catalog->hasAttribute($code)) {
                $result[$code] = $code;
            }
        }
        return array_values($result);
    }

    /**
     * Trimmed store view config value
     *
     * @param string $path
     * @param int $storeId
     * @return string
     */
    private function value(string $path, int $storeId): string
    {
        $value = $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);
        return is_scalar($value) ? trim((string)$value) : '';
    }

    /**
     * Path part of a URL or path, with a leading slash; null when empty
     *
     * @param string $url
     * @return string|null
     */
    private static function normalisePath(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        $path = preg_match('#^[a-z][a-z0-9+.\-]*://#i', $url) ? parse_url($url, PHP_URL_PATH) : strtok($url, '?#');
        if (!is_string($path) || trim($path) === '') {
            return null;
        }
        return '/' . ltrim(trim($path), '/');
    }
}
