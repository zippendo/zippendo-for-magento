<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\ServicePoint;

use Magento\Framework\Exception\LocalizedException;

/**
 * Zippendo could not list the service points (unreachable, refused, unreadable, or failing within the last minute),
 * so a point cannot be shown or checked. The message is for the buyer.
 */
class UnavailableException extends LocalizedException
{
    /**
     * Carries the message for the buyer, and the failure behind it when there was one.
     *
     * @param \Exception|null $cause
     */
    public function __construct(?\Exception $cause = null)
    {
        parent::__construct(__('Your service point could not be checked. Try again in a moment.'), $cause);
    }
}
