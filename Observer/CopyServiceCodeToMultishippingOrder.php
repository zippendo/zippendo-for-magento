<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Zippendo\Shipping\Model\ServicePoint\OrderServiceCode;

/**
 * On `checkout_type_multishipping_create_orders_single`: multishipping saves one order per address without
 * `sales_model_service_quote_submit_before`, and has no picker, so a service-point method gets the bare rate even when
 * the quote still holds a point chosen on the one-page checkout. Needs nothing from Magento_Multishipping: without the
 * module the event is never dispatched.
 */
class CopyServiceCodeToMultishippingOrder implements ObserverInterface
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
     * Gives the multishipping order its service code without a point: that checkout has no picker.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getData('order');
        if ($order instanceof Order) {
            $this->serviceCode->write($order, null);
        }
    }
}
