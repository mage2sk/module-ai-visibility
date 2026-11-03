<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\ViewModel\Learn;

use Magento\Framework\View\Element\Block\ArgumentInterface;
use Panth\AiVisibility\Api\AlertRepositoryInterface;
use Panth\AiVisibility\Api\HourlyRollupInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Api\ProductFeatureExtractorInterface;
use Panth\AiVisibility\Api\SourceClassifierInterface;
use Panth\AiVisibility\Model\Source\Category;
use Panth\AiVisibility\Service\Learning\AlertText;
use Panth\AiVisibility\Service\Readiness\ReadinessModel;
use Panth\AiVisibility\Service\Report\BotDirectory;

/**
 * Plain-language wording of the 1.2 "Learn" features: model status, alert texts and readiness features.
 *
 * Shared by the dashboard cards, the Alerts and AI Readiness pages and the weekly email. Returns raw text;
 * callers escape it (series names, bot names and stored messages can contain anything).
 */
class LearnPresenter implements ArgumentInterface
{
    public const STATE_ACTIVE = 'active';
    public const STATE_LEARNING = 'learning';
    public const STATE_UNTRAINED = 'untrained';
    public const STATE_OFF = 'off';

    /**
     * Longest stored message shown as is
     */
    private const MAX_MESSAGE = 160;

    /**
     * @param BotDirectory $botDirectory
     * @param SourceClassifierInterface $sourceClassifier
     */
    public function __construct(
        private readonly BotDirectory $botDirectory,
        private readonly SourceClassifierInterface $sourceClassifier
    ) {
    }

    /**
     * Model name
     *
     * @param string $code
     * @return string
     */
    public function modelLabel(string $code): string
    {
        switch ($code) {
            case ModelStoreInterface::MODEL_BASELINES:
                return (string)__('Normal levels (alerts)');
            case ModelStoreInterface::MODEL_HIDDEN:
                return (string)__('Hidden AI traffic');
            case ModelStoreInterface::MODEL_READINESS:
                return (string)__('AI readiness');
            case ModelStoreInterface::MODEL_EFFECTIVENESS:
                return (string)__('Fix effectiveness');
            default:
                return $code;
        }
    }

    /**
     * What a model learns, in one sentence
     *
     * @param string $code
     * @return string
     */
    public function modelPurpose(string $code): string
    {
        switch ($code) {
            case ModelStoreInterface::MODEL_BASELINES:
                return (string)__('Learns the usual traffic per weekday and hour, so alerts fire only on real changes.');
            case ModelStoreInterface::MODEL_HIDDEN:
                return (string)__('Estimates AI visits that arrive without a referrer.');
            case ModelStoreInterface::MODEL_READINESS:
                return (string)__('Learns which product features go with more AI attention on this store.');
            case ModelStoreInterface::MODEL_EFFECTIVENESS:
                return (string)__('Ranks recommendations by how well each kind of fix worked here.');
            default:
                return '';
        }
    }

    /**
     * "needs N more ..." unit of a model
     *
     * @param string $code
     * @param int $needed
     * @return string
     */
    public function neededText(string $code, int $needed): string
    {
        $needed = max(0, $needed);
        $count = number_format($needed);
        switch ($code) {
            case ModelStoreInterface::MODEL_BASELINES:
                return $needed === 1
                    ? (string)__('Learning - needs 1 more day of data')
                    : (string)__('Learning - needs %1 more days of data', $count);
            case ModelStoreInterface::MODEL_HIDDEN:
                return $needed === 1
                    ? (string)__('Learning - needs 1 more matched AI visit')
                    : (string)__('Learning - needs %1 more matched AI visits', $count);
            case ModelStoreInterface::MODEL_EFFECTIVENESS:
                return $needed === 1
                    ? (string)__('Learning - needs 1 more verified fix')
                    : (string)__('Learning - needs %1 more verified fixes', $count);
            default:
                return $needed === 1
                    ? (string)__('Learning - needs 1 more data point')
                    : (string)__('Learning - needs %1 more data points', $count);
        }
    }

    /**
     * State of a model: active | learning | untrained | off
     *
     * @param array|null $current ModelStoreInterface::current() row
     * @param bool $enabled
     * @return string
     */
    public function modelState(?array $current, bool $enabled): string
    {
        if (!$enabled) {
            return self::STATE_OFF;
        }
        if ($current === null) {
            return self::STATE_UNTRAINED;
        }
        return (string)($current['status'] ?? '') === ModelStoreInterface::STATUS_ACTIVE
            ? self::STATE_ACTIVE
            : self::STATE_LEARNING;
    }

    /**
     * Status of a model in plain words
     *
     * @param string $code
     * @param array|null $current ModelStoreInterface::current() row
     * @param bool $enabled
     * @param string $heldUntil End of a running merchant hold (ModelStoreInterface::heldUntil()), '' for none
     * @return string
     */
    public function modelStatusText(string $code, ?array $current, bool $enabled, string $heldUntil = ''): string
    {
        switch ($this->modelState($current, $enabled)) {
            case self::STATE_OFF:
                return (string)__('Switched off in the configuration. Built-in defaults are used.');
            case self::STATE_UNTRAINED:
                if ($heldUntil !== '') {
                    return (string)__(
                        'Reset: built-in defaults are used until %1; then the nightly learning run trains it again.',
                        $heldUntil
                    );
                }
                return (string)__('Not trained yet. Built-in defaults are used until the nightly learning run.');
            case self::STATE_ACTIVE:
                $text = (string)__(
                    'Active: learned from %1 data points on this store.',
                    number_format(max(0, (int)($current['data_points'] ?? 0)))
                );
                if ($heldUntil !== '') {
                    $text .= ' ' . (string)__(
                        'Rolled back: this version stays in use until %1; then the nightly learning run replaces it.',
                        $heldUntil
                    );
                }
                return $text;
            default:
                $message = $this->storedMessage($current);
                if ($message !== '') {
                    return $message;
                }
                $readiness = $code === ModelStoreInterface::MODEL_READINESS ? $this->readinessNeeded($current) : '';
                if ($readiness !== '') {
                    return $readiness;
                }
                $needed = (int)($current['needed'] ?? 0);
                return $needed > 0
                    ? $this->neededText($code, $needed)
                    : (string)__('Learning. Built-in defaults are used for now.');
        }
    }

    /**
     * What the readiness model still needs, from the learning row's metrics ('' when they do not say)
     *
     * The row's single "needed" number is the larger of two different shortfalls (products, and products
     * AI bots fetched), so it is not shown alone.
     *
     * @param array|null $current
     * @return string
     */
    private function readinessNeeded(?array $current): string
    {
        $metrics = $current['metrics'] ?? null;
        if (!is_array($metrics) || !isset($metrics['needed_products'], $metrics['needed_fetched'])) {
            return '';
        }
        $products = max(0, (int)$metrics['needed_products']);
        $fetched = max(0, (int)$metrics['needed_fetched']);
        return $products + $fetched > 0 ? ReadinessModel::neededMessage($products, $fetched) : '';
    }

    /**
     * Readiness feature name
     *
     * @param string $code
     * @return string
     */
    public function featureLabel(string $code): string
    {
        switch ($code) {
            case ProductFeatureExtractorInterface::FEATURE_DESC_WORDS:
                return (string)__('Description length');
            case ProductFeatureExtractorInterface::FEATURE_SD_COMPLETE:
                return (string)__('Complete structured data (price, availability, brand, GTIN)');
            case ProductFeatureExtractorInterface::FEATURE_IN_LLMS:
                return (string)__('Listed in llms.txt');
            case ProductFeatureExtractorInterface::FEATURE_IMAGE_ALT:
                return (string)__('Image alt texts');
            case ProductFeatureExtractorInterface::FEATURE_REVIEWS:
                return (string)__('Customer reviews');
            case ProductFeatureExtractorInterface::FEATURE_IN_STOCK:
                return (string)__('In stock');
            case ProductFeatureExtractorInterface::FEATURE_BOT_MS:
                return (string)__('Fast page for AI bots');
            case ProductFeatureExtractorInterface::FEATURE_URL_DEPTH:
                return (string)__('Short URL path');
            case ProductFeatureExtractorInterface::FEATURE_NOINDEX:
                return (string)__('Indexable (no noindex)');
            case ProductFeatureExtractorInterface::FEATURE_DAYS_SINCE_UPDATE:
                return (string)__('Recently updated');
            default:
                return $code;
        }
    }

    /**
     * Feature names of a list of codes (unknown codes kept as they are, empty values dropped)
     *
     * @param array $codes
     * @return string[]
     */
    public function featureLabels(array $codes): array
    {
        $labels = [];
        foreach ($codes as $code) {
            if (is_scalar($code) && trim((string)$code) !== '') {
                $labels[] = $this->featureLabel(trim((string)$code));
            }
        }
        return array_values(array_unique($labels));
    }

    /**
     * What a series measures, e.g. "GPTBot", "AI visits from ChatGPT", "All AI bots"
     *
     * @param string $series
     * @return string
     */
    public function seriesLabel(string $series): string
    {
        if (str_starts_with($series, HourlyRollupInterface::SERIES_BOT_PREFIX)) {
            $code = substr($series, strlen(HourlyRollupInterface::SERIES_BOT_PREFIX));
            try {
                return (string)$this->botDirectory->describe($code)['name'];
            } catch (\Throwable $e) {
                return $code;
            }
        }
        if (str_starts_with($series, HourlyRollupInterface::SERIES_SOURCE_PREFIX)) {
            return (string)__(
                'AI visits from %1',
                $this->sourceName(substr($series, strlen(HourlyRollupInterface::SERIES_SOURCE_PREFIX)))
            );
        }
        if (str_starts_with($series, HourlyRollupInterface::SERIES_CATEGORY_PREFIX)) {
            $labels = [
                Category::TRAINING => (string)__('Training bots'),
                Category::SEARCH => (string)__('AI search bots'),
                Category::LIVE => (string)__('Live-answer bots'),
                Category::OTHER => (string)__('Other AI bots'),
            ];
            $category = substr($series, strlen(HourlyRollupInterface::SERIES_CATEGORY_PREFIX));
            return $labels[$category] ?? $category;
        }
        $labels = [
            HourlyRollupInterface::SERIES_BOTS_ALL => (string)__('All AI bots'),
            HourlyRollupInterface::SERIES_4XX => (string)__('AI bot client errors (4xx)'),
            HourlyRollupInterface::SERIES_5XX => (string)__('AI bot server errors (5xx)'),
            HourlyRollupInterface::SERIES_MS => (string)__('AI bot response time'),
            HourlyRollupInterface::SERIES_VISITS_ALL => (string)__('AI visits'),
        ];
        return $labels[$series] ?? $series;
    }

    /**
     * Display name of an AI source code (the code itself when unknown)
     *
     * @param string $code
     * @return string
     */
    public function sourceName(string $code): string
    {
        try {
            $name = trim($this->sourceClassifier->nameFor($code));
        } catch (\Throwable $e) {
            $name = '';
        }
        return $name !== '' ? $name : $code;
    }

    /**
     * Alert type name
     *
     * @param string $type
     * @return string
     */
    public function alertTypeLabel(string $type): string
    {
        switch ($type) {
            case AlertRepositoryInterface::TYPE_STOPPED:
                return (string)__('Stopped');
            case AlertRepositoryInterface::TYPE_SPIKE:
                return (string)__('Unusual spike');
            case AlertRepositoryInterface::TYPE_ERRORS:
                return (string)__('More errors');
            case AlertRepositoryInterface::TYPE_SLOW:
                return (string)__('Slower responses');
            case AlertRepositoryInterface::TYPE_VISITS_DROP:
                return (string)__('Fewer AI visits');
            default:
                return $type;
        }
    }

    /**
     * Alert status name
     *
     * @param string $status
     * @return string
     */
    public function alertStatusLabel(string $status): string
    {
        switch ($status) {
            case AlertRepositoryInterface::STATUS_OPEN:
                return (string)__('Open');
            case AlertRepositoryInterface::STATUS_ACKNOWLEDGED:
                return (string)__('Acknowledged');
            case AlertRepositoryInterface::STATUS_RESOLVED:
                return (string)__('Resolved');
            default:
                return $status;
        }
    }

    /**
     * Alert headline, e.g. "GPTBot: Stopped"
     *
     * @param array $alert
     * @return string
     */
    public function alertTitle(array $alert): string
    {
        return (string)__(
            '%1: %2',
            $this->seriesLabel((string)($alert['series'] ?? '')),
            $this->alertTypeLabel((string)($alert['alert_type'] ?? ''))
        );
    }

    /**
     * What was observed against what is normal, in one sentence
     *
     * @param array $alert
     * @return string
     */
    public function alertSentence(array $alert): string
    {
        $type = (string)($alert['alert_type'] ?? '');
        $hours = max(1, (int)($alert['window_hours'] ?? 1));
        $observed = self::floatOrNull($alert['observed'] ?? null);
        $expected = self::floatOrNull($alert['expected'] ?? null);
        $low = self::floatOrNull($alert['expected_low'] ?? null);
        $high = self::floatOrNull($alert['expected_high'] ?? null);

        if ($type === AlertRepositoryInterface::TYPE_ERRORS) {
            // In the unit given by details.unit (percent from AlertRules), never guessed from the size.
            return (string)__(
                'Error share %1 in the last %2 hours; normally about %3.',
                AlertText::percentText(AlertText::percentOf($alert, $observed)),
                $hours,
                AlertText::percentText(AlertText::percentOf($alert, $expected))
            );
        }
        if ($type === AlertRepositoryInterface::TYPE_SLOW) {
            return (string)__(
                'Average response %1 ms in the last %2 hours; normally about %3 ms.',
                self::number($observed),
                $hours,
                self::number($expected)
            );
        }
        $range = $low !== null && $high !== null
            ? ' ' . (string)__('(usual range %1 to %2)', self::number($low), self::number($high))
            : '';
        if ($type === AlertRepositoryInterface::TYPE_STOPPED) {
            return (string)__(
                'No requests in the last %1 hour(s); normally about %2',
                $hours,
                self::number($expected)
            ) . $range . '.';
        }
        if ($type === AlertRepositoryInterface::TYPE_VISITS_DROP) {
            return (string)__(
                '%1 AI visits in the last %2 hours; normally about %3',
                self::number($observed),
                $hours,
                self::number($expected)
            ) . $range . '.';
        }
        return (string)__(
            '%1 requests in the last %2 hour(s); normally about %3',
            self::number($observed),
            $hours,
            self::number($expected)
        ) . $range . '.';
    }

    /**
     * "Useful" / "Not useful" / '' for a stored feedback value
     *
     * @param mixed $feedback
     * @return string
     */
    public function feedbackLabel($feedback): string
    {
        if ($feedback === null || $feedback === '' || !is_numeric($feedback)) {
            return '';
        }
        $value = (int)$feedback;
        if ($value === AlertRepositoryInterface::FEEDBACK_USEFUL) {
            return (string)__('Marked useful');
        }
        if ($value === AlertRepositoryInterface::FEEDBACK_NOT_USEFUL) {
            return (string)__('Marked not useful');
        }
        return '';
    }

    /**
     * Whole number with thousands separators; one decimal below 10 when the value has a fraction
     *
     * @param float|null $value
     * @return string
     */
    public static function number(?float $value): string
    {
        if ($value === null || !is_finite($value)) {
            return '-';
        }
        $rounded = round($value);
        if (abs($value) < 10 && abs($value - $rounded) >= 0.05) {
            return number_format($value, 1);
        }
        return number_format($rounded);
    }

    /**
     * A fraction (0..1) as a percentage, e.g. 0.35 => "35.0%"
     *
     * Alert values are not fractions: they are formatted with AlertText::percentOf() / percentText().
     *
     * @param float|null $value
     * @return string
     */
    public static function share(?float $value): string
    {
        if ($value === null || !is_finite($value)) {
            return '-';
        }
        return number_format($value * 100, 1) . '%';
    }

    /**
     * Message stored with a learning row (metrics.message), shortened; '' when none
     *
     * @param array|null $current
     * @return string
     */
    private function storedMessage(?array $current): string
    {
        $metrics = $current['metrics'] ?? null;
        if (!is_array($metrics) || !isset($metrics['message']) || !is_scalar($metrics['message'])) {
            return '';
        }
        $message = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$metrics['message']));
        return mb_strlen($message) > self::MAX_MESSAGE ? mb_substr($message, 0, self::MAX_MESSAGE - 1) . '…' : $message;
    }

    /**
     * Numeric value or null
     *
     * @param mixed $value
     * @return float|null
     */
    private static function floatOrNull($value): ?float
    {
        return is_numeric($value) ? (float)$value : null;
    }
}
