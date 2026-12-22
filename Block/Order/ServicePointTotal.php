<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Block\Order;

use Magento\Framework\DataObject;
use Magento\Framework\View\Element\Template;
use Magento\Sales\Block\Order\Totals;
use Zippendo\Shipping\ViewModel\OrderServicePoint;

/**
 * The service point row of the order email's totals table, after the shipping row.
 *
 * The email handle (`sales_email_order_items`) has one root block and its template renders only named children, so a
 * block placed beside it is never output. A totals child naming itself as a total's `block_name` is the one slot core
 * renders a custom block in. `initTotals()` is called by the parent before it renders; with no point the row is never
 * added, so no empty heading reaches the email.
 */
class ServicePointTotal extends Template
{
    /**
     * Whether the view model was asked already, so an order without a point is not looked up twice.
     *
     * @var bool
     */
    private bool $read = false;

    /** @var array{name: string, lines: list<string>}|null */
    private ?array $point = null;

    /**
     * Adds the service point row after the shipping row of the parent totals, only for an order with one.
     *
     * @return void
     */
    public function initTotals(): void
    {
        $parent = $this->getParentBlock();
        if (!$parent instanceof Totals || $this->getServicePoint() === null) {
            return;
        }
        $parent->addTotal(new DataObject([
            'code' => 'zippendo_service_point',
            'block_name' => $this->getNameInLayout(),
            'label' => __('Service point'),
        ]), 'shipping');
    }

    /**
     * The order's point as the email prints it, read from the view model once per block.
     *
     * @return array{name: string, lines: list<string>}|null
     */
    public function getServicePoint(): ?array
    {
        if (!$this->read) {
            $this->read = true;
            $viewModel = $this->getData('view_model');
            $this->point = $viewModel instanceof OrderServicePoint ? $viewModel->forLayout($this->getData()) : null;
        }
        return $this->point;
    }
}
