<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Controller;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Model\Rates\MethodCode;
use Zippendo\Shipping\Model\ServicePoint\CheckoutQuote;

/**
 * The checkout picker's endpoints (`POST /zippendo/servicepoint/*`, form-encoded): the buyer's own session cart only,
 * and always the session's form key. Magento lets an Ajax POST through without one by default; these spend the
 * store's checkout rate limit at Zippendo and write the cart, so they ask for it. A refused or malformed request is
 * answered in the endpoint's own JSON shape, never with Magento's redirect.
 */
abstract class ServicePoint implements HttpPostActionInterface, CsrfAwareActionInterface
{
    /** Longer than any country's postcode; a longer one is not a postcode. */
    private const POSTCODE_MAX_LENGTH = 20;

    /**
     * Takes what every picker endpoint shares: the request, the JSON answer, the form key check, the method codes,
     * the cart and the log.
     *
     * @param RequestInterface $request
     * @param JsonFactory $jsonFactory
     * @param FormKeyValidator $formKeyValidator
     * @param MethodCode $methodCode
     * @param CheckoutQuote $checkoutQuote
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly JsonFactory $jsonFactory,
        private readonly FormKeyValidator $formKeyValidator,
        private readonly MethodCode $methodCode,
        protected readonly CheckoutQuote $checkoutQuote,
        protected readonly LoggerInterface $logger
    ) {
    }

    /**
     * Accepts a request only with the session's form key, an Ajax one included.
     *
     * @param RequestInterface $request
     * @return bool|null
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return $this->formKeyValidator->validate($request);
    }

    /**
     * Refuses a request without the form key with 403 and the endpoint's own body, not a redirect.
     *
     * @param RequestInterface $request
     * @return InvalidRequestException|null
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return new InvalidRequestException($this->answer(403, $this->refusal()), []);
    }

    /**
     * The body answering a request this endpoint will not handle.
     *
     * @return array<string, mixed>
     */
    abstract protected function refusal(): array;

    /**
     * Builds the JSON result every endpoint answers with, at the given HTTP status.
     *
     * @param int $status
     * @param array<string,mixed> $body
     * @return Json
     */
    protected function answer(int $status, array $body): Json
    {
        $result = $this->jsonFactory->create();
        $result->setHttpResponseCode($status);
        $result->setData($body);
        return $result;
    }

    /**
     * A request parameter as trimmed text, empty when it is missing or not a string.
     *
     * @param string $name
     * @return string
     */
    protected function param(string $name): string
    {
        $value = $this->request->getParam($name);
        return is_string($value) ? trim($value) : '';
    }

    /**
     * The Zippendo rate id of the `methodCode` parameter, when it names a service-point method.
     *
     * @return string|null
     */
    protected function servicePointRateId(): ?string
    {
        return $this->methodCode->servicePointRateId($this->param('methodCode'));
    }

    /**
     * The `countryCode` and `postalCode` parameters, when they can be an address to search near.
     *
     * @return array{countryCode: string, postalCode: string}|null
     */
    protected function destination(): ?array
    {
        $countryCode = strtoupper($this->param('countryCode'));
        $postalCode = $this->param('postalCode');
        if (preg_match('/^[A-Z]{2}$/', $countryCode) !== 1
            || $postalCode === ''
            || mb_strlen($postalCode) > self::POSTCODE_MAX_LENGTH
        ) {
            return null;
        }
        return ['countryCode' => $countryCode, 'postalCode' => $postalCode];
    }

    /**
     * Logs an unexpected failure as a warning with the exception's class and message, never request data.
     *
     * @param string $endpoint
     * @param \Throwable $error
     * @return void
     */
    protected function logFailure(string $endpoint, \Throwable $error): void
    {
        $this->logger->warning('The Zippendo service point endpoint failed.', [
            'endpoint' => $endpoint,
            'error' => $error::class . ': ' . $error->getMessage(),
        ]);
    }
}
