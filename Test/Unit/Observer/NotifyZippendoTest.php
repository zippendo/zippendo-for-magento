<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\HTTP\ClientFactory;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\Api\CheckoutKey;
use Zippendo\Shipping\Model\Api\Client;
use Zippendo\Shipping\Model\Api\ResponseParser;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Model\OrderNotifier;
use Zippendo\Shipping\Observer\NotifyZippendo;
use Zippendo\Shipping\Test\Unit\Fake\FakeCache;
use Zippendo\Shipping\Test\Unit\Fake\FakeClock;
use Zippendo\Shipping\Test\Unit\Fake\FakeHttpClient;
use Zippendo\Shipping\Test\Unit\Fake\FakeLogger;
use Zippendo\Shipping\Test\Unit\Fake\FakeScopeConfig;

class NotifyZippendoTest extends TestCase
{
    private const TOKEN = 'zck_cmabc_se_cret';

    /**
     * Answers every notification 202.
     *
     * @var FakeHttpClient
     */
    private FakeHttpClient $http;
    /**
     * The notifier's clock, which a test can make fail.
     *
     * @var FakeClock
     */
    private FakeClock $clock;
    /**
     * Every log record of the observer and notifier.
     *
     * @var FakeLogger
     */
    private FakeLogger $logger;
    /**
     * The observer wired with store 1's token over the fakes.
     *
     * @var NotifyZippendo
     */
    private NotifyZippendo $observer;

    /**
     * Wires the observer for store 1, which has a token; store 0 has none.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $scopeConfig = (new FakeScopeConfig())
            ->set(Config::XML_PATH_API_URL, 'https://api.zippendo.com', ScopeInterface::SCOPE_STORE, 1)
            ->set(Config::XML_PATH_CHECKOUT_TOKEN, self::TOKEN, ScopeInterface::SCOPE_STORE, 1);
        $this->http = FakeHttpClient::answering(202, '{}');
        $factory = $this->createMock(ClientFactory::class);
        $factory->method('create')->willReturn($this->http);
        $this->logger = new FakeLogger();
        $config = new Config($scopeConfig);
        $this->clock = new FakeClock();
        $this->observer = new NotifyZippendo(
            new OrderNotifier(
                new Client($factory, $config, new ResponseParser(), new CheckoutKey(), $this->logger),
                $config,
                new FakeCache(),
                $this->clock,
                $this->logger
            ),
            $this->logger
        );
    }

    /**
     * The order id the database hands back as a string is sent as a JSON integer.
     *
     * @return void
     * @test
     */
    #[Test]
    public function notifiesWithTheOrderIdAsAnInteger(): void
    {
        // The database hands the id back as a string.
        $this->observer->execute($this->saved($this->order('42', 1)));

        $this->assertSame(['{"orderId":42}'], array_column($this->http->requests, 'body'));
    }

    /**
     * An order without a positive integer id sends and logs nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function skipsAnOrderWithoutAnId(): void
    {
        foreach ([null, '', '0', '-3', 'abc'] as $id) {
            $this->observer->execute($this->saved($this->order($id, 1)));
        }

        $this->assertSame([], $this->http->requests);
        $this->assertSame([], $this->logger->records);
    }

    /**
     * A store without a token sends and logs nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function doesNothingWithoutAToken(): void
    {
        $this->observer->execute($this->saved($this->order('42', 0)));

        $this->assertSame([], $this->http->requests);
        $this->assertSame([], $this->logger->records);
    }

    /**
     * A failed notification logs a warning with the order id and the save goes on.
     *
     * @return void
     * @test
     */
    #[Test]
    public function swallowsApiFailure(): void
    {
        $this->http = FakeHttpClient::failing('Connection timed out');
        $factory = $this->createMock(ClientFactory::class);
        $factory->method('create')->willReturn($this->http);

        $observer = $this->observerWith($factory);
        $observer->execute($this->saved($this->order('42', 1)));

        $this->assertSame(42, $this->logger->warnings()[0]['context']['orderId']);
    }

    /**
     * The several saves of one checkout send one notification.
     *
     * @return void
     * @test
     */
    #[Test]
    public function notifiesOncePerCheckout(): void
    {
        $event = $this->saved($this->order('42', 1));

        $this->observer->execute($event);
        $this->observer->execute($event);
        $this->observer->execute($event);

        $this->assertCount(1, $this->http->requests);
    }

    /**
     * An unreadable order and a failing clock each log a warning without the token, and nothing is sent.
     *
     * @return void
     * @test
     */
    #[Test]
    public function swallowsAnUnreadableOrderAndClock(): void
    {
        $broken = new class extends Order {
            /**
             * Needs no resources: getEntityId() fails before any is read.
             */
            public function __construct()
            {
            }

            /**
             * Fails as an order that cannot be read would.
             *
             * @return never
             * @throws \RuntimeException
             */
            public function getEntityId()
            {
                throw new \RuntimeException('Order unreadable');
            }
        };
        $this->observer->execute($this->saved($broken));
        $this->clock->failing = true;
        $this->observer->execute($this->saved($this->order('42', 1)));

        $this->assertSame([], $this->http->requests);
        $this->assertCount(2, $this->logger->warnings());
        $this->assertStringNotContainsString(self::TOKEN, (string) json_encode($this->logger->records));
    }

    /**
     * An event without an order sends nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function ignoresAnEventWithoutAnOrder(): void
    {
        $this->observer->execute(new Observer(['event' => new Event(['order' => null])]));

        $this->assertSame([], $this->http->requests);
    }

    /**
     * The observer for store 1 over this client factory.
     *
     * @param ClientFactory $factory
     * @return NotifyZippendo
     */
    private function observerWith(ClientFactory $factory): NotifyZippendo
    {
        $scopeConfig = (new FakeScopeConfig())
            ->set(Config::XML_PATH_API_URL, 'https://api.zippendo.com', ScopeInterface::SCOPE_STORE, 1)
            ->set(Config::XML_PATH_CHECKOUT_TOKEN, self::TOKEN, ScopeInterface::SCOPE_STORE, 1);
        $config = new Config($scopeConfig);

        return new NotifyZippendo(
            new OrderNotifier(
                new Client($factory, $config, new ResponseParser(), new CheckoutKey(), $this->logger),
                $config,
                new FakeCache(),
                new FakeClock(),
                $this->logger
            ),
            $this->logger
        );
    }

    /**
     * An order with this id and store, as `sales_order_save_commit_after` hands it over.
     *
     * @param string|null $entityId
     * @param int $storeId
     * @return Order
     */
    private function order(?string $entityId, int $storeId): Order
    {
        return new class ($entityId, $storeId) extends Order {
            /**
             * Takes the id and store the order answers with.
             *
             * @param string|null $entityId
             * @param int $store
             */
            public function __construct(private readonly ?string $entityId, private readonly int $store)
            {
            }

            /**
             * The id as the database hands it back, a string.
             *
             * @return string|null
             */
            public function getEntityId()
            {
                return $this->entityId;
            }

            /**
             * The store whose token the notification uses.
             *
             * @return int
             */
            public function getStoreId()
            {
                return $this->store;
            }
        };
    }

    /**
     * The `sales_order_save_commit_after` observer argument for this order.
     *
     * @param Order $order
     * @return Observer
     */
    private function saved(Order $order): Observer
    {
        return new Observer(['event' => new Event(['order' => $order])]);
    }
}
