<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Block\Adminhtml\Learn;

use PHPUnit\Framework\TestCase;

/**
 * Every echo of the 1.2 admin templates is escaped, an int cast, a fixed-string choice, or a reviewed
 * @noEscape value; no template loads external assets.
 */
class TemplateEscapeTest extends TestCase
{
    public static function templates(): array
    {
        return [
            'learning status' => ['learn/learning_status.phtml'],
            'alerts card' => ['learn/alerts_card.phtml'],
            'hidden card' => ['learn/hidden_traffic_card.phtml'],
            'what matters' => ['learn/what_matters_card.phtml'],
            'alerts page' => ['alert/index.phtml'],
            'readiness page' => ['readiness/index.phtml'],
        ];
    }

    /**
     * @dataProvider templates
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('templates')]
    public function testEveryEchoIsSafe(string $template): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 5) . '/view/adminhtml/templates/' . $template);
        preg_match_all('/<\?=\s*(.*?)\?>/s', $source, $matches);
        $this->assertNotEmpty($matches[1]);
        foreach ($matches[1] as $echo) {
            $echo = trim($echo);
            $ok = preg_match('/^\$escaper->escape(Html|HtmlAttr|Url)\(/', $echo)
                || preg_match('/^\(int\)\s*\$[A-Za-z_]+(\[\'[a-z_]+\'\])*$/', $echo)
                || preg_match('/^\(int\)\$counts\[\'[a-z]+\'\] > 0 \? \' [a-z_-]+\' : \'\'$/', $echo)
                || preg_match('/^\$[a-zA-Z]+(\[\'[a-z]+\'\])? === [^?]+ \? \'[^\']*\' : \'[^\']*\'$/', $echo)
                || preg_match('/^\$item\[\'positive\'\] \? \'\' : \' [a-z_-]+\'$/', $echo)
                || preg_match('/^\$row\[\'score\'\] < 40 \? \' [a-z_-]+\' : \'\'$/', $echo)
                || in_array($echo, ['/* @noEscape */ $storeField', '/* @noEscape */ $block->getWhatMattersHtml()'], true);
            $this->assertTrue((bool)$ok, "unescaped echo in $template: $echo");
        }
        $this->assertDoesNotMatchRegularExpression('#(src|href)\s*=\s*["\']https?://#i', $source);
        $this->assertStringNotContainsStringIgnoringCase('<script', $source);
        $this->assertStringNotContainsStringIgnoringCase('<img', $source);
    }
}
