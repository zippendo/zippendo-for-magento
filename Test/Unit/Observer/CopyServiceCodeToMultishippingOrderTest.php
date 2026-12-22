<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\ServicePointSelection;
use Zippendo\Shipping\Observer\CopyServiceCodeToMultishippingOrder;
use Zippendo\Shipping\Test\Unit\Fake\ServicePointFixtures as F;

class CopyServiceCodeToMultishippingOrderTest extends TestCase
{
    /**
     * A multishipping point order gets the bare rate, never a one-page point, and logs it without asking Zippendo.
     *
     * @return void
     * @test
     */
    #[Test]
    public function writesBareCodeForPointRateEvenWithAPointOnTheQuote(): void
    {
        $world = F::answering($this);
        $order = $world->order('zippendo_' . F::METHOD_CODE);
        // A point chosen on the one-page checkout before the buyer switched to several addresses.
        $quote = $world->quote(['zippendo_service_point' => $world->storedSelection()]);

        $this->copy($world, ['order' => $order, 'quote' => $quote, 'address' => null]);

        $this->assertSame(F::RATE_ID, $order->getData(ServicePointSelection::ORDER_CODE_COLUMN));
        $this->assertNull($order->getData(ServicePointSelection::ORDER_POINT_COLUMN));
        $this->assertSame(
            [['order' => '000000107', 'rateId' => F::RATE_ID]],
            array_column($world->logger->records, 'context')
        );
        $this->assertSame([], $world->http->requests);
    }

    /**
     * A home delivery order gets its rate id and nothing is logged.
     *
     * @return void
     * @test
     */
    #[Test]
    public function writesRateOnlyForHomeRate(): void
    {
        $world = F::answering($this);
        $order = $world->order('zippendo_' . F::HOME_METHOD_CODE);

        $this->copy($world, ['order' => $order]);

        $this->assertSame(F::HOME_RATE_ID, $order->getData(ServicePointSelection::ORDER_CODE_COLUMN));
        $this->assertNull($order->getData(ServicePointSelection::ORDER_POINT_COLUMN));
        $this->assertSame([], $world->logger->records);
    }

    /**
     * Other carriers, the fallback rate and an empty method get no code.
     *
     * @return void
     * @test
     */
    #[Test]
    public function leavesOtherCarriersAlone(): void
    {
        $world = F::answering($this);

        foreach (['flatrate_flatrate', 'zippendo_fallback', 'gls_' . F::METHOD_CODE, ''] as $method) {
            $order = $world->order($method);
            $this->copy($world, ['order' => $order]);
            $this->assertNull($order->getData(ServicePointSelection::ORDER_CODE_COLUMN), $method);
        }
    }

    /**
     * An order whose method cannot be read logs one warning with its number and is placed.
     *
     * @return void
     * @test
     */
    #[Test]
    public function neverStopsAnOrder(): void
    {
        $world = F::answering($this);
        $order = new class extends Order {
            /**
             * Needs no resources: the test sets the data it reads.
             */
            public function __construct()
            {
            }

            /**
             * Fails as an unreadable order would.
             *
             * @param bool $asObject
             * @return never
             * @throws \RuntimeException
             */
            public function getShippingMethod($asObject = false)
            {
                throw new \RuntimeException('Shipping method unreadable');
            }

            /**
             * The number the warning names the order by.
             *
             * @return string
             */
            public function getIncrementId()
            {
                return '000000111';
            }
        };

        $this->copy($world, ['order' => $order]);

        $warnings = $world->logger->warnings();
        $this->assertCount(1, $warnings);
        $this->assertSame('000000111', $warnings[0]['context']['order'] ?? null);
    }

    /**
     * An event without an order is left alone and logs nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function ignoresAnEventWithoutAnOrder(): void
    {
        $world = F::answering($this);

        $this->copy($world, ['order' => null]);

        $this->assertSame([], $world->logger->records);
    }

    /**
     * Runs `checkout_type_multishipping_create_orders_single` with this event data.
     *
     * @param F $world
     * @param array<string,mixed> $eventData
     * @return void
     */
    private function copy(F $world, array $eventData): void
    {
        (new CopyServiceCodeToMultishippingOrder($world->orderServiceCode()))->execute(
            new Observer(['event' => new Event($eventData)])
        );
    }
}
