<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\ViewModel;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Locale\ListsInterface;
use Magento\Framework\Registry;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Test\Unit\Fake\FakeLogger;
use Zippendo\Shipping\Test\Unit\Fake\FakeScopeConfig;
use Zippendo\Shipping\ViewModel\OrderServicePoint;

class OrderServicePointTest extends TestCase
{
    private const POINT = [
        'servicePointId' => '95558',
        'name' => 'Netto Østerbrogade',
        'address1' => 'Østerbrogade 12',
        'address2' => null,
        'postalCode' => '2100',
        'city' => 'København Ø',
        'countryCode' => 'DK',
        'lat' => 55.7101,
        'lng' => 12.5781,
        'distance' => 500.0,
        'openingHours' => ['Mon-Fri 08:00-20:00'],
    ];

    /**
     * A stored point reads as its name and the address lines the order pages print.
     *
     * @return void
     * @test
     */
    #[Test]
    public function readsPoint(): void
    {
        $result = $this->viewModel()->forOrder($this->order(self::POINT));

        $this->assertSame(
            ['name' => 'Netto Østerbrogade', 'lines' => ['Østerbrogade 12', '2100 København Ø', 'Denmark']],
            $result
        );
    }

    /**
     * No stored point, an empty one and no order all show nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function returnsNullForNoPoint(): void
    {
        $this->assertNull($this->viewModel()->forOrder($this->order(null)));
        $this->assertNull($this->viewModel()->forOrder($this->order('')));
        $this->assertNull($this->viewModel()->forOrder(null));
    }

    /**
     * Broken JSON and JSON that is no object both show nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function returnsNullForMalformedJson(): void
    {
        foreach (['{"name":', 'null', '"Netto"', '[]', '42'] as $stored) {
            $this->assertNull($this->viewModel()->forOrder($this->order($stored)), $stored);
        }
    }

    /**
     * A point without a usable name shows nothing rather than an unnamed block.
     *
     * @return void
     * @test
     */
    #[Test]
    public function returnsNullWithoutName(): void
    {
        foreach ([['name' => ''], ['name' => '  '], ['name' => 5], ['city' => 'Aarhus'], ['name' => null]] as $point) {
            $this->assertNull($this->viewModel()->forOrder($this->order($point)), (string) json_encode($point));
        }
    }

    /**
     * Empty and missing address parts are skipped, not printed as blank lines.
     *
     * @return void
     * @test
     */
    #[Test]
    public function skipsMissingAddressParts(): void
    {
        $point = [
            'name' => 'Kiosk',
            'address1' => '',
            'address2' => 'Gate B',
            'postalCode' => null,
            'city' => 'Aarhus',
        ];

        $result = $this->viewModel()->forOrder($this->order($point));

        $this->assertSame(['name' => 'Kiosk', 'lines' => ['Gate B', 'Aarhus']], $result);
    }

    /**
     * A point with only a name shows the name and no lines.
     *
     * @return void
     * @test
     */
    #[Test]
    public function showsOnlyTheNameForAPointWithNoAddress(): void
    {
        $this->assertSame(
            ['name' => 'Kiosk', 'lines' => []],
            $this->viewModel()->forOrder($this->order(['name' => 'Kiosk']))
        );
    }

    /**
     * The country is named in the locale of the order's store, not the admin's.
     *
     * @return void
     * @test
     */
    #[Test]
    public function namesTheCountryInTheStoreLocale(): void
    {
        $lists = $this->createMock(ListsInterface::class);
        $lists->expects($this->once())->method('getCountryTranslation')->with('DK', 'da_DK')->willReturn('Danmark');
        $config = (new FakeScopeConfig())->set('general/locale/code', 'da_DK', 'store', 3);

        $result = $this->viewModel(lists: $lists, config: $config)->forOrder($this->order(self::POINT, storeId: 3));

        $this->assertSame(['Østerbrogade 12', '2100 København Ø', 'Danmark'], $result['lines'] ?? null);
    }

    /**
     * A country without a translated name prints as its code.
     *
     * @return void
     * @test
     */
    #[Test]
    public function fallsBackToTheCountryCode(): void
    {
        $lists = $this->createStub(ListsInterface::class);
        $lists->method('getCountryTranslation')->willReturn(null);

        $result = $this->viewModel(lists: $lists)->forOrder($this->order(self::POINT));

        $this->assertSame('DK', $result['lines'][2] ?? null);
    }

    /**
     * A failing country lookup prints the code, so an email still sends.
     *
     * @return void
     * @test
     */
    #[Test]
    public function neverThrowsWhenTheLookupFails(): void
    {
        $lists = $this->createStub(ListsInterface::class);
        $lists->method('getCountryTranslation')->willThrowException(new \RuntimeException('no bundle'));

        $result = $this->viewModel(lists: $lists)->forOrder($this->order(self::POINT));

        $this->assertSame('DK', $result['lines'][2] ?? null);
    }

    /**
     * An email's `order_id` argument loads that order.
     *
     * @return void
     * @test
     */
    #[Test]
    public function takesTheOrderFromTheEmailsOrderId(): void
    {
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->expects($this->once())->method('get')->with(17)->willReturn($this->order(self::POINT));

        $result = $this->viewModel(orders: $orders)->forLayout(['order_id' => '17']);

        $this->assertSame('Netto Østerbrogade', $result['name'] ?? null);
    }

    /**
     * An order object in the layout data is used without loading the order again.
     *
     * @return void
     * @test
     */
    #[Test]
    public function takesTheOrderObjectFromLayoutDataBeforeLoadingOne(): void
    {
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->expects($this->never())->method('get');

        $result = $this->viewModel(orders: $orders)
            ->forLayout(['order' => $this->order(self::POINT), 'order_id' => '17']);

        $this->assertSame('Netto Østerbrogade', $result['name'] ?? null);
    }

    /**
     * `order_source` registry reads the order the admin or customer order page registered.
     *
     * @return void
     * @test
     */
    #[Test]
    public function takesTheCurrentOrderFromTheRegistry(): void
    {
        $registry = new Registry();
        $registry->register('current_order', $this->order(self::POINT));

        $result = $this->viewModel(registry: $registry)->forLayout(['order_source' => 'registry']);

        $this->assertSame('Netto Østerbrogade', $result['name'] ?? null);
    }

    /**
     * `order_source` checkout_session reads the order just placed, as the success page shows it.
     *
     * @return void
     * @test
     */
    #[Test]
    public function takesTheLastOrderFromTheCheckoutSession(): void
    {
        $session = $this->createMock(CheckoutSession::class);
        $session->expects($this->once())->method('getLastRealOrder')->willReturn($this->order(self::POINT));
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->expects($this->never())->method('get');

        $result = $this->viewModel(orders: $orders, session: $session)
            ->forLayout(['order_source' => 'checkout_session']);

        $this->assertSame('Netto Østerbrogade', $result['name'] ?? null);
    }

    /**
     * A missing order, no source and an unknown source show nothing; only the failed load warns.
     *
     * @return void
     * @test
     */
    #[Test]
    public function rendersNothingWhenTheOrderCannotBeFound(): void
    {
        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('get')->willThrowException(new \RuntimeException('gone'));
        $logger = new FakeLogger();

        $viewModel = $this->viewModel(orders: $orders, logger: $logger);

        $this->assertNull($viewModel->forLayout(['order_id' => '17']));
        $this->assertNull($viewModel->forLayout([]));
        $this->assertNull($viewModel->forLayout(['order_source' => 'registry']));
        $this->assertNull($viewModel->forLayout(['order_source' => 'unknown']));
        $this->assertCount(1, $logger->warnings());
    }

    /**
     * The view model over these collaborators, each a quiet stub unless given.
     *
     * @param ListsInterface|null $lists
     * @param ScopeConfigInterface|null $config
     * @param OrderRepositoryInterface|null $orders
     * @param Registry|null $registry
     * @param CheckoutSession|null $session
     * @param FakeLogger|null $logger
     * @return OrderServicePoint
     */
    private function viewModel(
        ?ListsInterface $lists = null,
        ?ScopeConfigInterface $config = null,
        ?OrderRepositoryInterface $orders = null,
        ?Registry $registry = null,
        ?CheckoutSession $session = null,
        ?FakeLogger $logger = null
    ): OrderServicePoint {
        if ($lists === null) {
            $lists = $this->createStub(ListsInterface::class);
            $lists->method('getCountryTranslation')->willReturn('Denmark');
        }
        return new OrderServicePoint(
            $orders ?? $this->createStub(OrderRepositoryInterface::class),
            $registry ?? new Registry(),
            $session ?? $this->createStub(CheckoutSession::class),
            $lists,
            $config ?? new FakeScopeConfig(),
            $logger ?? new FakeLogger()
        );
    }

    /**
     * An order of this store holding this stored point.
     *
     * @param array<string,mixed>|string|null $point An array is stored as JSON, a string as it is.
     * @param int $storeId
     * @return Order
     */
    private function order(array|string|null $point, int $storeId = 1): Order
    {
        /** @var Order $order */
        $order = (new ObjectManager($this))->getObject(Order::class);
        $order->addData([
            'store_id' => $storeId,
            'zippendo_service_point' => is_array($point) ? json_encode($point) : $point,
        ]);
        return $order;
    }
}
