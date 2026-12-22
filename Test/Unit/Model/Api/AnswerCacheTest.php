<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model\Api;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\Api\AnswerCache;
use Zippendo\Shipping\Model\Api\ApiException;
use Zippendo\Shipping\Model\Api\ResponseParser;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Test\Unit\Fake\FakeCache;
use Zippendo\Shipping\Test\Unit\Fake\FakeLogger;
use Zippendo\Shipping\Test\Unit\Fake\FakeScopeConfig;

class AnswerCacheTest extends TestCase
{
    private const STORE_ID = 1;

    private const TOKEN = 'zck_cmabc_se_cret';

    private const PAYLOAD = [
        'destination' => ['countryCode' => 'DK', 'postalCode' => '2100'],
        'cart' => [
            'currency' => 'DKK',
            'subtotalCents' => 49800,
            'totalWeightGrams' => 1000,
            'totalQuantity' => 2,
            'items' => [['sku' => 'SKU-1042-BLK', 'quantity' => 2, 'priceCents' => 24900, 'grams' => 500]],
        ],
    ];

    private const RATES = [
        [
            'rateId' => 'postnord:PNL13:rule_01HZX9K2QF',
            'label' => 'Standard DK',
            'description' => null,
            'priceCents' => 3900,
            'currency' => 'DKK',
            'isServicePoint' => false,
        ],
    ];

    private const POINTS_PAYLOAD = [
        'rateId' => 'gls_dk:shop-delivery:cm1',
        'destination' => ['countryCode' => 'DK', 'postalCode' => '2100'],
    ];

    private const POINTS = [
        [
            'servicePointId' => '95558',
            'name' => 'Netto Østerbrogade',
            'address1' => 'Østerbrogade 120',
            'address2' => null,
            'postalCode' => '2100',
            'city' => 'København Ø',
            'countryCode' => 'DK',
            'lat' => 55.7101,
            'lng' => 12.5781,
            'distance' => 320.0,
            'openingHours' => ['Man-Fre: 08:00-22:00'],
        ],
    ];

    private const PICKER = [
        'map' => ['googleMapsApiKey' => 'AIzaSyD-shop-key'],
        'pins' => ['postnord' => 'data:image/png;base64,iVBORw0KGgo='],
        'pinsComplete' => true,
    ];

    /**
     * Store 1's API address and token, which a test can change.
     *
     * @var FakeScopeConfig
     */
    private FakeScopeConfig $scopeConfig;

    /**
     * Magento's cache, in memory.
     *
     * @var FakeCache
     */
    private FakeCache $cache;

    /**
     * Every log record of the answer cache.
     *
     * @var FakeLogger
     */
    private FakeLogger $logger;

    /**
     * Saves store 1's API address and token.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->scopeConfig = (new FakeScopeConfig())
            ->set(Config::XML_PATH_API_URL, 'https://api.zippendo.com', 'store', self::STORE_ID)
            ->set(Config::XML_PATH_CHECKOUT_TOKEN, self::TOKEN, 'store', self::STORE_ID);
        $this->cache = new FakeCache();
        $this->logger = new FakeLogger();
    }

    /**
     * Rates are kept 600 seconds under `ZIPPENDO_CHECKOUT`, which a cache flush clears.
     *
     * @return void
     * @test
     */
    #[Test]
    public function keepsRatesForTenMinutesUnderItsOwnTag(): void
    {
        $this->answerCache()->saveRates(self::PAYLOAD, self::STORE_ID, self::RATES);

        $this->assertSame(600, $this->cache->saves[0]['lifeTime']);
        $this->assertSame([AnswerCache::CACHE_TAG], $this->cache->saves[0]['tags']);
        $this->assertSame('ZIPPENDO_CHECKOUT', AnswerCache::CACHE_TAG);
        $this->assertSame(self::RATES, $this->answerCache()->loadRates(self::PAYLOAD, self::STORE_ID));
    }

    /**
     * No rates is an answer, kept like any other, not a miss.
     *
     * @return void
     * @test
     */
    #[Test]
    public function keepsAnEmptyAnswerAsAnAnswer(): void
    {
        $this->answerCache()->saveRates(self::PAYLOAD, self::STORE_ID, []);

        $this->assertSame([], $this->answerCache()->loadRates(self::PAYLOAD, self::STORE_ID));
    }

    /**
     * A failure is kept 60 seconds and reads back as false, not a miss.
     *
     * @return void
     * @test
     */
    #[Test]
    public function remembersAFailureForAMinute(): void
    {
        $this->answerCache()->saveFailure(self::PAYLOAD, self::STORE_ID);

        $this->assertSame(60, $this->cache->saves[0]['lifeTime']);
        $this->assertSame([AnswerCache::CACHE_TAG], $this->cache->saves[0]['tags']);
        $this->assertFalse($this->answerCache()->loadRates(self::PAYLOAD, self::STORE_ID));
    }

    /**
     * Only a rates call that Zippendo did not answer pauses the store's rates and searches for a minute.
     *
     * No answer and Zippendo's own 5xx pause; a carrier's 5xx, a refusal (4xx), a call never sent and an error not from
     * the API do not, and a failure remembered for its request alone pauses nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function pausesTheStoreOnAnOutageOnly(): void
    {
        $otherCart = self::PAYLOAD;
        $otherCart['cart']['totalQuantity'] = 3;
        $timeout = new \RuntimeException('Connection timed out after 5001 milliseconds');
        $unreachable = new ApiException(__('Zippendo could not be reached.'), null, null, $timeout);
        $cases = [
            'unreachable' => [$unreachable, true],
            'server error' => [new ApiException(__('Error'), 503, 'SERVICE_UNAVAILABLE'), true],
            'a carrier not answering' => [new ApiException(__('Error'), 503, 'CARRIER_NOT_RESPONDING'), false],
            'the carrier server down' => [new ApiException(__('Error'), 503, 'CARRIER_SERVER_UNAVAILABLE'), false],
            'rate limited' => [new ApiException(__('Error'), 429, 'RATE_LIMITED'), false],
            'refused' => [new ApiException(__('Error'), 422, 'VALIDATION_FAILED'), false],
            'never sent' => [new ApiException(__('Paste the checkout token from Zippendo first.')), false],
            'not from the API' => [new \JsonException('Malformed'), false],
        ];
        foreach ($cases as $case => [$error, $paused]) {
            $this->cache = new FakeCache();
            $this->answerCache()->saveFailure(self::PAYLOAD, self::STORE_ID);
            $this->assertNull($this->answerCache()->loadRates($otherCart, self::STORE_ID), $case);
            $this->answerCache()->pauseOnOutage(self::STORE_ID, $error);

            $this->assertSame(
                $paused ? false : null,
                $this->answerCache()->loadRates($otherCart, self::STORE_ID),
                $case
            );
            $this->assertSame(
                $paused ? false : null,
                $this->answerCache()->loadServicePoints(self::POINTS_PAYLOAD, self::STORE_ID),
                $case
            );
            $this->assertSame($paused ? [60, 60] : [60], array_column($this->cache->saves, 'lifeTime'), $case);
        }
    }

    /**
     * During a pause, answers cached before it are still served; a new token is not paused.
     *
     * @return void
     * @test
     */
    #[Test]
    public function servesCachedAnswersDuringAPauseAndForgetsItForANewToken(): void
    {
        $otherCart = self::PAYLOAD;
        $otherCart['cart']['totalQuantity'] = 3;
        $this->answerCache()->saveRates(self::PAYLOAD, self::STORE_ID, self::RATES);
        $this->answerCache()->pauseOnOutage(self::STORE_ID, new ApiException(__('Error'), 502));

        $this->assertSame(self::RATES, $this->answerCache()->loadRates(self::PAYLOAD, self::STORE_ID));
        $this->assertFalse($this->answerCache()->loadServicePoints(self::POINTS_PAYLOAD, self::STORE_ID));

        $this->scopeConfig->set(Config::XML_PATH_CHECKOUT_TOKEN, 'zck_cmabc_ro_tated', 'store', self::STORE_ID);
        $this->assertNull($this->answerCache()->loadServicePoints(self::POINTS_PAYLOAD, self::STORE_ID));
    }

    /**
     * Another cart, one more item, misses the entry.
     *
     * @return void
     * @test
     */
    #[Test]
    public function missesForAnotherCart(): void
    {
        $this->answerCache()->saveRates(self::PAYLOAD, self::STORE_ID, self::RATES);
        $otherCart = self::PAYLOAD;
        $otherCart['cart']['totalQuantity'] = 3;

        $this->assertNull($this->answerCache()->loadRates($otherCart, self::STORE_ID));
    }

    /**
     * A new token misses the old token's answers.
     *
     * @return void
     * @test
     */
    #[Test]
    public function missesAfterTheTokenIsRotated(): void
    {
        $this->answerCache()->saveRates(self::PAYLOAD, self::STORE_ID, self::RATES);
        $this->scopeConfig->set(Config::XML_PATH_CHECKOUT_TOKEN, 'zck_cmabc_n3w', 'store', self::STORE_ID);

        $this->assertNull($this->answerCache()->loadRates(self::PAYLOAD, self::STORE_ID));
    }

    /**
     * Another API address misses the old address's answers.
     *
     * @return void
     * @test
     */
    #[Test]
    public function missesAfterTheApiAddressChanges(): void
    {
        $this->answerCache()->saveRates(self::PAYLOAD, self::STORE_ID, self::RATES);
        $this->scopeConfig->set(Config::XML_PATH_API_URL, 'https://staging.zippendo.com', 'store', self::STORE_ID);

        $this->assertNull($this->answerCache()->loadRates(self::PAYLOAD, self::STORE_ID));
    }

    /**
     * Another store with its own token misses this store's answers.
     *
     * @return void
     * @test
     */
    #[Test]
    public function readsTheStoresOwnConnection(): void
    {
        $this->answerCache()->saveRates(self::PAYLOAD, self::STORE_ID, self::RATES);
        $this->scopeConfig
            ->set(Config::XML_PATH_API_URL, 'https://api.zippendo.com', 'store', 2)
            ->set(Config::XML_PATH_CHECKOUT_TOKEN, 'zck_cmother_s3cret', 'store', 2);

        $this->assertNull($this->answerCache()->loadRates(self::PAYLOAD, 2));
    }

    /**
     * Neither the key nor the stored data hold the token; the key is a SHA-256 hash.
     *
     * @return void
     * @test
     */
    #[Test]
    public function neverStoresTheToken(): void
    {
        $this->answerCache()->saveRates(self::PAYLOAD, self::STORE_ID, self::RATES);

        $this->assertStringNotContainsString(self::TOKEN, $this->cache->saves[0]['identifier']);
        $this->assertStringNotContainsString(self::TOKEN, $this->cache->saves[0]['data']);
        $this->assertMatchesRegularExpression(
            '/^zippendo_checkout_[0-9a-f]{64}$/',
            $this->cache->saves[0]['identifier']
        );
    }

    /**
     * An entry the module could not have written reads as a miss, so Zippendo is asked again.
     *
     * @return void
     * @test
     */
    #[Test]
    public function readsAnUnreadableEntryAsAMiss(): void
    {
        $this->answerCache()->saveRates(self::PAYLOAD, self::STORE_ID, self::RATES);
        $key = $this->cache->saves[0]['identifier'];

        foreach (['not json', '{"rates":[{"rateId":""}]}', '"rates"', '{}'] as $stored) {
            $this->cache->entries[$key] = $stored;
            $this->assertNull($this->answerCache()->loadRates(self::PAYLOAD, self::STORE_ID), $stored);
        }
    }

    /**
     * A down cache misses every read and skips every write, each with a warning without the token.
     *
     * @return void
     * @test
     */
    #[Test]
    public function failsOpenWhenTheCacheIsDown(): void
    {
        $this->cache->failing = true;

        $this->assertNull($this->answerCache()->loadRates(self::PAYLOAD, self::STORE_ID));
        $this->assertNull($this->answerCache()->loadServicePoints(self::POINTS_PAYLOAD, self::STORE_ID));
        $this->answerCache()->saveRates(self::PAYLOAD, self::STORE_ID, self::RATES);
        $this->answerCache()->saveServicePoints(self::POINTS_PAYLOAD, self::STORE_ID, self::POINTS);
        $this->answerCache()->saveFailure(self::PAYLOAD, self::STORE_ID);

        $this->assertCount(5, $this->logger->warnings());
        $this->assertStringNotContainsString(self::TOKEN, (string) json_encode($this->logger->records));
    }

    /**
     * Points are kept 600 seconds under the same tag, hashed and without the token.
     *
     * @return void
     * @test
     */
    #[Test]
    public function keepsServicePointsForTenMinutesUnderTheSameTag(): void
    {
        $this->answerCache()->saveServicePoints(self::POINTS_PAYLOAD, self::STORE_ID, self::POINTS);

        $this->assertSame(600, $this->cache->saves[0]['lifeTime']);
        $this->assertSame([AnswerCache::CACHE_TAG], $this->cache->saves[0]['tags']);
        $this->assertMatchesRegularExpression(
            '/^zippendo_checkout_[0-9a-f]{64}$/',
            $this->cache->saves[0]['identifier']
        );
        $this->assertStringNotContainsString(self::TOKEN, $this->cache->saves[0]['data']);
        $this->assertSame(
            self::POINTS,
            $this->answerCache()->loadServicePoints(self::POINTS_PAYLOAD, self::STORE_ID)
        );
    }

    /**
     * A point search failure is kept 60 seconds and reads back as false.
     *
     * @return void
     * @test
     */
    #[Test]
    public function remembersAServicePointFailureForAMinute(): void
    {
        $this->answerCache()->saveFailure(self::POINTS_PAYLOAD, self::STORE_ID);

        $this->assertSame(60, $this->cache->saves[0]['lifeTime']);
        $this->assertFalse($this->answerCache()->loadServicePoints(self::POINTS_PAYLOAD, self::STORE_ID));
    }

    /**
     * A new token misses the old token's points.
     *
     * @return void
     * @test
     */
    #[Test]
    public function missesServicePointsAfterTheTokenIsRotated(): void
    {
        $this->answerCache()->saveServicePoints(self::POINTS_PAYLOAD, self::STORE_ID, self::POINTS);
        $this->scopeConfig->set(Config::XML_PATH_CHECKOUT_TOKEN, 'zck_cmabc_n3w', 'store', self::STORE_ID);

        $this->assertNull($this->answerCache()->loadServicePoints(self::POINTS_PAYLOAD, self::STORE_ID));
    }

    /**
     * Rates stored where points are read, and points where rates are read, both miss.
     *
     * @return void
     * @test
     */
    #[Test]
    public function neverReadsOneAnswerAsTheOther(): void
    {
        // Two different request bodies can never share a key; this pins that the stored answer is also checked.
        $this->answerCache()->saveRates(self::PAYLOAD, self::STORE_ID, self::RATES);
        $this->answerCache()->saveServicePoints(self::PAYLOAD + ['rateId' => 'x:y:z'], self::STORE_ID, self::POINTS);
        $rates = $this->cache->saves[0]['identifier'];
        $points = $this->cache->saves[1]['identifier'];
        [$this->cache->entries[$rates], $this->cache->entries[$points]] = [
            $this->cache->entries[$points],
            $this->cache->entries[$rates],
        ];

        $this->assertNull($this->answerCache()->loadRates(self::PAYLOAD, self::STORE_ID));
        $this->assertNull(
            $this->answerCache()->loadServicePoints(self::PAYLOAD + ['rateId' => 'x:y:z'], self::STORE_ID)
        );
    }

    /**
     * The picker's map key and pins are kept 600 seconds under the same tag, and a failure 60 seconds.
     *
     * @return void
     * @test
     */
    #[Test]
    public function keepsThePickerForTenMinutesAndAFailureForAMinute(): void
    {
        $this->answerCache()->savePicker(self::STORE_ID, self::PICKER);

        $this->assertSame(600, $this->cache->saves[0]['lifeTime']);
        $this->assertSame([AnswerCache::CACHE_TAG], $this->cache->saves[0]['tags']);
        $this->assertStringNotContainsString(self::TOKEN, $this->cache->saves[0]['identifier']);
        $this->assertSame(self::PICKER, $this->answerCache()->loadPicker(self::STORE_ID));

        $this->answerCache()->savePickerFailure(self::STORE_ID);

        $this->assertSame(60, $this->cache->saves[1]['lifeTime']);
        $this->assertFalse($this->answerCache()->loadPicker(self::STORE_ID));
    }

    /**
     * No map and no pins is an answer, kept like any other, not a miss.
     *
     * @return void
     * @test
     */
    #[Test]
    public function keepsAPickerWithoutMapOrPinsAsAnAnswer(): void
    {
        $picker = ['map' => null, 'pins' => [], 'pinsComplete' => true];
        $this->answerCache()->savePicker(self::STORE_ID, $picker);

        $this->assertSame($picker, $this->answerCache()->loadPicker(self::STORE_ID));
    }

    /**
     * An answer Zippendo sent without some of its pins is served for 60 seconds, then asked for again.
     *
     * @return void
     * @test
     */
    #[Test]
    public function keepsAPickerWithoutSomePinsForAMinute(): void
    {
        $picker = array_replace(self::PICKER, ['pinsComplete' => false]);
        $this->answerCache()->savePicker(self::STORE_ID, $picker);

        $this->assertSame(60, $this->cache->saves[0]['lifeTime']);
        $this->assertSame($picker, $this->answerCache()->loadPicker(self::STORE_ID));
    }

    /**
     * An entry kept before `pinsComplete` existed reads as complete.
     *
     * @return void
     * @test
     */
    #[Test]
    public function readsAPickerKeptWithoutPinsCompleteAsComplete(): void
    {
        $this->answerCache()->savePicker(self::STORE_ID, self::PICKER);
        $saved = $this->cache->saves[0];
        $entry = json_decode($saved['data'], true);
        $this->assertIsArray($entry);
        unset($entry['pinsComplete']);
        $this->cache->entries[$saved['identifier']] = (string) json_encode($entry, JSON_UNESCAPED_SLASHES);

        $this->assertSame(self::PICKER, $this->answerCache()->loadPicker(self::STORE_ID));
    }

    /**
     * A new token misses the picker another token was given.
     *
     * @return void
     * @test
     */
    #[Test]
    public function missesThePickerAfterTheTokenIsRotated(): void
    {
        $this->answerCache()->savePicker(self::STORE_ID, self::PICKER);
        $this->scopeConfig->set(Config::XML_PATH_CHECKOUT_TOKEN, 'zck_cmabc_n3w', 'store', self::STORE_ID);

        $this->assertNull($this->answerCache()->loadPicker(self::STORE_ID));
    }

    /**
     * While an outage pauses the store, a picker not kept yet is not asked for; one kept earlier is still served.
     *
     * @return void
     * @test
     */
    #[Test]
    public function skipsThePickerWhileTheStoreIsPaused(): void
    {
        $timeout = new \RuntimeException('Connection timed out after 5001 milliseconds');
        $this->answerCache()->pauseOnOutage(
            self::STORE_ID,
            new ApiException(__('Zippendo could not be reached.'), null, null, $timeout)
        );

        $this->assertFalse($this->answerCache()->loadPicker(self::STORE_ID));

        $this->answerCache()->savePicker(self::STORE_ID, self::PICKER);

        $this->assertSame(self::PICKER, $this->answerCache()->loadPicker(self::STORE_ID));
    }

    /**
     * The answer cache over the test's cache and settings.
     *
     * @return AnswerCache
     */
    private function answerCache(): AnswerCache
    {
        return new AnswerCache($this->cache, new Config($this->scopeConfig), new ResponseParser(), $this->logger);
    }
}
