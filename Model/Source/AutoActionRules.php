<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;
use Panth\AiVisibility\Api\AutoActionRunnerInterface;

/**
 * Fixes that have an auto-action (options of auto_actions/rules): every action registered on the runner.
 */
class AutoActionRules implements OptionSourceInterface
{
    /**
     * @param AutoActionRunnerInterface $runner
     */
    public function __construct(
        private readonly AutoActionRunnerInterface $runner
    ) {
    }

    /**
     * @inheritdoc
     */
    public function toOptionArray(): array
    {
        $options = [];
        foreach ($this->runner->actions() as $code => $action) {
            $options[] = ['value' => (string)$code, 'label' => $action->label()];
        }
        return $options;
    }
}
