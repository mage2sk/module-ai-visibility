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
 * Rolls a learned model of a store view back to its previous active version (POST, form key); the restored
 * version is in use at once (ModelChangeEffects: probable-AI cache, readiness scores).
 */
class Rollback extends Action implements HttpPostActionInterface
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
            if (!$this->modelStore->rollback($code, $storeId)) {
                $this->messageManager->addErrorMessage(
                    __('%1 has no earlier version to roll back to.', $this->presenter->modelLabel($code))
                );
                return $redirect;
            }
            $active = $this->modelStore->active($code, $storeId);
            $this->messageManager->addSuccessMessage(__(
                '%1 was rolled back to version %2.',
                $this->presenter->modelLabel($code),
                (int)($active['version'] ?? 0)
            ));
            $note = $this->effects->apply($code, $storeId);
            if ($note !== '') {
                $this->messageManager->addSuccessMessage($note);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[Panth_AiVisibility] model rollback failed: ' . $e->getMessage());
            $this->messageManager->addErrorMessage(
                __('The model could not be rolled back. Look in var/log/system.log for details and try again.')
            );
        }
        return $redirect;
    }
}
