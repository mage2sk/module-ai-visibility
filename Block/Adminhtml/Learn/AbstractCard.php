<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Block\Adminhtml\Learn;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Panth\AiVisibility\ViewModel\Learn\LearnPresenter;

/**
 * Shared base of the 1.2 "Learn" blocks: store view filter, memoised reads that never break the page.
 *
 * The dashboard filter "store" (GET, 0 = all store views) is reused. Learned models are kept per store
 * view, so "All store views" shows the models of the default store view and says so.
 */
abstract class AbstractCard extends Template
{
    /**
     * @var array<string, mixed>
     */
    private array $memo = [];

    /**
     * @param Context $context
     * @param LearnPresenter $presenter
     * @param array $data
     */
    public function __construct(
        Context $context,
        protected readonly LearnPresenter $presenter,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Wording helper for the template
     *
     * @return LearnPresenter
     */
    public function getPresenter(): LearnPresenter
    {
        return $this->presenter;
    }

    /**
     * Store views: id => "Website / Store view"
     *
     * @return array<int, string>
     */
    public function getStoreOptions(): array
    {
        return $this->memo('storeOptions', function (): array {
            $options = [];
            foreach ($this->_storeManager->getStores() as $store) {
                $name = (string)$store->getName();
                try {
                    $website = (string)$store->getWebsite()->getName();
                } catch (\Throwable $e) {
                    $website = '';
                }
                $options[(int)$store->getId()] = $website !== '' ? $website . ' / ' . $name : $name;
            }
            ksort($options);
            return $options;
        });
    }

    /**
     * Selected store view (0 = all store views); unknown or invalid ids fall back to 0
     *
     * @return int
     */
    public function getStoreId(): int
    {
        return $this->memo('storeId', function (): int {
            $value = $this->getRequest()->getParam('store', 0);
            if (!is_scalar($value) || is_bool($value) || !ctype_digit(trim((string)$value))) {
                return 0;
            }
            $storeId = (int)trim((string)$value);
            return isset($this->getStoreOptions()[$storeId]) ? $storeId : 0;
        }, 0);
    }

    /**
     * Store view whose learned models are shown: the selected one, else the default store view
     *
     * @return int
     */
    public function getModelStoreId(): int
    {
        return $this->memo('modelStoreId', function (): int {
            if ($this->getStoreId() > 0) {
                return $this->getStoreId();
            }
            $default = $this->_storeManager->getDefaultStoreView();
            if ($default !== null && (int)$default->getId() > 0) {
                return (int)$default->getId();
            }
            $ids = array_keys($this->getStoreOptions());
            return $ids === [] ? 0 : (int)$ids[0];
        }, 0);
    }

    /**
     * Store view ids a store-wide figure is summed over: the selected one, else every store view
     *
     * @return int[]
     */
    public function getScopeStoreIds(): array
    {
        if ($this->getStoreId() > 0) {
            return [$this->getStoreId()];
        }
        return array_map('intval', array_keys($this->getStoreOptions()));
    }

    /**
     * Name of a store view ('' when unknown)
     *
     * @param int $storeId
     * @return string
     */
    public function getStoreLabel(int $storeId): string
    {
        return $this->getStoreOptions()[$storeId] ?? '';
    }

    /**
     * Whether more than one store view exists (store names are then shown)
     *
     * @return bool
     */
    public function hasManyStores(): bool
    {
        return count($this->getStoreOptions()) > 1;
    }

    /**
     * Whether the admin has an ACL resource
     *
     * @param string $resource
     * @return bool
     */
    public function isAllowed(string $resource): bool
    {
        try {
            return $this->_authorization->isAllowed($resource);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * UTC 'Y-m-d H:i:s' as "Y-m-d H:i UTC" ('' when empty or invalid)
     *
     * @param mixed $utc
     * @return string
     */
    public function formatUtc($utc): string
    {
        if (!is_string($utc) || trim($utc) === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->format('Y-m-d H:i') . ' UTC';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Whole number with thousands separators
     *
     * @param int|float $value
     * @return string
     */
    public function formatNumber($value): string
    {
        return number_format((float)$value);
    }

    /**
     * Compute a value once per block; a failure is logged and replaced by $fallback
     *
     * @param string $key
     * @param callable $callback
     * @param mixed $fallback
     * @return mixed
     */
    protected function memo(string $key, callable $callback, $fallback = [])
    {
        if (!array_key_exists($key, $this->memo)) {
            try {
                $this->memo[$key] = $callback();
            } catch (\Throwable $e) {
                $this->_logger->warning('[Panth_AiVisibility] ' . static::class . ' ' . $key . ': ' . $e->getMessage());
                $this->memo[$key] = $fallback;
            }
        }
        return $this->memo[$key];
    }
}
