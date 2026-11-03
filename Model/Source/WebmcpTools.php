<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * Shop tools the storefront can register for browser AI agents through WebMCP (options of webmcp/tools).
 *
 * The codes are the WebMCP tool names used by view/frontend/web/js/webmcp.js, the collector beacon
 * (type "mcp") and panth_aiv_agent_daily.tool. Only add_to_cart changes anything (the shopper's own cart);
 * it is never selected by default.
 */
class WebmcpTools implements OptionSourceInterface
{
    public const TOOL_SEARCH_PRODUCTS = 'search_products';
    public const TOOL_GET_PRODUCT = 'get_product';
    public const TOOL_GET_CART = 'get_cart';
    public const TOOL_ADD_TO_CART = 'add_to_cart';

    /**
     * Every tool, in display and registration order
     */
    public const TOOLS = [
        self::TOOL_SEARCH_PRODUCTS,
        self::TOOL_GET_PRODUCT,
        self::TOOL_GET_CART,
        self::TOOL_ADD_TO_CART,
    ];

    /**
     * Tools selected by default (etc/config.xml): the read-only ones
     */
    public const DEFAULT_TOOLS = [
        self::TOOL_SEARCH_PRODUCTS,
        self::TOOL_GET_PRODUCT,
        self::TOOL_GET_CART,
    ];

    /**
     * Tools that only read (WebMCP annotation readOnlyHint)
     */
    public const READ_ONLY_TOOLS = self::DEFAULT_TOOLS;

    /**
     * Tools that call the store GraphQL endpoint (need Magento_CatalogGraphQl)
     */
    public const GRAPHQL_TOOLS = [
        self::TOOL_SEARCH_PRODUCTS,
        self::TOOL_GET_PRODUCT,
        self::TOOL_ADD_TO_CART,
    ];

    /**
     * @inheritdoc
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => self::TOOL_SEARCH_PRODUCTS, 'label' => __('Search products')],
            ['value' => self::TOOL_GET_PRODUCT, 'label' => __('Product details')],
            ['value' => self::TOOL_GET_CART, 'label' => __('Show cart')],
            ['value' => self::TOOL_ADD_TO_CART, 'label' => __('Add to cart (changes the shopper\'s cart)')],
        ];
    }

    /**
     * Whether a code is a known tool
     *
     * @param string $tool
     * @return bool
     */
    public static function isTool(string $tool): bool
    {
        return in_array($tool, self::TOOLS, true);
    }
}
