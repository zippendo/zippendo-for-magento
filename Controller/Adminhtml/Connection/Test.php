<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Controller\Adminhtml\Connection;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Zippendo\Shipping\Model\ConnectionCheck;

/**
 * The Delivery Methods page's "Test connection" button (POST with the admin form key; the same ACL resource as the
 * page, so whoever can edit the token can test it).
 */
class Test extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Magento_Shipping::carriers';

    /**
     * Takes the JSON result factory and the connection check behind the button.
     *
     * @param Context $context
     * @param JsonFactory $jsonFactory
     * @param ConnectionCheck $connectionCheck
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly ConnectionCheck $connectionCheck
    ) {
        parent::__construct($context);
    }

    /**
     * Runs the connection check for the typed token and the scope being edited, and answers its result.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $request = $this->getRequest();
        $typedToken = $request->getParam('checkout_token');
        $result = $this->connectionCheck->run(
            is_string($typedToken) ? $typedToken : '',
            (int) $request->getParam('website', 0),
            (int) $request->getParam('store', 0)
        );
        return $this->jsonFactory->create()->setData($result);
    }
}
