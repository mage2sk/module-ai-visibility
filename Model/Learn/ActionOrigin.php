<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Model\Learn;

use Magento\Framework\App\ResourceConnection;
use Panth\AiVisibility\Api\ActionLogInterface;

/**
 * Origin of a logged action (manual | auto), so the Undo action can hand auto-actions to the runner.
 */
class ActionOrigin
{
    /**
     * @param ResourceConnection $resource
     */
    public function __construct(
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * Stored origin of an action, null when the action does not exist
     *
     * @param int $actionId
     * @return string|null
     */
    public function origin(int $actionId): ?string
    {
        $connection = $this->resource->getConnection();
        $origin = $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName(ActionLogInterface::TABLE), ['origin'])
                ->where('action_id = ?', $actionId)
                ->limit(1)
        );
        return $origin === false || $origin === null ? null : (string)$origin;
    }
}
