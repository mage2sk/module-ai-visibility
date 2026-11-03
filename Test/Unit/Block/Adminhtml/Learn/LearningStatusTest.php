<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Block\Adminhtml\Learn;

use Panth\AiVisibility\Block\Adminhtml\Learn\LearningStatus;
use PHPUnit\Framework\TestCase;

class LearningStatusTest extends TestCase
{
    use LearnFixtureTrait;

    private function block(): LearningStatus
    {
        return new LearningStatus($this->blockContext(), $this->learnPresenter(), $this->modelStore(), $this->learnConfig());
    }

    /**
     * @return array<string, array>
     */
    private function rowsByCode(LearningStatus $block): array
    {
        $rows = [];
        foreach ($block->getModels() as $row) {
            $rows[$row['code']] = $row;
        }
        return $rows;
    }

    public function testEveryModelIsListedInOrderWithItsState(): void
    {
        $this->currentModels['baselines:1'] = self::modelRow('baselines', 1, 'learning', ['needed' => 12, 'data_points' => 9]);
        $this->currentModels['hidden:1'] = self::modelRow('hidden', 4, 'active');
        $this->switches['readinessEnabled'] = false;

        $block = $this->block();
        $rows = $this->rowsByCode($block);

        $this->assertSame(['baselines', 'hidden', 'readiness', 'effectiveness'], array_keys($rows));
        $this->assertSame('learning', $rows['baselines']['state']);
        $this->assertSame('Learning - needs 12 more days of data', $rows['baselines']['text']);
        $this->assertSame('active', $rows['hidden']['state']);
        $this->assertSame(4, $rows['hidden']['version']);
        $this->assertSame('2026-11-01 04:50 UTC', $rows['hidden']['trained_at']);
        $this->assertSame('Active: learned from 1,234 data points on this store.', $rows['hidden']['text']);
        $this->assertSame('off', $rows['readiness']['state']);
        $this->assertSame('untrained', $rows['effectiveness']['state']);
        $this->assertNull($rows['effectiveness']['version']);
        $this->assertFalse($rows['effectiveness']['can_reset']);
        $this->assertTrue($rows['hidden']['can_reset']);
        $this->assertFalse($rows['baselines']['can_reset'], 'a model that is still learning offers no Reset');
    }

    public function testReadinessLearningSaysWhatIsMissing(): void
    {
        $this->currentModels['readiness:1'] = self::modelRow('readiness', 1, 'learning', [
            'needed' => 30,
            'metrics' => ['products' => 197, 'fetched_products' => 0, 'needed_products' => 3, 'needed_fetched' => 30],
        ]);
        $this->assertSame(
            'Learning - needs 3 more enabled, visible products and 30 more products fetched by AI search or live bots.',
            $this->rowsByCode($this->block())['readiness']['text']
        );
        $this->currentModels['readiness:1'] = self::modelRow('readiness', 1, 'learning', [
            'needed' => 1,
            'metrics' => ['needed_products' => 0, 'needed_fetched' => 1],
        ]);
        $this->assertSame(
            'Learning - needs 1 more product fetched by AI search or live bots.',
            $this->rowsByCode($this->block())['readiness']['text']
        );
    }

    public function testAllStoreViewsShowsTheFirstStoreViewAndSelectedStoreIsUsed(): void
    {
        $this->currentModels['hidden:2'] = self::modelRow('hidden', 2, 'active', ['store_id' => 2]);
        $this->assertSame(1, $this->block()->getModelStoreId());

        $this->requestParams['store'] = '2';
        $block = $this->block();
        $this->assertSame(2, $block->getModelStoreId());
        $this->assertSame('active', $this->rowsByCode($block)['hidden']['state']);

        $this->requestParams['store'] = '2 OR 1=1';
        $this->assertSame(0, $this->block()->getStoreId());
    }

    public function testRollbackNeedsAnOlderOnceActiveRetiredVersion(): void
    {
        $this->currentModels['readiness:1'] = self::modelRow('readiness', 5, 'active');
        $this->modelHistory['readiness:1'] = [
            self::modelRow('readiness', 5, 'active'),
            self::modelRow('readiness', 4, 'retired', ['activated_at' => null]),
        ];
        $this->assertFalse($this->rowsByCode($this->block())['readiness']['can_rollback'], 'never-active version');

        $this->modelHistory['readiness:1'][] = self::modelRow('readiness', 3, 'retired', ['activated_at' => '2026-10-01 00:00:00']);
        $this->assertTrue($this->rowsByCode($this->block())['readiness']['can_rollback']);
    }

    public function testAfterResetAnyOnceActiveVersionCanBeRestored(): void
    {
        $this->modelHistory['hidden:1'] = [self::modelRow('hidden', 7, 'retired', ['activated_at' => '2026-10-20 00:00:00'])];
        $row = $this->rowsByCode($this->block())['hidden'];
        $this->assertSame('untrained', $row['state']);
        $this->assertFalse($row['can_reset']);
        $this->assertTrue($row['can_rollback']);
    }

    public function testStoredMessageIsPreferredAndEscaped(): void
    {
        $this->currentModels['baselines:1'] = self::modelRow('baselines', 1, 'learning', [
            'needed' => 3,
            'metrics' => ['message' => "<script>alert(1)</script>\nLearning - needs 3 more days"],
        ]);
        $html = $this->renderTemplate($this->block(), 'learn/learning_status.phtml');

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; Learning - needs 3 more days', $html);
    }

    public function testFormsOnlyWithLearningPermissionAndCarryFormKeyAndStore(): void
    {
        $this->currentModels['hidden:1'] = self::modelRow('hidden', 4, 'active');
        $this->requestParams['store'] = '1';
        $html = $this->renderTemplate($this->block(), 'learn/learning_status.phtml');

        $this->assertStringContainsString('panth_aivisibility/model/reset', $html);
        $this->assertStringContainsString('name="form_key" value="fk&quot;&lt;x&gt;"', $html);
        $this->assertStringContainsString('name="model" value="hidden"', $html);
        $this->assertStringContainsString('name="store" value="1"', $html);
        $this->assertStringContainsString('name="filter_store" value="1"', $html);
        $this->assertStringContainsString('method="post"', $html);
        $this->assertStringNotContainsString('model/rollback', $html, 'no rollback target');
        $this->assertContains('Panth_AiVisibility::learning', $this->aclAsked);

        $this->aclAllowed = false;
        $html = $this->renderTemplate($this->block(), 'learn/learning_status.phtml');
        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringContainsString('Hidden AI traffic', $html);
    }

    public function testLearningSwitchedOffShowsNoticeAndEveryModelOff(): void
    {
        $this->switches['learningEnabled'] = false;
        $this->currentModels['hidden:1'] = self::modelRow('hidden', 4, 'active');
        $block = $this->block();
        $html = $this->renderTemplate($block, 'learn/learning_status.phtml');

        $this->assertSame(['off'], array_values(array_unique(array_column($block->getModels(), 'state'))));
        $this->assertStringContainsString('Learning is switched off', $html);
        $this->assertStringContainsString('system_config/edit', $html);
    }

    public function testFailingModelStoreNeverBreaksThePage(): void
    {
        $this->modelStoreFails = true;
        $rows = $this->block()->getModels();
        $this->assertCount(4, $rows);
        $this->assertSame('untrained', $rows[0]['state']);
        $this->assertFalse($rows[0]['can_reset']);
    }

    public function testManyStoresNameTheShownStoreViewEscaped(): void
    {
        $this->requestParams['store'] = '2';
        $html = $this->renderTemplate($this->block(), 'learn/learning_status.phtml');
        $this->assertStringContainsString('Store view: Web / Second &lt;b&gt;View&lt;/b&gt;.', $html);
    }
}
