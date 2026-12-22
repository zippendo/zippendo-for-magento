<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\HTTP\ClientFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address as OrderAddress;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\Api\CheckoutKey;
use Zippendo\Shipping\Model\Api\Client;
use Zippendo\Shipping\Model\Api\ResponseParser;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Model\OrderNotifier;
use Zippendo\Shipping\Model\OrderUpdatedAt;
use Zippendo\Shipping\Observer\NotifyZippendoOfAddressChange;
use Zippendo\Shipping\Test\Unit\Fake\FakeCache;
use Zippendo\Shipping\Test\Unit\Fake\FakeClock;
use Zippendo\Shipping\Test\Unit\Fake\FakeHttpClient;
use Zippendo\Shipping\Test\Unit\Fake\FakeLogger;
use Zippendo\Shipping\Test\Unit\Fake\FakeScopeConfig;

class NotifyZippendoOfAddressChangeTest extends TestCase
{
    private const COMMIT = 'sales_order_address_save_commit_after';

    /**
     * Answers every notification 202.
     *
     * @var FakeHttpClient
     */
    private FakeHttpClient $http;
    /**
     * Every log record of the observer and notifier.
     *
     * @var FakeLogger
     */
    private FakeLogger $logger;
    /**
     * The order ids whose `updated_at` was moved, in order.
     *
     * @var list<int>
     */
    private array $touched = [];
    /**
     * Whether moving `updated_at` fails, as a lost database connection would.
     *
     * @var bool
     */
    private bool $touchFails = false;
    /**
     * The observer wired with store 1's token over the fakes; store 0 has none.
     *
     * @var NotifyZippendoOfAddressChange
     */
    private NotifyZippendoOfAddressChange $observer;

    /**
     * Wires the observer for store 1, which has a token, over a recording order stamp.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $scopeConfig = (new FakeScopeConfig())
            ->set(Config::XML_PATH_API_URL, 'https://api.zippendo.com', ScopeInterface::SCOPE_STORE, 1)
            ->set(Config::XML_PATH_CHECKOUT_TOKEN, 'zck_cmabc_se_cret', ScopeInterface::SCOPE_STORE, 1);
        $this->http = FakeHttpClient::answering(202, '{}');
        $factory = $this->createMock(ClientFactory::class);
        $factory->method('create')->willReturn($this->http);
        $this->logger = new FakeLogger();
        $config = new Config($scopeConfig);
        $updatedAt = $this->createMock(OrderUpdatedAt::class);
        $updatedAt->method('touch')->willReturnCallback(function (int $orderId): void {
            if ($this->touchFails) {
                throw new \RuntimeException('Connection lost');
            }
            $this->touched[] = $orderId;
        });
        $this->observer = new NotifyZippendoOfAddressChange(
            $updatedAt,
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
     * An edited address that already had a row moves its order's `updated_at` and sends one notification.
     *
     * @return void
     * @test
     */
    #[Test]
    public function movesAndNotifiesTheOrderOfAnEditedAddress(): void
    {
        $address = $this->address(7, 42, 1);

        $this->observer->execute($this->event(NotifyZippendoOfAddressChange::SAVE_BEFORE, $address));
        $this->observer->execute($this->event(self::COMMIT, $address));

        $this->assertSame([42], $this->touched);
        $this->assertSame(['{"orderId":42}'], array_column($this->http->requests, 'body'));
    }

    /**
     * An address inserted with its order does nothing, though it has an id by the time the save commits.
     *
     * @return void
     * @test
     */
    #[Test]
    public function leavesANewAddressToItsOrdersOwnSave(): void
    {
        $address = $this->address(null, 42, 1);

        $this->observer->execute($this->event(NotifyZippendoOfAddressChange::SAVE_BEFORE, $address));
        $address->setId(8);
        $this->observer->execute($this->event(self::COMMIT, $address));

        $this->assertSame([], $this->touched);
        $this->assertSame([], $this->http->requests);
    }

    /**
     * A commit this observer saw no save of does nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function ignoresACommitWithoutItsSave(): void
    {
        $this->observer->execute($this->event(self::COMMIT, $this->address(7, 42, 1)));

        $this->assertSame([], $this->touched);
        $this->assertSame([], $this->http->requests);
    }

    /**
     * A store without a token still gets the order moved, for Zippendo's regular pull, and sends nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function movesTheOrderOfAStoreWithoutAToken(): void
    {
        $address = $this->address(7, 42, 0);

        $this->observer->execute($this->event(NotifyZippendoOfAddressChange::SAVE_BEFORE, $address));
        $this->observer->execute($this->event(self::COMMIT, $address));

        $this->assertSame([42], $this->touched);
        $this->assertSame([], $this->http->requests);
    }

    /**
     * One save is handled once, however often its commit is reported.
     *
     * @return void
     * @test
     */
    #[Test]
    public function handlesEachSaveOnce(): void
    {
        $address = $this->address(7, 42, 1);

        $this->observer->execute($this->event(NotifyZippendoOfAddressChange::SAVE_BEFORE, $address));
        $this->observer->execute($this->event(self::COMMIT, $address));
        $this->observer->execute($this->event(self::COMMIT, $address));

        $this->assertSame([42], $this->touched);
    }

    /**
     * A failure to move the order logs a warning with the order id, sends nothing and throws nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function swallowsAFailureToMoveTheOrder(): void
    {
        $this->touchFails = true;
        $address = $this->address(7, 42, 1);

        $this->observer->execute($this->event(NotifyZippendoOfAddressChange::SAVE_BEFORE, $address));
        $this->observer->execute($this->event(self::COMMIT, $address));

        $this->assertSame([], $this->http->requests);
        $this->assertSame(42, $this->logger->warnings()[0]['context']['orderId']);
    }

    /**
     * An address without an order, and an event without an address, do nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function ignoresAnAddressWithoutAnOrderAndAnEventWithoutAnAddress(): void
    {
        $orphan = $this->address(7, 0, 1);
        $this->observer->execute($this->event(NotifyZippendoOfAddressChange::SAVE_BEFORE, $orphan));
        $this->observer->execute($this->event(self::COMMIT, $orphan));
        $this->observer->execute(new Observer(['event' => new Event(['address' => null])]));

        $this->assertSame([], $this->touched);
        $this->assertSame([], $this->http->requests);
        $this->assertSame([], $this->logger->records);
    }

    /**
     * An order address with this id (none before its insert) and order (0 for none), whose order has this store.
     *
     * @param int|null $id
     * @param int $parentId
     * @param int $storeId
     * @return OrderAddress
     */
    private function address(?int $id, int $parentId, int $storeId): OrderAddress
    {
        return new class ($id, $parentId, $storeId) extends OrderAddress {
            /**
             * Takes the row id, which a test sets as an insert would, the order id and the order's store.
             *
             * @param int|null $id
             * @param int $parent
             * @param int $store
             */
            public function __construct(?int $id, private readonly int $parent, private readonly int $store)
            {
                if ($id !== null) {
                    $this->setId($id);
                }
            }

            /**
             * The order's id.
             *
             * @return int
             */
            public function getParentId()
            {
                return $this->parent;
            }

            /**
             * The order, answering with its store.
             *
             * @return Order
             */
            public function getOrder()
            {
                return new class ($this->store) extends Order {
                    /**
                     * Takes the store the order answers with.
                     *
                     * @param int $store
                     */
                    public function __construct(private readonly int $store)
                    {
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
        };
    }

    /**
     * The observer argument Magento dispatches for this address event.
     *
     * @param string $name
     * @param OrderAddress $address
     * @return Observer
     */
    private function event(string $name, OrderAddress $address): Observer
    {
        $event = new Event(['address' => $address]);
        $event->setName($name);
        return new Observer(['event' => $event]);
    }
}
