<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Controller\Adminhtml\Recommendation;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Panth\AiVisibility\Api\ActionLogInterface;
use Panth\AiVisibility\Api\AutoActionRunnerInterface;
use Panth\AiVisibility\Model\Learn\ActionOrigin;
use Panth\AiVisibility\Model\Recommendation\RequestParams;
use Psr\Log\LoggerInterface;

/**
 * Marks a logged action as undone, so it is never verified (POST, form key).
 *
 * Actions of an auto-action (origin auto) go through AutoActionRunnerInterface::undo(), which also removes
 * what the auto-action created and has not been sent yet; manual actions keep ActionLog::undo().
 */
class Undo extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Panth_AiVisibility::recommendations';

    /**
     * @param Context $context
     * @param ActionLogInterface $actionLog
     * @param LoggerInterface $logger
     * @param AutoActionRunnerInterface $autoActions
     * @param ActionOrigin $actionOrigin
     */
    public function __construct(
        Context $context,
        private readonly ActionLogInterface $actionLog,
        private readonly LoggerInterface $logger,
        private readonly AutoActionRunnerInterface $autoActions,
        private readonly ActionOrigin $actionOrigin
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
        $actionId = RequestParams::positiveInt($request, 'action_id');
        if ($actionId === null) {
            $this->messageManager->addErrorMessage(__('No applied action was selected.'));
            return $redirect;
        }

        try {
            if ($this->actionOrigin->origin($actionId) === AutoActionRunnerInterface::ORIGIN_AUTO) {
                $result = $this->autoActions->undo($actionId);
                $this->messageManager->addSuccessMessage(__(
                    'The automatic fix was undone: %1 item(s) removed, %2 already sent and kept. It will not be verified.',
                    max(0, (int)($result['undone'] ?? 0)),
                    max(0, (int)($result['kept'] ?? 0))
                ));
                return $redirect;
            }
            $this->actionLog->undo($actionId);
            $this->messageManager->addSuccessMessage(
                __('The action was marked as undone. It will not be verified.')
            );
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] action undo failed: ' . $e->getMessage());
            $this->messageManager->addErrorMessage(
                __('The action could not be undone. Look in var/log/system.log for details and try again.')
            );
        }
        return $redirect;
    }
}
