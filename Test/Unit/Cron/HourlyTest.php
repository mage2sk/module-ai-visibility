<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Cron;

use Panth\AiVisibility\Api\AlertDetectorInterface;
use Panth\AiVisibility\Api\HourlyRollupInterface;
use Panth\AiVisibility\Cron\Hourly;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class HourlyTest extends TestCase
{
    public function testRollsUpThenDetects(): void
    {
        $order = [];
        $rollup = $this->createStub(HourlyRollupInterface::class);
        $rollup->method('rollHours')->willReturnCallback(function (...$args) use (&$order): int {
            $order[] = ['roll', $args];
            return 1;
        });
        $detector = $this->createStub(AlertDetectorInterface::class);
        $detector->method('detect')->willReturnCallback(function (...$args) use (&$order): array {
            $order[] = ['detect', $args];
            return [];
        });

        (new Hourly($rollup, $detector, $this->createStub(LoggerInterface::class)))->execute();

        $this->assertSame(
            [['roll', [null, null, false]], ['detect', [null, null, false, false]]],
            $order,
            'real slice, latest complete hour'
        );
    }

    public function testFailingRollupStillDetectsAndNothingIsThrown(): void
    {
        $rollup = $this->createStub(HourlyRollupInterface::class);
        $rollup->method('rollHours')->willThrowException(new \RuntimeException('deadlock'));
        $detector = $this->createMock(AlertDetectorInterface::class);
        $detector->expects($this->once())->method('detect')->willThrowException(new \RuntimeException('gone'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('warning');

        (new Hourly($rollup, $detector, $logger))->execute();
    }
}
