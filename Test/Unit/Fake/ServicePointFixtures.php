<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Fake;

use Magento\Framework\HTTP\ClientFactory;
use Magento\Framework\HTTP\ClientInterface;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address as OrderAddress;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\Api\AnswerCache;
use Zippendo\Shipping\Model\Api\CheckoutKey;
use Zippendo\Shipping\Model\Api\FailureContext;
use Zippendo\Shipping\Model\Api\Client;
use Zippendo\Shipping\Model\Api\ResponseParser;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Model\Rates\MethodCode;
use Zippendo\Shipping\Model\ServicePoint\OrderServiceCode;
use Zippendo\Shipping\Model\ServicePoint\PickerConfig;
use Zippendo\Shipping\Model\ServicePoint\PickerFormat;
use Zippendo\Shipping\Model\ServicePoint\PointSearch;
use Zippendo\Shipping\Model\ServicePointSelection;

/**
 * The service-point model wired as in the store, on fakes: Zippendo answers through `FakeHttpClient` (its picker
 * call with `PICKER` unless a test says otherwise), the cache is in memory, quote writes are recorded. The quote's
 * store (3) has its own token, so a read at another scope fails.
 */
class ServicePointFixtures
{
    public const STORE_ID = 3;

    public const TOKEN = 'zck_cmxf5grd200154xq08o10po8e_s3cr3t-Tok_en';

    public const RATE_ID = 'gls_dk:shop-delivery:cmxf5grf300174xq0wj4k4080';

    public const METHOD_CODE = 'p__gls_dk__shop-delivery__cmxf5grf300174xq0wj4k4080';

    public const OTHER_RATE_ID = 'postnord:PNL13:cmxf5grf300174xq0postnord1';

    public const OTHER_METHOD_CODE = 'p__postnord__PNL13__cmxf5grf300174xq0postnord1';

    public const HOME_RATE_ID = 'gls_dk:private-delivery:cmxf5grep00164xq00k6vp32g';

    public const HOME_METHOD_CODE = 'h__gls_dk__private-delivery__cmxf5grep00164xq00k6vp32g';

    public const GLS_PIN = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAAB/A==';

    /** The merchant's map key and a pin for GLS, as Zippendo's /checkout/picker sends them. */
    public const PICKER = [
        'map' => ['googleMapsApiKey' => 'AIzaSyD-shop-key'],
        'pins' => ['gls_dk' => self::GLS_PIN],
        'pinsComplete' => true,
    ];

    /** Two GLS pakkeshops near 2100 København Ø, as Zippendo's /checkout/service-points sends them. */
    public const POINTS = [
        [
            'servicePointId' => '95558',
            'name' => 'Netto Østerbrogade',
            'address1' => 'Østerbrogade 120',
            'postalCode' => '2100',
            'city' => 'København Ø',
            'countryCode' => 'DK',
            'lat' => 55.7101,
            'lng' => 12.5781,
            'distance' => 320,
            'openingHours' => ['Man-Fre: 08:00-22:00', 'Lør-Søn: 08:00-21:00'],
        ],
        [
            'servicePointId' => '95561',
            'name' => 'Føtex Trianglen',
            'address1' => 'Blegdamsvej 1',
            'postalCode' => '2100',
            'city' => 'København Ø',
            'countryCode' => 'DK',
            'lat' => 55.6995,
            'lng' => 12.5763,
            'distance' => 870,
            'openingHours' => [],
        ],
    ];

    /**
     * The store's settings: active, the production API address and the store's own token.
     *
     * @var FakeScopeConfig
     */
    public FakeScopeConfig $scopeConfig;

    /**
     * The checkout answer cache, in memory.
     *
     * @var FakeCache
     */
    public FakeCache $cache;

    /**
     * Every log record of the wired classes.
     *
     * @var FakeLogger
     */
    public FakeLogger $logger;

    /**
     * The quote column writes, recorded instead of written.
     *
     * @var FakeSelectionStorage
     */
    public FakeSelectionStorage $storage;

    /**
     * Wires the fakes with the store's settings: active, the production API address and its own token.
     *
     * @param TestCase $test
     * @param FakeHttpClient $http
     */
    public function __construct(
        private readonly TestCase $test,
        public FakeHttpClient $http
    ) {
        $this->scopeConfig = (new FakeScopeConfig())
            ->set(Config::XML_PATH_ACTIVE, '1', 'store', self::STORE_ID)
            ->set(Config::XML_PATH_API_URL, 'https://api.zippendo.com', 'store', self::STORE_ID)
            ->set(Config::XML_PATH_CHECKOUT_TOKEN, self::TOKEN, 'store', self::STORE_ID);
        $this->cache = new FakeCache();
        $this->logger = new FakeLogger();
        $this->storage = new FakeSelectionStorage();
    }

    /**
     * A world where Zippendo answers this status and body, by default the two points, and its picker `PICKER`.
     *
     * @param TestCase $test
     * @param int $status
     * @param string|null $body
     * @return self
     */
    public static function answering(TestCase $test, int $status = 200, ?string $body = null): self
    {
        $body ??= (string) json_encode(['servicePoints' => self::POINTS], JSON_UNESCAPED_UNICODE);
        $http = FakeHttpClient::answering($status, $body)
            ->answeringPath('/checkout/picker', 200, (string) json_encode(self::PICKER, JSON_UNESCAPED_SLASHES));
        return new self($test, $http);
    }

    /**
     * A world where Zippendo cannot be reached.
     *
     * @param TestCase $test
     * @return self
     */
    public static function unreachable(TestCase $test): self
    {
        return new self($test, FakeHttpClient::failing('Failed to connect to api.zippendo.com port 443'));
    }

    /**
     * The module's settings over the store's fake configuration.
     *
     * @return Config
     */
    public function config(): Config
    {
        return new Config($this->scopeConfig);
    }

    /**
     * The point search with its client and answer cache on the fakes.
     *
     * @return PointSearch
     */
    public function search(): PointSearch
    {
        $config = $this->config();
        $parser = new ResponseParser();
        return new PointSearch(
            new Client($this->httpFactory(), $config, $parser, new CheckoutKey(), $this->logger),
            new AnswerCache($this->cache, $config, $parser, $this->logger),
            new FailureContext(),
            $this->logger
        );
    }

    /**
     * The picker's map key and pins with their client and answer cache on the fakes.
     *
     * @return PickerConfig
     */
    public function pickerConfig(): PickerConfig
    {
        $config = $this->config();
        $parser = new ResponseParser();
        return new PickerConfig(
            new Client($this->httpFactory(), $config, $parser, new CheckoutKey(), $this->logger),
            new AnswerCache($this->cache, $config, $parser, $this->logger),
            new FailureContext(),
            $this->logger
        );
    }

    /**
     * The stored choice on the point search, writing to the recording storage.
     *
     * @return ServicePointSelection
     */
    public function selection(): ServicePointSelection
    {
        return new ServicePointSelection($this->search(), $this->storage, new ResponseParser(), new MethodCode());
    }

    /**
     * The picker's answer format.
     *
     * @return PickerFormat
     */
    public function picker(): PickerFormat
    {
        return new PickerFormat();
    }

    /**
     * The order service code writer on the stored choice.
     *
     * @return OrderServiceCode
     */
    public function orderServiceCode(): OrderServiceCode
    {
        return new OrderServiceCode($this->selection(), new MethodCode(), $this->logger);
    }

    /**
     * An open quote of the store with one item; the data given overrides those defaults.
     *
     * @param array<string,mixed> $data
     * @return Quote
     */
    public function quote(array $data = []): Quote
    {
        /** @var Quote $quote */
        $quote = (new ObjectManager($this->test))->getObject(Quote::class);
        // The helper's mocked resource names no id field, so getId() would read nothing.
        $quote->setIdFieldName('entity_id');
        $quote->setData(
            $data + ['entity_id' => 41, 'store_id' => self::STORE_ID, 'is_active' => 1, 'items_count' => 1]
        );
        return $quote;
    }

    /**
     * An order as `QuoteManagement::submitQuote` hands it to `sales_model_service_quote_submit_before`.
     *
     * @param string $shippingMethod
     * @param string|null $countryId
     * @param string|null $postcode
     * @return Order
     */
    public function order(string $shippingMethod, ?string $countryId = 'DK', ?string $postcode = '2100'): Order
    {
        $objectManager = new ObjectManager($this->test);
        /** @var OrderAddress $address */
        $address = $objectManager->getObject(OrderAddress::class);
        $address->setData(['address_type' => 'shipping', 'country_id' => $countryId, 'postcode' => $postcode]);
        /** @var Order $order */
        $order = $objectManager->getObject(Order::class);
        $order->setData([
            'increment_id' => '000000107',
            'store_id' => self::STORE_ID,
            'shipping_method' => $shippingMethod,
            'addresses' => [$address],
        ]);
        return $order;
    }

    /**
     * The selection the select endpoint stores for the first point near 2100.
     *
     * @param string $methodCode
     * @param string $rateId
     * @param string $postalCode
     * @param string $countryCode
     * @return string
     */
    public function storedSelection(
        string $methodCode = self::METHOD_CODE,
        string $rateId = self::RATE_ID,
        string $postalCode = '2100',
        string $countryCode = 'DK'
    ): string {
        return (string) json_encode([
            'methodCode' => $methodCode,
            'rateId' => $rateId,
            'point' => (new ResponseParser())->servicePoints(['servicePoints' => [self::POINTS[0]]])[0] ?? null,
            'postalCode' => $postalCode,
            'countryCode' => $countryCode,
        ]);
    }

    /**
     * A client factory that hands out the fake HTTP client every time.
     *
     * @return ClientFactory
     */
    private function httpFactory(): ClientFactory
    {
        return new class ($this->http) extends ClientFactory {
            /**
             * Takes the one HTTP client every create() hands out.
             *
             * @param ClientInterface $http
             */
            public function __construct(
                private readonly ClientInterface $http
            ) {
            }

            /**
             * The fake HTTP client, whatever the data.
             *
             * @param array<string,mixed> $data
             * @return ClientInterface
             */
            public function create(array $data = []): ClientInterface
            {
                return $this->http;
            }
        };
    }
}
