<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Model\Learn;

use Magento\Framework\App\RequestInterface;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;

/**
 * Request parameter checks of the model Reset / Roll back actions.
 */
class ModelRequest
{
    /**
     * Model code from "model", null unless it is one of ModelStoreInterface::MODEL_CODES
     *
     * @param RequestInterface $request
     * @return string|null
     */
    public static function modelCode(RequestInterface $request): ?string
    {
        $value = $request->getParam('model');
        if (!is_string($value)) {
            return null;
        }
        return in_array($value, ModelStoreInterface::MODEL_CODES, true) ? $value : null;
    }

    /**
     * Store view id from "store" (digits only, an existing store view), else null
     *
     * @param RequestInterface $request
     * @param StoreManagerInterface $storeManager
     * @return int|null
     */
    public static function storeId(RequestInterface $request, StoreManagerInterface $storeManager): ?int
    {
        $value = self::digits($request->getParam('store'));
        if ($value === null) {
            return null;
        }
        try {
            foreach ($storeManager->getStores() as $store) {
                if ((int)$store->getId() === $value) {
                    return $value;
                }
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    /**
     * Dashboard route params that keep the store view filter ("filter_store"), or []
     *
     * @param RequestInterface $request
     * @return array
     */
    public static function dashboardParams(RequestInterface $request): array
    {
        $value = self::digits($request->getParam('filter_store'));
        return $value === null || $value === 0 ? [] : ['store' => $value];
    }

    /**
     * Non-negative integer of at most 10 digits, else null
     *
     * @param mixed $value
     * @return int|null
     */
    private static function digits($value): ?int
    {
        if (!is_scalar($value) || is_bool($value)) {
            return null;
        }
        $value = trim((string)$value);
        if ($value === '' || strlen($value) > 10 || !ctype_digit($value)) {
            return null;
        }
        return (int)$value;
    }
}
