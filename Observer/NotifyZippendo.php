<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Model\OrderNotifier;

/**
 * On `sales_order_save_commit_after`: hands the saved order to the notifier. Catches everything, because the order is
 * committed by now and an exception here would show the buyer or admin an error for an order that exists.
 */
class NotifyZippendo implements ObserverInterface
{
    /**
     * Takes the order notifier and the log.
     *
     * @param OrderNotifier $notifier
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly OrderNotifier $notifier,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Hands the committed order to the notifier; a failure is logged, never thrown.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $orderId = null;
        try {
            $order = $observer->getEvent()->getData('order');
            if (!$order instanceof Order) {
                return;
            }
            $orderId = (int) $order->getEntityId();
            if ($orderId > 0) {
                $this->notifier->notify($orderId, $order->getStoreId());
            }
        } catch (\Throwable $error) {
            $this->logger->warning('Zippendo was not notified of a changed order.', [
                'orderId' => $orderId,
                'error' => $error::class,
            ]);
        }
    }
}
