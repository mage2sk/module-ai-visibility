<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Block\Adminhtml\Learn;

use Panth\AiVisibility\Api\ReadinessModelInterface;
use Panth\AiVisibility\Block\Adminhtml\Learn\AlertsCard;
use Panth\AiVisibility\Block\Adminhtml\Learn\HiddenTrafficCard;
use Panth\AiVisibility\Block\Adminhtml\Learn\WhatMattersCard;
use Panth\AiVisibility\Service\Learning\HiddenTrafficSummary;
use Panth\AiVisibility\Service\Report\DateRange;
use PHPUnit\Framework\TestCase;

/**
 * Alerts, hidden AI traffic and "what matters" dashboard cards.
 */
class CardsTest extends TestCase
{
    use LearnFixtureTrait;

    /** @var array<int, array> store id => latest() result */
    private array $estimates = [];

    /** @var array<int, string> forRange() ranges as "from..to" */
    private array $estimateRanges = [];

    /** @var array<int, array[]> store id => whatMatters() */
    private array $matters = [];

    private function alertsCard(): AlertsCard
    {
        return new AlertsCard(
            $this->blockContext(),
            $this->learnPresenter(),
            $this->alertRepository(),
            $this->modelStore(),
            $this->learnConfig()
        );
    }

    private function hiddenCard(): HiddenTrafficCard
    {
        $estimator = $this->createStub(HiddenTrafficSummary::class);
        $estimator->method('forRange')->willReturnCallback(function (int $storeId, DateRange $range): array {
            $this->estimateRanges[] = $range->from() . '..' . $range->to();
            return $this->estimates[$storeId] ?? ['status' => 'learning', 'needed' => 0, 'confirmed' => 0,
                'estimated' => 0.0, 'low' => 0.0, 'high' => 0.0, 'days' => [], 'sources' => []];
        });
        return new HiddenTrafficCard($this->blockContext(), $this->learnPresenter(), $estimator, $this->learnConfig());
    }

    private function mattersCard(array $data = []): WhatMattersCard
    {
        $readiness = $this->createStub(ReadinessModelInterface::class);
        $readiness->method('whatMatters')->willReturnCallback(fn (int $storeId): array => $this->matters[$storeId] ?? []);
        return new WhatMattersCard(
            $this->blockContext(),
            $this->learnPresenter(),
            $readiness,
            $this->modelStore(),
            $this->learnConfig(),
            $data
        );
    }

    // ------------------------------------------------------------------ alerts card

    public function testAlertsCardNeedsItsAcl(): void
    {
        $this->aclAllowed = false;
        $this->alertRows = [self::alert(1)];
        $this->assertSame('', $this->callProtected($this->alertsCard(), '_toHtml'));
        $this->assertSame(['Panth_AiVisibility::alerts'], $this->aclAsked);
    }

    public function testAlertsCardListsOpenAlertsInPlainWordsEscaped(): void
    {
        $this->alertCounts = ['open' => 2, 'acknowledged' => 1, 'resolved' => 9];
        $this->alertRows = [
            self::alert(1),
            self::alert(2, ['series' => 'bot:<img src=x onerror=alert(1)>', 'alert_type' => 'spike', 'observed' => '250',
                'expected' => '40', 'window_hours' => 3]),
        ];
        $card = $this->alertsCard();
        $html = $this->renderTemplate($card, 'learn/alerts_card.phtml');

        $this->assertStringContainsString('GPTBot: Stopped', $html);
        $this->assertStringContainsString('No requests in the last 1 hour(s); normally about 43 (usual range 30 to 55).', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;: Unusual spike', $html);
        $this->assertStringContainsString('250 requests in the last 3 hour(s); normally about 40', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('open alerts, 1 acknowledged', $html);
        $this->assertStringContainsString('Open Alerts (3)', $html);
        $this->assertSame([null], $this->listOpenStores, 'all store views');
    }

    public function testAlertsCardFiltersBySelectedStore(): void
    {
        $this->requestParams['store'] = '2';
        $this->alertRows = [self::alert(1, ['store_id' => 1])];
        $this->assertSame([], $this->alertsCard()->getOpenAlerts());
        $this->assertSame([2], $this->listOpenStores);
    }

    public function testAlertsCardExplainsWhyItIsQuiet(): void
    {
        $this->currentModels['baselines:1'] = self::modelRow('baselines', 1, 'learning', ['needed' => 12]);
        $html = $this->renderTemplate($this->alertsCard(), 'learn/alerts_card.phtml');
        $this->assertStringContainsString(
            'Alerts start once normal levels are learned. Learning - needs 12 more days of data.',
            $html
        );

        $this->currentModels['baselines:1'] = self::modelRow('baselines', 2, 'active');
        $this->assertSame('', $this->alertsCard()->getQuietReason());
        $html = $this->renderTemplate($this->alertsCard(), 'learn/alerts_card.phtml');
        $this->assertStringContainsString('Nothing unusual.', $html);

        $this->switches['alertsEnabled'] = false;
        $this->assertSame('Alerts are switched off in the configuration.', $this->alertsCard()->getQuietReason());
    }

    public function testCardCountsFollowTheStoreFilter(): void
    {
        $this->requestParams['store'] = '2';
        $this->alertsCard()->getCounts();
        $this->assertSame([2], $this->countStores);
    }

    // ------------------------------------------------------------------ hidden traffic card

    public function testConfirmedAndEstimateStaySeparateAndAreNeverSummed(): void
    {
        $this->estimates[1] = ['status' => 'active', 'needed' => 0, 'confirmed' => 120, 'estimated' => 30.4,
            'low' => 18.6, 'high' => 44.2, 'has_range' => true, 'days' => [], 'sources' => [
                ['source_code' => 'chatgpt', 'confirmed' => 100, 'estimated' => 25.0, 'est_low' => 15.0, 'est_high' => 36.0],
                ['source_code' => 'all', 'confirmed' => 120, 'estimated' => 30.4, 'est_low' => 18.6, 'est_high' => 44.2],
            ]];
        $this->estimates[2] = ['status' => 'learning', 'needed' => 8, 'confirmed' => 7, 'estimated' => 99.0,
            'low' => 0.0, 'high' => 0.0, 'days' => [], 'sources' => []];

        $card = $this->hiddenCard();
        $summary = $card->getSummary();
        $html = $this->renderTemplate($card, 'learn/hidden_traffic_card.phtml');

        // confirmed = 120 + 7; the estimate comes only from the active store view 1 (30.4 -> 30, 18.6 -> 18, 44.2 -> 45)
        $this->assertSame(127, $summary['confirmed']);
        $this->assertSame(30, $summary['estimated']);
        $this->assertSame(18, $summary['low']);
        $this->assertSame(45, $summary['high']);
        $this->assertSame('active', $summary['status']);
        $this->assertCount(1, $summary['sources'], 'the "all" row is not a source');
        $this->assertSame(['name' => 'ChatGPT', 'confirmed' => 100, 'estimated' => 25], $summary['sources'][0], 'sources have no range');
        $this->assertTrue($summary['has_range']);
        $this->assertStringContainsString('about 25 hidden (no range per source)', $html);
        $this->assertStringContainsString('>127<', $html);
        $this->assertStringContainsString('about 30', $html);
        $this->assertStringContainsString('estimated hidden AI visits, likely 18 to 45', $html);
        $this->assertStringNotContainsString('157', $html, 'confirmed + estimate must never be shown');
        $this->assertStringContainsString('never added to confirmed visits', $html);
    }

    /**
     * Regression (re-verifier H-B1): ranges cannot be added up, so a period without its own range (several model
     * versions, or several store views with an estimate) shows the estimate with "range not available".
     */
    public function testRangeIsShownOnlyWhenOneStoreViewHasItsOwnRange(): void
    {
        $this->estimates[1] = ['status' => 'active', 'needed' => 0, 'confirmed' => 50, 'estimated' => 12.2,
            'low' => 12.2, 'high' => 12.2, 'has_range' => false, 'covered_days' => 30, 'days' => [], 'sources' => []];
        $card = $this->hiddenCard();
        $summary = $card->getSummary();
        $html = $this->renderTemplate($card, 'learn/hidden_traffic_card.phtml');
        $this->assertSame([false, 12, 12, 12], [$summary['has_range'], $summary['estimated'], $summary['low'], $summary['high']]);
        $this->assertStringContainsString('range not available for this period', $html);
        $this->assertStringNotContainsString('visits, likely', $html);

        // Two store views, each with its own range: the sum has none
        $this->estimates[1]['has_range'] = true;
        $this->estimates[1]['low'] = 5.0;
        $this->estimates[1]['high'] = 20.0;
        $this->estimates[2] = $this->estimates[1];
        $two = $this->hiddenCard()->getSummary();
        $this->assertSame([false, 24, 24, 24], [$two['has_range'], $two['estimated'], $two['low'], $two['high']]);
    }

    public function testNotReliableEstimateShowsNoNumber(): void
    {
        $this->estimates[1] = ['status' => 'active', 'needed' => 0, 'confirmed' => 50, 'estimated' => 120.0,
            'low' => 120.0, 'high' => 120.0, 'has_range' => false, 'reliable' => false, 'covered_days' => 7,
            'days' => [], 'sources' => [['source_code' => 'chatgpt', 'confirmed' => 5, 'estimated' => 100.0]]];
        $card = $this->hiddenCard();
        $html = $this->renderTemplate($card, 'learn/hidden_traffic_card.phtml');
        $this->assertFalse($card->getSummary()['reliable']);
        $this->assertStringContainsString('Estimate not reliable for this period: direct traffic arrives in bursts that coincide with AI fetches.', $html);
        $this->assertStringNotContainsString('about 120', $html);
        $this->assertStringNotContainsString('about 100 hidden', $html, 'no source numbers either');
    }

    public function testLearningShowsWhatIsNeededSmallestFirst(): void
    {
        $this->estimates[1] = ['status' => 'learning', 'needed' => 21, 'confirmed' => 9];
        $this->estimates[2] = ['status' => 'learning', 'needed' => 14, 'confirmed' => 3];
        $card = $this->hiddenCard();
        $html = $this->renderTemplate($card, 'learn/hidden_traffic_card.phtml');

        $this->assertSame(14, $card->getSummary()['needed']);
        $this->assertStringContainsString('Learning - needs 14 more matched AI visits', $html);
        $this->assertStringContainsString('>12<', $html);
        $this->assertStringNotContainsString('about ', $html);
    }

    public function testDisabledEstimateSaysSoAndPeriodFollowsTheDashboard(): void
    {
        $this->switches['hiddenEnabled'] = false;
        $this->requestParams['period'] = '7';
        $card = $this->hiddenCard();
        $html = $this->renderTemplate($card, 'learn/hidden_traffic_card.phtml');

        $this->assertSame(7, $card->getDays());
        $range = DateRange::fromInput('7');
        $this->assertSame(array_fill(0, 2, $range->from() . '..' . $range->to()), $this->estimateRanges);
        $this->assertStringContainsString('experimental and switched off by default', $html);
        $this->assertStringContainsString($range->from() . ' to ' . $range->to() . ' (UTC).', $html);
    }

    /**
     * Regression (deep test F2-1): a custom dashboard range is passed through as it is, and a range the model
     * never covered says so instead of showing the numbers of another period.
     */
    public function testCustomRangeIsUsedAndUncoveredRangeHasNoEstimate(): void
    {
        $this->requestParams['period'] = 'custom';
        $this->requestParams['from'] = '2026-10-01';
        $this->requestParams['to'] = '2026-10-10';
        $this->estimates[1] = ['status' => 'active', 'confirmed' => 42, 'estimated' => 0.0, 'low' => 0.0,
            'high' => 0.0, 'covered_days' => 0, 'sources' => []];
        $card = $this->hiddenCard();
        $html = $this->renderTemplate($card, 'learn/hidden_traffic_card.phtml');

        $this->assertContains('2026-10-01..2026-10-10', $this->estimateRanges);
        $this->assertSame([0, 10], [$card->getSummary()['covered_days'], $card->getSummary()['range_days']]);
        $this->assertStringContainsString('>42<', $html);
        $this->assertStringContainsString('No estimate for this date range.', $html);
        $this->assertStringNotContainsString('about 0', $html);
    }

    public function testPartlyCoveredRangeSaysHowManyDaysTheEstimateCovers(): void
    {
        $this->requestParams['period'] = '7';
        $this->estimates[1] = ['status' => 'active', 'confirmed' => 9, 'estimated' => 3.0, 'low' => 1.0,
            'high' => 5.0, 'covered_days' => 6, 'sources' => []];
        $html = $this->renderTemplate($this->hiddenCard(), 'learn/hidden_traffic_card.phtml');

        $this->assertStringContainsString('about 3', $html);
        $this->assertStringContainsString('The estimate covers 6 of the 7 days in this range.', $html);
    }

    public function testSelectedStoreOnlyAndHostileSourceNamesEscaped(): void
    {
        $this->requestParams['store'] = '2';
        $this->estimates[2] = ['status' => 'active', 'confirmed' => 5, 'estimated' => 2.0, 'low' => 1.0, 'high' => 3.0,
            'sources' => ['<b>x</b>' => ['confirmed' => 1, 'estimated' => 2.0, 'low' => 1.0, 'high' => 3.0]]];
        $this->estimates[1] = ['status' => 'active', 'confirmed' => 1000, 'estimated' => 500.0, 'low' => 1.0, 'high' => 900.0];
        $card = $this->hiddenCard();
        $html = $this->renderTemplate($card, 'learn/hidden_traffic_card.phtml');

        $this->assertSame(5, $card->getSummary()['confirmed']);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
    }

    // ------------------------------------------------------------------ what matters card

    public function testWhatMattersListsStrongFeaturesEscaped(): void
    {
        $this->matters[1] = [
            ['feature' => 'sd_complete', 'beta' => 0.42, 'low' => 0.2, 'high' => 0.6,
                'text' => 'Products with complete structured data get about 2x more AI fetches here <script>'],
            ['feature' => 'noindex', 'beta' => -0.2, 'low' => -0.3, 'high' => -0.1, 'text' => ''],
        ];
        $card = $this->mattersCard();
        $html = $this->renderTemplate($card, 'learn/what_matters_card.phtml');

        $this->assertCount(2, $card->getItems());
        $this->assertFalse($card->getItems()[1]['positive']);
        $this->assertSame('Indexable (no noindex)', $card->getItems()[1]['text']);
        $this->assertStringContainsString('about 2x more AI fetches here &lt;script&gt;', $html);
        $this->assertStringContainsString('Complete structured data', $html);
        $this->assertStringContainsString('panth_aivisibility/readiness/index', $html);
    }

    public function testWhatMattersEmptyStatesAndLinks(): void
    {
        $this->currentModels['readiness:1'] = self::modelRow('readiness', 1, 'learning', ['needed' => 150]);
        $this->assertSame('Learning - needs 150 more data points', $this->mattersCard()->getEmptyText());

        $this->currentModels['readiness:1'] = self::modelRow('readiness', 2, 'active');
        $this->assertStringContainsString('No product feature stands out', $this->mattersCard()->getEmptyText());

        $this->assertFalse($this->mattersCard(['hide_page_link' => true])->showPageLink());
        $this->aclAllowed = false;
        $card = $this->mattersCard();
        $this->assertSame('', $card->getReadinessUrl());
        $this->assertStringNotContainsString('readiness/index', $this->renderTemplate($card, 'learn/what_matters_card.phtml'));
    }
}
