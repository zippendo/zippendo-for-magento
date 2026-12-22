<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Plugin\Sales;

use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Sales\Api\Data\OrderExtensionFactory;
use Magento\Sales\Api\Data\OrderExtensionInterface;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Plugin\Sales\OrderRepositoryPlugin;

class OrderRepositoryPluginTest extends TestCase
{
    private const CODE = 'gls_dk:shop-delivery:cmxf5grf300174xq0wj4k4080|95558';

    private const POINT = '{"servicePointId":"95558","name":"Netto Østerbrogade","lat":55.7101,"lng":12.5781}';

    /**
     * An order read by id gets both columns as extension attributes, and the same order comes back.
     *
     * @return void
     * @test
     */
    #[Test]
    public function addsTheColumnsToAnOrderItReads(): void
    {
        $extension = $this->extension();
        $extension->expects($this->once())->method('setZippendoServiceCode')->with(self::CODE);
        $extension->expects($this->once())->method('setZippendoServicePoint')->with(self::POINT);
        $order = $this->order(['zippendo_service_code' => self::CODE, 'zippendo_service_point' => self::POINT]);
        $order->setExtensionAttributes($extension);

        $returned = $this->plugin()->afterGet($this->createStub(OrderRepositoryInterface::class), $order);

        $this->assertSame($order, $returned);
        $this->assertSame($extension, $order->getExtensionAttributes());
    }

    /**
     * Every order of a search result gets its own code; an order without one gets none.
     *
     * @return void
     * @test
     */
    #[Test]
    public function addsTheColumnsToEveryOrderOfAList(): void
    {
        $codes = [];
        $orders = [];
        foreach ([self::CODE, 'gls_dk:private-delivery:cmxf5grep00164xq00k6vp32g', null] as $index => $code) {
            $extension = $this->extension();
            $extension->method('setZippendoServiceCode')->willReturnCallback(
                function (string $value) use (&$codes, $index, $extension): OrderExtensionInterface {
                    $codes[$index] = $value;
                    return $extension;
                }
            );
            $order = $this->order(['zippendo_service_code' => $code]);
            $order->setExtensionAttributes($extension);
            $orders[] = $order;
        }
        $result = $this->createStub(OrderSearchResultInterface::class);
        $result->method('getItems')->willReturn($orders);

        $returned = $this->plugin()->afterGetList($this->createStub(OrderRepositoryInterface::class), $result);

        $this->assertSame($result, $returned);
        $this->assertSame([0 => self::CODE, 1 => 'gls_dk:private-delivery:cmxf5grep00164xq00k6vp32g'], $codes);
    }

    /**
     * An order that did not ship with Zippendo gets no extension attributes set.
     *
     * @return void
     * @test
     */
    #[Test]
    public function setsNothingOnAnOrderWithoutACode(): void
    {
        $extension = $this->extension();
        $extension->expects($this->never())->method('setZippendoServiceCode');
        $extension->expects($this->never())->method('setZippendoServicePoint');
        $order = $this->order([]);
        $order->setExtensionAttributes($extension);

        $this->plugin()->afterGet($this->createStub(OrderRepositoryInterface::class), $order);
    }

    /**
     * An order without an extension object gets a new one from the factory.
     *
     * @return void
     * @test
     */
    #[Test]
    public function makesTheExtensionWhenTheOrderHasNone(): void
    {
        $extension = $this->extension();
        $extension->expects($this->once())->method('setZippendoServiceCode')->with(self::CODE);
        $factory = $this->createMock(OrderExtensionFactory::class);
        $factory->expects($this->once())->method('create')->willReturn($extension);
        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getExtensionAttributes', 'setExtensionAttributes'])
            ->getMock();
        $order->setData('zippendo_service_code', self::CODE);
        $order->method('getExtensionAttributes')->willReturn(null);
        $order->expects($this->once())->method('setExtensionAttributes')->with($extension);

        (new OrderRepositoryPlugin($factory))->afterGet($this->createStub(OrderRepositoryInterface::class), $order);
    }

    /**
     * The plugin with a factory that fails the test if it is used.
     *
     * @return OrderRepositoryPlugin
     */
    private function plugin(): OrderRepositoryPlugin
    {
        $factory = $this->createMock(OrderExtensionFactory::class);
        $factory->expects($this->never())->method('create');
        return new OrderRepositoryPlugin($factory);
    }

    /**
     * An order holding this data, as the repository loads it.
     *
     * @param array<string,mixed> $data
     * @return Order
     */
    private function order(array $data): Order
    {
        /** @var Order $order */
        $order = (new ObjectManager($this))->getObject(Order::class);
        $order->addData($data);
        return $order;
    }

    /**
     * An extension attributes mock; the interface setup:di:compile generates declares both setters.
     *
     * @return OrderExtensionInterface&MockObject
     */
    private function extension(): OrderExtensionInterface
    {
        return $this->createMock(OrderExtensionInterface::class);
    }
}
