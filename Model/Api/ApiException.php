<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\Api;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

/**
 * A call to Zippendo that did not produce a usable answer: not sent (no or malformed token, insecure API address),
 * not answered (transport), refused (non-2xx) or unreadable. The message is a translated phrase fit for the admin;
 * `getLogMessage()` gives the English one. Neither ever carries the checkout token.
 */
class ApiException extends LocalizedException
{
    /**
     * Carries the translated phrase, and Zippendo's HTTP status and error code when an answer arrived.
     *
     * @param Phrase $phrase
     * @param int|null $status
     * @param string|null $errorCode
     * @param \Exception|null $cause
     */
    public function __construct(
        Phrase $phrase,
        private readonly ?int $status = null,
        private readonly ?string $errorCode = null,
        ?\Exception $cause = null
    ) {
        parent::__construct($phrase, $cause);
    }

    /**
     * The HTTP status Zippendo answered with; null when no answer arrived.
     *
     * @return int|null
     */
    public function getStatus(): ?int
    {
        return $this->status;
    }

    /**
     * The `code` of Zippendo's error body (e.g. `CHECKOUT_TOKEN_INVALID`, `RATE_LIMITED`), when it sent one.
     *
     * @return string|null
     */
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    /**
     * Whether Zippendo itself is down rather than refusing this request: no answer, or a 5xx not a carrier's.
     *
     * No answer includes a timeout; a call that was never sent (no token, insecure address) has neither a status nor
     * a cause. A 5xx with a `CARRIER_` code (`CARRIER_NOT_RESPONDING`, `CARRIER_SERVER_UNAVAILABLE`) is one carrier
     * failing behind a Zippendo that answered.
     *
     * @return bool
     */
    public function isOutage(): bool
    {
        if ($this->status === null) {
            return $this->getPrevious() !== null;
        }
        return $this->status >= 500 && !str_starts_with((string) $this->errorCode, 'CARRIER_');
    }
}
