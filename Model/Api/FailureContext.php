<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\Api;

use Magento\Framework\Exception\LocalizedException;

/**
 * The log context of a failed call to Zippendo, the same for the rates and the service-point search: Zippendo's
 * status and error code when it answered, the English reason and the cause. Never the checkout token: no message the
 * client builds carries it.
 */
class FailureContext
{
    /**
     * The context to log with a warning about this failure.
     *
     * @param \Throwable $error
     * @return array{status: ?int, code: ?string, reason: string, cause: ?string}
     */
    public function of(\Throwable $error): array
    {
        return [
            'status' => $error instanceof ApiException ? $error->getStatus() : null,
            'code' => $error instanceof ApiException ? $error->getErrorCode() : null,
            'reason' => $error instanceof LocalizedException
                ? $error->getLogMessage()
                : $error::class . ': ' . $error->getMessage(),
            'cause' => $error->getPrevious()?->getMessage(),
        ];
    }
}
