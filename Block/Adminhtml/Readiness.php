<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Block\Adminhtml;

use Magento\Backend\Block\Template\Context;
use Magento\Backend\Model\UrlInterface as BackendUrlInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Api\ReadinessModelInterface;
use Panth\AiVisibility\Block\Adminhtml\Learn\AbstractCard;
use Panth\AiVisibility\Model\Config;
use Panth\AiVisibility\Service\Report\CatalogLookup;
use Panth\AiVisibility\ViewModel\Learn\LearnPresenter;

/**
 * AI Readiness page (layout block panth_aiv.readiness): the lowest-scoring products of a store view with
 * the features they miss, links to edit them and a CSV download. Scores are the stored weekly scores.
 */
class Readiness extends AbstractCard
{
    public const PAGE_SIZE = 50;
    public const MAX_PAGE = 200;
    public const ACL_PRODUCTS = 'Magento_Catalog::products';

    /**
     * @var string
     */
    protected $_template = 'Panth_AiVisibility::readiness/index.phtml';

    /**
     * @param Context $context
     * @param LearnPresenter $presenter
     * @param ReadinessModelInterface $readiness
     * @param ModelStoreInterface $modelStore
     * @param CatalogLookup $catalogLookup
     * @param Config $config
     * @param array $data
     */
    public function __construct(
        Context $context,
        LearnPresenter $presenter,
        private readonly ReadinessModelInterface $readiness,
        private readonly ModelStoreInterface $modelStore,
        private readonly CatalogLookup $catalogLookup,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $presenter, $data);
    }

    /**
     * Page number (1-based, digits only, at most MAX_PAGE)
     *
     * @return int
     */
    public function getPage(): int
    {
        $value = $this->getRequest()->getParam('p', 1);
        if (!is_scalar($value) || is_bool($value) || !ctype_digit(trim((string)$value))) {
            return 1;
        }
        return max(1, min(self::MAX_PAGE, (int)trim((string)$value)));
    }

    /**
     * Lowest-scoring products of the page: id, name, score, missing feature names, edit URL
     *
     * @return array<int, array{product_id: int, name: string, score: int, missing: string[], edit_url: string,
     *     computed_at: string}>
     */
    public function getRows(): array
    {
        return $this->memo(__FUNCTION__, function (): array {
            $storeId = $this->getModelStoreId();
            $rows = $this->readiness->lowest($storeId, self::PAGE_SIZE + 1, ($this->getPage() - 1) * self::PAGE_SIZE);
            $rows = array_values(array_filter($rows, static fn ($r): bool => is_array($r)
                && (int)($r['product_id'] ?? 0) > 0));
            $refs = array_map(
                static fn (array $r): array => ['entity_type' => 'product', 'entity_id' => (int)$r['product_id']],
                $rows
            );
            $names = $refs === [] ? [] : $this->catalogLookup->entityNames($refs, $storeId);
            $canEdit = $this->isAllowed(self::ACL_PRODUCTS);
            $result = [];
            foreach ($rows as $row) {
                $id = (int)$row['product_id'];
                $result[] = [
                    'product_id' => $id,
                    'name' => (string)($names['product:' . $id] ?? __('Product #%1', $id)),
                    'score' => max(0, min(100, (int)($row['score'] ?? 0))),
                    'missing' => $this->presenter->featureLabels(
                        is_array($row['missing'] ?? null) ? $row['missing'] : []
                    ),
                    'edit_url' => $canEdit ? $this->getUrl('catalog/product/edit', ['id' => $id]) : '',
                    'computed_at' => $this->formatUtc($row['computed_at'] ?? null),
                ];
            }
            return $result;
        });
    }

    /**
     * Rows shown on this page (the extra row only tells whether a next page exists)
     *
     * @return array[]
     */
    public function getPageRows(): array
    {
        return array_slice($this->getRows(), 0, self::PAGE_SIZE);
    }

    /**
     * Whether another page follows
     *
     * @return bool
     */
    public function hasNextPage(): bool
    {
        return count($this->getRows()) > self::PAGE_SIZE && $this->getPage() < self::MAX_PAGE;
    }

    /**
     * Status of the readiness model of the store view in plain words
     *
     * @return array{state: string, text: string}
     */
    public function getModelStatus(): array
    {
        return $this->memo(__FUNCTION__, function (): array {
            $enabled = $this->config->learningEnabled() && $this->config->readinessEnabled();
            $current = $this->modelStore->current(ModelStoreInterface::MODEL_READINESS, $this->getModelStoreId());
            $state = $this->presenter->modelState($current, $enabled);
            $text = $state === LearnPresenter::STATE_ACTIVE
                ? (string)__('Scores use weights learned on this store.')
                : (string)__('Scores use built-in weights.') . ' '
                    . $this->presenter->modelStatusText(ModelStoreInterface::MODEL_READINESS, $current, $enabled);
            return ['state' => $state, 'text' => $text];
        }, ['state' => LearnPresenter::STATE_UNTRAINED, 'text' => '']);
    }

    /**
     * URL of a page of this list
     *
     * @param int $page
     * @return string
     */
    public function getPageUrl(int $page): string
    {
        $query = ['store' => $this->getModelStoreId()];
        if ($page > 1) {
            $query['p'] = $page;
        }
        return $this->getUrl('panth_aivisibility/readiness/index', ['_query' => $query]);
    }

    /**
     * "What matters on your store" card (child block what_matters, escaped by its own template)
     *
     * @return string
     */
    public function getWhatMattersHtml(): string
    {
        try {
            return (string)$this->getChildHtml('what_matters');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Form action of the store view filter (GET)
     *
     * @return string
     */
    public function getFilterUrl(): string
    {
        return $this->getUrl('panth_aivisibility/readiness/index');
    }

    /**
     * CSV download of the whole list of the store view (GET). Admin URLs carry the secret key when it is
     * enabled; stores that switched secret keys off get the form key in the link, which the export
     * controller then requires (same rule as the dashboard ExportLinks block).
     *
     * @return string
     */
    public function getExportUrl(): string
    {
        $query = ['store' => $this->getModelStoreId()];
        if (!($this->_urlBuilder instanceof BackendUrlInterface && $this->_urlBuilder->useSecretKey())) {
            $query['form_key'] = $this->getFormKey();
        }
        return $this->getUrl('panth_aivisibility/readiness/export', ['_query' => $query]);
    }
}
