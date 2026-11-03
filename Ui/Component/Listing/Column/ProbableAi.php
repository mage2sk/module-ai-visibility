<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Ui\Component\Listing\Column;

use Magento\Ui\Component\Listing\Columns\Column;

/**
 * Order grid "Probable AI" column: the stored probability (0-1) of a probable-AI order as "Probable AI (85%)".
 *
 * Kept apart from the "AI Source" column: a probable order was not confirmed as coming from an AI assistant.
 * Orders without a probable-AI tag stay empty. The default text cell template escapes the value.
 */
class ProbableAi extends Column
{
    /**
     * @inheritdoc
     */
    public function prepareDataSource(array $dataSource)
    {
        if (!isset($dataSource['data']['items']) || !is_array($dataSource['data']['items'])) {
            return $dataSource;
        }
        $field = (string)($this->getData('name') ?: 'probable_ai');
        foreach ($dataSource['data']['items'] as &$item) {
            $item[$field] = self::label($item[$field] ?? null);
        }
        unset($item);
        return $dataSource;
    }

    /**
     * Cell text for a stored probability; '' when there is none or it is not a number in 0..1
     *
     * @param mixed $value
     * @return string
     */
    public static function label($value): string
    {
        if (!is_scalar($value) || is_bool($value) || !is_numeric($value)) {
            return '';
        }
        $probability = (float)$value;
        if ($probability <= 0.0 || $probability > 1.0) {
            return '';
        }
        return (string)__('Probable AI (%1%)', (int)round($probability * 100));
    }
}
