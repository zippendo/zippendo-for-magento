<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model;

/**
 * The current time in seconds, as a seam a test replaces.
 */
class Clock
{
    /**
     * Seconds since the Unix epoch, with microseconds.
     *
     * @return float
     */
    public function now(): float
    {
        return microtime(true);
    }
}
