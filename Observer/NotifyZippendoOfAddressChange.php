<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order\Address as OrderAddress;
use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Model\OrderNotifier;
use Zippendo\Shipping\Model\OrderUpdatedAt;

/**
 * On an existing order address's save (the admin's address edit, the REST `PUT /V1/orders/:parent_id`): moves the
 * order's `updated_at` and notifies Zippendo. Magento saves only the address row then, so neither the order's
 * `updated_at`, which Zippendo's pull reads, nor `sales_order_save_commit_after` moves.
 *
 * Listens to `sales_order_address_save_before` to remember which addresses already had a row, and acts on
 * `sales_order_address_save_commit_after` for those only: a new address is saved with its order, which notifies on its
 * own, and by commit time Magento's sales resources have already marked it as not new. One shared instance receives
 * both events. Catches everything, because the address is committed by then.
 */
class NotifyZippendoOfAddressChange implements ObserverInterface
{
    public const SAVE_BEFORE = 'sales_order_address_save_before';

    /** @var \WeakMap<OrderAddress, true> The addresses being saved that already had a row. */
    private \WeakMap $existing;

    /**
     * Takes the order stamp, the order notifier and the log.
     *
     * @param OrderUpdatedAt $updatedAt
     * @param OrderNotifier $notifier
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly OrderUpdatedAt $updatedAt,
        private readonly OrderNotifier $notifier,
        private readonly LoggerInterface $logger
    ) {
        $this->existing = new \WeakMap();
    }

    /**
     * Before the save: remembers an address that has a row. After the commit: marks and notifies its order.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $orderId = null;
        try {
            $event = $observer->getEvent();
            $address = $event->getData('address');
            if (!$address instanceof OrderAddress) {
                return;
            }
            if ($event->getName() === self::SAVE_BEFORE) {
                if ((int) $address->getId() > 0) {
                    $this->existing[$address] = true;
                }
                return;
            }
            if (!isset($this->existing[$address])) {
                return;
            }
            unset($this->existing[$address]);
            $orderId = (int) $address->getParentId();
            if ($orderId <= 0) {
                return;
            }
            $this->updatedAt->touch($orderId);
            $this->notifier->notify($orderId, $address->getOrder()->getStoreId());
        } catch (\Throwable $error) {
            $this->logger->warning('Zippendo was not told of a changed order address.', [
                'orderId' => $orderId,
                'error' => $error::class,
            ]);
        }
    }
}
