<?php
/**
 * Copyright © Panth Infotech. All rights reserved.
 */
declare(strict_types=1);

namespace Panth\AiVisibility\Controller\Adminhtml\Model;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Store\Model\StoreManagerInterface;
use Panth\AiVisibility\Api\ModelStoreInterface;
use Panth\AiVisibility\Model\Learn\ModelRequest;
use Panth\AiVisibility\Service\Learning\ModelChangeEffects;
use Panth\AiVisibility\ViewModel\Learn\LearnPresenter;
use Psr\Log\LoggerInterface;

/**
 * Resets a learned model of a store view (POST, form key): every version is retired, built-in defaults
 * apply again at once (ModelChangeEffects: probable-AI cache, readiness scores) and the model re-learns after
 * the 7-day hold. Only a model with an active version can be reset. Real models only.
 */
class Reset extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Panth_AiVisibility::learning';

    /**
     * @param Context $context
     * @param ModelStoreInterface $modelStore
     * @param StoreManagerInterface $storeManager
     * @param LearnPresenter $presenter
     * @param LoggerInterface $logger
     * @param ModelChangeEffects $effects
     */
    public function __construct(
        Context $context,
        private readonly ModelStoreInterface $modelStore,
        private readonly StoreManagerInterface $storeManager,
        private readonly LearnPresenter $presenter,
        private readonly LoggerInterface $logger,
        private readonly ModelChangeEffects $effects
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
        $redirect->setPath('panth_aivisibility/dashboard/index', ModelRequest::dashboardParams($request));

        if (!$this->_formKeyValidator->validate($request)) {
            $this->messageManager->addErrorMessage(
                __('Your session has expired or the form was out of date. Reload the page and try again.')
            );
            return $redirect;
        }
        $code = ModelRequest::modelCode($request);
        $storeId = ModelRequest::storeId($request, $this->storeManager);
        if ($code === null || $storeId === null) {
            $this->messageManager->addErrorMessage(__('Choose a model and a store view.'));
            return $redirect;
        }

        try {
            $current = $this->modelStore->current($code, $storeId);
            if ((string)($current['status'] ?? '') !== ModelStoreInterface::STATUS_ACTIVE) {
                // Resetting a model that is still learning would only delay its training by 7 days
                $this->messageManager->addNoticeMessage(__(
                    '%1 has no learned version yet, so built-in defaults already apply and there is nothing to reset.',
                    $this->presenter->modelLabel($code)
                ));
                return $redirect;
            }
            $retired = $this->modelStore->reset($code, $storeId);
            $this->messageManager->addSuccessMessage(
                $retired > 0
                    ? __(
                        '%1 was reset. Built-in defaults apply for 7 days; after that it learns again.',
                        $this->presenter->modelLabel($code)
                    )
                    : __('%1 had nothing to reset.', $this->presenter->modelLabel($code))
            );
            $note = $retired > 0 ? $this->effects->apply($code, $storeId) : '';
            if ($note !== '') {
                $this->messageManager->addSuccessMessage($note);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] model reset failed: ' . $e->getMessage());
            $this->messageManager->addErrorMessage(
                __('The model could not be reset. Look in var/log/system.log for details and try again.')
            );
        }
        return $redirect;
    }
}
