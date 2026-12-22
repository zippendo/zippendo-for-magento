<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Block\Order;

use Magento\Framework\DataObject;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Framework\View\Element\Template\Context;
use Magento\Framework\View\LayoutInterface;
use Magento\Sales\Block\Order\Totals;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Block\Order\ServicePointTotal;
use Zippendo\Shipping\ViewModel\OrderServicePoint;

class ServicePointTotalTest extends TestCase
{
    /**
     * The totals get a `zippendo_service_point` row after `shipping`, rendered by this block.
     *
     * @return void
     * @test
     */
    #[Test]
    public function addsARowAfterShippingForAnOrderWithAPoint(): void
    {
        $totals = $this->createMock(Totals::class);
        $totals->expects($this->once())->method('addTotal')->with(
            $this->callback(static fn (DataObject $total): bool => $total->getData('code') === 'zippendo_service_point'
                && $total->getData('block_name') === 'zippendo.service.point'),
            'shipping'
        );

        $this->block($totals, ['name' => 'Netto', 'lines' => []])->initTotals();
    }

    /**
     * An order without a point adds nothing to the totals, so the email shows no empty heading.
     *
     * @return void
     * @test
     */
    #[Test]
    public function addsNoRowWithoutAPoint(): void
    {
        $totals = $this->createMock(Totals::class);
        $totals->expects($this->never())->method('addTotal');

        $block = $this->block($totals, null);
        $block->initTotals();

        $this->assertNull($block->getServicePoint());
    }

    /**
     * The view model is asked once, with the email handle's `order_id`, however often the point is read.
     *
     * @return void
     * @test
     */
    #[Test]
    public function readsThePointOnceAndPassesTheHandleArguments(): void
    {
        $viewModel = $this->createMock(OrderServicePoint::class);
        $viewModel->expects($this->once())->method('forLayout')
            ->with($this->callback(static fn (array $data): bool => ($data['order_id'] ?? null) === '17'))
            ->willReturn(['name' => 'Netto', 'lines' => ['2100 København Ø']]);
        $block = $this->newBlock($viewModel);
        $block->setData('order_id', '17');

        $expected = ['name' => 'Netto', 'lines' => ['2100 København Ø']];
        $this->assertSame($expected, $block->getServicePoint());
        $this->assertSame($expected, $block->getServicePoint());
    }

    /**
     * The block under a totals parent, its view model answering this point.
     *
     * @param Totals $totals
     * @param array|null $point
     * @phpstan-param array{name: string, lines: list<string>}|null $point
     * @return ServicePointTotal
     */
    private function block(Totals $totals, ?array $point): ServicePointTotal
    {
        $viewModel = $this->createStub(OrderServicePoint::class);
        $viewModel->method('forLayout')->willReturn($point);
        $block = $this->newBlock($viewModel);
        $block->setNameInLayout('zippendo.service.point');
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getParentName')->willReturn('order_totals');
        $layout->method('getBlock')->willReturn($totals);
        $block->setLayout($layout);
        return $block;
    }

    /**
     * The block with this view model, as the email layout creates it.
     *
     * @param OrderServicePoint $viewModel
     * @return ServicePointTotal
     */
    private function newBlock(OrderServicePoint $viewModel): ServicePointTotal
    {
        $objects = new ObjectManager($this);
        /** @var ServicePointTotal $block */
        $block = $objects->getObject(ServicePointTotal::class, [
            'context' => $objects->getObject(Context::class),
            'data' => ['view_model' => $viewModel],
        ]);
        return $block;
    }
}
