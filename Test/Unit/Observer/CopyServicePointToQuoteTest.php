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
use Zippendo\Shipping\Observer\CopyServicePointToQuote;
use Zippendo\Shipping\Test\Unit\Fake\ServicePointFixtures as F;

/**
 * The admin's order edit and reorder: `AdminOrder\Create::initFromOrder` builds a new quote from the order and
 * dispatches `sales_convert_order_to_quote`, and the order the admin then submits goes through
 * `sales_model_service_quote_submit_before` like any other.
 */
class CopyServicePointToQuoteTest extends TestCase
{
    /**
     * Editing an order to the same address carries its point onto the replacement order, quietly.
     *
     * @return void
     * @test
     */
    #[Test]
    public function anEditedOrderKeepsTheChosenPoint(): void
    {
        $world = F::answering($this);
        $editQuote = $world->quote(['entity_id' => 78]);

        $this->toQuote($world, $this->placedWithPoint($world), $editQuote);
        $replacement = $this->submit($world, $editQuote, $world->order('zippendo_' . F::METHOD_CODE, 'DK', '2100'));

        $this->assertSame(F::RATE_ID . '|95558', $replacement->getData(ServicePointSelection::ORDER_CODE_COLUMN));
        $point = json_decode((string) $replacement->getData(ServicePointSelection::ORDER_POINT_COLUMN), true);
        $this->assertSame('Netto Østerbrogade', is_array($point) ? $point['name'] : null);
        $this->assertSame([], $world->logger->records);
    }

    /**
     * A reorder is a new delivery, so its quote starts without the old point and the order gets only the rate.
     *
     * @return void
     * @test
     */
    #[Test]
    public function aReorderStartsWithoutAPoint(): void
    {
        $world = F::answering($this);
        $order = $this->placedWithPoint($world);
        $order->setData('reordered', true);
        $reorderQuote = $world->quote(['entity_id' => 78]);

        $this->toQuote($world, $order, $reorderQuote);
        $placed = $this->submit($world, $reorderQuote, $world->order('zippendo_' . F::METHOD_CODE, 'DK', '2100'));

        $this->assertNull($reorderQuote->getData(ServicePointSelection::QUOTE_COLUMN));
        $this->assertSame(F::RATE_ID, $placed->getData(ServicePointSelection::ORDER_CODE_COLUMN));
        $this->assertNull($placed->getData(ServicePointSelection::ORDER_POINT_COLUMN));
    }

    /**
     * An edit to another postcode keeps the rate but drops the point, which was chosen near the old address.
     *
     * @return void
     * @test
     */
    #[Test]
    public function anEditToAnotherAddressDropsThePoint(): void
    {
        $world = F::answering($this);
        $editQuote = $world->quote(['entity_id' => 78]);

        $this->toQuote($world, $this->placedWithPoint($world), $editQuote);
        $replacement = $this->submit($world, $editQuote, $world->order('zippendo_' . F::METHOD_CODE, 'DK', '8000'));

        $this->assertSame(F::RATE_ID, $replacement->getData(ServicePointSelection::ORDER_CODE_COLUMN));
        $this->assertNull($replacement->getData(ServicePointSelection::ORDER_POINT_COLUMN));
    }

    /**
     * A bare point code, a home delivery and another carrier's order give the quote nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function copiesNothingFromAnOrderWithoutAPoint(): void
    {
        $world = F::answering($this);
        $orders = [
            'bare service point code' => $world->order('zippendo_' . F::METHOD_CODE),
            'home delivery' => $world->order('zippendo_' . F::HOME_METHOD_CODE),
            'another carrier' => $world->order('flatrate_flatrate'),
        ];
        $orders['bare service point code']->setData(ServicePointSelection::ORDER_CODE_COLUMN, F::RATE_ID);
        $orders['home delivery']->setData(ServicePointSelection::ORDER_CODE_COLUMN, F::HOME_RATE_ID);

        foreach ($orders as $case => $order) {
            $quote = $world->quote(['entity_id' => 78]);
            $this->toQuote($world, $order, $quote);
            $this->assertNull($quote->getData(ServicePointSelection::QUOTE_COLUMN), $case);
        }
    }

    /**
     * A code naming another point or rate, or no point, gives the quote nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function copiesNothingWhenTheOrdersCodeNamesAnotherPointOrRate(): void
    {
        $world = F::answering($this);
        foreach ([F::RATE_ID . '|95561', F::OTHER_RATE_ID . '|95558', F::RATE_ID] as $code) {
            $order = $this->placedWithPoint($world);
            $order->setData(ServicePointSelection::ORDER_CODE_COLUMN, $code);
            $quote = $world->quote(['entity_id' => 78]);

            $this->toQuote($world, $order, $quote);

            $this->assertNull($quote->getData(ServicePointSelection::QUOTE_COLUMN), $code);
        }
    }

    /**
     * A stored point without a name and position gives the quote nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function copiesNothingFromAStoredPointThatIsNotAPoint(): void
    {
        $world = F::answering($this);
        $order = $this->placedWithPoint($world);
        $order->setData(ServicePointSelection::ORDER_POINT_COLUMN, '{"servicePointId":"95558"}');
        $quote = $world->quote(['entity_id' => 78]);

        $this->toQuote($world, $order, $quote);

        $this->assertNull($quote->getData(ServicePointSelection::QUOTE_COLUMN));
    }

    /**
     * An order whose address cannot be read logs one warning with its number and the edit goes on.
     *
     * @return void
     * @test
     */
    #[Test]
    public function neverStopsTheEdit(): void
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
        $order->setData(ServicePointSelection::ORDER_CODE_COLUMN, F::RATE_ID . '|95558');
        $order->setData(ServicePointSelection::ORDER_POINT_COLUMN, (string) json_encode(F::POINTS[0]));
        $quote = $world->quote(['entity_id' => 78]);

        $this->toQuote($world, $order, $quote);

        $this->assertNull($quote->getData(ServicePointSelection::QUOTE_COLUMN));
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

        (new CopyServicePointToQuote($world->selection(), $world->logger))
            ->execute(new Observer(['event' => new Event(['order' => null, 'quote' => null])]));

        $this->assertSame([], $world->logger->records);
    }

    /**
     * An order placed at checkout with the first point near 2100 chosen.
     *
     * @param F $world
     * @return Order
     */
    private function placedWithPoint(F $world): Order
    {
        $quote = $world->quote(['zippendo_service_point' => $world->storedSelection()]);
        $order = $this->submit($world, $quote, $world->order('zippendo_' . F::METHOD_CODE, 'DK', '2100'));
        $this->assertSame(F::RATE_ID . '|95558', $order->getData(ServicePointSelection::ORDER_CODE_COLUMN));
        return $order;
    }

    /**
     * Runs `sales_convert_order_to_quote` for this order and quote.
     *
     * @param F $world
     * @param Order $order
     * @param Quote $quote
     * @return void
     */
    private function toQuote(F $world, Order $order, Quote $quote): void
    {
        (new CopyServicePointToQuote($world->selection(), $world->logger))->execute(
            new Observer(['event' => new Event(['order' => $order, 'quote' => $quote])])
        );
    }

    /**
     * Runs `sales_model_service_quote_submit_before` for this quote and order.
     *
     * @param F $world
     * @param Quote $quote
     * @param Order $order
     * @return Order
     */
    private function submit(F $world, Quote $quote, Order $order): Order
    {
        (new CopyServicePointToOrder($world->orderServiceCode()))->execute(
            new Observer(['event' => new Event(['order' => $order, 'quote' => $quote])])
        );
        return $order;
    }
}
