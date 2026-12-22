<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\ServicePoint;

use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Model\Rates\MethodCode;
use Zippendo\Shipping\Model\ServicePointSelection;

/**
 * Gives an order on a Zippendo method its service code, the rate id (`{carrier}:{product}:{rule}`) and, on a
 * service-point method, `|{pointId}` with the point's JSON, which Zippendo reads over REST to import the order with its
 * rule and point. Called by the order observers just before an order is saved.
 *
 * Never refuses and never throws: an order on a service-point method without a point chosen for that method and the
 * order's shipping address gets the bare rate, and Zippendo picks the point nearest the shipping address. Only a
 * checkout that had the picker (its shipping step carries the `zippendo_picker` marker) is refused without a point,
 * earlier, by the shipping-information plugin; every other way an order is placed (admin, GraphQL, the wallet buttons,
 * headless REST, multishipping, checkouts without the picker) reaches here without one. Other carriers and the
 * fallback rate are left alone.
 */
class OrderServiceCode
{
    /** `sales_order.zippendo_service_code` is varchar(255); a longer code would fail the order save. */
    private const CODE_MAX_LENGTH = 255;

    /**
     * Takes the stored choice, the method code reader and the log.
     *
     * @param ServicePointSelection $selection
     * @param MethodCode $methodCode
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ServicePointSelection $selection,
        private readonly MethodCode $methodCode,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Writes the service code, and a chosen point, to an order about to be saved; a failure is only logged.
     *
     * @param Order $order
     * @param Quote|null $quote The quote whose stored choice applies; null where no point can have been chosen.
     * @return void
     */
    public function write(Order $order, ?Quote $quote): void
    {
        try {
            $this->copy($order, $quote);
        } catch (\Throwable $error) {
            $this->logger->warning('The Zippendo service code was not written to an order.', [
                'order' => $order->getIncrementId(),
                'error' => $error::class . ': ' . $error->getMessage(),
            ]);
        }
    }

    /**
     * Writes the rate id with the point chosen for the order's method and address, else the bare rate id.
     *
     * @param Order $order
     * @param Quote|null $quote
     * @return void
     */
    private function copy(Order $order, ?Quote $quote): void
    {
        $methodCode = $this->methodCode->fromShippingMethod($order->getShippingMethod());
        $decoded = $methodCode === null ? null : $this->methodCode->decode($methodCode);
        if ($methodCode === null || $decoded === null) {
            return;
        }
        $rateId = $decoded['rateId'];
        if (!$decoded['servicePoint']) {
            $order->setData(ServicePointSelection::ORDER_CODE_COLUMN, $rateId);
            return;
        }

        $selection = null;
        if ($quote !== null) {
            $address = $order->getShippingAddress();
            $selection = $this->selection->current(
                $quote,
                $address?->getCountryId(),
                $address?->getPostcode(),
                $methodCode
            );
        }
        if ($selection !== null) {
            $code = $rateId . '|' . $selection['point']['servicePointId'];
            if (strlen($code) <= self::CODE_MAX_LENGTH) {
                $point = $this->selection->encode($selection['point']);
                $order->setData(ServicePointSelection::ORDER_CODE_COLUMN, $code);
                $order->setData(ServicePointSelection::ORDER_POINT_COLUMN, $point);
                return;
            }
        }
        $order->setData(ServicePointSelection::ORDER_CODE_COLUMN, $rateId);
        $this->logger->info(
            'Zippendo order on a service point rate without a chosen point: Zippendo will pick the point nearest '
            . 'the shipping address.',
            ['order' => $order->getIncrementId(), 'rateId' => $rateId]
        );
    }
}
