<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Fake;

use Magento\Quote\Model\Quote;
use Zippendo\Shipping\Model\ServicePoint\CheckoutQuote;

/**
 * The buyer's cart a request would find in its session, or none.
 */
class FakeCheckoutQuote extends CheckoutQuote
{
    /**
     * Takes the cart the session holds, or null for a request without one.
     *
     * @param Quote|null $quote
     */
    public function __construct(
        private readonly ?Quote $quote
    ) {
    }

    /**
     * The cart given to the constructor, whatever its state.
     *
     * @return Quote|null
     */
    public function withItems(): ?Quote
    {
        return $this->quote;
    }
}
