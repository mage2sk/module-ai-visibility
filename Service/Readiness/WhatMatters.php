<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Service\Readiness;

use Panth\AiVisibility\Api\ProductFeatureExtractorInterface as F;

/**
 * "What matters on your store": the strong features of an active readiness model in plain words.
 *
 * The size comes from the feature's effect over its whole good scale (ScoreScale::effect() of the
 * unshrunk coefficient): exp(effect) is the ratio of (1 + AI fetches) between a product at the good end
 * and one at the other end, e.g. "Products with complete structured data get about 2x more AI fetches
 * here". Ratios below 1.5 are written as a percentage; effects against the good direction as "fewer".
 */
class WhatMatters
{
    /**
     * Panel rows from the stored model parameters, in the stored ranking
     *
     * @param array $params Active readiness model params ("strong" ranked codes, "features" per code)
     * @return array<int, array{feature: string, beta: float, low: float, high: float, text: string}>
     */
    public function describe(array $params): array
    {
        $rows = [];
        foreach ((array)($params['strong'] ?? []) as $code) {
            $feature = $params['features'][$code] ?? null;
            if (!is_string($code) || !is_array($feature) || !isset(ScoreScale::SCALES[$code])) {
                continue;
            }
            $effect = ScoreScale::effect($code, (float)($feature['beta'] ?? 0.0), (float)($feature['sd'] ?? 0.0));
            $rows[] = [
                'feature' => $code,
                'beta' => round((float)($feature['beta'] ?? 0.0), 4),
                'low' => round((float)($feature['low'] ?? 0.0), 4),
                'high' => round((float)($feature['high'] ?? 0.0), 4),
                'text' => $this->sentence($code, $effect),
            ];
        }
        return $rows;
    }

    /**
     * One plain-language sentence for a feature and its effect
     *
     * @param string $code
     * @param float $effect Change of log1p(fetches) over the feature's good scale
     * @return string
     */
    public function sentence(string $code, float $effect): string
    {
        $subject = $this->subject($code);
        $ratio = exp(max(-20.0, min(20.0, $effect)));
        if ($ratio >= 1.5) {
            return (string)__('%1 get about %2x more AI fetches here.', $subject, self::formatRatio($ratio));
        }
        if ($ratio >= 1.0) {
            return (string)__('%1 get about %2% more AI fetches here.', $subject, (int)round(($ratio - 1.0) * 100));
        }
        return (string)__('%1 get about %2% fewer AI fetches here.', $subject, (int)round((1.0 - $ratio) * 100));
    }

    /**
     * Ratio with one decimal, without a trailing ".0"
     *
     * @param float $ratio
     * @return string
     */
    public static function formatRatio(float $ratio): string
    {
        $text = number_format($ratio, 1, '.', '');
        return substr($text, -2) === '.0' ? substr($text, 0, -2) : $text;
    }

    /**
     * Products at the good end of a feature, in plain words
     *
     * @param string $code
     * @return string
     */
    private function subject(string $code): string
    {
        switch ($code) {
            case F::FEATURE_DESC_WORDS:
                return (string)__('Products with long descriptions (300+ words)');
            case F::FEATURE_SD_COMPLETE:
                return (string)__('Products with complete structured data');
            case F::FEATURE_IN_LLMS:
                return (string)__('Products listed in llms.txt');
            case F::FEATURE_IMAGE_ALT:
                return (string)__('Products whose images all have alt text');
            case F::FEATURE_REVIEWS:
                return (string)__('Products with 20+ reviews');
            case F::FEATURE_IN_STOCK:
                return (string)__('In-stock products');
            case F::FEATURE_BOT_MS:
                return (string)__('Products that answer bots quickly');
            case F::FEATURE_URL_DEPTH:
                return (string)__('Products with short URLs');
            case F::FEATURE_NOINDEX:
                return (string)__('Products search engines may index');
            case F::FEATURE_DAYS_SINCE_UPDATE:
                return (string)__('Recently updated products');
            default:
                return $code;
        }
    }
}
