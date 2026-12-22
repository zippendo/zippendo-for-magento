<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\ServicePoint;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Quote\Model\Quote;

/**
 * The buyer's cart from the storefront session, when it is open and has something in it. The picker's endpoints
 * answer nothing else, so a request without a cart (a bot) never spends the store's checkout rate limit at Zippendo.
 */
class CheckoutQuote
{
    /**
     * Takes the storefront checkout session.
     *
     * @param CheckoutSession $session
     */
    public function __construct(
        private readonly CheckoutSession $session
    ) {
    }

    /**
     * The session's cart while it is open and holds items; null otherwise, never a new empty quote.
     *
     * @return Quote|null
     */
    public function withItems(): ?Quote
    {
        // getQuote() makes an empty quote for a session without one; the id says whether there is a cart at all.
        if (!$this->session->getQuoteId()) {
            return null;
        }
        $quote = $this->session->getQuote();
        $open = $quote->getId() && $quote->getIsActive() && (int) $quote->getItemsCount() > 0;
        return $open ? $quote : null;
    }
}
