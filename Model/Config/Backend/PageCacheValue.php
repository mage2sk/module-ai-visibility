<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Model\Config\Backend;

use Magento\Framework\App\Config\Value;

/**
 * Config value printed into cached storefront pages: cleans the full page cache when it changes.
 *
 * The visit collector snippet (Block\Collector) and its WebMCP loader config, and the origin trial meta
 * tag, are part of the page HTML, so a full-page-cached page keeps the old setting until the page cache is
 * refreshed. This backend model (master switch, "Track Visits from AI Assistants", the landing sample rate
 * and every WebMCP field) cleans the full_page cache type right after a changed value is saved, from the
 * admin configuration or bin/magento config:set. With Varnish, Magento purges it on the same clean. The
 * parent still invalidates the config cache. Nothing happens when the saved value did not change.
 */
class PageCacheValue extends Value
{
    /**
     * Magento\PageCache\Model\Cache\Type::TYPE_IDENTIFIER (string here: no dependency on Magento_PageCache)
     */
    public const CACHE_TYPE = 'full_page';

    /**
     * @inheritdoc
     */
    public function afterSave()
    {
        if ($this->isValueChanged()) {
            try {
                $this->cacheTypeList->cleanType(self::CACHE_TYPE);
            } catch (\Throwable $e) {
                $this->_logger->warning(
                    '[Panth_AiVisibility] full page cache not cleaned after a config change: ' . $e->getMessage()
                );
            }
        }
        return parent::afterSave();
    }
}
