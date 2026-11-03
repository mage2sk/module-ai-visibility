<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Ui\Component\Listing\Column;

use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Panth\AiVisibility\Ui\Component\Listing\Column\ProbableAi;
use PHPUnit\Framework\TestCase;

class ProbableAiTest extends TestCase
{
    /**
     * @dataProvider values
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('values')]
    public function testLabel($value, string $expected): void
    {
        $this->assertSame($expected, ProbableAi::label($value));
    }

    public static function values(): array
    {
        return [
            'decimal string' => ['0.8500', 'Probable AI (85%)'],
            'rounding' => ['0.8049', 'Probable AI (80%)'],
            'one' => [1, 'Probable AI (100%)'],
            'null' => [null, ''],
            'zero' => ['0.0000', ''],
            'above one' => ['1.5', ''],
            'negative' => ['-0.2', ''],
            'text' => ['<b>x</b>', ''],
            'array' => [['0.9'], ''],
            'bool' => [true, ''],
        ];
    }

    public function testPrepareDataSourceFormatsOnlyItsField(): void
    {
        $column = new ProbableAi(
            $this->createStub(ContextInterface::class),
            $this->createStub(UiComponentFactory::class),
            [],
            ['name' => 'probable_ai']
        );
        $result = $column->prepareDataSource(['data' => ['items' => [
            ['entity_id' => 1, 'probable_ai' => '0.9100', 'ai_source' => 'chatgpt'],
            ['entity_id' => 2, 'ai_source' => 'claude'],
        ]]]);

        $this->assertSame('Probable AI (91%)', $result['data']['items'][0]['probable_ai']);
        $this->assertSame('chatgpt', $result['data']['items'][0]['ai_source']);
        $this->assertSame('', $result['data']['items'][1]['probable_ai']);
        $this->assertSame(['data' => []], $column->prepareDataSource(['data' => []]));
    }
}
