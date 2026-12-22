<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Model\ServicePointSelection;

/**
 * On `sales_convert_order_to_quote` (the admin's order edit and reorder, `AdminOrder\Create::initFromOrder`): an
 * edited order's replacement keeps the point the buyer chose, unless the admin changes its address or method. A
 * reorder is a new shipment and starts without one, so Zippendo picks the point nearest its address. Never stops the
 * edit: a failure only logs.
 */
class CopyServicePointToQuote implements ObserverInterface
{
    /**
     * Takes the stored choice and the log.
     *
     * @param ServicePointSelection $selection
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ServicePointSelection $selection,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Copies an edited order's point to the quote replacing it; a reorder starts without one.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getData('order');
        $quote = $observer->getEvent()->getData('quote');
        if (!$order instanceof Order || !$quote instanceof Quote || $order->getData('reordered')) {
            return;
        }
        try {
            $this->selection->copyFromOrder($order, $quote);
        } catch (\Throwable $error) {
            $this->logger->warning('The Zippendo service point was not copied to the edited order.', [
                'order' => $order->getIncrementId(),
                'error' => $error::class . ': ' . $error->getMessage(),
            ]);
        }
    }
}
