<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model;

use Magento\Framework\HTTP\ClientFactory;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\Api\CheckoutKey;
use Zippendo\Shipping\Model\Api\Client;
use Zippendo\Shipping\Model\Api\ResponseParser;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Model\OrderNotifier;
use Zippendo\Shipping\Test\Unit\Fake\FakeCache;
use Zippendo\Shipping\Test\Unit\Fake\FakeClock;
use Zippendo\Shipping\Test\Unit\Fake\FakeHttpClient;
use Zippendo\Shipping\Test\Unit\Fake\FakeLogger;
use Zippendo\Shipping\Test\Unit\Fake\FakeScopeConfig;

class OrderNotifierTest extends TestCase
{
    private const TOKEN = 'zck_cmabc_se_cret';
    private const OTHER_TOKEN = 'zck_cmother_se_cret';
    private const STORE = 1;
    private const OTHER_STORE = 2;

    /**
     * Two stores, each with its own token.
     *
     * @var FakeScopeConfig
     */
    private FakeScopeConfig $scopeConfig;
    /**
     * Holds the per-store pause, which a test can expire or make fail.
     *
     * @var FakeCache
     */
    private FakeCache $cache;
    /**
     * Moves the 2-second window forward.
     *
     * @var FakeClock
     */
    private FakeClock $clock;
    /**
     * Every log record of the notifier and client.
     *
     * @var FakeLogger
     */
    private FakeLogger $logger;

    /** @var list<FakeHttpClient> */
    private array $https = [];

    /**
     * Saves an API address and a token for each of two stores.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->scopeConfig = new FakeScopeConfig();
        foreach ([self::STORE => self::TOKEN, self::OTHER_STORE => self::OTHER_TOKEN] as $store => $token) {
            $this->scopeConfig
                ->set(Config::XML_PATH_API_URL, 'https://api.zippendo.com', ScopeInterface::SCOPE_STORE, $store)
                ->set(Config::XML_PATH_CHECKOUT_TOKEN, $token, ScopeInterface::SCOPE_STORE, $store);
        }
        $this->cache = new FakeCache();
        $this->clock = new FakeClock();
        $this->logger = new FakeLogger();
    }

    /**
     * The notification goes to the channel and token of the order's own store.
     *
     * @return void
     * @test
     */
    #[Test]
    public function notifiesWithTheOrderIdOfTheOrdersStore(): void
    {
        $this->notifier(202)->notify(42, self::OTHER_STORE);

        $request = $this->sent()[0];
        $this->assertSame('{"orderId":42}', $request['body']);
        $this->assertSame('https://api.zippendo.com/webhooks/order-channels/cmother', $request['url']);
        $this->assertSame('Bearer ' . self::OTHER_TOKEN, $request['headers']['Authorization']);
    }

    /**
     * A store without a token, the admin store included, sends and logs nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function doesNothingWithoutAToken(): void
    {
        $this->scopeConfig->set(Config::XML_PATH_CHECKOUT_TOKEN, null, ScopeInterface::SCOPE_STORE, self::STORE);

        $this->notifier(202)->notify(42, self::STORE);
        // The admin store (0) has no token of its own.
        $this->notifier(202)->notify(43, 0);

        $this->assertSame([], $this->sent());
        $this->assertSame([], $this->logger->records);
    }

    /**
     * Orders still reach Zippendo while the carrier's rates are switched off.
     *
     * @return void
     * @test
     */
    #[Test]
    public function notifiesWhenRatesAreOff(): void
    {
        $this->scopeConfig->set(Config::XML_PATH_ACTIVE, '0', ScopeInterface::SCOPE_STORE, self::STORE);

        $this->notifier(202)->notify(42, self::STORE);

        $this->assertCount(1, $this->sent());
    }

    /**
     * A second save of the same order inside 2 seconds is not sent; another order is.
     *
     * @return void
     * @test
     */
    #[Test]
    public function collapsesRepeatedSavesWithinTheWindow(): void
    {
        $notifier = $this->notifier(202);

        $notifier->notify(42, self::STORE);
        $this->clock->advance(1.9);
        $notifier->notify(42, self::STORE);
        $notifier->notify(43, self::STORE);

        $this->assertSame(['{"orderId":42}', '{"orderId":43}'], array_column($this->sent(), 'body'));
    }

    /**
     * A save 2 seconds later is sent again, as a real change would be.
     *
     * @return void
     * @test
     */
    #[Test]
    public function notifiesAgainAfterTheWindow(): void
    {
        $notifier = $this->notifier(202);

        $notifier->notify(42, self::STORE);
        $this->clock->advance(2.0);
        $notifier->notify(42, self::STORE);

        $this->assertCount(2, $this->sent());
    }

    /**
     * A failed notification logs once and pauses the store for 60 seconds in the shared cache.
     *
     * @return void
     * @test
     */
    #[Test]
    public function pausesTheStoreAfterAFailure(): void
    {
        $notifier = $this->notifier(503);

        $notifier->notify(42, self::STORE);
        $this->clock->advance(3);
        $notifier->notify(43, self::STORE);

        $this->assertCount(1, $this->sent());
        $this->assertCount(1, $this->logger->warnings());
        $this->assertSame(60, $this->cache->saves[0]['lifeTime']);
    }

    /**
     * Notifications resume once the cache has dropped the pause.
     *
     * @return void
     * @test
     */
    #[Test]
    public function resumesAfterThePause(): void
    {
        $notifier = $this->notifier(503);
        $notifier->notify(42, self::STORE);

        // The cache drops the entry when its 60 seconds are over.
        $this->cache->entries = [];
        $this->clock->advance(61);
        $notifier->notify(43, self::STORE);

        $this->assertCount(2, $this->sent());
    }

    /**
     * A token pasted after a refusal is used at once, and the pause's key never holds a token.
     *
     * The pause belongs to the token (hashed) and API address that failed, so the merchant's fix is not held back.
     *
     * @return void
     * @test
     */
    #[Test]
    public function usesANewTokenAtOnceAfterARefusal(): void
    {
        $notifier = $this->notifier(401);
        $notifier->notify(42, self::STORE);

        $this->scopeConfig->set(
            Config::XML_PATH_CHECKOUT_TOKEN,
            'zck_cmabc_n3w',
            ScopeInterface::SCOPE_STORE,
            self::STORE
        );
        $this->clock->advance(3);
        $notifier->notify(43, self::STORE);

        $this->assertSame(['{"orderId":42}', '{"orderId":43}'], array_column($this->sent(), 'body'));
        $this->assertSame('Bearer zck_cmabc_n3w', $this->sent()[1]['headers']['Authorization']);
        $pauseKey = $this->cache->saves[0]['identifier'];
        $this->assertMatchesRegularExpression('/^zippendo_order_notify_paused_[0-9a-f]{64}$/', $pauseKey);
        $this->assertStringNotContainsString(self::TOKEN, $pauseKey);
    }

    /**
     * One store's failure does not pause another store's notifications.
     *
     * @return void
     * @test
     */
    #[Test]
    public function pauseIsPerStore(): void
    {
        $notifier = $this->notifier(503);

        $notifier->notify(42, self::STORE);
        $notifier->notify(43, self::OTHER_STORE);

        $this->assertCount(2, $this->sent());
    }

    /**
     * A delivered notification writes no pause.
     *
     * @return void
     * @test
     */
    #[Test]
    public function aDeliveredNotificationDoesNotPause(): void
    {
        $notifier = $this->notifier(202);

        $notifier->notify(42, self::STORE);
        $this->clock->advance(3);
        $notifier->notify(43, self::STORE);

        $this->assertCount(2, $this->sent());
        $this->assertSame([], $this->cache->saves);
    }

    /**
     * A down cache does not stop the notification.
     *
     * @return void
     * @test
     */
    #[Test]
    public function notifiesWhenTheCacheIsDown(): void
    {
        $this->cache->failing = true;

        $this->notifier(202)->notify(42, self::STORE);

        $this->assertCount(1, $this->sent());
    }

    /**
     * A failed notification with the cache down returns quietly, so the order save goes on.
     *
     * @return void
     * @test
     */
    #[Test]
    public function aFailureWithTheCacheDownStillNeverThrows(): void
    {
        $this->cache->failing = true;

        $this->notifier(503)->notify(42, self::STORE);

        $this->assertCount(1, $this->sent());
    }

    /**
     * A notifier whose every request is answered with this status.
     *
     * @param int $status
     * @return OrderNotifier
     */
    private function notifier(int $status): OrderNotifier
    {
        $http = FakeHttpClient::answering($status, '{}');
        $this->https[] = $http;
        $factory = $this->createMock(ClientFactory::class);
        $factory->method('create')->willReturn($http);
        $config = new Config($this->scopeConfig);

        return new OrderNotifier(
            new Client($factory, $config, new ResponseParser(), new CheckoutKey(), $this->logger),
            $config,
            $this->cache,
            $this->clock,
            $this->logger
        );
    }

    /**
     * Every request every notifier of the test sent, in order.
     *
     * @return list<array{method: string, url: string, body: ?string, headers: array<string, string>, timeout: int,
     *     options: array<int|string, mixed>}>
     */
    private function sent(): array
    {
        return array_merge(...array_map(fn (FakeHttpClient $http): array => $http->requests, $this->https));
    }
}
