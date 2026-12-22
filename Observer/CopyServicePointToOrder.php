<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Zippendo\Shipping\Model\ServicePoint\OrderServiceCode;

/**
 * On `sales_model_service_quote_submit_before`, every area (storefront, admin, REST, GraphQL): writes the order's
 * service code with the point the buyer chose on this quote, if any.
 */
class CopyServicePointToOrder implements ObserverInterface
{
    /**
     * Takes the service code writer.
     *
     * @param OrderServiceCode $serviceCode
     */
    public function __construct(
        private readonly OrderServiceCode $serviceCode
    ) {
    }

    /**
     * Writes the order's service code with the point the buyer chose on the quote being submitted.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getData('order');
        $quote = $observer->getEvent()->getData('quote');
        if ($order instanceof Order && $quote instanceof Quote) {
            $this->serviceCode->write($order, $quote);
        }
    }
}
