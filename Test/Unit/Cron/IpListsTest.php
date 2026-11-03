<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Cron;

use Panth\AiVisibility\Api\IpListUpdaterInterface;
use Panth\AiVisibility\Cron\IpLists;
use Panth\AiVisibility\Model\Config;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class IpListsTest extends TestCase
{
    public function testFeatureOffMakesNoRefresh(): void
    {
        $updater = $this->createMock(IpListUpdaterInterface::class);
        $updater->expects($this->never())->method('refresh');
        $config = $this->createStub(Config::class);
        $config->method('ipVerificationEnabled')->willReturn(false);

        (new IpLists($updater, $config, $this->createStub(LoggerInterface::class)))->execute();
    }

    public function testFeatureOnRefreshesOnce(): void
    {
        $updater = $this->createMock(IpListUpdaterInterface::class);
        $updater->expects($this->once())->method('refresh')->with(false)
            ->willReturn(['enabled' => true, 'lists' => [], 'message' => '']);
        $config = $this->createStub(Config::class);
        $config->method('ipVerificationEnabled')->willReturn(true);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        (new IpLists($updater, $config, $logger))->execute();
    }

    public function testNeverThrows(): void
    {
        $updater = $this->createStub(IpListUpdaterInterface::class);
        $updater->method('refresh')->willThrowException(new \RuntimeException('db down'));
        $config = $this->createStub(Config::class);
        $config->method('ipVerificationEnabled')->willReturn(true);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with($this->stringContains('db down'));

        (new IpLists($updater, $config, $logger))->execute();
    }
}
