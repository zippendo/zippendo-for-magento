<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model\Carrier;

use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Framework\HTTP\ClientFactory;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Quote\Model\Quote\Address\RateResult\ErrorFactory;
use Magento\Quote\Model\Quote\Address\RateResult\Method;
use Magento\Quote\Model\Quote\Address\RateResult\MethodFactory;
use Magento\Quote\Model\Quote\Item;
use Magento\Shipping\Model\Rate\Result;
use Magento\Shipping\Model\Rate\ResultFactory;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\Api\AnswerCache;
use Zippendo\Shipping\Model\Api\CheckoutKey;
use Zippendo\Shipping\Model\Api\FailureContext;
use Zippendo\Shipping\Model\Api\Client;
use Zippendo\Shipping\Model\Api\ResponseParser;
use Zippendo\Shipping\Model\Carrier\Zippendo;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Model\Rates\MethodCode;
use Zippendo\Shipping\Model\Rates\RequestBuilder;
use Zippendo\Shipping\Test\Unit\Fake\FakeCache;
use Zippendo\Shipping\Test\Unit\Fake\FakeHttpClient;
use Zippendo\Shipping\Test\Unit\Fake\FakeLogger;
use Zippendo\Shipping\Test\Unit\Fake\FakeProduct;
use Zippendo\Shipping\Test\Unit\Fake\FakeScopeConfig;

class ZippendoTest extends TestCase
{
    private const STORE_ID = 1;

    private const TOKEN = 'zck_cmabc_se_cret';

    private const HOME_RATE = [
        'rateId' => 'postnord:PNL13:rule_01HZX9K2QF',
        'label' => 'Standard DK',
        'description' => 'Levering til døren',
        'priceCents' => 3900,
        'currency' => 'DKK',
        'isServicePoint' => false,
    ];

    private const POINT_RATE = [
        'rateId' => 'gls_dk:SHOP:cm1',
        'label' => 'GLS Pakkeshop',
        'priceCents' => 2900,
        'currency' => 'DKK',
        'isServicePoint' => true,
        'servicePoints' => [
            ['servicePointId' => '95558', 'name' => 'Netto Østerbro', 'lat' => 55.7, 'lng' => 12.57],
        ],
    ];

    /**
     * Store 1's carrier settings, connection and weight unit.
     *
     * @var FakeScopeConfig
     */
    private FakeScopeConfig $scopeConfig;

    /**
     * The answer cache, in memory; a test can make it fail or start over.
     *
     * @var FakeCache
     */
    private FakeCache $cache;

    /**
     * Every log record of the carrier, client and cache.
     *
     * @var FakeLogger
     */
    private FakeLogger $logger;

    /**
     * Configures store 1 with the carrier on, the fallback off and a token.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->scopeConfig = new FakeScopeConfig();
        $this->configureStore(self::STORE_ID, self::TOKEN);
        $this->cache = new FakeCache();
        $this->logger = new FakeLogger();
    }

    /**
     * Each rate becomes a method under its encoded code, and the full address is sent.
     *
     * @return void
     * @test
     */
    #[Test]
    public function returnsOneMethodPerRate(): void
    {
        $http = $this->answering([self::HOME_RATE, self::POINT_RATE]);

        $result = $this->carrier($http)->collectRates($this->request());

        $this->assertSame([
            ['zippendo', 'Zippendo', 'h__postnord__PNL13__rule_01HZX9K2QF', 'Standard DK', 39.0, 39.0],
            ['zippendo', 'Zippendo', 'p__gls_dk__SHOP__cm1', 'GLS Pakkeshop', 29.0, 29.0],
        ], $this->methods($result));
        $request = $http->lastRequest();
        $this->assertSame('https://api.zippendo.com/checkout/rates', $request['url']);
        $this->assertSame(
            ['countryCode' => 'DK', 'postalCode' => '2100', 'city' => 'København Ø', 'address1' => 'Østerbrogade 42'],
            json_decode((string) $request['body'], true)['destination']
        );
    }

    /**
     * Every way the rates call can fail: an error, no connection, an unreadable answer and a PHP error.
     *
     * @return array<string, array{FakeHttpClient|\Throwable}>
     */
    public static function failures(): array
    {
        return [
            'server error' => [FakeHttpClient::answering(500, '{"code":"INTERNAL_SERVER_ERROR"}')],
            'unreachable' => [FakeHttpClient::failing('Connection timed out after 5001 milliseconds')],
            'unreadable answer' => [FakeHttpClient::answering(200, '<html>Bad gateway</html>')],
            'not an API exception' => [new \TypeError('Unsupported operand types')],
        ];
    }

    /**
     * A failure shows the fallback rate when it is on, and no Zippendo methods when it is off.
     *
     * @param FakeHttpClient|\Throwable $failure A client that fails, or the error creating one throws.
     * @return void
     * @test
     * @dataProvider failures
     */
    #[Test]
    #[DataProvider('failures')]
    public function fallsBackWhenApiFails(FakeHttpClient|\Throwable $failure): void
    {
        $this->scopeConfig->set('carriers/zippendo/fallback_enabled', '1', 'store', self::STORE_ID);

        $result = $this->carrier($failure)->collectRates($this->request());

        $this->assertSame(
            [['zippendo', 'Zippendo', 'fallback', 'Standard delivery', 49.0, 49.0]],
            $this->methods($result)
        );

        $this->scopeConfig->set('carriers/zippendo/fallback_enabled', '0', 'store', self::STORE_ID);
        $this->cache = new FakeCache();

        $this->assertFalse($this->carrier($failure)->collectRates($this->request()));
    }

    /**
     * A refused call logs one warning with the status and error code, never the token.
     *
     * @return void
     * @test
     */
    #[Test]
    public function logsAFailureWithoutTheToken(): void
    {
        $http = FakeHttpClient::answering(401, '{"code":"CHECKOUT_TOKEN_INVALID"}');

        $this->carrier($http)->collectRates($this->request());

        $warnings = $this->logger->warnings();
        $this->assertCount(1, $warnings);
        $this->assertSame(401, $warnings[0]['context']['status']);
        $this->assertSame('CHECKOUT_TOKEN_INVALID', $warnings[0]['context']['code']);
        $this->assertStringNotContainsString(self::TOKEN, (string) json_encode($this->logger->records));
    }

    /**
     * The same cart and address are answered from the cache for 600 seconds.
     *
     * @return void
     * @test
     */
    #[Test]
    public function cachesIdenticalRequests(): void
    {
        $http = $this->answering([self::HOME_RATE, self::POINT_RATE]);

        $first = $this->carrier($http)->collectRates($this->request());
        $second = $this->carrier($http)->collectRates($this->request());

        $this->assertCount(1, $http->requests);
        $this->assertSame($this->methods($first), $this->methods($second));
        $this->assertSame(600, $this->cache->saves[0]['lifeTime']);
    }

    /**
     * Another postcode is another request, not a cache hit.
     *
     * @return void
     * @test
     */
    #[Test]
    public function asksAgainForAnotherCart(): void
    {
        $http = $this->answering([self::HOME_RATE]);

        $this->carrier($http)->collectRates($this->request());
        $this->carrier($http)->collectRates($this->request()->setDestPostcode('8000'));

        $this->assertCount(2, $http->requests);
    }

    /**
     * A failure is cached 60 seconds, the fallback shown meanwhile without asking again.
     *
     * @return void
     * @test
     */
    #[Test]
    public function remembersAFailureForAMinute(): void
    {
        $this->scopeConfig->set('carriers/zippendo/fallback_enabled', '1', 'store', self::STORE_ID);
        $http = FakeHttpClient::answering(503, '{"code":"SERVICE_UNAVAILABLE"}');

        $this->carrier($http)->collectRates($this->request());
        $second = $this->carrier($http)->collectRates($this->request());

        $this->assertCount(1, $http->requests);
        $this->assertSame(60, $this->cache->saves[0]['lifeTime']);
        $this->assertSame('fallback', $this->methods($second)[0][2]);
    }

    /**
     * An outage pauses the store's rates for a minute: another postcode gets the fallback without a call.
     *
     * @return void
     * @test
     */
    #[Test]
    public function pausesEveryCartOfTheStoreDuringAnOutage(): void
    {
        $this->scopeConfig->set('carriers/zippendo/fallback_enabled', '1', 'store', self::STORE_ID);
        $http = FakeHttpClient::failing('Connection timed out after 5001 milliseconds');

        $this->carrier($http)->collectRates($this->request());
        $other = $this->carrier($http)->collectRates($this->request()->setDestPostcode('8000'));

        $this->assertCount(1, $http->requests);
        $this->assertSame('fallback', $this->methods($other)[0][2]);
    }

    /**
     * A carrier failing behind Zippendo (a 503 with a `CARRIER_` code) is remembered for that cart only.
     *
     * @return void
     * @test
     */
    #[Test]
    public function keepsAskingForOtherCartsWhenACarrierFails(): void
    {
        $http = FakeHttpClient::answering(503, '{"code":"CARRIER_NOT_RESPONDING"}');

        $this->carrier($http)->collectRates($this->request());
        $this->carrier($http)->collectRates($this->request()->setDestPostcode('8000'));

        $this->assertCount(2, $http->requests);
    }

    /**
     * A refusal of one cart is remembered for that cart only: another postcode still asks.
     *
     * @return void
     * @test
     */
    #[Test]
    public function keepsAskingForOtherCartsAfterARefusal(): void
    {
        $http = FakeHttpClient::answering(422, '{"code":"VALIDATION_FAILED"}');

        $this->carrier($http)->collectRates($this->request());
        $this->carrier($http)->collectRates($this->request()->setDestPostcode('8000'));

        $this->assertCount(2, $http->requests);
    }

    /**
     * A down cache does not stop the rates.
     *
     * @return void
     * @test
     */
    #[Test]
    public function keepsQuotingWhenTheCacheIsDown(): void
    {
        $this->cache->failing = true;
        $http = $this->answering([self::HOME_RATE]);

        $result = $this->carrier($http)->collectRates($this->request());

        $this->assertSame('h__postnord__PNL13__rule_01HZX9K2QF', $this->methods($result)[0][2]);
    }

    /**
     * The quote's store token is sent, not the default scope's.
     *
     * @return void
     * @test
     */
    #[Test]
    public function usesTheQuotesStoreConnection(): void
    {
        $this->scopeConfig
            ->set(Config::XML_PATH_API_URL, 'https://api.zippendo.com', 'default')
            ->set(Config::XML_PATH_CHECKOUT_TOKEN, 'zck_cmdefault_s3cret', 'default');
        $this->configureStore(3, 'zck_cmstore3_s3cret');
        $http = $this->answering([self::HOME_RATE]);

        $result = $this->carrier($http, 'DKK', 3)->collectRates($this->request(3));

        $this->assertSame('Bearer zck_cmstore3_s3cret', $http->lastRequest()['headers']['Authorization']);
        $this->assertCount(1, $this->methods($result));
    }

    /**
     * The cart is sent in the base currency; a rate in another currency is dropped and logged.
     *
     * @return void
     * @test
     */
    #[Test]
    public function sendsTheBaseCurrencyAndDropsRatesInAnother(): void
    {
        $euroRate = ['rateId' => 'dhl:EXPRESS:rule_2', 'currency' => 'EUR'] + self::HOME_RATE;
        $http = $this->answering([self::HOME_RATE, $euroRate]);

        $result = $this->carrier($http, 'DKK')->collectRates($this->request());

        $this->assertSame('DKK', json_decode((string) $http->lastRequest()['body'], true)['cart']['currency']);
        $this->assertSame(['h__postnord__PNL13__rule_01HZX9K2QF'], array_column($this->methods($result), 2));
        $this->assertSame(
            [['rateId' => 'dhl:EXPRESS:rule_2', 'currency' => 'EUR', 'baseCurrency' => 'DKK']],
            array_column($this->logger->warnings(), 'context')
        );
    }

    /**
     * A rate currency in lower case still matches the base currency.
     *
     * @return void
     * @test
     */
    #[Test]
    public function readsARateCurrencyInAnyCase(): void
    {
        $http = $this->answering([['currency' => 'dkk'] + self::HOME_RATE]);

        $this->assertCount(1, $this->methods($this->carrier($http, 'DKK')->collectRates($this->request())));
    }

    /**
     * The free shipping flag as Magento's totals set it and as a boolean.
     *
     * @return array<string, array{int|bool}>
     */
    public static function freeShippingFlags(): array
    {
        // The shipping total sets the address flag as an int (Quote\Address\Total\Shipping::collect).
        return ['as Magento sets it' => [1], 'as a boolean' => [true]];
    }

    /**
     * Free shipping from a cart rule prices every method at zero.
     *
     * @param int|bool $flag The address's free shipping flag.
     * @return void
     * @test
     * @dataProvider freeShippingFlags
     */
    #[Test]
    #[DataProvider('freeShippingFlags')]
    public function freeShippingZeroesEveryMethod(int|bool $flag): void
    {
        $http = $this->answering([self::HOME_RATE, self::POINT_RATE]);

        $result = $this->carrier($http)->collectRates($this->request()->setData('free_shipping', $flag));

        $this->assertSame([
            ['zippendo', 'Zippendo', 'h__postnord__PNL13__rule_01HZX9K2QF', 'Standard DK', 0.0, 0.0],
            ['zippendo', 'Zippendo', 'p__gls_dk__SHOP__cm1', 'GLS Pakkeshop', 0.0, 0.0],
        ], $this->methods($result));
    }

    /**
     * Free shipping prices the fallback at zero as well.
     *
     * @return void
     * @test
     */
    #[Test]
    public function freeShippingZeroesTheFallbackToo(): void
    {
        $this->scopeConfig->set('carriers/zippendo/fallback_enabled', '1', 'store', self::STORE_ID);
        $http = FakeHttpClient::answering(500, '{}');

        $result = $this->carrier($http)->collectRates($this->request()->setData('free_shipping', 1));

        $this->assertSame(0.0, $this->methods($result)[0][4]);
    }

    /**
     * A rate id with no method code is skipped and logged; the others are shown.
     *
     * @return void
     * @test
     */
    #[Test]
    public function skipsARateWhoseIdCannotBeAMethodCode(): void
    {
        $http = $this->answering([['rateId' => 'gls_:SHOP:cm1'] + self::POINT_RATE, self::HOME_RATE]);

        $result = $this->carrier($http)->collectRates($this->request());

        $this->assertSame(['h__postnord__PNL13__rule_01HZX9K2QF'], array_column($this->methods($result), 2));
        $this->assertSame([['rateId' => 'gls_:SHOP:cm1']], array_column($this->logger->warnings(), 'context'));
    }

    /**
     * No rates from Zippendo is an answer: no methods and no fallback.
     *
     * @return void
     * @test
     */
    #[Test]
    public function answersNoMethodsWhenNoRuleMatches(): void
    {
        $this->scopeConfig->set('carriers/zippendo/fallback_enabled', '1', 'store', self::STORE_ID);

        $result = $this->carrier($this->answering([]))->collectRates($this->request());

        $this->assertSame([], $this->methods($result));
    }

    /**
     * Without a postcode or country nothing is asked and nothing is offered.
     *
     * @return void
     * @test
     */
    #[Test]
    public function asksNothingBeforeAPostcode(): void
    {
        $http = $this->answering([self::HOME_RATE]);

        $this->assertFalse($this->carrier($http)->collectRates($this->request()->setDestPostcode('  ')));
        $this->assertFalse($this->carrier($http)->collectRates($this->request()->setData('dest_country_id', null)));
        $this->assertCount(0, $http->requests);
    }

    /**
     * Where the store makes the postcode optional, an address without one is quoted.
     *
     * It is sent with an empty postcode; a Danish address still waits for its postcode.
     *
     * @return void
     * @test
     */
    #[Test]
    public function quotesWithoutAPostcodeWhereTheStoreMakesItOptional(): void
    {
        $this->scopeConfig->set(Config::XML_PATH_OPTIONAL_POSTCODE_COUNTRIES, 'IE,HK,MO,PA', 'store', self::STORE_ID);
        $http = $this->answering([self::HOME_RATE]);

        $irish = $this->carrier($http)->collectRates(
            $this->request()->setDestCountryId('IE')->setDestPostcode('')->setDestCity('Dublin')
        );
        $danish = $this->carrier($http)->collectRates($this->request()->setDestPostcode(''));

        $this->assertCount(1, $this->methods($irish));
        $this->assertCount(1, $http->requests);
        $sent = json_decode((string) $http->requests[0]['body'], true);
        $this->assertSame(['IE', ''], [$sent['destination']['countryCode'], $sent['destination']['postalCode']]);
        $this->assertFalse($danish);
    }

    /**
     * A store with the carrier off offers nothing and asks nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function offersNothingWhenDisabled(): void
    {
        $this->scopeConfig->set('carriers/zippendo/active', '0', 'store', self::STORE_ID);
        $http = $this->answering([self::HOME_RATE]);

        $this->assertFalse($this->carrier($http)->collectRates($this->request()));
        $this->assertCount(0, $http->requests);
    }

    /**
     * A store without a base currency shows the fallback without asking and logs why.
     *
     * @return void
     * @test
     */
    #[Test]
    public function fallsBackWhenTheStoreHasNoBaseCurrency(): void
    {
        $this->scopeConfig->set('carriers/zippendo/fallback_enabled', '1', 'store', self::STORE_ID);
        $http = $this->answering([self::HOME_RATE]);
        $carrier = $this->carrier($http, store: $this->createMock(StoreInterface::class));

        $this->assertSame('fallback', $this->methods($carrier->collectRates($this->request()))[0][2]);
        $this->assertCount(0, $http->requests);
        $reason = (string) $this->logger->warnings()[0]['context']['reason'];
        $this->assertStringContainsString('no base currency', $reason);
    }

    /**
     * A fallback price that is no number offers no fallback rather than a free one.
     *
     * @return void
     * @test
     */
    #[Test]
    public function offersNoFallbackAtAnUnreadablePrice(): void
    {
        $this->scopeConfig
            ->set('carriers/zippendo/fallback_enabled', '1', 'store', self::STORE_ID)
            ->set('carriers/zippendo/fallback_price', 'gratis', 'store', self::STORE_ID);

        $this->assertFalse($this->carrier(FakeHttpClient::answering(500, '{}'))->collectRates($this->request()));
    }

    /**
     * A blank fallback label shows the translated default name.
     *
     * @return void
     * @test
     */
    #[Test]
    public function namesTheFallbackWhenItsLabelIsEmpty(): void
    {
        $this->scopeConfig
            ->set('carriers/zippendo/fallback_enabled', '1', 'store', self::STORE_ID)
            ->set('carriers/zippendo/fallback_title', ' ', 'store', self::STORE_ID);

        $result = $this->carrier(FakeHttpClient::answering(500, '{}'))->collectRates($this->request());

        $this->assertSame('Standard delivery', $this->methods($result)[0][3]);
    }

    /**
     * The shipped config.xml leaves the label empty, so each store view's language names it.
     *
     * @return void
     * @test
     */
    #[Test]
    public function shipsNoFallbackLabelSoTheStoreLanguageNamesIt(): void
    {
        $config = simplexml_load_file(dirname(__DIR__, 4) . '/etc/config.xml');

        $this->assertNotFalse($config);
        $this->assertSame('', (string) $config->default->carriers->zippendo->fallback_title);
    }

    /**
     * The shipped fallback is off and costs 0 when turned on, as the WooCommerce plugin's: no currency-blind amount.
     *
     * @return void
     * @test
     */
    #[Test]
    public function shipsTheFallbackOffAtNoCost(): void
    {
        $config = simplexml_load_file(dirname(__DIR__, 4) . '/etc/config.xml');
        $this->assertNotFalse($config);
        $shipped = $config->default->carriers->zippendo;
        $this->assertSame('0', (string) $shipped->fallback_enabled);

        $this->scopeConfig
            ->set('carriers/zippendo/fallback_enabled', '1', 'store', self::STORE_ID)
            ->set('carriers/zippendo/fallback_price', (string) $shipped->fallback_price, 'store', self::STORE_ID);
        $result = $this->carrier(FakeHttpClient::answering(500, '{}'))->collectRates($this->request());

        $this->assertSame(
            [['zippendo', 'Zippendo', 'fallback', 'Standard delivery', 0.0, 0.0]],
            $this->methods($result)
        );
    }

    /**
     * The fallback is the only method the carrier lists for the admin.
     *
     * @return void
     * @test
     */
    #[Test]
    public function listsTheFallbackAsItsOnlyFixedMethod(): void
    {
        $this->assertSame(
            ['fallback' => 'Standard delivery'],
            $this->carrier($this->answering([]))->getAllowedMethods()
        );
    }

    /**
     * Saves the carrier settings, connection and weight unit for this store.
     *
     * @param int $storeId
     * @param string $token
     * @return void
     */
    private function configureStore(int $storeId, string $token): void
    {
        $values = [
            'carriers/zippendo/active' => '1',
            'carriers/zippendo/title' => 'Zippendo',
            'carriers/zippendo/fallback_enabled' => '0',
            'carriers/zippendo/fallback_price' => '49',
            'carriers/zippendo/fallback_title' => '',
            Config::XML_PATH_API_URL => 'https://api.zippendo.com',
            Config::XML_PATH_CHECKOUT_TOKEN => $token,
            DirectoryHelper::XML_PATH_WEIGHT_UNIT => 'kgs',
        ];
        foreach ($values as $path => $value) {
            $this->scopeConfig->set($path, $value, 'store', $storeId);
        }
    }

    /**
     * A client that answers every rates call with these rates.
     *
     * @param list<array<string,mixed>> $rates
     * @return FakeHttpClient
     */
    private function answering(array $rates): FakeHttpClient
    {
        return FakeHttpClient::answering(200, (string) json_encode(['rates' => $rates], JSON_UNESCAPED_UNICODE));
    }

    /**
     * The carrier for this store over this client, its store answering this base currency unless one is given.
     *
     * @param FakeHttpClient|\Throwable $http A client, or the error creating one throws.
     * @param string $baseCurrency
     * @param int $storeId
     * @param StoreInterface|null $store Replaces the store that answers the base currency.
     * @return Zippendo
     */
    private function carrier(
        FakeHttpClient|\Throwable $http,
        string $baseCurrency = 'DKK',
        int $storeId = self::STORE_ID,
        ?StoreInterface $store = null
    ): Zippendo {
        $httpFactory = $this->createMock(ClientFactory::class);
        if ($http instanceof \Throwable) {
            $httpFactory->method('create')->willThrowException($http);
        } else {
            $httpFactory->method('create')->willReturn($http);
        }
        if ($store === null) {
            $store = $this->createMock(Store::class);
            $store->method('getBaseCurrencyCode')->willReturn($baseCurrency);
        }
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->with($storeId)->willReturn($store);
        $priceCurrency = $this->createMock(PriceCurrencyInterface::class);
        $priceCurrency->method('round')->willReturnCallback(fn (mixed $price): float => round((float) $price, 2));
        $methodFactory = $this->createMock(MethodFactory::class);
        $methodFactory->method('create')->willReturnCallback(fn (): Method => new Method($priceCurrency));
        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->method('create')->willReturnCallback(fn (): Result => new Result($storeManager));
        $config = new Config($this->scopeConfig);
        $parser = new ResponseParser();

        $carrier = new Zippendo(
            $this->scopeConfig,
            $this->createMock(ErrorFactory::class),
            $this->logger,
            $resultFactory,
            $methodFactory,
            new Client($httpFactory, $config, $parser, new CheckoutKey(), $this->logger),
            new RequestBuilder($this->scopeConfig),
            new AnswerCache($this->cache, $config, $parser, $this->logger),
            $storeManager,
            new MethodCode(),
            $config,
            new FailureContext()
        );
        // As CarrierFactory::create does for the quote's store.
        $carrier->setStore($storeId);
        return $carrier;
    }

    /**
     * A rate request for two of one item to Østerbrogade, 2100 København Ø.
     *
     * @param int $storeId
     * @return RateRequest
     */
    private function request(int $storeId = self::STORE_ID): RateRequest
    {
        /** @var Item $item */
        $item = (new ObjectManager($this))->getObject(Item::class);
        $item->setData([
            'sku' => 'SKU-1042-BLK',
            'qty' => 2,
            'base_row_total' => 498,
            'weight' => 0.5,
            'product' => FakeProduct::physical(),
        ]);
        return (new RateRequest())
            ->setStoreId($storeId)
            ->setAllItems([$item])
            ->setDestCountryId('DK')
            ->setDestPostcode('2100')
            ->setDestCity('København Ø')
            ->setDestStreet('Østerbrogade 42')
            // An int, as Address::requestShippingRates passes it, whatever RateRequest's @method says.
            ->setData('free_shipping', 0);
    }

    /**
     * Each method of the result as carrier, carrier title, code, title, price and cost.
     *
     * @param mixed $result What collectRates() returned.
     * @return list<array{mixed, mixed, mixed, mixed, mixed, mixed}>
     */
    private function methods(mixed $result): array
    {
        $this->assertInstanceOf(Result::class, $result);
        return array_map(
            fn (Method $method): array => [
                $method->getCarrier(),
                $method->getCarrierTitle(),
                $method->getMethod(),
                $method->getMethodTitle(),
                $method->getPrice(),
                $method->getCost(),
            ],
            $result->getAllRates()
        );
    }
}
