<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\ServicePoint;

use Magento\Framework\Exception\LocalizedException;

/**
 * A search near the buyer's address does not list the point they chose (closed, moved, or never offered for that
 * rate), so it is not stored, or, at "Next", not kept. The message is for the buyer.
 */
class PointNotListedException extends LocalizedException
{
    /**
     * The code a REST refusal of "Next" carries in its error body, by which Luma's picker tells it from any other
     * refusal and drops the point; Magento's own exceptions carry 0.
     */
    public const CODE = 6100;

    /**
     * Carries the buyer's message and `CODE`, which the REST error body passes on to the picker.
     */
    public function __construct()
    {
        parent::__construct(__('This service point is no longer available. Choose another one.'), null, self::CODE);
    }
}
