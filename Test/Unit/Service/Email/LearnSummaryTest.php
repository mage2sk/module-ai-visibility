<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Email;

use Magento\Framework\DataObject;
use Magento\Framework\Escaper;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\AlertRepositoryInterface;
use Panth\AiVisibility\Api\HiddenTrafficEstimatorInterface;
use Panth\AiVisibility\Api\ReadinessModelInterface;
use Panth\AiVisibility\Api\SourceClassifierInterface;
use Panth\AiVisibility\Service\Email\LearnSummary;
use Panth\AiVisibility\Service\Email\WeeklySummaryFormatter;
use Panth\AiVisibility\Service\Report\BotDirectory;
use Panth\AiVisibility\Service\Report\CatalogLookup;
use Panth\AiVisibility\ViewModel\Learn\LearnPresenter;
use PHPUnit\Framework\TestCase;

/**
 * 1.2 weekly email sections: data (LearnSummary) and their escaped HTML / text (WeeklySummaryFormatter).
 */
class LearnSummaryTest extends TestCase
{
    private array $estimates = [];

    private array $scores = [];

    private array $matters = [];

    private array $openAlerts = [];

    private array $estimateArgs = [];

    private function summary(): LearnSummary
    {
        $alerts = $this->createStub(AlertRepositoryInterface::class);
        $alerts->method('counts')->willReturn(['open' => 2, 'acknowledged' => 1, 'resolved' => 40]);
        $alerts->method('listOpen')->willReturnCallback(fn (?int $s, int $limit): array => array_slice($this->openAlerts, 0, $limit));
        $hidden = $this->createStub(HiddenTrafficEstimatorInterface::class);
        $hidden->method('latest')->willReturnCallback(function (int $storeId, int $days): array {
            $this->estimateArgs[] = [$storeId, $days];
            return $this->estimates[$storeId] ?? ['status' => 'learning', 'needed' => 0, 'confirmed' => 0];
        });
        $readiness = $this->createStub(ReadinessModelInterface::class);
        $readiness->method('lowest')->willReturnCallback(fn (int $storeId, int $limit): array => array_slice($this->scores[$storeId] ?? [], 0, $limit));
        $readiness->method('whatMatters')->willReturnCallback(fn (int $storeId): array => $this->matters[$storeId] ?? []);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([
            new DataObject(['id' => 2, 'name' => 'French']),
            new DataObject(['id' => 1, 'name' => 'Default']),
        ]);
        $catalog = $this->createStub(CatalogLookup::class);
        $catalog->method('entityNames')->willReturnCallback(static fn (array $refs, int $storeId): array => [
            'product:' . $refs[0]['entity_id'] => '<i>P' . $refs[0]['entity_id'] . '</i> @' . $storeId,
        ]);
        $bots = $this->createStub(BotDirectory::class);
        $bots->method('describe')->willReturnCallback(static fn (string $c): array => ['name' => $c, 'company' => '', 'category' => '']);
        $presenter = new LearnPresenter($bots, $this->createStub(SourceClassifierInterface::class));
        return new LearnSummary($alerts, $hidden, $readiness, $stores, $catalog, $presenter);
    }

    public function testAlertsSection(): void
    {
        $this->openAlerts = [['series' => 'bot:<script>x</script>', 'alert_type' => 'stopped', 'status' => 'open',
            'window_hours' => 1, 'expected' => '20', 'store_id' => 2]];
        $alerts = $this->summary()->alerts();

        $this->assertSame(3, $alerts['open']);
        // Regression (deep test F5-7): with several store views the email names the store view of each alert.
        $this->assertSame('<script>x</script>: Stopped (French)', $alerts['items'][0]['title']);

        $html = (new WeeklySummaryFormatter(new Escaper()))->templateVars(['alerts' => $alerts], 'Shop', '')['alerts_html'];
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;: Stopped (French)', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('3 alert(s) are open.', $html);
    }

    public function testHiddenSumsStoresButKeepsTheEstimateApart(): void
    {
        $this->estimates[1] = ['status' => 'active', 'confirmed' => 100, 'estimated' => 20.6, 'low' => 10.2, 'high' => 31.1,
            'has_range' => true];
        $this->estimates[2] = ['status' => 'active', 'confirmed' => 50, 'estimated' => 5.0, 'low' => 2.9, 'high' => 8.0,
            'has_range' => true];
        $hidden = $this->summary()->hidden(7);

        // 20.6 + 5.0 = 25.6 -> 26; two store views' ranges cannot be added up: no range (re-verifier H-B1)
        $this->assertSame(['active' => true, 'needed' => 0, 'confirmed' => 150, 'estimated' => 26, 'low' => 26, 'high' => 26,
            'covered' => true, 'has_range' => false, 'reliable' => true, 'covered_days' => 7, 'days' => 7], $hidden);
        $this->assertSame([[1, 7], [2, 7]], $this->estimateArgs);

        $formatter = new WeeklySummaryFormatter(new Escaper());
        $this->assertSame(
            '150 confirmed AI visits. Separately, about 26 estimated hidden AI visits (range not available for this period).',
            $formatter->hiddenText($hidden)
        );
        $vars = $formatter->templateVars(['hidden' => $hidden], 'Shop', '');
        $this->assertStringNotContainsString('176', $vars['hidden_html'], 'never summed');
        $text = $formatter->text(['hidden' => $hidden], 'Shop');
        $this->assertStringContainsString('Hidden AI traffic (estimate, not added to any figure above):', $text);
    }

    public function testHiddenRangeOfTheEmailWeekComesFromTheOneStoreViewModel(): void
    {
        $this->estimates[1] = ['status' => 'active', 'confirmed' => 100, 'estimated' => 20.6, 'low' => 10.2, 'high' => 31.1,
            'has_range' => true, 'covered_days' => 7];
        $this->estimates[2] = ['status' => 'learning', 'needed' => 4, 'confirmed' => 50];
        $hidden = $this->summary()->hidden(7);
        $this->assertSame([true, 10, 32, 21], [$hidden['has_range'], $hidden['low'], $hidden['high'], $hidden['estimated']]);
        $this->assertSame(
            '150 confirmed AI visits. Separately, about 21 estimated hidden AI visits (likely 10 to 32).',
            (new WeeklySummaryFormatter(new Escaper()))->hiddenText($hidden)
        );
        // The same store view without its own range for these days (rows of two model versions)
        $this->estimates[1]['has_range'] = false;
        $this->assertSame([false, 21, 21], [
            $this->summary()->hidden(7)['has_range'], $this->summary()->hidden(7)['low'], $this->summary()->hidden(7)['high'],
        ]);
    }

    public function testEmailWeekOnlyPartlyCoveredSaysSoAndShortRunsHaveNoRange(): void
    {
        $formatter = new WeeklySummaryFormatter(new Escaper());
        $base = ['active' => true, 'confirmed' => 40, 'estimated' => 9, 'low' => 9, 'high' => 9, 'covered' => true,
            'reliable' => true, 'has_range' => false, 'days' => 7];
        $this->assertSame(
            '40 confirmed AI visits. Separately, about 9 estimated hidden AI visits (range not available for periods shorter than 7 days). The estimate covers only 3 of the 7 days (the model is trained on Mondays).',
            $formatter->hiddenText($base + ['covered_days' => 3])
        );
        $this->assertSame(
            '40 confirmed AI visits. Separately, about 9 estimated hidden AI visits (likely 2 to 20).',
            $formatter->hiddenText(['has_range' => true, 'low' => 2, 'high' => 20, 'covered_days' => 7] + $base)
        );
        $this->assertSame(
            '40 confirmed AI visits. Hidden visits: estimate not reliable for this period: direct traffic arrives in bursts that coincide with AI fetches.',
            $formatter->hiddenText(['reliable' => false, 'covered_days' => 7] + $base)
        );
    }

    public function testHiddenActiveWithoutRowsForTheWeekSaysNoEstimate(): void
    {
        $this->estimates[1] = ['status' => 'active', 'confirmed' => 12, 'estimated' => 0.0, 'covered_days' => 0];
        $hidden = $this->summary()->hidden(7);

        $this->assertTrue($hidden['active']);
        $this->assertFalse($hidden['covered']);
        $this->assertSame(
            '12 confirmed AI visits. Hidden visits: no estimate for these days yet.',
            (new WeeklySummaryFormatter(new Escaper()))->hiddenText($hidden)
        );
    }

    public function testHiddenLearning(): void
    {
        $this->estimates[1] = ['status' => 'learning', 'needed' => 9, 'confirmed' => 4];
        $this->estimates[2] = ['status' => 'learning', 'needed' => 30, 'confirmed' => 1];
        $hidden = $this->summary()->hidden(500);

        $this->assertFalse($hidden['active']);
        $this->assertSame(9, $hidden['needed']);
        $this->assertSame(5, $hidden['confirmed']);
        $this->assertSame([[1, 90], [2, 90]], $this->estimateArgs, 'days clamped to 90');
        $this->assertSame(
            '5 confirmed AI visits. Hidden visits: learning - needs 9 more matched AI visits.',
            (new WeeklySummaryFormatter(new Escaper()))->hiddenText($hidden)
        );
    }

    public function testReadinessLowestOverStoresAndWhatMatters(): void
    {
        $this->scores[1] = [['product_id' => 5, 'score' => 30, 'missing' => ['reviews']], ['product_id' => 6, 'score' => 70, 'missing' => []]];
        $this->scores[2] = [['product_id' => 7, 'score' => 10, 'missing' => ['sd_complete', 'image_alt']], ['product_id' => 8, 'score' => 20, 'missing' => []]];
        $this->matters[2] = [['feature' => 'sd_complete', 'text' => 'Structured data <b>matters</b>']];
        $readiness = $this->summary()->readiness();

        $this->assertSame(['<i>P7</i> @2', '<i>P8</i> @2', '<i>P5</i> @1'], array_column($readiness['products'], 'name'));
        $this->assertSame('Complete structured data (price, availability, brand, GTIN), Image alt texts', $readiness['products'][0]['missing']);
        $this->assertSame('Structured data <b>matters</b>', $readiness['matters']);

        $formatter = new WeeklySummaryFormatter(new Escaper());
        $html = $formatter->templateVars(['readiness' => $readiness], 'Shop', '')['readiness_html'];
        $this->assertStringContainsString('&lt;i&gt;P7&lt;/i&gt;', $html);
        $this->assertStringContainsString('10 / 100', $html);
        $this->assertStringContainsString('Structured data &lt;b&gt;matters&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<i>', $html);
        $this->assertStringContainsString('What matters on your store: Structured data <b>matters</b>', $formatter->text(['readiness' => $readiness], 'Shop'));
    }

    public function testEmptySectionsHaveFriendlyText(): void
    {
        $vars = (new WeeklySummaryFormatter(new Escaper()))->templateVars([], 'Shop', '');
        $this->assertStringContainsString('No open alerts', $vars['alerts_html']);
        $this->assertStringContainsString('Hidden visits: not estimated yet.', $vars['hidden_html']);
        $this->assertStringContainsString('No product scores yet.', $vars['readiness_html']);
    }

    public function testTemplateHasTheNewSectionsAndNoExternalResources(): void
    {
        $tpl = (string)file_get_contents(dirname(__DIR__, 4) . '/view/frontend/email/weekly_summary.html');
        foreach (['alerts_html', 'hidden_html', 'readiness_html'] as $var) {
            $this->assertStringContainsString('{{var ' . $var . '|raw}}', $tpl);
            $this->assertStringContainsString('"var ' . $var . '|raw"', $tpl);
        }
        $this->assertStringNotContainsStringIgnoringCase('<img', $tpl);
        $this->assertDoesNotMatchRegularExpression('#(src|href)\s*=\s*["\']?https?://#i', $tpl);
    }
}
