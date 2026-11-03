<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Controller\Adminhtml\Alert;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Panth\AiVisibility\Api\AlertRepositoryInterface;
use Panth\AiVisibility\Model\Recommendation\RequestParams;
use Psr\Log\LoggerInterface;

/**
 * Marks an open alert as acknowledged (POST, form key). It still resolves by itself after normal hours.
 */
class Acknowledge extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Panth_AiVisibility::alerts';

    /**
     * @param Context $context
     * @param AlertRepositoryInterface $alerts
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly AlertRepositoryInterface $alerts,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritdoc
     */
    public function execute(): ResultInterface
    {
        $request = $this->getRequest();
        $redirect = $this->resultRedirectFactory->create();
        $redirect->setPath('*/*/index', RequestParams::storeRouteParams($request));

        if (!$this->_formKeyValidator->validate($request)) {
            $this->messageManager->addErrorMessage(
                __('Your session has expired or the form was out of date. Reload the page and try again.')
            );
            return $redirect;
        }
        $alertId = RequestParams::positiveInt($request, 'alert_id');
        if ($alertId === null) {
            $this->messageManager->addErrorMessage(__('No alert was selected.'));
            return $redirect;
        }

        try {
            $alert = $this->alerts->get($alertId);
            if ($alert === null) {
                throw new LocalizedException(__('This alert no longer exists.'));
            }
            if ((string)($alert['status'] ?? '') !== AlertRepositoryInterface::STATUS_OPEN) {
                throw new LocalizedException(__('This alert is no longer open.'));
            }
            $this->alerts->acknowledge($alertId);
            $this->messageManager->addSuccessMessage(
                __('The alert is acknowledged. It closes by itself once the series is back to normal.')
            );
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] alert acknowledge failed: ' . $e->getMessage());
            $this->messageManager->addErrorMessage(
                __('The alert could not be updated. Look in var/log/system.log for details and try again.')
            );
        }
        return $redirect;
    }
}
