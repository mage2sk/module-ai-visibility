<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Controller\Adminhtml\Readiness;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Model\Learn\ModelRequest;
use Panth\AiVisibility\Service\Export\CsvWriter;
use Panth\AiVisibility\Service\Export\ReportExporter;
use Psr\Log\LoggerInterface;

/**
 * CSV of the AI readiness list of a store view (GET).
 *
 * Parameters: store = store view id (default: the default store view), bom=0 leaves out the UTF-8 byte order
 * mark. Like the dashboard export, the request must carry a valid admin URL secret key or, when secret keys
 * are switched off, a valid form_key. Text cells are protected against spreadsheet formulas by CsvWriter.
 */
class Export extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Panth_AiVisibility::readiness';

    public const FILE_PREFIX = 'panth-ai-readiness-store-';

    /**
     * @param Context $context
     * @param RawFactory $rawFactory
     * @param ReportExporter $exporter
     * @param CsvWriter $csvWriter
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly RawFactory $rawFactory,
        private readonly ReportExporter $exporter,
        private readonly CsvWriter $csvWriter,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Send the CSV file, or go back to the AI Readiness page with an error
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        $request = $this->getRequest();
        if (!$this->_backendUrl->useSecretKey() && !$this->_formKeyValidator->validate($request)) {
            $this->messageManager->addErrorMessage(__('Invalid form key. Please refresh the page and try again.'));
            return $this->backToPage();
        }
        $storeId = $request->getParam('store') === null
            ? $this->defaultStoreId()
            : ModelRequest::storeId($request, $this->storeManager);
        if ($storeId === null) {
            $this->messageManager->addErrorMessage(__('Choose an existing store view.'));
            return $this->backToPage();
        }
        $bom = $request->getParam('bom', '1');
        $withBom = !(is_scalar($bom) && (string)$bom === '0');

        try {
            $data = $this->exporter->readiness($storeId);
            $csv = $this->csvWriter->document($data['headers'], $data['rows'], $withBom);
        } catch (\Throwable $e) {
            $this->logger->warning('Panth AI Visibility: readiness CSV export failed: ' . $e->getMessage());
            $this->messageManager->addErrorMessage(__('The export could not be created. Please try again later.'));
            return $this->backToPage();
        }

        $result = $this->rawFactory->create();
        $result->setHttpResponseCode(200);
        $result->setHeader('Content-Type', 'text/csv; charset=UTF-8', true);
        $result->setHeader(
            'Content-Disposition',
            'attachment; filename="' . self::fileName($storeId, gmdate('Y-m-d')) . '"',
            true
        );
        $result->setHeader('Content-Length', (string)strlen($csv), true);
        $result->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, private', true);
        $result->setHeader('Pragma', 'no-cache', true);
        $result->setHeader('X-Content-Type-Options', 'nosniff', true);
        $result->setContents($csv);
        return $result;
    }

    /**
     * File name: panth-ai-readiness-store-<id>-<Y-m-d>.csv
     *
     * @param int $storeId
     * @param string $day
     * @return string
     */
    public static function fileName(int $storeId, string $day): string
    {
        return (string)preg_replace('/[^A-Za-z0-9._-]/', '', self::FILE_PREFIX . $storeId . '-' . $day . '.csv');
    }

    /**
     * Id of the default store view, null when there is none
     *
     * @return int|null
     */
    private function defaultStoreId(): ?int
    {
        try {
            $store = $this->storeManager->getDefaultStoreView();
            return $store !== null && (int)$store->getId() > 0 ? (int)$store->getId() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Redirect to the AI Readiness page
     *
     * @return ResultInterface
     */
    private function backToPage(): ResultInterface
    {
        return $this->resultRedirectFactory->create()->setPath('panth_aivisibility/readiness/index');
    }
}
