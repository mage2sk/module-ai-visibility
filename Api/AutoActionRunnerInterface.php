<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Api;

/**
 * Runs the selected auto-actions after the nightly recommendation engine.
 *
 * Only when auto_actions/enabled = 1 (re-checked before every action), the rule is selected in
 * auto_actions/rules and the action isAvailable(). Every action is logged in panth_aiv_action with
 * origin "auto", applied_by "auto" and its payload, and verified like a manual fix.
 */
interface AutoActionRunnerInterface
{
    public const ORIGIN_MANUAL = 'manual';
    public const ORIGIN_AUTO = 'auto';

    /**
     * Value of panth_aiv_action.applied_by for auto-actions
     */
    public const APPLIED_BY_AUTO = 'auto';

    /**
     * Run every eligible auto-action
     *
     * @param bool $dryRun Plan only, change nothing
     * @return array{enabled: bool, actions: array[], items: int, message: string}
     */
    public function run(bool $dryRun = false): array;

    /**
     * Undo an auto-action logged in panth_aiv_action and mark it undone
     *
     * @param int $actionId
     * @return array{undone: int, kept: int, message: string}
     * @throws \Magento\Framework\Exception\LocalizedException unknown action, not an auto-action, or already undone
     */
    public function undo(int $actionId): array;

    /**
     * Registered auto-actions: rule code => action
     *
     * @return array<string, AutoActionInterface>
     */
    public function actions(): array;
}
