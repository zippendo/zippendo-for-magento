<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Fake;

use Zippendo\Shipping\Model\Clock;

/**
 * A clock a test moves by hand, and can make fail.
 */
class FakeClock extends Clock
{
    /**
     * Makes now() throw, as an unreadable clock would.
     *
     * @var bool
     */
    public bool $failing = false;

    /**
     * Starts the clock at a fixed time, in seconds.
     *
     * @param float $now
     */
    public function __construct(private float $now = 1_000_000.0)
    {
    }

    /**
     * Moves the clock forward by this many seconds.
     *
     * @param float $seconds
     * @return void
     */
    public function advance(float $seconds): void
    {
        $this->now += $seconds;
    }

    /**
     * The time the test set, in seconds.
     *
     * @return float
     * @throws \RuntimeException While failing.
     */
    public function now(): float
    {
        if ($this->failing) {
            throw new \RuntimeException('The clock is unreadable');
        }
        return $this->now;
    }
}
