<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Api;

/**
 * One safe auto-action for one recommendation rule (registered in di.xml on the runner, item name = rule code).
 */
interface AutoActionInterface
{
    /**
     * Rule code the action fixes (RecommendationRuleInterface::code())
     *
     * @return string
     */
    public function ruleCode(): string;

    /**
     * Admin label (also used by the configuration multiselect)
     *
     * @return string
     */
    public function label(): string;

    /**
     * Whether everything the action needs is installed, enabled and configured for the store view
     *
     * @param int $storeId
     * @return bool
     */
    public function isAvailable(int $storeId): bool;

    /**
     * Apply the fix for an open recommendation (row as RecommendationRepositoryInterface returns it)
     *
     * The payload is stored in panth_aiv_action.auto_payload: at least ['items' => int, 'subjects' => string[]]
     * plus whatever undo() needs.
     *
     * @param array $recommendation
     * @param int $limit Max items to touch (remaining daily limit)
     * @param bool $dryRun Plan only, change nothing
     * @return array
     */
    public function execute(array $recommendation, int $limit, bool $dryRun): array;

    /**
     * Undo what execute() created, as far as possible (kept = items that could not be recalled)
     *
     * @param array $payload
     * @return array{undone: int, kept: int, message: string}
     */
    public function undo(array $payload): array;
}
