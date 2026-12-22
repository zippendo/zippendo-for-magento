<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model\Api;

use Magento\Framework\HTTP\ClientFactory;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Model\Api\ApiException;
use Zippendo\Shipping\Model\Api\CheckoutKey;
use Zippendo\Shipping\Model\Api\Client;
use Zippendo\Shipping\Model\Api\ResponseParser;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Model\ModuleVersion;
use Zippendo\Shipping\Test\Unit\Fake\FakeHttpClient;
use Zippendo\Shipping\Test\Unit\Fake\FakeScopeConfig;

class ClientTest extends TestCase
{
    private const TOKEN = 'zck_cmabc_se_cret';

    private const DESTINATION = [
        'countryCode' => 'DK',
        'postalCode' => '2100',
        'city' => 'København Ø',
        'address1' => 'Østerbrogade 42',
    ];

    private const CART = [
        'currency' => 'DKK',
        'subtotalCents' => 49800,
        'totalWeightGrams' => 1000,
        'totalQuantity' => 2,
        'items' => [['sku' => 'SKU-1042-BLK', 'quantity' => 2, 'priceCents' => 24900, 'grams' => 500]],
    ];

    private const POINT = [
        'servicePointId' => '1234567',
        'name' => 'PostNord Pakkeshop Netto',
        'address1' => 'Nørrebrogade 155',
        'postalCode' => '2200',
        'city' => 'København N',
        'countryCode' => 'DK',
        'lat' => 55.6961,
        'lng' => 12.5528,
        'distance' => 320,
        'openingHours' => ['Man-Fre: 08:00-20:00'],
    ];

    private const PIN = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAAB/A==';

    /**
     * The default scope's API address and token, which a test can change.
     *
     * @var FakeScopeConfig
     */
    private FakeScopeConfig $scopeConfig;

    /**
     * Expects the warnings a test names and no others.
     *
     * Typed in the docblock only: Magento's property sniff cannot read a native intersection type.
     *
     * @var LoggerInterface&MockObject
     */
    private MockObject $logger;

    /**
     * Saves the production API address and a token at the default scope.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->scopeConfig = (new FakeScopeConfig())
            ->set(Config::XML_PATH_API_URL, 'https://api.zippendo.com')
            ->set(Config::XML_PATH_CHECKOUT_TOKEN, self::TOKEN);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    /**
     * A rates call posts the destination and cart with the bearer and short timeouts, and parses each rate.
     *
     * @return void
     * @test
     */
    #[Test]
    public function sendsBearerAndParsesRates(): void
    {
        $http = FakeHttpClient::answering(200, $this->encode([
            'rates' => [
                [
                    'rateId' => 'postnord:PNL13:rule_01HZX9K2QF',
                    'label' => 'Standard DK',
                    'description' => 'Levering til døren',
                    'priceCents' => 3900,
                    'currency' => 'DKK',
                    'isServicePoint' => false,
                ],
                [
                    'rateId' => 'postnord:PNL19:rule_01HZX9K2QG',
                    'label' => 'Pakkeshop',
                    'priceCents' => 2900,
                    'currency' => 'DKK',
                    'isServicePoint' => true,
                    'servicePoints' => [self::POINT],
                ],
            ],
        ]));

        $rates = $this->client($http)->rates(self::DESTINATION, self::CART);

        $request = $http->lastRequest();
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://api.zippendo.com/checkout/rates', $request['url']);
        $this->assertSame('Bearer ' . self::TOKEN, $request['headers']['Authorization']);
        $this->assertSame('Zippendo-Magento/' . ModuleVersion::VERSION, $request['headers']['User-Agent']);
        $this->assertSame('application/json', $request['headers']['Content-Type']);
        // Without it Magento's curl client reports an interim 100 as the status of a large body.
        $this->assertSame('', $request['headers']['Expect'] ?? null);
        $this->assertSame(
            ['destination' => self::DESTINATION, 'cart' => self::CART],
            json_decode((string) $request['body'], true)
        );
        $this->assertSame(5, $request['timeout']);
        $this->assertSame(2, $request['options'][CURLOPT_CONNECTTIMEOUT]);
        $this->assertSame([
            [
                'rateId' => 'postnord:PNL13:rule_01HZX9K2QF',
                'label' => 'Standard DK',
                'description' => 'Levering til døren',
                'priceCents' => 3900,
                'currency' => 'DKK',
                'isServicePoint' => false,
            ],
            [
                'rateId' => 'postnord:PNL19:rule_01HZX9K2QG',
                'label' => 'Pakkeshop',
                'description' => null,
                'priceCents' => 2900,
                'currency' => 'DKK',
                'isServicePoint' => true,
            ],
        ], $rates);
    }

    /**
     * A 500 throws with its status and error code and a message that names the status only.
     *
     * @return void
     * @test
     */
    #[Test]
    public function throwsOnServerError(): void
    {
        $http = FakeHttpClient::answering(500, $this->encode([
            'code' => 'INTERNAL_SERVER_ERROR',
            'error' => 'Internal Server Error',
            'message' => 'Something went wrong.',
        ]));

        $error = $this->apiException(fn () => $this->client($http)->rates(self::DESTINATION, self::CART));

        $this->assertSame(500, $error->getStatus());
        $this->assertSame('INTERNAL_SERVER_ERROR', $error->getErrorCode());
        $this->assertSame(
            'Zippendo could not answer right now (error 500). Try again in a moment.',
            $error->getMessage()
        );
    }

    /**
     * A 200 the module cannot read throws rather than show a wrong price.
     *
     * @param string $body
     * @return void
     * @test
     * @dataProvider unexpectedRatesBodies
     */
    #[Test]
    #[DataProvider('unexpectedRatesBodies')]
    public function throwsOnUnexpectedShape(string $body): void
    {
        $http = FakeHttpClient::answering(200, $body);

        $error = $this->apiException(fn () => $this->client($http)->rates(self::DESTINATION, self::CART));

        $this->assertSame(200, $error->getStatus());
        $this->assertSame(
            'Something went wrong while contacting Zippendo. Try again in a moment.',
            $error->getMessage()
        );
    }

    /**
     * Rates answers that are not JSON, not the agreed shape, or wrong in one field.
     *
     * @return array<string, array{string}>
     */
    public static function unexpectedRatesBodies(): array
    {
        return [
            'not json' => ['<html>Bad gateway</html>'],
            'empty body' => [''],
            'json null' => ['null'],
            'empty object' => ['{}'],
            'rates not a list' => ['{"rates":{"a":1}}'],
            'rates a string' => ['{"rates":"none"}'],
            'rate missing fields' => ['{"rates":[{"rateId":"postnord:PNL13:r1"}]}'],
            'price as a string' => [
                '{"rates":[{"rateId":"a:b:c","label":"A","priceCents":"39","currency":"DKK","isServicePoint":false}]}',
            ],
            'empty rate id' => [
                '{"rates":[{"rateId":"","label":"A","priceCents":39,"currency":"DKK","isServicePoint":false}]}',
            ],
            'description not a string' => [
                '{"rates":[{"rateId":"a:b:c","label":"A","description":7,"priceCents":39,"currency":"DKK",'
                . '"isServicePoint":false}]}',
            ],
        ];
    }

    /**
     * A refused token throws the admin's instruction to make a new one, never the token itself.
     *
     * @return void
     * @test
     */
    #[Test]
    public function mapsRejectedTokenWithoutEchoingIt(): void
    {
        $http = FakeHttpClient::answering(401, $this->encode([
            'code' => 'CHECKOUT_TOKEN_INVALID',
            'error' => 'Unauthorized',
            'message' => 'Invalid checkout token.',
        ]));

        $error = $this->apiException(fn () => $this->client($http)->ping());

        $this->assertSame(401, $error->getStatus());
        $this->assertSame('CHECKOUT_TOKEN_INVALID', $error->getErrorCode());
        $this->assertSame(
            'The checkout token is no longer valid. Create a new one on the Magento order channel in Zippendo '
            . 'and paste it here.',
            $error->getMessage()
        );
        $this->assertStringNotContainsString(self::TOKEN, $error->getMessage());
    }

    /**
     * A transport failure throws without a status, the curl error kept as the previous exception.
     *
     * @return void
     * @test
     */
    #[Test]
    public function wrapsTransportFailure(): void
    {
        $http = FakeHttpClient::failing('Operation timed out after 5001 milliseconds with 0 bytes received');

        $error = $this->apiException(fn () => $this->client($http)->ping());

        $this->assertNull($error->getStatus());
        $this->assertSame('Zippendo could not be reached. Try again in a moment.', $error->getMessage());
        $this->assertInstanceOf(\Exception::class, $error->getPrevious());
    }

    /**
     * A missing or malformed token throws its own message before anything is sent.
     *
     * @param string|null $token As saved.
     * @param string $message The message the admin sees.
     * @return void
     * @test
     * @dataProvider unusableTokens
     */
    #[Test]
    #[DataProvider('unusableTokens')]
    public function sendsNothingWithoutAWellFormedToken(?string $token, string $message): void
    {
        $this->scopeConfig->set(Config::XML_PATH_CHECKOUT_TOKEN, $token);
        $http = FakeHttpClient::answering(200, '{}');

        $error = $this->apiException(fn () => $this->client($http)->ping());

        $this->assertSame($message, $error->getMessage());
        $this->assertSame([], $http->requests);
    }

    /**
     * Saved tokens no request may carry, each with the message the admin sees.
     *
     * @return array<string, array{?string, string}>
     */
    public static function unusableTokens(): array
    {
        $missing = 'Paste the checkout token from Zippendo first.';
        $malformed = 'This is not a Zippendo checkout token. Paste the token you copied from Zippendo, or generate '
            . 'a new one on your Magento order channel in Zippendo.';
        return [
            'not saved' => [null, $missing],
            'blank' => ['   ', $missing],
            'not a token' => ['ck_live_123', $malformed],
            'line break inside' => ["zck_cmabc_se\r\ncret", $malformed],
        ];
    }

    /**
     * An address that is not https, or not a local plain-http host, sends nothing.
     *
     * @param string $apiUrl
     * @return void
     * @test
     * @dataProvider insecureApiUrls
     */
    #[Test]
    #[DataProvider('insecureApiUrls')]
    public function refusesInsecureApiUrl(string $apiUrl): void
    {
        $this->scopeConfig->set(Config::XML_PATH_API_URL, $apiUrl);
        $http = FakeHttpClient::answering(200, '{}');

        $error = $this->apiException(fn () => $this->client($http)->ping());

        $this->assertSame('The Zippendo API address must start with https://.', $error->getMessage());
        $this->assertSame([], $http->requests);
    }

    /**
     * Addresses that must not receive the token, lookalikes of a local host included.
     *
     * @return array<string, array{string}>
     */
    public static function insecureApiUrls(): array
    {
        return [
            'plain http' => ['http://api.zippendo.com'],
            'other scheme' => ['ftp://api.zippendo.com'],
            'no scheme' => ['api.zippendo.com'],
            'no host' => ['https://'],
            'lookalike host' => ['http://localhost.evil.example'],
            'userinfo trick' => ['http://localhost@evil.example'],
            'empty' => [''],
        ];
    }

    /**
     * Plain http to the Docker host, localhost or the loopback address is allowed, the trailing slash dropped.
     *
     * @param string $apiUrl
     * @param string $pingUrl The address the ping must go to.
     * @return void
     * @test
     * @dataProvider developmentApiUrls
     */
    #[Test]
    #[DataProvider('developmentApiUrls')]
    public function allowsPlainHttpForLocalDevelopment(string $apiUrl, string $pingUrl): void
    {
        $this->scopeConfig->set(Config::XML_PATH_API_URL, $apiUrl);
        $http = FakeHttpClient::answering(200, $this->encode(['channelId' => 'cmabc', 'orgName' => 'Anna']));

        $this->client($http)->ping();

        $this->assertSame($pingUrl, $http->lastRequest()['url']);
    }

    /**
     * Local plain-http addresses, each with the ping address it must produce.
     *
     * @return array<string, array{string, string}>
     */
    public static function developmentApiUrls(): array
    {
        return [
            'docker host' => ['http://host.docker.internal:3001/', 'http://host.docker.internal:3001/checkout/ping'],
            'localhost' => ['http://localhost:3001', 'http://localhost:3001/checkout/ping'],
            'loopback' => ['http://127.0.0.1:3001', 'http://127.0.0.1:3001/checkout/ping'],
        ];
    }

    /**
     * A plain-http address passes the guard exactly when libcurl would connect to a local host.
     *
     * Plain http is allowed only to a local host, so the host the guard reads must be the one libcurl, under Magento's
     * curl client, connects to. Each address goes through the client, and the URL it would send (or, when refused,
     * would have sent) goes to libcurl itself: `localhost` is pinned to a listener on 127.0.0.1 and `evil.invalid` to
     * 127.0.0.2, where nothing listens, so no name is looked up and a connection to the listener proves libcurl read
     * `localhost`.
     *
     * @param string $apiUrl
     * @param bool $local Whether libcurl connects to localhost.
     * @return void
     * @test
     * @dataProvider ambiguousHosts
     */
    #[Test]
    #[DataProvider('ambiguousHosts')]
    public function readsTheHostLibcurlConnectsTo(string $apiUrl, bool $local): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($listener === false) {
            $this->fail('No local listener: ' . $errorMessage);
        }
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1);
        $apiUrl = strtr($apiUrl, ['{port}' => (string) $port]);
        $this->scopeConfig->set(Config::XML_PATH_API_URL, $apiUrl);
        $http = FakeHttpClient::answering(200, $this->encode(['channelId' => 'cmabc', 'orgName' => 'Anna']));

        try {
            $this->client($http)->ping();
            $sent = $http->lastRequest()['url'];
        } catch (ApiException) {
            $sent = null;
        }

        $curl = curl_init();
        if ($curl === false) {
            $this->fail('libcurl did not start.');
        }
        curl_setopt_array($curl, [
            CURLOPT_URL => $sent ?? rtrim($apiUrl, '/') . '/checkout/ping',
            CURLOPT_CONNECT_ONLY => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_RESOLVE => [
                "localhost:$port:127.0.0.1",
                "evil.invalid:$port:127.0.0.2",
                'evil.invalid:80:127.0.0.2',
            ],
        ]);
        curl_exec($curl);
        $reachedLocalhost = curl_errno($curl) === 0 && curl_getinfo($curl, CURLINFO_PRIMARY_PORT) === $port;
        unset($curl);
        fclose($listener);

        $this->assertSame($local, $sent !== null, 'guard');
        $this->assertSame($local, $reachedLocalhost, 'libcurl');
    }

    /**
     * Addresses whose host a URL parser and libcurl could read differently.
     *
     * @return array<string, array{string, bool}>
     */
    public static function ambiguousHosts(): array
    {
        return [
            'backslash before the userinfo @' => ['http://evil.invalid\\@localhost:{port}/', true],
            'backslash after a local name' => ['http://localhost\\@evil.invalid:{port}/', false],
            'local name as userinfo' => ['http://localhost@evil.invalid:{port}/', false],
            '@ inside the fragment' => ['http://localhost:{port}#@evil.invalid/', true],
            '@ after a fragment mark' => ['http://evil.invalid#@localhost:{port}/', false],
            '@ after a query mark' => ['http://evil.invalid?@localhost:{port}/', false],
        ];
    }

    /**
     * A point search posts the rate and destination and fills absent fields with null.
     *
     * @return void
     * @test
     */
    #[Test]
    public function searchesServicePoints(): void
    {
        $point = self::POINT;
        $point['lat'] = 55;
        unset($point['address1'], $point['distance']);
        $http = FakeHttpClient::answering(200, $this->encode(['servicePoints' => [$point]]));

        $points = $this->client($http)->servicePoints('postnord:PNL19:rule_01HZX9K2QG', self::DESTINATION);

        $request = $http->lastRequest();
        $this->assertSame('https://api.zippendo.com/checkout/service-points', $request['url']);
        $this->assertSame(
            ['rateId' => 'postnord:PNL19:rule_01HZX9K2QG', 'destination' => self::DESTINATION],
            json_decode((string) $request['body'], true)
        );
        $this->assertSame([
            [
                'servicePointId' => '1234567',
                'name' => 'PostNord Pakkeshop Netto',
                'address1' => null,
                'address2' => null,
                'postalCode' => '2200',
                'city' => 'København N',
                'countryCode' => 'DK',
                'lat' => 55.0,
                'lng' => 12.5528,
                'distance' => null,
                'openingHours' => ['Man-Fre: 08:00-20:00'],
            ],
        ], $points);
    }

    /**
     * A point with a missing or mistyped field throws rather than show a broken list.
     *
     * @param array<string,mixed> $point
     * @return void
     * @test
     * @dataProvider malformedServicePoints
     */
    #[Test]
    #[DataProvider('malformedServicePoints')]
    public function throwsOnMalformedServicePoint(array $point): void
    {
        $http = FakeHttpClient::answering(200, $this->encode(['servicePoints' => [$point]]));

        $error = $this->apiException(fn () => $this->client($http)->servicePoints('a:b:c', self::DESTINATION));

        $this->assertSame(
            'Something went wrong while contacting Zippendo. Try again in a moment.',
            $error->getMessage()
        );
    }

    /**
     * Points one field off the agreed shape.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function malformedServicePoints(): array
    {
        return [
            'no latitude' => [array_diff_key(self::POINT, ['lat' => true])],
            'street not a string' => [array_replace(self::POINT, ['address1' => 155])],
            'distance as a string' => [array_replace(self::POINT, ['distance' => '320'])],
            'opening hours not a list of strings' => [array_replace(self::POINT, ['openingHours' => ['Man-Fre', 8]])],
        ];
    }

    /**
     * A ping whose store URL is not a string throws.
     *
     * @return void
     * @test
     */
    #[Test]
    public function throwsOnSiteUrlOfTheWrongType(): void
    {
        $http = FakeHttpClient::answering(
            200,
            $this->encode(['channelId' => 'cmabc', 'siteUrl' => 42, 'orgName' => 'Anna'])
        );

        $error = $this->apiException(fn () => $this->client($http)->ping());

        $this->assertSame(
            'Something went wrong while contacting Zippendo. Try again in a moment.',
            $error->getMessage()
        );
    }

    /**
     * A ping is a GET with the bearer, answered with the channel, store URL and organisation.
     *
     * @return void
     * @test
     */
    #[Test]
    public function pingsTheChannel(): void
    {
        $http = FakeHttpClient::answering(200, $this->encode([
            'channelId' => 'cmabc',
            'siteUrl' => 'https://butik.dk',
            'orgName' => "Anna's Butik ApS",
        ]));

        $answer = $this->client($http)->ping();

        $request = $http->lastRequest();
        $this->assertSame('GET', $request['method']);
        $this->assertSame('https://api.zippendo.com/checkout/ping', $request['url']);
        $this->assertSame('Bearer ' . self::TOKEN, $request['headers']['Authorization']);
        $this->assertSame(
            ['channelId' => 'cmabc', 'siteUrl' => 'https://butik.dk', 'orgName' => "Anna's Butik ApS"],
            $answer
        );
    }

    /**
     * The picker's map key and pins are a GET with the bearer and shorter timeouts than the points they come with.
     *
     * @return void
     * @test
     */
    #[Test]
    public function asksForThePickersMapAndPins(): void
    {
        $http = FakeHttpClient::answering(200, $this->encode([
            'map' => ['googleMapsApiKey' => 'AIzaSyD-shop-key'],
            'pins' => ['postnord' => self::PIN],
        ]));

        $answer = $this->client($http)->picker();

        $request = $http->lastRequest();
        $this->assertSame('GET', $request['method']);
        $this->assertSame('https://api.zippendo.com/checkout/picker', $request['url']);
        $this->assertSame('Bearer ' . self::TOKEN, $request['headers']['Authorization']);
        $this->assertSame(3, $request['timeout']);
        $this->assertSame(2, $request['options'][CURLOPT_CONNECTTIMEOUT]);
        $this->assertSame(
            [
                'map' => ['googleMapsApiKey' => 'AIzaSyD-shop-key'],
                'pins' => ['postnord' => self::PIN],
                'pinsComplete' => true,
            ],
            $answer
        );
    }

    /**
     * Without a key the map is null; no pins arrive as an empty JSON object, which PHP decodes as a list.
     *
     * @return void
     * @test
     */
    #[Test]
    public function readsThePickerWithoutAMapOrPins(): void
    {
        $http = FakeHttpClient::answering(200, '{"map":null,"pins":{},"pinsComplete":true}');

        $this->assertSame(['map' => null, 'pins' => [], 'pinsComplete' => true], $this->client($http)->picker());
    }

    /**
     * Zippendo says when it left pins out to answer in time; an API that predates the field sends every pin it has.
     *
     * @return void
     * @test
     */
    #[Test]
    public function readsWhetherThePinsAreComplete(): void
    {
        $bodies = ['{"map":null,"pins":{},"pinsComplete":false}' => false, '{"map":null,"pins":{}}' => true];
        foreach ($bodies as $body => $complete) {
            $http = FakeHttpClient::answering(200, $body);

            $this->assertSame($complete, $this->client($http)->picker()['pinsComplete'], $body);
        }
    }

    /**
     * A picker answer the module cannot read throws, so it shows neither a map nor a pin it was not promised.
     *
     * @param array<mixed> $body
     * @return void
     * @test
     * @dataProvider unexpectedPickerBodies
     */
    #[Test]
    #[DataProvider('unexpectedPickerBodies')]
    public function throwsOnAnUnexpectedPicker(array $body): void
    {
        $http = FakeHttpClient::answering(200, $this->encode($body));

        $error = $this->apiException(fn () => $this->client($http)->picker());

        $this->assertSame(200, $error->getStatus());
    }

    /**
     * Picker answers whose map or pins object breaks the contract.
     *
     * @return array<string, array{array<mixed>}>
     */
    public static function unexpectedPickerBodies(): array
    {
        return [
            'no pins' => [['map' => null]],
            'no map field' => [['pins' => []]],
            'a map without a key' => [['map' => ['googleMapsApiKey' => ''], 'pins' => []]],
            'a key that is no text' => [['map' => ['googleMapsApiKey' => 42], 'pins' => []]],
            'a map that is no object' => [['map' => 'AIzaSyD-shop-key', 'pins' => []]],
            'pins as a list' => [['map' => null, 'pins' => [self::PIN]]],
            'pins that are no object' => [['map' => null, 'pins' => self::PIN]],
            'pinsComplete that is no boolean' => [['map' => null, 'pins' => [], 'pinsComplete' => 'false']],
        ];
    }

    /**
     * A pin that is no PNG data URI is dropped alone: the map and the other carriers' pins stay.
     *
     * @return void
     * @test
     */
    #[Test]
    public function dropsOnlyAPinThatIsNoPngDataUri(): void
    {
        $http = FakeHttpClient::answering(200, $this->encode([
            'map' => ['googleMapsApiKey' => 'AIzaSyD-shop-key'],
            'pins' => [
                'postnord' => 'https://api.zippendo.com/shopify/checkout-picker/markers/postnord.png',
                'gls_dk' => 'data:image/svg+xml;base64,PHN2Zz4=',
                'dao_dk' => 'data:image/png;base64,<script>',
                'bring' => self::PIN . "\n",
                'posti' => 7,
                'dhl' => self::PIN,
            ],
        ]));

        $this->assertSame(
            [
                'map' => ['googleMapsApiKey' => 'AIzaSyD-shop-key'],
                'pins' => ['dhl' => self::PIN],
                'pinsComplete' => true,
            ],
            $this->client($http)->picker()
        );
    }

    /**
     * A channel without a store URL pings with the URL as null.
     *
     * @return void
     * @test
     */
    #[Test]
    public function pingAnswersWithoutSiteUrl(): void
    {
        $http = FakeHttpClient::answering(200, $this->encode(['channelId' => 'cmabc', 'orgName' => 'Anna']));

        $this->assertSame(
            ['channelId' => 'cmabc', 'siteUrl' => null, 'orgName' => 'Anna'],
            $this->client($http)->ping()
        );
    }

    /**
     * A notification posts the integer id to the channel's webhook with the topic header and tighter timeouts.
     *
     * @return void
     * @test
     */
    #[Test]
    public function notifiesOrderChangedWithIntegerId(): void
    {
        $http = FakeHttpClient::answering(202, '{"received":true}');
        $this->logger->expects($this->never())->method($this->anything());

        $this->assertTrue($this->client($http)->notifyOrderChanged(42));

        $request = $http->lastRequest();
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://api.zippendo.com/webhooks/order-channels/cmabc', $request['url']);
        $this->assertSame('{"orderId":42}', $request['body']);
        $this->assertSame('order.changed', $request['headers']['X-Zippendo-Topic']);
        $this->assertSame('Bearer ' . self::TOKEN, $request['headers']['Authorization']);
        $this->assertSame('Zippendo-Magento/' . ModuleVersion::VERSION, $request['headers']['User-Agent']);
        $this->assertSame('application/json', $request['headers']['Content-Type']);
        $this->assertSame('', $request['headers']['Expect'] ?? null);
        $this->assertSame(2, $request['timeout']);
        $this->assertSame(1, $request['options'][CURLOPT_CONNECTTIMEOUT]);
    }

    /**
     * A refused notification logs one warning with the order id and returns false.
     *
     * @return void
     * @test
     */
    #[Test]
    public function notifyLogsAndSwallowsRejection(): void
    {
        $http = FakeHttpClient::answering(401, '{"code":"WEBHOOK_SIGNATURE_INVALID","error":"x","message":"y"}');
        $this->expectWarningForOrder(42);

        $this->assertFalse($this->client($http)->notifyOrderChanged(42));
    }

    /**
     * A notification that cannot connect logs one warning and returns false.
     *
     * @return void
     * @test
     */
    #[Test]
    public function notifyLogsAndSwallowsTransportFailure(): void
    {
        $http = FakeHttpClient::failing('Connection timed out after 1001 milliseconds');
        $this->expectWarningForOrder(7);

        $this->assertFalse($this->client($http)->notifyOrderChanged(7));
    }

    /**
     * A notification without a token sends nothing, logs one warning and returns false.
     *
     * @return void
     * @test
     */
    #[Test]
    public function notifyLogsAndSwallowsMissingToken(): void
    {
        $this->scopeConfig->set(Config::XML_PATH_CHECKOUT_TOKEN, null);
        $http = FakeHttpClient::answering(202, '{}');
        $this->expectWarningForOrder(9);

        $this->assertFalse($this->client($http)->notifyOrderChanged(9));

        $this->assertSame([], $http->requests);
    }

    /**
     * An address and token given to withConnection() are used, trimmed, instead of the saved ones.
     *
     * @return void
     * @test
     */
    #[Test]
    public function usesAnExplicitConnection(): void
    {
        $http = FakeHttpClient::answering(200, $this->encode(['channelId' => 'cmother', 'orgName' => 'Anna']));

        $this->client($http)->withConnection('https://staging.zippendo.test/', ' zck_cmother_s3cret ')->ping();

        $request = $http->lastRequest();
        $this->assertSame('https://staging.zippendo.test/checkout/ping', $request['url']);
        $this->assertSame('Bearer zck_cmother_s3cret', $request['headers']['Authorization']);
    }

    /**
     * A client bound to a store reads that store's address and token.
     *
     * @return void
     * @test
     */
    #[Test]
    public function readsTheStoreScopeItIsBoundTo(): void
    {
        $this->scopeConfig
            ->set(Config::XML_PATH_API_URL, 'https://eu.zippendo.test', ScopeInterface::SCOPE_STORE, 3)
            ->set(Config::XML_PATH_CHECKOUT_TOKEN, 'zck_cmstore3_x', ScopeInterface::SCOPE_STORE, 3);
        $http = FakeHttpClient::answering(200, $this->encode(['channelId' => 'cmstore3', 'orgName' => 'Anna']));

        $this->client($http)->forStore(3)->ping();

        $request = $http->lastRequest();
        $this->assertSame('https://eu.zippendo.test/checkout/ping', $request['url']);
        $this->assertSame('Bearer zck_cmstore3_x', $request['headers']['Authorization']);
    }

    /**
     * A client over this HTTP fake and the test's settings.
     *
     * @param FakeHttpClient $http
     * @return Client
     */
    private function client(FakeHttpClient $http): Client
    {
        $factory = $this->createMock(ClientFactory::class);
        $factory->method('create')->willReturn($http);
        return new Client(
            $factory,
            new Config($this->scopeConfig),
            new ResponseParser(),
            new CheckoutKey(),
            $this->logger
        );
    }

    /**
     * Expects one warning naming this order, with the token in neither the message nor the context.
     *
     * @param int $orderId
     * @return void
     */
    private function expectWarningForOrder(int $orderId): void
    {
        $this->logger->expects($this->once())->method('warning')->with(
            $this->logicalNot($this->stringContains(self::TOKEN)),
            $this->callback(function (array $context) use ($orderId): bool {
                $this->assertSame($orderId, $context['orderId']);
                $this->assertStringNotContainsString(self::TOKEN, (string) json_encode($context));
                return true;
            })
        );
    }

    /**
     * JSON as Zippendo sends it, Danish letters unescaped.
     *
     * @param array<mixed> $payload
     * @return string
     */
    private function encode(array $payload): string
    {
        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
    }

    /**
     * The ApiException the call throws; fails the test when it throws none.
     *
     * @param callable $call
     * @return ApiException
     */
    private function apiException(callable $call): ApiException
    {
        try {
            $call();
        } catch (ApiException $error) {
            return $error;
        }
        $this->fail('Expected an ApiException.');
    }
}
