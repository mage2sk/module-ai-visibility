<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Service\Learning;

use Panth\AiVisibility\Service\Learning\LagModel;
use PHPUnit\Framework\TestCase;

class LagModelTest extends TestCase
{
    public function testLagsUseTheLatestFetchOfALinkedBotOnTheSamePath(): void
    {
        $fetches = [
            'a' => ['chatgpt' => [100, 200, 1000], 'perplexity' => [150]],
            'b' => ['chatgpt' => [205]],
        ];
        $visits = [
            [50, 'a', 'chatgpt'],      // no fetch before the visit
            [160, 'a', 'perplexity'],  // 160 - 150
            [210, 'a', 'chatgpt'],     // latest chatgpt fetch of path a is 200 (b's 205 is another path)
            [500, 'a', 'claude'],      // no claude fetch
            [1000, 'a', 'chatgpt'],    // same second: lag 0
            [2801, 'a', 'chatgpt'],    // 1801 s after the last fetch: outside the 30 minute lookback
            [2800, 'a', 'chatgpt'],    // exactly 1800 s: still matched
            [300, 'c', 'chatgpt'],     // path never fetched
        ];
        $this->assertSame([10, 10, 0, 1800], (new LagModel())->lags($visits, $fetches));
    }

    public function testWindowIsTheType7NinetiethPercentileWithCaptureShare(): void
    {
        // Sorted lags 100 .. 1000: h = 9 x 0.9 = 8.1 -> 900 + 0.1 x (1000 - 900) = 910; 9 of 10 lags <= 910.
        $lags = [1000, 100, 900, 200, 800, 300, 700, 400, 600, 500];
        $this->assertSame(
            ['window' => 910, 'capture' => 0.9, 'matched' => 10, 'p90' => 910.0],
            (new LagModel())->window($lags)
        );
    }

    public function testWindowIsClampedAndCaptureFollowsTheClampedWindow(): void
    {
        $model = new LagModel();
        // [0, 10, 10]: p90 = 10 + 0.8 x 0 = 10 -> clamped up to 30 s; every lag is inside.
        $this->assertSame(['window' => 30, 'capture' => 1.0, 'matched' => 3, 'p90' => 10.0], $model->window([10, 0, 10]));
        $this->assertSame(1800, $model->window([1800, 1800, 1700])['window']);
        // p90 = 1799 + 0.9 x 1 = 1799.9 rounds to 1800 (the upper clamp)
        $this->assertSame(1800, $model->window([1799, 1800])['window']);
        $this->assertSame(['window' => 30, 'capture' => 1.0, 'matched' => 0, 'p90' => null], $model->window([]));
    }

    public function testLatestAtOrBefore(): void
    {
        $this->assertNull(LagModel::latestAtOrBefore([], 5));
        $this->assertNull(LagModel::latestAtOrBefore([10, 20], 9));
        $this->assertSame(10, LagModel::latestAtOrBefore([10, 20], 10));
        $this->assertSame(10, LagModel::latestAtOrBefore([10, 20], 19));
        $this->assertSame(20, LagModel::latestAtOrBefore([10, 20, 30], 29));
        $this->assertSame(30, LagModel::latestAtOrBefore([10, 20, 30], 999));
    }
}
