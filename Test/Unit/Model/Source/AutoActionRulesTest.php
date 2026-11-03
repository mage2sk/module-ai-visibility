<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Model\Source;

use Panth\AiVisibility\Api\AutoActionRunnerInterface;
use Panth\AiVisibility\Model\Source\AutoActionRules;
use Panth\AiVisibility\Test\Unit\Service\AutoAction\RecordingAction;
use PHPUnit\Framework\TestCase;

class AutoActionRulesTest extends TestCase
{
    public function testOneOptionPerRegisteredAction(): void
    {
        $runner = $this->createStub(AutoActionRunnerInterface::class);
        $runner->method('actions')->willReturn(['never_crawled_products' => new RecordingAction()]);

        $this->assertSame(
            [['value' => 'never_crawled_products', 'label' => 'Recording action']],
            (new AutoActionRules($runner))->toOptionArray()
        );
    }

    public function testNoActionsNoOptions(): void
    {
        $runner = $this->createStub(AutoActionRunnerInterface::class);
        $runner->method('actions')->willReturn([]);
        $this->assertSame([], (new AutoActionRules($runner))->toOptionArray());
    }
}
