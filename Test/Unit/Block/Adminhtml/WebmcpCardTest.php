<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Block\Adminhtml;

use Panth\AiVisibility\Block\Adminhtml\WebmcpCard;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Model\Source\WebmcpTools;
use Panth\AiVisibility\Service\Report\AgentReport;
use Panth\AiVisibility\Service\Report\DateRange;
use Panth\AiVisibility\Test\Unit\Block\Adminhtml\Learn\LearnFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * "Browser agents (WebMCP)" dashboard card: off / on states, figures, filters and escaping.
 */
class WebmcpCardTest extends TestCase
{
    use LearnFixtureTrait;

    private bool $webmcpOn = false;

    /** @var string[] */
    private array $webmcpTools = WebmcpTools::DEFAULT_TOOLS;

    private bool $trackCalls = true;

    private bool $moduleOn = true;

    private bool $trackVisits = true;

    /** @var array<int, int|null> store ids passed to Config::isEnabled() */
    private array $enabledAsked = [];

    /** @var array<string, array{calls: int, errors: int, sessions: int}> */
    private array $toolStats = [];

    /** @var array{orders: int, revenue: float} */
    private array $orders = ['orders' => 0, 'revenue' => 0.0];

    private bool $reportFails = false;

    /** @var array<int, array{0: string, 1: string, 2: int, 3: bool}> AgentReport calls as [from, to, store, sim] */
    private array $reportCalls = [];

    private function card(): WebmcpCard
    {
        $config = $this->createStub(Config::class);
        $config->method('webmcpEnabled')->willReturnCallback(fn (): bool => $this->webmcpOn);
        $config->method('webmcpTools')->willReturnCallback(fn (): array => $this->webmcpTools);
        $config->method('webmcpTrackCalls')->willReturnCallback(fn (): bool => $this->trackCalls);
        $config->method('isEnabled')->willReturnCallback(function (?int $storeId = null): bool {
            $this->enabledAsked[] = $storeId;
            return $this->moduleOn;
        });
        $config->method('trackVisits')->willReturnCallback(fn (): bool => $this->trackVisits);
        $config->method('webmcpToolEnabled')->willReturnCallback(
            fn (string $tool): bool => $this->webmcpOn && in_array($tool, $this->webmcpTools, true)
        );

        $report = $this->createStub(AgentReport::class);
        $report->method('toolStats')->willReturnCallback(
            function (DateRange $range, int $storeId, bool $includeSim): array {
                $this->reportCalls[] = [$range->from(), $range->to(), $storeId, $includeSim];
                if ($this->reportFails) {
                    throw new \RuntimeException('table missing');
                }
                return $this->toolStats;
            }
        );
        $report->method('orderTotals')->willReturnCallback(function (): array {
            if ($this->reportFails) {
                throw new \RuntimeException('table missing');
            }
            return $this->orders;
        });

        return new WebmcpCard($this->blockContext(), $this->learnPresenter(), $report, $config, new WebmcpTools());
    }

    private function render(?WebmcpCard $card = null): string
    {
        return $this->renderTemplate($card ?? $this->card(), 'webmcp/card.phtml');
    }

    public function testOffWithoutDataExplainsTheFeatureAndLinksToTheConfiguration(): void
    {
        $html = $this->render();

        $this->assertStringContainsString('Browser agents (WebMCP)', $html);
        $this->assertStringContainsString('panth-aiv-learn__state--off', $html);
        $this->assertStringContainsString('experimental and switched off by default', $html);
        $this->assertStringContainsString('Chrome with WebMCP turned on through the developer flag', $html);
        $this->assertStringContainsString('origin trial', $html);
        $this->assertStringContainsString(
            'href="https://shop.test/admin/adminhtml/system_config/edit/section/panth_aivisibility/_fragment/panth_aivisibility_webmcp-link"',
            $html
        );
        $this->assertStringNotContainsString('panth-aiv__kpi"', $html);
        $this->assertStringNotContainsString('Tools offered', $html);
    }

    public function testOnWithDataShowsStatusFiguresAndToolRowsForTheDashboardFilters(): void
    {
        $this->webmcpOn = true;
        $this->webmcpTools = WebmcpTools::TOOLS;
        $this->requestParams = ['period' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-07', 'store' => '1', 'sim' => '1'];
        $this->toolStats = [
            'search_products' => ['calls' => 1200, 'errors' => 24, 'sessions' => 300],
            'add_to_cart' => ['calls' => 50, 'errors' => 10, 'sessions' => 0],
        ];
        $this->orders = ['orders' => 7, 'revenue' => 431.25];

        $card = $this->card();
        $html = $this->render($card);

        $this->assertSame([['2026-10-01', '2026-10-07', 1, true]], $this->reportCalls, 'one tool query, dashboard filters');
        $this->assertStringContainsString('panth-aiv-learn__state--active', $html);
        $this->assertStringContainsString(
            'Tools offered: Search products, Product details, Show cart, Add to cart (changes the shopper&#039;s cart).',
            $html
        );
        $this->assertStringContainsString('Add to cart is on', $html);
        $this->assertStringContainsString('2026-10-01 to 2026-10-07 (UTC)', $html);
        $this->assertStringContainsString('>1,250<', $html, 'tool calls');
        $this->assertStringContainsString('>2.0%<', $html, 'error share of the read tools 24 / 1200');
        $this->assertStringContainsString('Error share of read tools (24 failed calls)', $html);
        $this->assertStringContainsString('Added to cart by agents (10 not added)', $html);
        $this->assertStringContainsString('>300<', $html, 'agent sessions');
        $this->assertStringContainsString('>40<', $html, 'successful add-to-carts');
        $this->assertStringContainsString('>7<', $html, 'webmcp orders');
        $this->assertStringContainsString('>431.25<', $html, 'webmcp revenue');
        $this->assertStringContainsString('24 (2.0%)', $html);
        $this->assertStringContainsString('Added: 40, not added: 10', $html, 'add_to_cart row never shows errors');
        $this->assertStringNotContainsString('10 (20.0%)', $html);
        $this->assertStringContainsString('never added to confirmed AI referral orders', $html);
        $this->assertStringNotContainsString('switched off by default', $html);
        $this->assertSame(
            ['calls' => 1250, 'errors' => 24, 'error_share' => 0.02, 'sessions' => 300, 'add_to_cart' => 40, 'not_added' => 10],
            $card->getTotals()
        );
    }

    public function testReadOnlyToolsSayAddToCartIsOff(): void
    {
        $this->webmcpOn = true;
        $html = $this->render();
        $this->assertStringContainsString('Tools offered: Search products, Product details, Show cart.', $html);
        $this->assertStringContainsString('Add to cart is off', $html);
        $this->assertStringContainsString('No tool calls in this date range.', $html);
    }

    public function testEnabledWithoutToolsCountsAsOff(): void
    {
        $this->webmcpOn = true;
        $this->webmcpTools = [];
        $card = $this->card();
        $this->assertSame(WebmcpCard::STATUS_OFF, $card->getStatus());
        $this->assertStringContainsString('switched off by default', $this->render($card));
    }

    public function testHostileStoredToolNamesAndStoreNamesAreEscaped(): void
    {
        $this->webmcpOn = true;
        $this->requestParams = ['store' => '2'];
        $this->toolStats = [
            '<script>alert(1)</script>' => ['calls' => 3, 'errors' => 1, 'sessions' => 1],
            '"><img src=x onerror=alert(2)>' => ['calls' => 2, 'errors' => 0, 'sessions' => 0],
        ];

        $html = $this->render();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<b>View</b>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('&quot;&gt;&lt;img src=x onerror=alert(2)&gt;', $html);
        $this->assertStringContainsString('Second &lt;b&gt;View&lt;/b&gt;', $html);
    }

    public function testSwitchedOffWithEarlierFiguresShowsThemWithANote(): void
    {
        $this->toolStats = ['get_cart' => ['calls' => 5, 'errors' => 0, 'sessions' => 2]];
        $html = $this->render();
        $this->assertStringContainsString('Switched off now.', $html);
        $this->assertStringContainsString('Show cart', $html);
        $this->assertStringNotContainsString('switched off by default', $html);
    }

    public function testOrdersAloneCountAsActivity(): void
    {
        $this->webmcpOn = true;
        $this->orders = ['orders' => 1, 'revenue' => 20.0];
        $card = $this->card();
        $this->assertTrue($card->hasActivity());
        $html = $this->render($card);
        $this->assertStringContainsString('>20.00<', $html);
        $this->assertStringNotContainsString('<table', $html, 'no tool rows without tool calls');
    }

    public function testCountingSwitchedOffIsSaid(): void
    {
        $this->webmcpOn = true;
        $this->trackCalls = false;
        $this->assertStringContainsString('Counting is switched off', $this->render());
    }

    public function testFailingReadsAreLoggedAndTheCardStillRenders(): void
    {
        $this->webmcpOn = true;
        $this->reportFails = true;
        $html = $this->render();
        $this->assertStringContainsString('No tool calls in this date range.', $html);
        $this->assertNotEmpty($this->loggedWarnings);
        $this->assertStringContainsString('table missing', implode("\n", $this->loggedWarnings));
    }

    public function testNoConfigurationLinkWithoutTheConfigurationPermission(): void
    {
        $this->aclAllowed = false;
        $html = $this->render();
        $this->assertStringNotContainsString('system_config', $html);
        $this->assertContains('Panth_AiVisibility::config', $this->aclAsked);
    }

    public function testEveryEchoOfTheTemplateIsEscapedAndNothingExternalIsLoaded(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 4) . '/view/adminhtml/templates/webmcp/card.phtml');
        preg_match_all('/<\?=\s*(.*?)\?>/s', $source, $matches);
        $this->assertNotEmpty($matches[1]);
        foreach ($matches[1] as $echo) {
            $this->assertMatchesRegularExpression('/^\$escaper->escape(Html|HtmlAttr|Url)\(/', trim($echo));
        }
        $this->assertDoesNotMatchRegularExpression('#(src|href)\s*=\s*["\']https?://#i', $source);
        $this->assertStringNotContainsStringIgnoringCase('<script', $source);
        $this->assertStringNotContainsStringIgnoringCase('<img', $source);
        $this->assertStringNotContainsStringIgnoringCase('style=', $source);
    }

    public function testToHtmlUsesTheReservedTemplate(): void
    {
        $this->assertSame('Panth_AiVisibility::webmcp/card.phtml', $this->card()->getTemplate());
        $this->assertTrue($this->card()->isVisible());
    }

    public function testTrackVisitsOffMeansOffWithANoteNamingTheSetting(): void
    {
        $this->webmcpOn = true;
        $this->trackVisits = false;
        $card = $this->card();
        $this->assertSame(WebmcpCard::STATUS_OFF, $card->getStatus());
        $this->assertTrue($card->needsCollector());
        $html = $this->render($card);
        $this->assertStringContainsString('panth-aiv-learn__state--off', $html);
        $this->assertStringContainsString('needs Track Visits from AI Assistants', $html);
        $this->assertStringNotContainsString('Tools offered', $html);
    }

    public function testModuleSwitchedOffForTheSelectedStoreViewMeansOff(): void
    {
        $this->webmcpOn = true;
        $this->moduleOn = false;
        $this->requestParams = ['store' => '2'];
        $card = $this->card();
        $this->assertSame(WebmcpCard::STATUS_OFF, $card->getStatus());
        $this->assertTrue($card->needsCollector());
        $this->assertSame([2], array_values(array_unique($this->enabledAsked)), 'the filtered store view is checked');
    }

    public function testAllStoreViewsCheckTheDefaultScope(): void
    {
        $this->webmcpOn = true;
        $card = $this->card();
        $this->assertSame(WebmcpCard::STATUS_ON, $card->getStatus());
        $this->assertFalse($card->needsCollector());
        $this->assertSame([null], array_values(array_unique($this->enabledAsked)));
        $this->assertStringNotContainsString('needs Track Visits', $this->render($card));
    }

    public function testNoCollectorNoteWhileWebmcpItselfIsOff(): void
    {
        $this->trackVisits = false;
        $card = $this->card();
        $this->assertFalse($card->needsCollector());
        $this->assertStringNotContainsString('needs Track Visits', $this->render($card));
    }

    public function testOneFailedCallIsSingular(): void
    {
        $this->webmcpOn = true;
        $this->toolStats = ['get_cart' => ['calls' => 4, 'errors' => 1, 'sessions' => 1]];
        $html = $this->render();
        $this->assertStringContainsString('Error share of read tools (1 failed call)', $html);
        $this->assertStringNotContainsString('(1 calls)', $html);
        $this->toolStats = ['get_cart' => ['calls' => 4, 'errors' => 2, 'sessions' => 1]];
        $this->assertStringContainsString('Error share of read tools (2 failed calls)', $this->render());
    }

    public function testAddToCartNotAddedIsNeverAnErrorInTheShare(): void
    {
        $this->webmcpOn = true;
        $this->toolStats = [
            'get_product' => ['calls' => 10, 'errors' => 0, 'sessions' => 2],
            'add_to_cart' => ['calls' => 5, 'errors' => 5, 'sessions' => 0],
        ];
        $card = $this->card();
        $html = $this->render($card);
        $this->assertSame(0.0, $card->getTotals()['error_share']);
        $this->assertStringContainsString('>0.0%<', $html);
        $this->assertStringContainsString('Added: 0, not added: 5', $html);
        $this->assertStringContainsString('Added to cart by agents (5 not added)', $html);
    }
}
