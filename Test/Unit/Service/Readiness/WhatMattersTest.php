<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Readiness;

use Panth\AiVisibility\Api\ProductFeatureExtractorInterface as F;
use Panth\AiVisibility\Service\Readiness\WhatMatters;
use PHPUnit\Framework\TestCase;

/**
 * Plain-language "What matters on your store" rows.
 */
class WhatMattersTest extends TestCase
{
    public function testSentences(): void
    {
        $panel = new WhatMatters();
        $this->assertSame(
            'Products with complete structured data get about 2x more AI fetches here.',
            $panel->sentence(F::FEATURE_SD_COMPLETE, log(2))
        );
        $this->assertSame(
            'Products with long descriptions (300+ words) get about 2.5x more AI fetches here.',
            $panel->sentence(F::FEATURE_DESC_WORDS, log(2.5))
        );
        $this->assertSame('In-stock products get about 20% more AI fetches here.', $panel->sentence(F::FEATURE_IN_STOCK, log(1.2)));
        $this->assertSame(
            'Products that answer bots quickly get about 50% fewer AI fetches here.',
            $panel->sentence(F::FEATURE_BOT_MS, log(0.5))
        );
        $this->assertSame('3', WhatMatters::formatRatio(3.04));
        $this->assertSame('1.8', WhatMatters::formatRatio(1.75));
    }

    public function testDescribeKeepsTheStoredRankingAndSkipsUnknownRows(): void
    {
        $params = [
            'strong' => [F::FEATURE_SD_COMPLETE, F::FEATURE_URL_DEPTH, 'gone', F::FEATURE_REVIEWS],
            'features' => [
                // effect = 0.2 / 0.288539 x 1 = ln 2 -> 2x
                F::FEATURE_SD_COMPLETE => ['beta' => 0.2, 'low' => 0.12, 'high' => 0.28, 'sd' => 0.2 / log(2)],
                // less is better: beta -0.1 per sd 1 over 4 segments -> e = 0.4 -> 49% more
                F::FEATURE_URL_DEPTH => ['beta' => -0.1, 'low' => -0.15, 'high' => -0.05, 'sd' => 1.0],
            ],
        ];
        $rows = (new WhatMatters())->describe($params);

        $this->assertSame([F::FEATURE_SD_COMPLETE, F::FEATURE_URL_DEPTH], array_column($rows, 'feature'));
        $this->assertSame(
            'Products with complete structured data get about 2x more AI fetches here.',
            $rows[0]['text']
        );
        $this->assertSame(0.12, $rows[0]['low']);
        $this->assertSame('Products with short URLs get about 49% more AI fetches here.', $rows[1]['text']);
        $this->assertSame([], (new WhatMatters())->describe([]));
    }
}
