<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\Api;

use Laminas\Uri\Exception\ExceptionInterface as UriException;
use Laminas\Uri\UriFactory;
use Magento\Framework\HTTP\ClientFactory;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Model\ModuleVersion;

/**
 * Zippendo's checkout API and order notification, authenticated with the channel's checkout token. Reads the API
 * address and token of the current store unless bound with `forStore()` or `withConnection()`. Sends only to https
 * (plain http only to a local development host), and the token goes nowhere but the `Authorization` header: never
 * into a message, an exception or the log. `rates()`, `servicePoints()`, `picker()` and `ping()` throw `ApiException`
 * for a missing or malformed token, an insecure address, a transport failure, a non-2xx answer or an answer of the
 * wrong shape; `notifyOrderChanged()` logs instead, because an order save must never fail or wait on Zippendo.
 *
 * Built on Magento's `ClientInterface` (curl) through its factory: a fresh client per request, since a curl client
 * keeps headers and options between calls, and an interface a test replaces with a recording fake. Curl, unlike the
 * Laminas client, takes a separate connect timeout.
 *
 * @phpstan-import-type Point from \Zippendo\Shipping\Model\ServicePointSelection
 */
class Client
{
    private const QUOTE_CONNECT_TIMEOUT = 2;
    private const QUOTE_TIMEOUT = 5;
    private const NOTIFY_CONNECT_TIMEOUT = 1;
    private const NOTIFY_TIMEOUT = 2;
    /** The map and pins come with a point search the shopper waits for, so they get less time than the points. */
    private const PICKER_TIMEOUT = 3;
    private const DEVELOPMENT_HOSTS = ['localhost', '127.0.0.1', 'host.docker.internal'];

    /**
     * The store whose saved address and token are read; null for the current store.
     *
     * Typed in the docblock only: Magento's property sniff cannot read a native union with `null`.
     *
     * @var int|string|null
     */
    private mixed $storeId = null;

    /**
     * The API address `withConnection()` bound instead of the saved one.
     *
     * @var string|null
     */
    private ?string $apiUrl = null;

    /**
     * The token `withConnection()` bound instead of the saved one.
     *
     * @var string|null
     */
    private ?string $checkoutToken = null;

    /**
     * Takes the HTTP client factory, the saved connection, the answer parser, the token reader and the log.
     *
     * @param ClientFactory $httpClientFactory
     * @param Config $config
     * @param ResponseParser $parser
     * @param CheckoutKey $checkoutKey
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ClientFactory $httpClientFactory,
        private readonly Config $config,
        private readonly ResponseParser $parser,
        private readonly CheckoutKey $checkoutKey,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * A client reading the API address and token of the given store instead of the current one.
     *
     * @param int|string|null $storeId
     * @return self
     */
    public function forStore(int|string|null $storeId): self
    {
        $client = clone $this;
        $client->storeId = $storeId;
        return $client;
    }

    /**
     * A client using this address and token instead of the saved ones (the admin's connection test).
     *
     * @param string $apiUrl
     * @param string $checkoutToken
     * @return self
     */
    public function withConnection(string $apiUrl, string $checkoutToken): self
    {
        $client = clone $this;
        $client->apiUrl = trim($apiUrl);
        $client->checkoutToken = trim($checkoutToken);
        return $client;
    }

    /**
     * The rates the channel's shipping rules in Zippendo give this cart at this destination.
     *
     * @param array<string,mixed> $destination
     * @param array<string,mixed> $cart
     * @return list<array{rateId: string, label: string, description: ?string, priceCents: int, currency: string,
     *     isServicePoint: bool}>
     * @throws ApiException
     */
    public function rates(array $destination, array $cart): array
    {
        $response = $this->quote('/checkout/rates', ['destination' => $destination, 'cart' => $cart]);
        return $this->parser->rates($response['body']) ?? throw $this->unreadable($response['status']);
    }

    /**
     * The service points near the destination for one service-point rate.
     *
     * As many points as the channel's own setting in Zippendo lists.
     *
     * @param string $rateId
     * @param array<string,mixed> $destination
     * @return list<Point>
     * @throws ApiException
     */
    public function servicePoints(string $rateId, array $destination): array
    {
        $response = $this->quote('/checkout/service-points', ['rateId' => $rateId, 'destination' => $destination]);
        return $this->parser->servicePoints($response['body']) ?? throw $this->unreadable($response['status']);
    }

    /**
     * The merchant's Google Maps key, a pin image per carrier, and whether Zippendo sent every pin.
     *
     * The map is null unless the merchant saved their own key in Zippendo.
     *
     * @return array{map: array{googleMapsApiKey: string}|null, pins: array<string, string>, pinsComplete: bool}
     * @throws ApiException
     */
    public function picker(): array
    {
        $response = $this->quote('/checkout/picker', null, self::PICKER_TIMEOUT);
        return $this->parser->picker($response['body']) ?? throw $this->unreadable($response['status']);
    }

    /**
     * Asks Zippendo which channel, organisation and store URL the token belongs to.
     *
     * @return array{channelId: string, siteUrl: ?string, orgName: string}
     * @throws ApiException
     */
    public function ping(): array
    {
        $response = $this->quote('/checkout/ping', null);
        return $this->parser->ping($response['body']) ?? throw $this->unreadable($response['status']);
    }

    /**
     * Tells Zippendo the order changed, so it pulls the order within seconds.
     *
     * Zippendo reads the order itself over the store's REST connection; the body only names it. A missed notification
     * is caught by the next one or Zippendo's regular pull.
     *
     * @param int $orderId
     * @return bool Whether Zippendo accepted it; a failure is logged, never thrown.
     */
    public function notifyOrderChanged(int $orderId): bool
    {
        try {
            $this->send(
                '/webhooks/order-channels/{channelId}',
                ['orderId' => $orderId],
                self::NOTIFY_CONNECT_TIMEOUT,
                self::NOTIFY_TIMEOUT,
                ['X-Zippendo-Topic' => 'order.changed']
            );
            return true;
        } catch (\Throwable $error) {
            $this->logger->warning('Zippendo was not notified of a changed order.', [
                'orderId' => $orderId,
                'status' => $error instanceof ApiException ? $error->getStatus() : null,
                'reason' => $error instanceof ApiException ? $error->getLogMessage() : $error->getMessage(),
                'cause' => $error->getPrevious()?->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Sends a checkout request with the checkout's short timeouts and decodes its JSON answer.
     *
     * @param string $path
     * @param array<string,mixed>|null $payload Sent as a JSON body; null sends a GET.
     * @param int $timeout In seconds, for the whole request.
     * @return array{status: int, body: array<mixed>}
     * @throws ApiException
     */
    private function quote(string $path, ?array $payload, int $timeout = self::QUOTE_TIMEOUT): array
    {
        $response = $this->send($path, $payload, self::QUOTE_CONNECT_TIMEOUT, $timeout);
        try {
            $body = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw $this->unreadable($response['status'], $error);
        }
        if (!is_array($body)) {
            throw $this->unreadable($response['status']);
        }
        return ['status' => $response['status'], 'body' => $body];
    }

    /**
     * Sends one authenticated request and returns its 2xx answer; another status or no answer throws.
     *
     * @param string $path May hold `{channelId}`, filled from the token.
     * @param array<string,mixed>|null $payload Sent as a JSON body; null sends a GET.
     * @param int $connectTimeout In seconds.
     * @param int $timeout In seconds, for the whole request.
     * @param array<string,string> $headers
     * @return array{status: int, body: string}
     * @throws ApiException
     */
    private function send(
        string $path,
        ?array $payload,
        int $connectTimeout,
        int $timeout,
        array $headers = []
    ): array {
        [$token, $channelId] = $this->credentials();
        $url = $this->baseUrl() . strtr($path, ['{channelId}' => $channelId]);
        $headers = [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
            'User-Agent' => 'Zippendo-Magento/' . ModuleVersion::VERSION,
        ] + $headers;
        $body = null;
        if ($payload !== null) {
            $headers['Content-Type'] = 'application/json';
            // An empty Expect stops curl adding `Expect: 100-continue` to a large body (over 1 MB on the store's
            // libcurl 7.88, from 1 KB on older ones): Magento's curl client then reports the interim 100 as the
            // status (measured: 100 where the API answered 413).
            $headers['Expect'] = '';
            // Substitute rather than fail on a malformed address character: the rate is worth more than the glyph.
            $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        }

        $http = $this->httpClientFactory->create();
        $http->setHeaders($headers);
        $http->setTimeout($timeout);
        $http->setOption(CURLOPT_CONNECTTIMEOUT, $connectTimeout);
        try {
            if ($body === null) {
                $http->get($url);
            } else {
                $http->post($url, $body);
            }
        } catch (\Exception $error) {
            throw new ApiException(__('Zippendo could not be reached. Try again in a moment.'), null, null, $error);
        }

        $status = (int) $http->getStatus();
        $responseBody = (string) $http->getBody();
        if ($status === 401) {
            throw new ApiException(
                __(
                    'The checkout token is no longer valid. Create a new one on the Magento order channel in Zippendo '
                    . 'and paste it here.'
                ),
                $status,
                $this->errorCode($responseBody)
            );
        }
        if ($status < 200 || $status >= 300) {
            throw new ApiException(
                __('Zippendo could not answer right now (error %1). Try again in a moment.', $status),
                $status,
                $this->errorCode($responseBody)
            );
        }
        return ['status' => $status, 'body' => $responseBody];
    }

    /**
     * The token to send, bound or saved, and the channel id it names.
     *
     * @return array{string, string} The token and the channel id it names.
     * @throws ApiException
     */
    private function credentials(): array
    {
        $token = $this->checkoutToken
            ?? $this->config->getCheckoutToken(ScopeInterface::SCOPE_STORE, $this->storeId);
        if ($token === '') {
            throw new ApiException(__('Paste the checkout token from Zippendo first.'));
        }
        $channelId = $this->checkoutKey->channelId($token);
        if ($channelId === null) {
            throw new ApiException(
                __(
                    'This is not a Zippendo checkout token. Paste the token you copied from Zippendo, or generate '
                    . 'a new one on your Magento order channel in Zippendo.'
                )
            );
        }
        return [$token, $channelId];
    }

    /**
     * The API address, refused unless it is https or plain http to a local development host.
     *
     * TOMS C.2.1 promises every transmission is encrypted; the token and the buyer's address travel in each call.
     *
     * @return string
     * @throws ApiException
     */
    private function baseUrl(): string
    {
        $url = rtrim($this->apiUrl ?? $this->config->getApiUrl(ScopeInterface::SCOPE_STORE, $this->storeId), '/');
        // The host must be the one libcurl connects to, or the plain-http exception for local hosts would send the
        // token elsewhere in the clear (ClientTest::readsTheHostLibcurlConnectsTo).
        try {
            $uri = UriFactory::factory($url);
            $scheme = strtolower((string) $uri->getScheme());
            $host = strtolower((string) $uri->getHost());
        } catch (UriException) {
            $scheme = $host = '';
        }
        $secure = $scheme === 'https' || ($scheme === 'http' && in_array($host, self::DEVELOPMENT_HOSTS, true));
        if (!$secure || $host === '') {
            throw new ApiException(__('The Zippendo API address must start with https://.'));
        }
        return $url;
    }

    /**
     * The `code` of Zippendo's JSON error body, when it has one.
     *
     * @param string $body
     * @return string|null
     */
    private function errorCode(string $body): ?string
    {
        $decoded = json_decode($body, true);
        return is_array($decoded) && is_string($decoded['code'] ?? null) ? $decoded['code'] : null;
    }

    /**
     * The exception for an answer that is not the JSON the call expects.
     *
     * @param int $status
     * @param \Exception|null $cause
     * @return ApiException
     */
    private function unreadable(int $status, ?\Exception $cause = null): ApiException
    {
        return new ApiException(
            __('Something went wrong while contacting Zippendo. Try again in a moment.'),
            $status,
            null,
            $cause
        );
    }
}
