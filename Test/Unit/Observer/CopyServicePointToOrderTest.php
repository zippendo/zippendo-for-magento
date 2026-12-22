<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\ServicePointSelection;
use Zippendo\Shipping\Observer\CopyServicePointToOrder;
use Zippendo\Shipping\Test\Unit\Fake\ServicePointFixtures as F;

class CopyServicePointToOrderTest extends TestCase
{
    /**
     * A point order gets `rateId|pointId` and the point's JSON, the order's postcode padding ignored.
     *
     * @return void
     * @test
     */
    #[Test]
    public function writesCodeForPointRate(): void
    {
        $world = F::answering($this);
        $order = $world->order('zippendo_' . F::METHOD_CODE, 'DK', '2100 ');

        $this->copy($world, $world->quote(['zippendo_service_point' => $world->storedSelection()]), $order);

        $this->assertSame(F::RATE_ID . '|95558', $order->getData(ServicePointSelection::ORDER_CODE_COLUMN));
        $point = json_decode((string) $order->getData(ServicePointSelection::ORDER_POINT_COLUMN), true);
        $this->assertIsArray($point);
        $this->assertSame('95558', $point['servicePointId']);
        $this->assertSame('Netto Østerbrogade', $point['name']);
        $this->assertSame([], $world->logger->records);
    }

    /**
     * The point JSON is printable ASCII with the distance as a float, whatever the table's charset.
     *
     * @return void
     * @test
     */
    #[Test]
    public function writesThePointAsAsciiJson(): void
    {
        $world = F::answering($this);
        $order = $world->order('zippendo_' . F::METHOD_CODE);

        $this->copy($world, $world->quote(['zippendo_service_point' => $world->storedSelection()]), $order);

        $json = (string) $order->getData(ServicePointSelection::ORDER_POINT_COLUMN);
        $this->assertMatchesRegularExpression('/^[\x20-\x7e]+$/', $json);
        $this->assertStringContainsString('"distance":320.0', $json);
    }

    /**
     * A home delivery order gets its rate id and no point, even with a point on the quote.
     *
     * @return void
     * @test
     */
    #[Test]
    public function writesRateOnlyForHomeRate(): void
    {
        $world = F::answering($this);
        $order = $world->order('zippendo_' . F::HOME_METHOD_CODE);

        $this->copy($world, $world->quote(['zippendo_service_point' => $world->storedSelection()]), $order);

        $this->assertSame(F::HOME_RATE_ID, $order->getData(ServicePointSelection::ORDER_CODE_COLUMN));
        $this->assertNull($order->getData(ServicePointSelection::ORDER_POINT_COLUMN));
    }

    /**
     * A point order without a chosen point gets the bare rate and an info log.
     *
     * @return void
     * @test
     */
    #[Test]
    public function writesBareCodeForPointRateWithoutPoint(): void
    {
        $world = F::answering($this);
        $order = $world->order('zippendo_' . F::METHOD_CODE);

        $this->copy($world, $world->quote(), $order);

        $this->assertBareCode($world, $order);
    }

    /**
     * An admin-created point order gets the bare rate, so Zippendo picks the nearest point.
     *
     * @return void
     * @test
     */
    #[Test]
    public function writesBareCodeForAnAdminOrderWithoutSelection(): void
    {
        $world = F::answering($this);
        // The admin's order-create quote: no customer session, no picker, no stored point.
        $quote = $world->quote(['entity_id' => 77, 'customer_is_guest' => 0, 'customer_id' => 12]);
        $order = $world->order('zippendo_' . F::METHOD_CODE, 'DK', '8000');

        $this->copy($world, $quote, $order);

        $this->assertBareCode($world, $order);
    }

    /**
     * A point chosen for another postcode is not written; the order gets the bare rate.
     *
     * @return void
     * @test
     */
    #[Test]
    public function writesBareCodeWhenThePointWasChosenNearAnotherAddress(): void
    {
        $world = F::answering($this);
        $order = $world->order('zippendo_' . F::METHOD_CODE, 'DK', '8000');

        $this->copy($world, $world->quote(['zippendo_service_point' => $world->storedSelection()]), $order);

        $this->assertBareCode($world, $order);
    }

    /**
     * A point chosen for another rate is not written; the order gets its own bare rate.
     *
     * @return void
     * @test
     */
    #[Test]
    public function writesBareCodeWhenThePointBelongsToAnotherRate(): void
    {
        $world = F::answering($this);
        $order = $world->order('zippendo_' . F::OTHER_METHOD_CODE);

        $this->copy($world, $world->quote(['zippendo_service_point' => $world->storedSelection()]), $order);

        $this->assertSame(F::OTHER_RATE_ID, $order->getData(ServicePointSelection::ORDER_CODE_COLUMN));
        $this->assertNull($order->getData(ServicePointSelection::ORDER_POINT_COLUMN));
        $this->assertSame(
            [['order' => '000000107', 'rateId' => F::OTHER_RATE_ID]],
            array_column($world->logger->records, 'context')
        );
    }

    /**
     * A rate and point too long for the code column give the bare rate rather than a cut code.
     *
     * @return void
     * @test
     */
    #[Test]
    public function writesBareCodeWhenRateAndPointCannotFitTheColumn(): void
    {
        $world = F::answering($this);
        $selection = json_decode($world->storedSelection(), true);
        $selection['point']['servicePointId'] = str_repeat('9', 250);
        $order = $world->order('zippendo_' . F::METHOD_CODE);

        $this->copy($world, $world->quote(['zippendo_service_point' => json_encode($selection)]), $order);

        $this->assertBareCode($world, $order);
    }

    /**
     * Other carriers, the fallback, the carrier's own code and an empty method get nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function leavesOtherCarriersAlone(): void
    {
        $world = F::answering($this);
        $quote = $world->quote(['zippendo_service_point' => $world->storedSelection()]);

        $methods = ['flatrate_flatrate', 'zippendo_fallback', 'zippendo_zippendo', 'gls_' . F::METHOD_CODE, ''];
        foreach ($methods as $method) {
            $order = $world->order($method);
            $this->copy($world, $quote, $order);
            $this->assertNull($order->getData(ServicePointSelection::ORDER_CODE_COLUMN), $method);
            $this->assertNull($order->getData(ServicePointSelection::ORDER_POINT_COLUMN), $method);
        }
    }

    /**
     * An order whose address cannot be read logs one warning with its number and is placed.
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
             * A Zippendo point method, as the order was placed with.
             *
             * @param bool $asObject
             * @return string
             */
            public function getShippingMethod($asObject = false)
            {
                return 'zippendo_' . F::METHOD_CODE;
            }

            /**
             * Fails as an unreadable address collection would.
             *
             * @return never
             * @throws \RuntimeException
             */
            public function getShippingAddress()
            {
                throw new \RuntimeException('Address collection unavailable');
            }

            /**
             * The number the warning names the order by.
             *
             * @return string
             */
            public function getIncrementId()
            {
                return '000000108';
            }
        };

        $this->copy($world, $world->quote(['zippendo_service_point' => $world->storedSelection()]), $order);

        $warnings = $world->logger->warnings();
        $this->assertCount(1, $warnings);
        $this->assertSame('000000108', $warnings[0]['context']['order'] ?? null);
    }

    /**
     * An event without an order or quote is left alone and logs nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function ignoresAnEventWithoutOrderOrQuote(): void
    {
        $world = F::answering($this);
        $observer = new CopyServicePointToOrder($world->orderServiceCode());

        $observer->execute(new Observer(['event' => new Event(['order' => null, 'quote' => null])]));

        $this->assertSame([], $world->logger->records);
    }

    /**
     * Asserts the order got the bare rate, no point, and the one info log that says so.
     *
     * @param F $world
     * @param Order $order
     * @return void
     */
    private function assertBareCode(F $world, Order $order): void
    {
        $this->assertSame(F::RATE_ID, $order->getData(ServicePointSelection::ORDER_CODE_COLUMN));
        $this->assertNull($order->getData(ServicePointSelection::ORDER_POINT_COLUMN));
        $this->assertSame(
            [[
                'level' => 'info',
                'message' => 'Zippendo order on a service point rate without a chosen point: Zippendo will pick the '
                    . 'point nearest the shipping address.',
                'context' => ['order' => '000000107', 'rateId' => F::RATE_ID],
            ]],
            $world->logger->records
        );
    }

    /**
     * Runs `sales_model_service_quote_submit_before` for this quote and order.
     *
     * @param F $world
     * @param Quote $quote
     * @param Order $order
     * @return void
     */
    private function copy(F $world, Quote $quote, Order $order): void
    {
        (new CopyServicePointToOrder($world->orderServiceCode()))->execute(
            new Observer(['event' => new Event(['order' => $order, 'quote' => $quote])])
        );
    }
}
