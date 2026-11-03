<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Model\Source;

use Panth\AiVisibility\Model\Source\WebmcpTools;
use PHPUnit\Framework\TestCase;

/**
 * Options of webmcp/tools.
 */
class WebmcpToolsTest extends TestCase
{
    public function testOptionsListEveryToolInOrder(): void
    {
        $options = (new WebmcpTools())->toOptionArray();

        $this->assertSame(WebmcpTools::TOOLS, array_column($options, 'value'));
        foreach ($options as $option) {
            $this->assertNotSame('', (string)$option['label']);
        }
    }

    public function testSystemXmlUsesTheSourceModel(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 4) . '/etc/adminhtml/system.xml');
        $model = (string)($xml->xpath('//group[@id="webmcp"]/field[@id="tools"]/source_model')[0] ?? '');

        $this->assertSame(WebmcpTools::class, $model);
    }
}
