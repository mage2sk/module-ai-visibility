<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Block;

use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Panth\AiVisibility\Model\Config;

/**
 * Chrome origin trial token for WebMCP: <meta http-equiv="origin-trial" content="TOKEN"> in the page head.
 *
 * Printed only when the module is enabled for the store view, webmcp/enabled = 1 and the store view has a
 * token (Config::webmcpOriginTrialToken(), base64 characters only). The token is public and the same for
 * every visitor, so the output is safe in the full page cache.
 *
 * Layout: block panth.aivisibility.origin_trial in head.additional (view/frontend/layout/default.xml),
 * template Panth_AiVisibility::origin_trial.phtml.
 */
class OriginTrial extends Template
{
    /**
     * @param Context $context
     * @param Config $config
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Token to print for the current store view, '' for none
     *
     * @return string
     */
    public function getToken(): string
    {
        try {
            $storeId = (int)$this->_storeManager->getStore()->getId();
            if (!$this->config->isEnabled($storeId) || !$this->config->webmcpEnabled()) {
                return '';
            }
            return $this->config->webmcpOriginTrialToken($storeId);
        } catch (\Throwable $e) {
            return '';
        }
    }
}
