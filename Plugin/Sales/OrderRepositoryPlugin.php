<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Plugin\Sales;

use Magento\Framework\DataObject;
use Magento\Sales\Api\Data\OrderExtensionFactory;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Zippendo\Shipping\Model\ServicePointSelection;

/**
 * Puts the order's `zippendo_service_code` and `zippendo_service_point` columns into its extension attributes of the
 * same names on every order the repository returns, so REST `GET /V1/orders` and `GET /V1/orders/{id}` carry them to
 * Zippendo's import. The columns are already on the loaded order; nothing is loaded again. An order without a value
 * gets no attribute (REST leaves it out).
 */
class OrderRepositoryPlugin
{
    /**
     * Takes the factory for an order that has no extension attributes yet.
     *
     * @param OrderExtensionFactory $extensionFactory
     */
    public function __construct(
        private readonly OrderExtensionFactory $extensionFactory
    ) {
    }

    /**
     * Adds the Zippendo columns to the order the repository returned.
     *
     * @param OrderRepositoryInterface $subject
     * @param OrderInterface $order
     * @return OrderInterface
     */
    public function afterGet(OrderRepositoryInterface $subject, OrderInterface $order): OrderInterface
    {
        $this->attach($order);
        return $order;
    }

    /**
     * Adds the Zippendo columns to every order of the search result.
     *
     * @param OrderRepositoryInterface $subject
     * @param OrderSearchResultInterface $result
     * @return OrderSearchResultInterface
     */
    public function afterGetList(
        OrderRepositoryInterface $subject,
        OrderSearchResultInterface $result
    ): OrderSearchResultInterface {
        foreach ($result->getItems() as $order) {
            $this->attach($order);
        }
        return $result;
    }

    /**
     * Copies the service code and point columns into extension attributes, those with a value only.
     *
     * @param OrderInterface $order
     * @return void
     */
    private function attach(OrderInterface $order): void
    {
        if (!$order instanceof DataObject) {
            return;
        }
        $code = $order->getData(ServicePointSelection::ORDER_CODE_COLUMN);
        $point = $order->getData(ServicePointSelection::ORDER_POINT_COLUMN);
        if (!is_string($code) && !is_string($point)) {
            return;
        }
        $extension = $order->getExtensionAttributes() ?? $this->extensionFactory->create();
        if (is_string($code)) {
            $extension->setZippendoServiceCode($code);
        }
        if (is_string($point)) {
            $extension->setZippendoServicePoint($point);
        }
        $order->setExtensionAttributes($extension);
    }
}
