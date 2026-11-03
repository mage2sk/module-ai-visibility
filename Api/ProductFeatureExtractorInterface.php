<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Api;

/**
 * Raw AI readiness features of products (store view scope).
 *
 * A feature whose source module is not installed is skipped (absent from featureCodes() and from the
 * rows), never reported as 0.
 */
interface ProductFeatureExtractorInterface
{
    public const FEATURE_DESC_WORDS = 'desc_words';
    public const FEATURE_SD_COMPLETE = 'sd_complete';
    public const FEATURE_IN_LLMS = 'in_llms';
    public const FEATURE_IMAGE_ALT = 'image_alt';
    public const FEATURE_REVIEWS = 'reviews';
    public const FEATURE_IN_STOCK = 'in_stock';
    public const FEATURE_BOT_MS = 'bot_ms';
    public const FEATURE_URL_DEPTH = 'url_depth';
    public const FEATURE_NOINDEX = 'noindex';
    public const FEATURE_DAYS_SINCE_UPDATE = 'days_since_update';

    public const FEATURES = [
        self::FEATURE_DESC_WORDS,
        self::FEATURE_SD_COMPLETE,
        self::FEATURE_IN_LLMS,
        self::FEATURE_IMAGE_ALT,
        self::FEATURE_REVIEWS,
        self::FEATURE_IN_STOCK,
        self::FEATURE_BOT_MS,
        self::FEATURE_URL_DEPTH,
        self::FEATURE_NOINDEX,
        self::FEATURE_DAYS_SINCE_UPDATE,
    ];

    /**
     * Feature values per product: product_id => feature code => float (transformed as documented per feature)
     *
     * Products that are not enabled and visible in the store view are left out. With $simulated = true
     * (simulator previews and release gates only) simulated-only feature overlays apply; real mode never
     * reads them.
     *
     * @param int $storeId
     * @param int[] $productIds
     * @param bool $simulated
     * @return array<int, array<string, float>>
     */
    public function features(int $storeId, array $productIds, bool $simulated = false): array;

    /**
     * Feature codes available on this installation (subset of FEATURES, in FEATURES order)
     *
     * @return string[]
     */
    public function featureCodes(): array;
}
