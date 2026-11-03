<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Email;

use Magento\Framework\Escaper;
use Panth\AiVisibility\Service\Email\WeeklySummaryFormatter;
use PHPUnit\Framework\TestCase;

/**
 * Browser agent (WebMCP) block of the weekly summary email: present only with activity, escaped.
 */
class WebmcpSummaryTest extends TestCase
{
    private function formatter(): WeeklySummaryFormatter
    {
        return new WeeklySummaryFormatter(new Escaper());
    }

    private static function active(array $overrides = []): array
    {
        return array_merge([
            'active' => true,
            'calls' => 1234,
            'errors' => 37,
            'error_share' => 0.03,
            'sessions' => 210,
            'add_to_cart' => 18,
            'orders' => 4,
            'revenue' => 321.5,
            'money' => '$321.50',
        ], $overrides);
    }

    public function testNoBlockWithoutActivity(): void
    {
        foreach ([[], ['active' => false]] as $webmcp) {
            $summary = ['from' => '2026-10-19', 'to' => '2026-10-25', 'webmcp' => $webmcp];
            $vars = $this->formatter()->templateVars($summary, 'Shop', '');
            $this->assertSame('', $vars['webmcp_html']);
            $this->assertStringNotContainsString('WebMCP', $this->formatter()->text($summary, 'Shop'));
        }
        $vars = $this->formatter()->templateVars(['from' => 'a', 'to' => 'b'], 'Shop', '');
        $this->assertSame('', $vars['webmcp_html'], 'summaries built before 1.3 have no webmcp key');
    }

    public function testBlockWithActivityShowsTheFigures(): void
    {
        $summary = ['from' => '2026-10-19', 'to' => '2026-10-25', 'webmcp' => self::active()];
        $html = $this->formatter()->templateVars($summary, 'Shop', '')['webmcp_html'];
        $this->assertStringStartsWith('<tr><td', $html);
        $this->assertStringEndsWith('</td></tr>', $html);
        $this->assertStringContainsString('Browser agents (WebMCP, experimental)', $html);
        $this->assertStringContainsString(
            '1,234 tool calls (3.0% read-tool errors), 210 agent sessions, 18 add-to-carts, 4 orders with channel WebMCP ($321.50).',
            $html
        );
        $this->assertStringContainsString('never added to the AI orders above', $html);

        $text = $this->formatter()->text($summary, 'Shop');
        $this->assertStringContainsString('Browser agents (WebMCP, experimental; not part of the AI orders above):', $text);
        $this->assertStringContainsString('  1,234 tool calls (3.0% read-tool errors)', $text);
    }

    public function testBlockEscapesStoredText(): void
    {
        $summary = ['from' => 'a', 'to' => 'b', 'webmcp' => self::active(['money' => '<b onmouseover=x>1</b>'])];
        $html = $this->formatter()->templateVars($summary, 'Shop', '')['webmcp_html'];
        $this->assertStringNotContainsString('<b', $html);
        $this->assertStringContainsString('&lt;b onmouseover=x&gt;1&lt;/b&gt;', $html);
        preg_match_all('/<[^>]*>/', $html, $tags);
        $this->assertDoesNotMatchRegularExpression('/\s(src|background|on[a-z]+)\s*=/i', implode('', $tags[0]));
    }

    public function testTemplatePrintsTheBlockBetweenTableRows(): void
    {
        $tpl = (string)file_get_contents(dirname(__DIR__, 4) . '/view/frontend/email/weekly_summary.html');
        $this->assertStringContainsString('"var webmcp_html|raw"', $tpl);
        $this->assertMatchesRegularExpression('#</tr>\s*\{\{var webmcp_html\|raw\}\}\s*<tr>#', $tpl);
    }

    public function testOneOfEachIsSingular(): void
    {
        $text = $this->formatter()->webmcpText(self::active([
            'calls' => 1, 'error_share' => 0, 'sessions' => 1, 'add_to_cart' => 1, 'orders' => 1, 'money' => '$9.00',
        ]));
        $this->assertSame(
            '1 tool call (0.0% read-tool errors), 1 agent session, 1 add-to-cart, 1 order with channel WebMCP ($9.00).',
            $text
        );
    }

    public function testZeroIsPlural(): void
    {
        $text = $this->formatter()->webmcpText(self::active([
            'calls' => 0, 'sessions' => 0, 'add_to_cart' => 0, 'orders' => 0,
        ]));
        $this->assertStringContainsString('0 tool calls', $text);
        $this->assertStringContainsString('0 agent sessions, 0 add-to-carts, 0 orders with channel WebMCP', $text);
    }

    public function testAddsThatDidNotHappenAreNotAddedNotErrors(): void
    {
        $text = $this->formatter()->webmcpText(self::active(['add_to_cart' => 2, 'not_added' => 3]));
        $this->assertStringContainsString('2 add-to-carts (3 not added), 4 orders', $text);
        $this->assertStringNotContainsString('not added', $this->formatter()->webmcpText(self::active(['not_added' => 0])));
    }
}
