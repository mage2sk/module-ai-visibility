<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Api;

/**
 * Probability that a direct (no referrer) landing is a hidden AI visit.
 *
 * Used by the visit collector for every no-referrer deep landing it receives (sampled or not). One indexed
 * query per call; never throws (returns null on any problem).
 */
interface ProbableAiInterface
{
    /**
     * Probability 0-1 when a linked live bot fetched the same path within the learned window before $at
     *
     * Null otherwise, also while the hidden model is learning or the feature is off.
     *
     * @param int $storeId
     * @param string $path URL path without query (as stored in panth_aiv_hit.path)
     * @param \DateTimeImmutable $at Landing time
     * @return float|null
     */
    public function probabilityForLanding(int $storeId, string $path, \DateTimeImmutable $at): ?float;
}
