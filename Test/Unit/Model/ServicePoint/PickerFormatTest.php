<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model\ServicePoint;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\ServicePoint\PickerFormat;
use Zippendo\Shipping\Test\Unit\Fake\ServicePointFixtures as F;

class PickerFormatTest extends TestCase
{
    private const BARE_POINT = [
        'servicePointId' => '95558',
        'name' => 'Netto Østerbrogade',
        'address1' => null,
        'address2' => null,
        'postalCode' => null,
        'city' => null,
        'countryCode' => null,
        'lat' => 55.7101,
        'lng' => 12.5781,
        'distance' => null,
        'openingHours' => null,
    ];

    /**
     * Null address fields, distance and hours are left out, not sent as null.
     *
     * @return void
     * @test
     */
    #[Test]
    public function leavesOutWhatThePointDoesNotHave(): void
    {
        $this->assertSame(
            ['id' => '95558', 'name' => 'Netto Østerbrogade', 'lat' => 55.7101, 'lng' => 12.5781],
            (new PickerFormat())->point(self::BARE_POINT)
        );
    }

    /**
     * An empty opening hours list is left out, so the picker shows no empty hours table.
     *
     * @return void
     * @test
     */
    #[Test]
    public function leavesOutAnEmptyOpeningHoursList(): void
    {
        $point = (new PickerFormat())->point(['openingHours' => []] + self::BARE_POINT);

        $this->assertArrayNotHasKey('openingHours', $point);
    }

    /**
     * The second address line is passed on for the order, though the picker does not show it.
     *
     * @return void
     * @test
     */
    #[Test]
    public function keepsTheSecondAddressLineThePickerIgnores(): void
    {
        $point = (new PickerFormat())->point(['address2' => '2. sal'] + self::BARE_POINT);

        $this->assertSame('2. sal', $point['address2'] ?? null);
    }

    /**
     * Points and opening hours with gaps in their keys still encode as JSON arrays, not objects.
     *
     * @return void
     * @test
     */
    #[Test]
    public function sendsListsAsJsonArrays(): void
    {
        $points = [
            3 => ['servicePointId' => 'a'] + self::BARE_POINT,
            7 => ['servicePointId' => 'b'] + self::BARE_POINT,
        ];
        $hours = [2 => 'Man-Fre: 08:00-22:00'];

        $json = (string) json_encode((new PickerFormat())->found(
            F::METHOD_CODE,
            array_map(fn (array $point): array => ['openingHours' => $hours] + $point, $points)
        ));

        $this->assertStringContainsString('"rates":[{', $json);
        $this->assertStringContainsString('"points":[{', $json);
        $this->assertStringContainsString('"openingHours":["Man-Fre', $json);
        $this->assertStringContainsString('"map":null', $json);
    }

    /**
     * The merchant's map key goes out with an empty pins object, and the carrier's pin on the rate itself.
     *
     * @return void
     * @test
     */
    #[Test]
    public function addsTheMapKeyAndTheRatesPin(): void
    {
        $pin = 'data:image/png;base64,iVBORw0KGgo=';

        $json = (string) json_encode((new PickerFormat())->found(
            F::METHOD_CODE,
            [self::BARE_POINT],
            ['googleMapsApiKey' => 'AIzaSyD-shop-key'],
            $pin
        ), JSON_UNESCAPED_SLASHES);

        $this->assertStringContainsString('"map":{"googleMapsApiKey":"AIzaSyD-shop-key","pins":{}}', $json);
        $this->assertStringContainsString('"pin":"' . $pin . '"', $json);
    }

    /**
     * Without a key there is no map, and without a pin the rate has no `pin`, so the picker shows its line pin.
     *
     * @return void
     * @test
     */
    #[Test]
    public function sendsNoMapWithoutAKeyAndNoPinWithoutOne(): void
    {
        $found = (new PickerFormat())->found(F::METHOD_CODE, [self::BARE_POINT], null, null);

        $this->assertNull($found['map']);
        $this->assertArrayNotHasKey('pin', $found['rates'][0]);
    }

    /**
     * A stored selection answers under the method code the picker knows the rate by, not the rate id.
     *
     * @return void
     * @test
     */
    #[Test]
    public function answersASelectionUnderItsMethodCode(): void
    {
        $this->assertSame(
            [
                'rateId' => F::METHOD_CODE,
                'point' => ['id' => '95558', 'name' => 'Netto Østerbrogade', 'lat' => 55.7101, 'lng' => 12.5781],
            ],
            (new PickerFormat())->selection([
                'methodCode' => F::METHOD_CODE,
                'rateId' => F::RATE_ID,
                'point' => self::BARE_POINT,
                'postalCode' => '2100',
                'countryCode' => 'DK',
            ])
        );
    }
}
