<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Plugin\Checkout;

use Magento\Checkout\Api\Data\ShippingInformationExtensionInterface;
use Magento\Checkout\Api\Data\ShippingInformationInterface;
use Magento\Checkout\Api\ShippingInformationManagementInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\Rates\MethodCode;
use Zippendo\Shipping\Model\ServicePoint\PointNotListedException;
use Zippendo\Shipping\Plugin\Checkout\ShippingInformationManagementPlugin;
use Zippendo\Shipping\Test\Unit\Fake\FakeCartRepository;
use Zippendo\Shipping\Test\Unit\Fake\ServicePointFixtures as F;

class ShippingInformationManagementPluginTest extends TestCase
{
    private const CART_ID = 41;

    /** The marker is absent from the request: no extension attributes at all, or one without `zippendo_picker`. */
    private const ABSENT = 'absent';

    /**
     * A point rate saved from the picker without a chosen point is refused with code 0, so the picker keeps its state.
     *
     * @return void
     * @test
     */
    #[Test]
    public function refusesPointRateWithoutPoint(): void
    {
        $world = F::answering($this);

        $error = $this->assertRefused($world, $world->quote(), $this->information('zippendo', F::METHOD_CODE));
        // Only a point that is no longer listed makes the picker drop its choice.
        $this->assertSame(0, $error->getCode());
    }

    /**
     * A point rate with its point chosen near the same address passes, the postcode's spaces ignored.
     *
     * @return void
     * @test
     */
    #[Test]
    public function letsAPointRateWithItsPointThrough(): void
    {
        $world = F::answering($this);
        $quote = $world->quote(['zippendo_service_point' => $world->storedSelection()]);

        $this->assertLetThrough($world, $quote, $this->information('zippendo', F::METHOD_CODE, 'DK', '21 00'));
    }

    /**
     * The check reuses the buyer's cached search, so Next costs no second call to Zippendo.
     *
     * @return void
     * @test
     */
    #[Test]
    public function asksNothingNewWithinTheBuyersOwnSearch(): void
    {
        $world = F::answering($this);
        $world->search()->find(F::STORE_ID, F::RATE_ID, 'DK', '2100');
        $quote = $world->quote(['zippendo_service_point' => $world->storedSelection()]);

        $this->assertLetThrough($world, $quote, $this->information('zippendo', F::METHOD_CODE));
        $this->assertCount(1, $world->http->requests);
    }

    /**
     * A point Zippendo no longer lists is refused with code 6100, which tells the picker to drop it.
     *
     * @return void
     * @test
     */
    #[Test]
    public function refusesAPointThatHasClosedSince(): void
    {
        $world = F::answering($this, body: (string) json_encode(['servicePoints' => [F::POINTS[1]]]));
        $quote = $world->quote(['zippendo_service_point' => $world->storedSelection()]);

        $error = $this->assertRefused(
            $world,
            $quote,
            $this->information('zippendo', F::METHOD_CODE),
            'This service point is no longer available. Choose another one.'
        );
        // The code reaches the REST error body, where Luma's picker reads it to drop the point.
        $this->assertSame(PointNotListedException::CODE, $error->getCode());
    }

    /**
     * An unreachable Zippendo lets the chosen point through rather than block every checkout.
     *
     * @return void
     * @test
     */
    #[Test]
    public function letsTheChosenPointThroughWhenZippendoCannotBeAsked(): void
    {
        $world = F::unreachable($this);
        $quote = $world->quote(['zippendo_service_point' => $world->storedSelection()]);

        $this->assertLetThrough($world, $quote, $this->information('zippendo', F::METHOD_CODE));
    }

    /**
     * A point chosen for another postcode or country is refused.
     *
     * @return void
     * @test
     */
    #[Test]
    public function refusesAPointChosenNearAnotherAddress(): void
    {
        $world = F::answering($this);
        $quote = $world->quote(['zippendo_service_point' => $world->storedSelection()]);

        $this->assertRefused($world, $quote, $this->information('zippendo', F::METHOD_CODE, 'DK', '8000'));
        $this->assertRefused($world, $quote, $this->information('zippendo', F::METHOD_CODE, 'SE', '2100'));
    }

    /**
     * A point chosen for another rate is refused.
     *
     * @return void
     * @test
     */
    #[Test]
    public function refusesAPointChosenForAnotherRate(): void
    {
        $world = F::answering($this);
        $quote = $world->quote(['zippendo_service_point' => $world->storedSelection()]);

        $this->assertRefused($world, $quote, $this->information('zippendo', F::OTHER_METHOD_CODE));
    }

    /**
     * Without the picker marker a point rate passes bare, as GraphQL and wallet buttons send it.
     *
     * @return void
     * @test
     */
    #[Test]
    public function letsAPointRateWithoutPointThroughWithoutThePickerMarker(): void
    {
        $world = F::answering($this);

        // GraphQL setShippingMethodsOnCart, wallet buttons, headless REST: no picker, so the order gets the bare rate.
        foreach ([self::ABSENT, null, false] as $picker) {
            $unmarked = $this->information('zippendo', F::METHOD_CODE, picker: $picker);
            $this->assertLetThrough($world, $world->quote(), $unmarked);
        }
    }

    /**
     * Home delivery, the fallback rate and other carriers pass whatever the marker says.
     *
     * @return void
     * @test
     */
    #[Test]
    public function letsEveryOtherMethodThroughWithThePickerMarker(): void
    {
        $world = F::answering($this);

        foreach ([
            ['zippendo', F::HOME_METHOD_CODE],
            ['zippendo', 'fallback'],
            ['flatrate', 'flatrate'],
            ['gls', F::METHOD_CODE],
        ] as [$carrier, $method]) {
            $this->assertLetThrough($world, $world->quote(), $this->information($carrier, $method));
        }
    }

    /**
     * A request without an address passes, so core refuses it with its own message.
     *
     * @return void
     * @test
     */
    #[Test]
    public function leavesAMissingAddressToCheckout(): void
    {
        $world = F::answering($this);

        // Core refuses next with its own "The shipping address is missing" message.
        $withoutAddress = $this->information('zippendo', F::METHOD_CODE, withAddress: false);
        $this->assertLetThrough($world, $world->quote(), $withoutAddress);
    }

    /**
     * An unknown cart id passes, so core answers it as it does without the module.
     *
     * @return void
     * @test
     */
    #[Test]
    public function leavesAMissingCartToCheckout(): void
    {
        $world = F::answering($this);

        $this->assertNull($this->plugin($world, $world->quote())->beforeSaveAddressInformation(
            $this->subject(),
            999,
            $this->information('zippendo', F::METHOD_CODE)
        ));
    }

    /**
     * Asserts the plugin refuses this shipping step with this message, and returns the refusal.
     *
     * @param F $world
     * @param Quote $quote
     * @param ShippingInformationInterface $information
     * @param string $message
     * @return LocalizedException
     */
    private function assertRefused(
        F $world,
        Quote $quote,
        ShippingInformationInterface $information,
        string $message = 'Choose a service point for this delivery.'
    ): LocalizedException {
        try {
            $this->plugin($world, $quote)->beforeSaveAddressInformation($this->subject(), self::CART_ID, $information);
        } catch (LocalizedException $error) {
            $this->assertSame($message, $error->getRawMessage());
            return $error;
        }
        $this->fail('The shipping step went on without a point.');
    }

    /**
     * Asserts the plugin lets this shipping step through unchanged.
     *
     * @param F $world
     * @param Quote $quote
     * @param ShippingInformationInterface $information
     * @return void
     */
    private function assertLetThrough(F $world, Quote $quote, ShippingInformationInterface $information): void
    {
        $this->assertNull(
            $this->plugin($world, $quote)->beforeSaveAddressInformation($this->subject(), self::CART_ID, $information),
            $information->getShippingCarrierCode() . '_' . $information->getShippingMethodCode()
        );
    }

    /**
     * The plugin over a cart repository holding this quote under the test's cart id.
     *
     * @param F $world
     * @param Quote $quote
     * @return ShippingInformationManagementPlugin
     */
    private function plugin(F $world, Quote $quote): ShippingInformationManagementPlugin
    {
        return new ShippingInformationManagementPlugin(
            (new FakeCartRepository())->add(self::CART_ID, $quote),
            $world->selection(),
            new MethodCode()
        );
    }

    /**
     * The core shipping information manager the plugin wraps.
     *
     * @return ShippingInformationManagementInterface
     */
    private function subject(): ShippingInformationManagementInterface
    {
        return $this->createStub(ShippingInformationManagementInterface::class);
    }

    /**
     * The shipping step as Luma sends it: method, address and the picker marker.
     *
     * @param string $carrierCode
     * @param string $methodCode
     * @param string $countryId
     * @param string $postcode
     * @param bool|string|null $picker The `zippendo_picker` extension attribute as the request carried it.
     * @param bool $withAddress
     * @phpstan-param bool|null|self::ABSENT $picker
     * @return ShippingInformationInterface
     */
    private function information(
        string $carrierCode,
        string $methodCode,
        string $countryId = 'DK',
        string $postcode = '2100',
        bool|null|string $picker = true,
        bool $withAddress = true
    ): ShippingInformationInterface {
        $address = null;
        if ($withAddress) {
            // Built without its constructor: on Magento 2.4.6 that constructor asks the global ObjectManager for a
            // validator, and unit tests have none.
            $address = (new \ReflectionClass(Address::class))->newInstanceWithoutConstructor();
            $address->setCountryId($countryId)->setPostcode($postcode);
        }
        $information = $this->createStub(ShippingInformationInterface::class);
        $information->method('getShippingAddress')->willReturn($address);
        $information->method('getShippingCarrierCode')->willReturn($carrierCode);
        $information->method('getShippingMethodCode')->willReturn($methodCode);
        $information->method('getExtensionAttributes')->willReturn(
            $picker === self::ABSENT ? null : $this->extension($picker)
        );
        return $information;
    }

    /**
     * An extension attributes mock answering this marker; setup:di:compile generates the getter on the interface.
     *
     * @param bool|null $picker
     * @return ShippingInformationExtensionInterface
     */
    private function extension(?bool $picker): ShippingInformationExtensionInterface
    {
        $extension = $this->createMock(ShippingInformationExtensionInterface::class);
        $extension->method('getZippendoPicker')->willReturn($picker);
        return $extension;
    }
}
