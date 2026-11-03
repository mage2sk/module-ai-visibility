<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Test\Unit\Observer;

use Magento\Framework\Event\Observer;
use Panth\AiVisibility\Observer\ClearAgentCookie;
use Panth\AiVisibility\Service\Agent\AgentCookie;
use PHPUnit\Framework\TestCase;

/**
 * The browser agent cookie is deleted on customer logout.
 */
class ClearAgentCookieTest extends TestCase
{
    public function testLogoutClearsTheAgentCookie(): void
    {
        $cookie = $this->createMock(AgentCookie::class);
        $cookie->expects($this->once())->method('clear');
        $cookie->expects($this->never())->method('touch');
        (new ClearAgentCookie($cookie))->execute(new Observer());
    }

    public function testRegisteredOnCustomerLogoutInTheStorefront(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/etc/frontend/events.xml');
        $observers = $xml->xpath('//event[@name="customer_logout"]/observer');
        $this->assertCount(1, $observers);
        $this->assertSame(ClearAgentCookie::class, (string)$observers[0]['instance']);
        $this->assertSame('panth_aiv_clear_agent_cookie', (string)$observers[0]['name']);
    }
}
