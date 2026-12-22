<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model\ServicePoint;

use Magento\Checkout\Model\Session;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\ServicePoint\CheckoutQuote;
use Zippendo\Shipping\Test\Unit\Fake\ServicePointFixtures as F;

class CheckoutQuoteTest extends TestCase
{
    /**
     * An open cart with items is the session's own quote.
     *
     * @return void
     * @test
     */
    #[Test]
    public function findsTheSessionsCartWithItems(): void
    {
        $quote = F::answering($this)->quote();

        $this->assertSame($quote, (new CheckoutQuote($this->session(41, $quote)))->withItems());
    }

    /**
     * A session without a cart id finds nothing and never loads a quote, which would create one.
     *
     * @return void
     * @test
     */
    #[Test]
    public function findsNothingForASessionWithoutACart(): void
    {
        $session = $this->createMock(Session::class);
        $session->method('getQuoteId')->willReturn(null);
        $session->expects($this->never())->method('getQuote');

        $this->assertNull((new CheckoutQuote($session))->withItems());
    }

    /**
     * An empty cart, a closed cart and an unsaved cart all find nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function findsNothingInAnEmptyOrClosedCart(): void
    {
        $world = F::answering($this);

        foreach ([['items_count' => 0], ['is_active' => 0], ['entity_id' => null]] as $change) {
            $quote = $world->quote($change);
            $this->assertNull(
                (new CheckoutQuote($this->session(41, $quote)))->withItems(),
                (string) json_encode($change)
            );
        }
    }

    /**
     * A checkout session holding this cart id and quote.
     *
     * @param int $quoteId
     * @param Quote $quote
     * @return Session
     */
    private function session(int $quoteId, Quote $quote): Session
    {
        $session = $this->createMock(Session::class);
        $session->method('getQuoteId')->willReturn($quoteId);
        $session->method('getQuote')->willReturn($quote);
        return $session;
    }
}
