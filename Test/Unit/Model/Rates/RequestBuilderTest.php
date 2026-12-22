<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model\Rates;

use Magento\Catalog\Model\Product\Type\AbstractType;
use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Address\FreeShippingInterface;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\Quote\Address\Total\Shipping as ShippingTotal;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Shipping;
use Magento\Quote\Model\ShippingAssignment;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\Rates\RequestBuilder;
use Zippendo\Shipping\Test\Unit\Fake\FakeProduct;
use Zippendo\Shipping\Test\Unit\Fake\FakeScopeConfig;

class RequestBuilderTest extends TestCase
{
    private const STORE_ID = 1;

    private const FIXED_WEIGHT = 1;

    /**
     * Store 1 weighing in kilograms, which a test can change.
     *
     * @var FakeScopeConfig
     */
    private FakeScopeConfig $scopeConfig;

    /**
     * Weighs store 1 in kilograms.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->scopeConfig = (new FakeScopeConfig())
            ->set(DirectoryHelper::XML_PATH_WEIGHT_UNIT, 'kgs', 'store', self::STORE_ID);
    }

    /**
     * Decimal quantities are weighed as Magento weighs them, before any rounding.
     *
     * @return void
     * @test
     */
    #[Test]
    public function sendsTheWeightMagentoShipsForDecimalQuantities(): void
    {
        $request = $this->magentoRequest([
            $this->item(['sku' => 'CHEESE', 'qty' => 0.25, 'base_row_total' => 30, 'weight' => 1]),
            $this->item(['sku' => 'ROPE', 'qty' => 1.4, 'base_row_total' => 14, 'weight' => 1]),
            $this->item(['sku' => 'FABRIC', 'qty' => 2.6, 'base_row_total' => 26, 'weight' => 0.2]),
        ]);

        $cart = $this->builder()->fromRateRequest($request, 'DKK')['cart'];

        // 0.25 + 1.4 + 0.52 kg: rounding each row's quantity first sent 2600 g, across a 2-2.5 kg band edge.
        $this->assertSame(2170, $cart['totalWeightGrams']);
        $this->assertSame(4, $cart['totalQuantity']);
    }

    /**
     * A thousand units under a gram each weigh their total, though each row rounds to 0 g.
     *
     * @return void
     * @test
     */
    #[Test]
    public function sendsTheWeightOfManySubGramUnits(): void
    {
        $request = $this->magentoRequest([
            $this->item(['sku' => 'BEAD', 'qty' => 1000, 'base_row_total' => 100, 'weight' => 0.0004]),
        ]);

        $cart = $this->builder()->fromRateRequest($request, 'DKK')['cart'];

        $this->assertSame(400, $cart['totalWeightGrams']);
        $this->assertSame(0, $cart['items'][0]['grams'] ?? null);
    }

    /**
     * A pound total is converted to grams once, not unit by unit.
     *
     * @return void
     * @test
     */
    #[Test]
    public function convertsTheLbsTotalOnce(): void
    {
        $this->scopeConfig->set(DirectoryHelper::XML_PATH_WEIGHT_UNIT, 'lbs', 'store', self::STORE_ID);
        $request = $this->magentoRequest([
            $this->item(['sku' => 'WASHER', 'qty' => 100, 'base_row_total' => 100, 'weight' => 0.01]),
        ]);

        $cart = $this->builder()->fromRateRequest($request, 'USD')['cart'];

        // 1 lb = 453.59237 g; converting each unit first sent 5 g × 100.
        $this->assertSame(454, $cart['totalWeightGrams']);
    }

    /**
     * Pounds become whole grams per unit and in the total.
     *
     * @return void
     * @test
     */
    #[Test]
    public function convertsLbsToGrams(): void
    {
        $this->scopeConfig->set(DirectoryHelper::XML_PATH_WEIGHT_UNIT, 'lbs', 'store', self::STORE_ID);
        $request = $this->magentoRequest([
            $this->item(['sku' => 'WT09-XS-Purple', 'qty' => 3, 'base_row_total' => 87, 'weight' => 2]),
        ]);

        $cart = $this->builder()->fromRateRequest($request, 'USD')['cart'];

        // 2 lb = 907.18474 g, sent as whole grams per unit; the total is 6 lb.
        $this->assertSame(907, $cart['items'][0]['grams'] ?? null);
        $this->assertSame(2722, $cart['totalWeightGrams']);
    }

    /**
     * Kilograms become whole grams per unit and in the total.
     *
     * @return void
     * @test
     */
    #[Test]
    public function convertsKgsToGrams(): void
    {
        $request = $this->magentoRequest([
            $this->item(['sku' => 'MH01-XS-Black', 'qty' => 2, 'base_row_total' => 104, 'weight' => 0.4536]),
        ]);

        $cart = $this->builder()->fromRateRequest($request, 'DKK')['cart'];

        $this->assertSame(454, $cart['items'][0]['grams'] ?? null);
        $this->assertSame(907, $cart['totalWeightGrams']);
    }

    /**
     * A configurable is sent by its parent row, and a virtual row is left out.
     *
     * @return void
     * @test
     */
    #[Test]
    public function usesParentRowsOnly(): void
    {
        $configurable = $this->item([
            'sku' => 'MH01-XS-Black',
            'qty' => 2,
            'base_row_total' => 104,
            'weight' => 0.5,
        ]);
        $child = $this->item(['sku' => 'MH01-XS-Black', 'qty' => 1, 'base_row_total' => 0, 'weight' => 0.5]);
        $child->setParentItem($configurable);
        $simple = $this->item(['sku' => 'WT09', 'qty' => 1, 'base_row_total' => 29.95, 'weight' => 1.2]);
        $giftCard = $this->item(['sku' => 'GIFT-200', 'qty' => 1, 'base_row_total' => 200], FakeProduct::virtual());

        $cart = $this->builder()
            ->fromRateRequest($this->magentoRequest([$configurable, $child, $simple, $giftCard]), 'DKK')['cart'];

        $this->assertSame([
            'currency' => 'DKK',
            'subtotalCents' => 13395,
            'totalWeightGrams' => 2200,
            'totalQuantity' => 3,
            'items' => [
                ['sku' => 'MH01-XS-Black', 'quantity' => 2, 'priceCents' => 5200, 'grams' => 500],
                ['sku' => 'WT09', 'quantity' => 1, 'priceCents' => 2995, 'grams' => 1200],
            ],
        ], $cart);
    }

    /**
     * A bundle shipped together weighs and counts as its own row.
     *
     * @return void
     * @test
     */
    #[Test]
    public function weighsABundleShippedTogetherByItsParentRow(): void
    {
        $bundle = $this->bundle(AbstractType::SHIPMENT_TOGETHER, ['qty' => 2, 'weight' => 1.7]);

        $cart = $this->builder()->fromRateRequest($this->magentoRequest($this->withChildren($bundle)), 'DKK')['cart'];

        $this->assertSame(3400, $cart['totalWeightGrams']);
        $this->assertSame(2, $cart['totalQuantity']);
    }

    /**
     * A bundle shipped separately weighs and counts its physical children, listed as one row.
     *
     * @return void
     * @test
     */
    #[Test]
    public function weighsABundleShippedSeparatelyByItsChildren(): void
    {
        $bundle = $this->bundle(AbstractType::SHIPMENT_SEPARATELY, ['qty' => 2, 'weight' => 1.7]);

        $cart = $this->builder()->fromRateRequest($this->magentoRequest($this->withChildren($bundle)), 'DKK')['cart'];

        // Magento weighs and counts each shipped child: 2 × (1 × 0.5 kg + 3 × 0.4 kg), 2 × (1 + 3) units.
        $this->assertSame(3400, $cart['totalWeightGrams']);
        $this->assertSame(8, $cart['totalQuantity']);
        $this->assertSame([['sku' => 'KIT', 'quantity' => 2, 'priceCents' => 5000, 'grams' => 1700]], $cart['items']);
    }

    /**
     * A cart with a bundle of each kind is sent as the local 2.4.8 store sent it.
     *
     * @return void
     * @test
     */
    #[Test]
    public function sendsTheCartOfARealOrderWithBothKindsOfBundle(): void
    {
        $giftBox = $this->bundle(
            AbstractType::SHIPMENT_TOGETHER,
            ['sku' => 'ZIP-GIFTBOX-ZIP-MUG-ZIP-JACKET', 'qty' => 1, 'base_row_total' => 1197, 'weight' => 2]
        );
        $giftBoxParts = [
            $this->item(['sku' => 'ZIP-MUG', 'qty' => 2, 'base_row_total' => 298, 'weight' => 0.4]),
            $this->item(['sku' => 'ZIP-JACKET', 'qty' => 1, 'base_row_total' => 899, 'weight' => 1.2]),
        ];
        $rainKit = $this->bundle(
            AbstractType::SHIPMENT_SEPARATELY,
            ['sku' => 'ZIP-RAINKIT', 'qty' => 2, 'base_row_total' => 1998, 'weight' => 2],
            self::FIXED_WEIGHT
        );
        $rainKitParts = [
            $this->item(['sku' => 'ZIP-JACKET', 'qty' => 1, 'base_row_total' => 0, 'weight' => 1.2]),
            $this->item(['sku' => 'ZIP-MUG', 'qty' => 1, 'base_row_total' => 0, 'weight' => 0.4]),
        ];
        foreach ($giftBoxParts as $part) {
            $part->setParentItem($giftBox);
        }
        foreach ($rainKitParts as $part) {
            $part->setParentItem($rainKit);
        }

        $request = $this->magentoRequest([$giftBox, ...$giftBoxParts, $rainKit, ...$rainKitParts]);
        $cart = $this->builder()->fromRateRequest($request, 'DKK')['cart'];

        // As the local 2.4.8 store sent it: 2 kg for the box, the kits' fixed 2 kg each, and 1 + 2 × 2 units.
        $this->assertSame([
            'currency' => 'DKK',
            'subtotalCents' => 319500,
            'totalWeightGrams' => 6000,
            'totalQuantity' => 5,
            'items' => [
                ['sku' => 'ZIP-GIFTBOX-ZIP-MUG-ZIP-JACKET', 'quantity' => 1, 'priceCents' => 119700, 'grams' => 2000],
                ['sku' => 'ZIP-RAINKIT', 'quantity' => 2, 'priceCents' => 99900, 'grams' => 2000],
            ],
        ], $cart);
    }

    /**
     * Without Magento's package figures the items are weighed and counted here.
     *
     * @return void
     * @test
     */
    #[Test]
    public function weighsTheItemsWhenTheRequestCarriesNoPackageWeight(): void
    {
        $request = $this->request([
            $this->item(['sku' => 'CHEESE', 'qty' => 0.25, 'base_row_total' => 30, 'weight' => 1]),
            $this->item(['sku' => 'ROPE', 'qty' => 1.4, 'base_row_total' => 14, 'weight' => 1]),
            $this->item(['sku' => 'FABRIC', 'qty' => 2.6, 'base_row_total' => 26, 'weight' => 0.2]),
            $this->item(['sku' => 'BEAD', 'qty' => 1000, 'base_row_total' => 100, 'weight' => 0.0004]),
        ]);

        $cart = $this->builder()->fromRateRequest($request, 'DKK')['cart'];

        $this->assertSame(2570, $cart['totalWeightGrams']);
        $this->assertSame(1004, $cart['totalQuantity']);
    }

    /**
     * An item without a SKU or weight is sent without them.
     *
     * @return void
     * @test
     */
    #[Test]
    public function leavesOutWhatTheItemDoesNotHave(): void
    {
        $request = $this->magentoRequest([$this->item(['qty' => 1, 'base_row_total' => 10])]);

        $cart = $this->builder()->fromRateRequest($request, 'DKK')['cart'];

        $this->assertSame([['quantity' => 1, 'priceCents' => 1000]], $cart['items']);
        $this->assertSame(0, $cart['totalWeightGrams']);
    }

    /**
     * A decimal quantity is sent rounded, and never below one.
     *
     * @return void
     * @test
     */
    #[Test]
    public function roundsADecimalQuantityToAtLeastOne(): void
    {
        $request = $this->magentoRequest([
            $this->item(['sku' => 'CHEESE', 'qty' => 0.25, 'base_row_total' => 30, 'weight' => 1]),
            $this->item(['sku' => 'ROPE', 'qty' => 2.5, 'base_row_total' => 50]),
        ]);

        $cart = $this->builder()->fromRateRequest($request, 'DKK')['cart'];

        $this->assertSame(1, $cart['items'][0]['quantity']);
        $this->assertSame(3, $cart['items'][1]['quantity']);
        $this->assertSame(3, $cart['totalQuantity']);
    }

    /**
     * A cart of less than one unit counts as one.
     *
     * @return void
     * @test
     */
    #[Test]
    public function countsACartOfLessThanOneUnitAsOne(): void
    {
        $request = $this->magentoRequest([
            $this->item(['sku' => 'CHEESE', 'qty' => 0.25, 'base_row_total' => 30, 'weight' => 1]),
        ]);

        $this->assertSame(1, $this->builder()->fromRateRequest($request, 'DKK')['cart']['totalQuantity']);
    }

    /**
     * The destination carries the country, the trimmed postcode, the city and the first street line.
     *
     * @return void
     * @test
     */
    #[Test]
    public function sendsTheDestinationFieldsTheApiTakes(): void
    {
        $request = $this->request([])
            ->setDestCountryId('DK')
            ->setDestPostcode(' 2100 ')
            ->setDestCity('København Ø')
            ->setDestStreet("Østerbrogade 42\n3. tv.")
            ->setDestRegionCode('DK-84');

        $this->assertSame(
            ['countryCode' => 'DK', 'postalCode' => '2100', 'city' => 'København Ø', 'address1' => 'Østerbrogade 42'],
            $this->builder()->fromRateRequest($request, 'DKK')['destination']
        );
    }

    /**
     * An empty city or street is left out of the destination.
     *
     * @return void
     * @test
     */
    #[Test]
    public function leavesOutAnEmptyCityAndStreet(): void
    {
        $request = $this->request([])->setDestCountryId('DK')->setDestPostcode('2100')->setDestStreet('');

        $this->assertSame(
            ['countryCode' => 'DK', 'postalCode' => '2100'],
            $this->builder()->fromRateRequest($request, 'DKK')['destination']
        );
    }

    /**
     * A street given as lines sends its first line.
     *
     * @return void
     * @test
     */
    #[Test]
    public function takesTheFirstLineOfAStreetGivenAsLines(): void
    {
        $request = $this->request([])->setData('dest_street', ['Østerbrogade 42', '2. tv']);

        $this->assertSame(
            ['countryCode' => 'DK', 'postalCode' => '2100', 'address1' => 'Østerbrogade 42'],
            $this->builder()->fromRateRequest($request, 'DKK')['destination']
        );
    }

    /**
     * The builder under test, on the test's scope config.
     *
     * @return RequestBuilder
     */
    private function builder(): RequestBuilder
    {
        return new RequestBuilder($this->scopeConfig);
    }

    /**
     * A rate request for store 1 to Copenhagen with the given items and no package figures.
     *
     * @param list<Item> $items The quote items, children included.
     * @return RateRequest
     */
    private function request(array $items): RateRequest
    {
        return (new RateRequest())
            ->setStoreId(self::STORE_ID)
            ->setAllItems($items)
            ->setDestCountryId('DK')
            ->setDestPostcode('2100');
    }

    /**
     * The request as a checkout sends it, with Magento's package weight and quantity.
     *
     * Magento's own shipping total weighs and counts the items, and the address hands its weight and quantity to the
     * carriers as the package's (Quote\Address::requestShippingRates).
     *
     * @param list<Item> $items The quote items, children included.
     * @return RateRequest
     */
    private function magentoRequest(array $items): RateRequest
    {
        $objectManager = new ObjectManager($this);
        // Built without its constructor: on Magento 2.4.6 that constructor asks the global ObjectManager for a
        // validator, and unit tests have none.
        $address = (new \ReflectionClass(Address::class))->newInstanceWithoutConstructor();
        /** @var Shipping $shipping */
        $shipping = $objectManager->getObject(Shipping::class);
        /** @var ShippingAssignment $assignment */
        $assignment = $objectManager->getObject(ShippingAssignment::class);
        $shipping->setAddress($address);
        $assignment->setShipping($shipping);
        $assignment->setItems($items);

        (new ShippingTotal(
            $this->createStub(PriceCurrencyInterface::class),
            $this->createStub(FreeShippingInterface::class)
        ))->collect($this->createStub(Quote::class), $assignment, new Total([], new Json()));

        return $this->request($items)
            ->setPackageWeight($address->getWeight())
            ->setPackageQty($address->getItemQty());
    }

    /**
     * A bundle's own row, sku KIT priced 100 unless the data says otherwise.
     *
     * @param int $shipmentType AbstractType::SHIPMENT_TOGETHER or SHIPMENT_SEPARATELY.
     * @param array<string,mixed> $data The row's data, over the defaults.
     * @param int $weightType 0 for a weight summed from the children, 1 for a fixed weight.
     * @return Item
     */
    private function bundle(int $shipmentType, array $data, int $weightType = 0): Item
    {
        return $this->item(
            $data + ['sku' => 'KIT', 'base_row_total' => 100],
            new FakeProduct(['is_virtual' => false, 'shipment_type' => $shipmentType, 'weight_type' => $weightType])
        );
    }

    /**
     * A bundle with its children as a quote holds them.
     *
     * Per bundle: 1 × 0.5 kg, 3 × 0.4 kg and a virtual warranty.
     *
     * @param Item $bundle The bundle's own row.
     * @return list<Item> The bundle row, then its children.
     */
    private function withChildren(Item $bundle): array
    {
        $children = [
            $this->item(['sku' => 'KIT-MAT', 'qty' => 1, 'base_row_total' => 0, 'weight' => 0.5]),
            $this->item(['sku' => 'KIT-BLOCK', 'qty' => 3, 'base_row_total' => 0, 'weight' => 0.4]),
            $this->item(['sku' => 'KIT-WARRANTY', 'qty' => 1, 'base_row_total' => 0], FakeProduct::virtual()),
        ];
        foreach ($children as $child) {
            $child->setParentItem($bundle);
        }
        return [$bundle, ...$children];
    }

    /**
     * A quote item with the given data, on a physical product unless one is given.
     *
     * @param array<string,mixed> $data The item's data.
     * @param FakeProduct|null $product The product, physical when null.
     * @return Item
     */
    private function item(array $data, ?FakeProduct $product = null): Item
    {
        /** @var Item $item */
        $item = (new ObjectManager($this))->getObject(Item::class);
        $item->setData($data + ['product' => $product ?? FakeProduct::physical()]);
        return $item;
    }
}
