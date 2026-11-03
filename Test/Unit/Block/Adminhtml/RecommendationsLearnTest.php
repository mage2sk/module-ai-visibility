<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Block\Adminhtml;

use Panth\AiVisibility\Block\Adminhtml\Recommendations;
use PHPUnit\Framework\TestCase;

/**
 * 1.2 parts of the Recommendations page: effectiveness text, auto-action status (kill switch), badge, undo.
 */
class RecommendationsLearnTest extends TestCase
{
    use RecommendationFixtureTrait;

    private function block(): Recommendations
    {
        return new Recommendations(
            $this->blockContext(),
            $this->dataSource(),
            $this->presenter(),
            $this->fixLinks(),
            $this->bars(),
            $this->moduleConfig(),
            $this->timezone(),
            $this->logger(),
            $this->effectiveness(),
            $this->autoRunner()
        );
    }

    private function render(): string
    {
        return $this->renderTemplate($this->block(), 'recommendation/index.phtml');
    }

    public function testEffectivenessTextFromVerdicts(): void
    {
        $this->verdictStats['bot_404'] = ['helped' => 3, 'no_effect' => 1, 'worse' => 1, 'verified' => 5, 'multiplier' => 1.2];
        $this->openRows = [self::hostileRecommendation()];

        $html = $this->render();

        $this->assertStringContainsString('Worked on this store: 3 of 5 verified fixes. Ranked higher for that.', $html);
    }

    public function testOpenListKeepsTheRepositoryRankingWithoutApplyingTheMultiplierTwice(): void
    {
        // The repository's rank_score already is impact x feedback x multiplier (Ranking): the page must not
        // multiply again, or it would disagree with the dashboard card, the weekly email and auto-actions.
        $this->verdictStats['bot_404'] = ['helped' => 0, 'no_effect' => 3, 'worse' => 1, 'verified' => 4, 'multiplier' => 0.5];
        $this->verdictStats['llms_not_served'] = ['helped' => 5, 'no_effect' => 0, 'worse' => 0, 'verified' => 5, 'multiplier' => 1.5];
        // Applying 0.5 / 1.5 again would give 2 (60), 3 (45), 1 (20).
        $this->openRows = [
            self::hostileRecommendation(2, ['rule_code' => 'parameter_crawl_waste', 'rank_score' => 60.0]),
            self::hostileRecommendation(1, ['rank_score' => 40.0]),
            self::hostileRecommendation(3, ['rule_code' => 'llms_not_served', 'rank_score' => 30.0]),
        ];
        $ids = array_map(static fn (array $r): int => (int)$r['rec_id'], $this->block()->getOpenRecommendations());
        $this->assertSame([2, 1, 3], $ids);
    }

    public function testNoEffectivenessTextWithoutVerdicts(): void
    {
        $this->openRows = [self::hostileRecommendation()];
        $block = $this->block();
        $this->assertSame('', $block->getEffectivenessText(self::hostileRecommendation()));
        $this->assertStringNotContainsString('Worked on this store', $this->render());
    }

    public function testLowerMultiplierSaysRankedLower(): void
    {
        $this->verdictStats['bot_404'] = ['helped' => 0, 'no_effect' => 2, 'worse' => 2, 'verified' => 4, 'multiplier' => 0.5];
        $this->assertSame(
            'Worked on this store: 0 of 4 verified fixes. Ranked lower for that.',
            $this->block()->getEffectivenessText(self::hostileRecommendation())
        );
    }

    public function testNoAutoStatusLineWithoutRegisteredAutoActions(): void
    {
        $this->assertSame(['enabled' => false, 'text' => ''], $this->block()->getAutoActionStatus());
        $this->assertStringNotContainsString('Automatic fixes', $this->render());
    }

    public function testKillSwitchOffIsShown(): void
    {
        $this->autoActionDefs['never_crawled_products'] = ['label' => 'Submit to IndexNow', 'available' => true];
        $this->autoRules = ['never_crawled_products'];

        $status = $this->block()->getAutoActionStatus();
        $html = $this->render();

        $this->assertFalse($status['enabled']);
        $this->assertStringContainsString('global kill switch', $status['text']);
        $this->assertStringContainsString('Automatic fixes off', $html);
    }

    public function testEnabledListsSelectedActionsAndReadiness(): void
    {
        $this->autoEnabled = true;
        $this->autoRules = ['never_crawled_products', 'not_registered'];
        $this->autoActionDefs['never_crawled_products'] = ['label' => 'Submit <b>URLs</b>', 'available' => false];

        $status = $this->block()->getAutoActionStatus();
        $html = $this->render();

        $this->assertTrue($status['enabled']);
        $this->assertStringContainsString('Submit <b>URLs</b> (not ready', $status['text']);
        $this->assertStringContainsString('At most 100 items a day', $status['text']);
        $this->assertStringContainsString('Submit &lt;b&gt;URLs&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>URLs</b>', $html);
    }

    public function testEnabledWithoutSelectedRuleSaysSo(): void
    {
        $this->autoEnabled = true;
        $this->autoActionDefs['never_crawled_products'] = ['label' => 'Submit', 'available' => true];
        $this->assertStringContainsString('no fix is selected', $this->block()->getAutoActionStatus()['text']);
    }

    public function testWillAutoFixNeedsSwitchRuleAndAvailability(): void
    {
        $rec = self::hostileRecommendation(7, ['rule_code' => 'never_crawled_products']);
        $this->autoActionDefs['never_crawled_products'] = ['label' => 'Submit', 'available' => true];
        $this->assertFalse($this->block()->willAutoFix($rec), 'kill switch off');

        $this->autoEnabled = true;
        $this->assertFalse($this->block()->willAutoFix($rec), 'rule not selected');

        $this->autoRules = ['never_crawled_products'];
        $this->assertTrue($this->block()->willAutoFix($rec));

        $this->openRows = [$rec];
        $this->assertStringContainsString('Fixed automatically at the next nightly run', $this->render());

        $this->autoActionDefs['never_crawled_products']['available'] = false;
        $this->assertFalse($this->block()->willAutoFix($rec), 'not available');
    }

    public function testAutoActionRowHasBadgeSummaryAndOwnUndoText(): void
    {
        $this->actionRows = [
            self::action(31, 'pending', null, [
                'origin' => 'auto',
                'applied_by' => 'auto',
                'auto_payload' => json_encode(['items' => 12, 'subjects' => ['1', '2'], 'queue_ids' => [5]]),
            ]),
            self::action(32, 'pending', null, ['origin' => 'manual']),
        ];

        $block = $this->block();
        $html = $this->render();

        $this->assertTrue($block->isAutoAction($this->actionRows[0]));
        $this->assertFalse($block->isAutoAction($this->actionRows[1]));
        $this->assertFalse($block->isAutoAction(['origin' => null]));
        $this->assertSame('automatic fix', $block->getAppliedBy($this->actionRows[0]));
        $this->assertSame('12 items changed automatically', $block->getAutoActionSummary($this->actionRows[0]));
        $this->assertSame('', $block->getAutoActionSummary($this->actionRows[1]));
        $this->assertStringContainsString('>Automatic</span>', $html);
        $this->assertStringContainsString('Requests already sent cannot be recalled', $html);
        $this->assertStringContainsString('Use this when you reverted the change', $html);
        $this->assertSame(2, substr_count($html, 'name="action_id"'));
    }

    public function testBrokenPayloadCountsZeroItems(): void
    {
        $action = self::action(33, 'pending', null, ['origin' => 'auto', 'auto_payload' => '{oops']);
        $this->assertSame('0 items changed automatically', $this->block()->getAutoActionSummary($action));
        $one = self::action(34, 'pending', null, ['origin' => 'auto', 'auto_payload' => ['items' => 1]]);
        $this->assertSame('1 item changed automatically', $this->block()->getAutoActionSummary($one));
    }
}
