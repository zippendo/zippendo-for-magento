<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\ServicePoint;

/**
 * What the checkout's service-point picker reads from its host: a search answer and a stored choice. The picker's rate
 * id on Magento is the method code, so a choice it made matches the rate the checkout shows. A point is the API's point
 * with `servicePointId` as `id`; a field the point lacks is left out rather than sent as null, and so is an empty
 * opening-hours list. Grouped opening hours (`hours`) are never sent: the picker shows an empty table for an empty
 * group list. Lists are JSON arrays whatever their keys.
 *
 * The rate's `label` is empty: Magento keeps the method title only on the page (a quote's rates are not saved until
 * the shipping step is), so the checkout's picker labels the rate itself, as it does for `setRate`. The carrier's pin
 * goes on the rate (`pin`), so the list shows it without a map too, and the map carries the merchant's key with an
 * empty `pins` object.
 *
 * @phpstan-import-type Point from \Zippendo\Shipping\Model\ServicePointSelection
 * @phpstan-import-type Selection from \Zippendo\Shipping\Model\ServicePointSelection
 */
class PickerFormat
{
    /**
     * A search answer listing the points under the method code, with the map and the carrier's pin when given.
     *
     * @param string $methodCode
     * @param list<Point> $points
     * @param array|null $map
     * @phpstan-param array{googleMapsApiKey: string}|null $map
     * @param string|null $pin
     * @return array{kind: 'found',
     *     rates: list<array{rateId: string, label: string, points: list<array<string, mixed>>, pin?: string}>,
     *     map: array{googleMapsApiKey: string, pins: \stdClass}|null}
     */
    public function found(string $methodCode, array $points, ?array $map = null, ?string $pin = null): array
    {
        $rate = [
            'rateId' => $methodCode,
            'label' => '',
            'points' => array_values(array_map(fn (array $point): array => $this->point($point), $points)),
        ];
        if ($pin !== null) {
            $rate['pin'] = $pin;
        }
        return [
            'kind' => 'found',
            'rates' => [$rate],
            // An object, so the pins encode as `{}`: an empty PHP array would encode as a list.
            'map' => $map === null ? null : ['googleMapsApiKey' => $map['googleMapsApiKey'], 'pins' => new \stdClass()],
        ];
    }

    /**
     * A stored choice as the picker reads it, under its method code.
     *
     * @param Selection $selection
     * @return array{rateId: string, point: array<string, mixed>}
     */
    public function selection(array $selection): array
    {
        return ['rateId' => $selection['methodCode'], 'point' => $this->point($selection['point'])];
    }

    /**
     * One point as the picker reads it, with absent fields and empty opening hours left out.
     *
     * @param Point $point
     * @return array<string, mixed>
     */
    public function point(array $point): array
    {
        $openingHours = $point['openingHours'] === null ? [] : array_values($point['openingHours']);
        return array_filter([
            'id' => $point['servicePointId'],
            'name' => $point['name'],
            'address1' => $point['address1'],
            'address2' => $point['address2'],
            'postalCode' => $point['postalCode'],
            'city' => $point['city'],
            'countryCode' => $point['countryCode'],
            'lat' => $point['lat'],
            'lng' => $point['lng'],
            'distance' => $point['distance'],
            'openingHours' => $openingHours === [] ? null : $openingHours,
        ], fn (mixed $value): bool => $value !== null);
    }
}
