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
 * Stores "Useful" / "Not useful" feedback on an alert (POST, form key); the repository tunes the
 * sensitivity of that series and alert type.
 */
class Feedback extends Action implements HttpPostActionInterface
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
        $value = $request->getParam('value');
        $value = is_scalar($value) && !is_bool($value) ? trim((string)$value) : '';
        $allowed = [
            (string)AlertRepositoryInterface::FEEDBACK_USEFUL,
            (string)AlertRepositoryInterface::FEEDBACK_NOT_USEFUL,
        ];
        if (!in_array($value, $allowed, true)) {
            $this->messageManager->addErrorMessage(__('Choose "Useful" or "Not useful".'));
            return $redirect;
        }

        try {
            if ($this->alerts->get($alertId) === null) {
                throw new LocalizedException(__('This alert no longer exists.'));
            }
            $this->alerts->setFeedback($alertId, (int)$value);
            $this->messageManager->addSuccessMessage(
                (int)$value === AlertRepositoryInterface::FEEDBACK_USEFUL
                    ? __('Thanks. Alerts of this kind for this series become a little more sensitive.')
                    : __('Thanks. Alerts of this kind for this series become less sensitive.')
            );
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] alert feedback failed: ' . $e->getMessage());
            $this->messageManager->addErrorMessage(
                __('The feedback could not be saved. Look in var/log/system.log for details and try again.')
            );
        }
        return $redirect;
    }
}
