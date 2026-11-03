<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Panth\AiVisibility\Service\Agent\AgentCookie;

/**
 * Deletes the browser agent cookie (panth_aiv_a) on customer_logout.
 *
 * Without this, a different shopper who signs in and orders later in the same browser within the cookie
 * lifetime would get an order with channel "webmcp". Deleting needs no cookie consent and runs whatever
 * the WebMCP settings are (a tag set while the feature was on is removed too). AgentCookie::clear() does
 * nothing when the request has no such cookie and never throws.
 */
class ClearAgentCookie implements ObserverInterface
{
    /**
     * @param AgentCookie $agentCookie
     */
    public function __construct(
        private readonly AgentCookie $agentCookie
    ) {
    }

    /**
     * Delete the agent cookie of the logged out shopper
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        $this->agentCookie->clear();
    }
}
