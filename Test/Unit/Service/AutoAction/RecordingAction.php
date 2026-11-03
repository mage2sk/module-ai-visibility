<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\AutoAction;

use Panth\AiVisibility\Api\AutoActionInterface;

/**
 * Auto-action test double that records every call
 */
class RecordingAction implements AutoActionInterface
{
    /**
     * @var string[]
     */
    public array $calls = [];

    /**
     * [rec_id, limit, dryRun] per execute()
     *
     * @var array<int, array>
     */
    public array $executeArgs = [];

    /**
     * @var array<int, array>
     */
    public array $undoArgs = [];

    /**
     * Availability per store view (missing = available)
     *
     * @var array<int, bool>
     */
    public array $available = [];

    /**
     * Recommendation IDs whose execute() throws
     *
     * @var int[]
     */
    public array $throwFor = [];

    public bool $undoThrows = false;

    /**
     * @var array
     */
    public array $undoResult = ['undone' => 0, 'kept' => 0, 'message' => ''];

    /**
     * Called during each execute()
     *
     * @var callable|null
     */
    public $onExecute = null;

    /**
     * @param array $payload Returned by execute()
     * @param string $code Rule code
     */
    public function __construct(
        private readonly array $payload = ['items' => 1, 'subjects' => ['1']],
        private readonly string $code = 'never_crawled_products'
    ) {
    }

    /**
     * @inheritdoc
     */
    public function ruleCode(): string
    {
        return $this->code;
    }

    /**
     * @inheritdoc
     */
    public function label(): string
    {
        return 'Recording action';
    }

    /**
     * @inheritdoc
     */
    public function isAvailable(int $storeId): bool
    {
        $this->calls[] = 'isAvailable';
        return $this->available[$storeId] ?? true;
    }

    /**
     * @inheritdoc
     */
    public function execute(array $recommendation, int $limit, bool $dryRun): array
    {
        $this->calls[] = 'execute';
        $this->executeArgs[] = [(int)($recommendation['rec_id'] ?? 0), $limit, $dryRun];
        if (in_array((int)($recommendation['rec_id'] ?? 0), $this->throwFor, true)) {
            throw new \RuntimeException('queue down');
        }
        if ($this->onExecute !== null) {
            ($this->onExecute)();
        }
        return $this->payload;
    }

    /**
     * @inheritdoc
     */
    public function undo(array $payload): array
    {
        $this->calls[] = 'undo';
        $this->undoArgs[] = $payload;
        if ($this->undoThrows) {
            throw new \RuntimeException('queue table gone');
        }
        return $this->undoResult;
    }

    /**
     * Number of execute() calls
     *
     * @return int
     */
    public function executions(): int
    {
        return count($this->executeArgs);
    }
}
