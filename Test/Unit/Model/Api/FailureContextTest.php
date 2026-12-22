<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model\Api;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\Api\ApiException;
use Zippendo\Shipping\Model\Api\FailureContext;

class FailureContextTest extends TestCase
{
    /**
     * Zippendo's status, error code and the cause for its own failures; the class and message for any other.
     *
     * @return void
     * @test
     */
    #[Test]
    public function describesAFailedCallAndAnyOtherError(): void
    {
        $context = new FailureContext();
        $refused = new ApiException(
            __('Zippendo could not answer right now (error %1). Try again in a moment.', 429),
            429,
            'RATE_LIMITED'
        );
        $timeout = new \RuntimeException('Timeout');
        $unreachable = new ApiException(__('Zippendo could not be reached.'), null, null, $timeout);

        $this->assertSame(
            [
                'status' => 429,
                'code' => 'RATE_LIMITED',
                'reason' => 'Zippendo could not answer right now (error 429). Try again in a moment.',
                'cause' => null,
            ],
            $context->of($refused)
        );
        $this->assertSame('Timeout', $context->of($unreachable)['cause']);
        $this->assertSame(
            ['status' => null, 'code' => null, 'reason' => 'JsonException: Syntax error', 'cause' => null],
            $context->of(new \JsonException('Syntax error'))
        );
    }
}
