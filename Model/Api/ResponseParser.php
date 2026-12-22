<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\Api;

/**
 * Checks Zippendo's checkout answers against the checkout API's contract and returns them in a fixed shape: absent
 * optional fields become null, so callers never test `isset`. Any field of the wrong type rejects the whole answer
 * (null), because a contract change must surface rather than drop rates or points one by one. A carrier pin is the
 * exception: one that is no PNG data URI costs only that carrier's pin (`picker()`).
 *
 * @phpstan-import-type Point from \Zippendo\Shipping\Model\ServicePointSelection
 */
class ResponseParser
{
    private const PIN_PATTERN = '#^data:image/png;base64,[A-Za-z0-9+/]++={0,2}\z#';

    /**
     * The rates of a `/checkout/rates` answer; null when any field breaks the contract.
     *
     * @param array<mixed> $body
     * @return list<array{rateId: string, label: string, description: ?string, priceCents: int, currency: string,
     *     isServicePoint: bool}>|null
     */
    public function rates(array $body): ?array
    {
        return $this->listOf($body['rates'] ?? null, fn (mixed $rate): ?array => $this->rate($rate));
    }

    /**
     * The points of a `/checkout/service-points` answer; null when any field breaks the contract.
     *
     * @param array<mixed> $body
     * @return list<Point>|null
     */
    public function servicePoints(array $body): ?array
    {
        return $this->listOf($body['servicePoints'] ?? null, fn (mixed $point): ?array => $this->point($point));
    }

    /**
     * The channel, organisation and store URL of a `/checkout/ping` answer; null when one breaks the contract.
     *
     * @param array<mixed> $body
     * @return array{channelId: string, siteUrl: ?string, orgName: string}|null
     */
    public function ping(array $body): ?array
    {
        $channelId = $body['channelId'] ?? null;
        $orgName = $body['orgName'] ?? null;
        $siteUrl = $body['siteUrl'] ?? null;
        if (!$this->isId($channelId) || !is_string($orgName) || !$this->isOptionalString($siteUrl)) {
            return null;
        }
        return ['channelId' => $channelId, 'siteUrl' => $siteUrl, 'orgName' => $orgName];
    }

    /**
     * The map key, carrier pins and `pinsComplete` of a `/checkout/picker` answer; null when one breaks the contract.
     *
     * A pin must be a PNG data URI, so the shopper's browser never loads an image from Zippendo; any other pin is
     * dropped alone, and that carrier's points show the line pin, as the WooCommerce plugin does. No pins arrive as an
     * empty JSON object, which PHP decodes as an empty list. `pinsComplete` is false when Zippendo left pins out to
     * answer in time; an API that predates it sends none, which reads as true.
     *
     * @param array<mixed> $body
     * @return array{map: array{googleMapsApiKey: string}|null, pins: array<string, string>, pinsComplete: bool}|null
     */
    public function picker(array $body): ?array
    {
        $pinsComplete = $body['pinsComplete'] ?? true;
        if (!array_key_exists('map', $body) || !is_array($body['pins'] ?? null) || !is_bool($pinsComplete)) {
            return null;
        }
        $map = $body['map'];
        if ($map !== null && !(is_array($map) && $this->isId($map['googleMapsApiKey'] ?? null))) {
            return null;
        }
        $pins = $body['pins'];
        if ($pins !== [] && array_is_list($pins)) {
            return null;
        }
        $parsed = [];
        foreach ($pins as $slug => $pin) {
            if ($this->isId($slug) && is_string($pin) && preg_match(self::PIN_PATTERN, $pin) === 1) {
                $parsed[$slug] = $pin;
            }
        }
        return [
            'map' => $map === null ? null : ['googleMapsApiKey' => $map['googleMapsApiKey']],
            'pins' => $parsed,
            'pinsComplete' => $pinsComplete,
        ];
    }

    /**
     * One rate in the fixed shape; null when a field is missing or of the wrong type.
     *
     * @param mixed $rate
     * @return array{rateId: string, label: string, description: ?string, priceCents: int, currency: string,
     *     isServicePoint: bool}|null
     */
    private function rate(mixed $rate): ?array
    {
        if (!is_array($rate)) {
            return null;
        }
        $rateId = $rate['rateId'] ?? null;
        $label = $rate['label'] ?? null;
        $description = $rate['description'] ?? null;
        $priceCents = $rate['priceCents'] ?? null;
        $currency = $rate['currency'] ?? null;
        $isServicePoint = $rate['isServicePoint'] ?? null;
        if (!$this->isId($rateId)
            || !is_string($label)
            || !$this->isOptionalString($description)
            || !is_int($priceCents)
            || !is_string($currency)
            || !is_bool($isServicePoint)
        ) {
            return null;
        }
        return [
            'rateId' => $rateId,
            'label' => $label,
            'description' => $description,
            'priceCents' => $priceCents,
            'currency' => $currency,
            'isServicePoint' => $isServicePoint,
        ];
    }

    /**
     * One point in the fixed shape, coordinates and distance as floats; null when a field is wrong.
     *
     * @param mixed $point
     * @return Point|null
     */
    private function point(mixed $point): ?array
    {
        if (!is_array($point)) {
            return null;
        }
        $servicePointId = $point['servicePointId'] ?? null;
        $name = $point['name'] ?? null;
        $address1 = $point['address1'] ?? null;
        $address2 = $point['address2'] ?? null;
        $postalCode = $point['postalCode'] ?? null;
        $city = $point['city'] ?? null;
        $countryCode = $point['countryCode'] ?? null;
        $lat = $point['lat'] ?? null;
        $lng = $point['lng'] ?? null;
        $distance = $point['distance'] ?? null;
        $openingHours = $point['openingHours'] ?? null;
        if (!$this->isId($servicePointId)
            || !is_string($name)
            || !$this->isOptionalString($address1)
            || !$this->isOptionalString($address2)
            || !$this->isOptionalString($postalCode)
            || !$this->isOptionalString($city)
            || !$this->isOptionalString($countryCode)
            || !$this->isNumber($lat)
            || !$this->isNumber($lng)
            || ($distance !== null && !$this->isNumber($distance))
            || ($openingHours !== null && !$this->isStringList($openingHours))
        ) {
            return null;
        }
        return [
            'servicePointId' => $servicePointId,
            'name' => $name,
            'address1' => $address1,
            'address2' => $address2,
            'postalCode' => $postalCode,
            'city' => $city,
            'countryCode' => $countryCode,
            'lat' => (float) $lat,
            'lng' => (float) $lng,
            'distance' => $distance === null ? null : (float) $distance,
            'openingHours' => $openingHours,
        ];
    }

    /**
     * Parses every item of a JSON list; null when it is not a list or any item fails.
     *
     * @template T
     * @param mixed $items
     * @param callable $parse
     * @phpstan-param callable(mixed): (T|null) $parse
     * @return list<T>|null
     */
    private function listOf(mixed $items, callable $parse): ?array
    {
        if (!is_array($items) || !array_is_list($items)) {
            return null;
        }
        $parsed = [];
        foreach ($items as $item) {
            $value = $parse($item);
            if ($value === null) {
                return null;
            }
            $parsed[] = $value;
        }
        return $parsed;
    }

    /**
     * Whether the value is a non-empty string, as every id Zippendo sends is.
     *
     * @param mixed $value
     * @return bool
     * @phpstan-assert-if-true non-empty-string $value
     */
    private function isId(mixed $value): bool
    {
        return is_string($value) && $value !== '';
    }

    /**
     * Accepts a string, or null for an optional field that is absent or null.
     *
     * @param mixed $value
     * @return bool
     * @phpstan-assert-if-true string|null $value
     */
    private function isOptionalString(mixed $value): bool
    {
        return $value === null || is_string($value);
    }

    /**
     * Whether the value is a JSON number, which decodes to an int or a float.
     *
     * @param mixed $value
     * @return bool
     * @phpstan-assert-if-true int|float $value
     */
    private function isNumber(mixed $value): bool
    {
        return is_int($value) || is_float($value);
    }

    /**
     * Whether the value is a JSON array of strings only, such as a point's opening hours.
     *
     * @param mixed $value
     * @return bool
     * @phpstan-assert-if-true list<string> $value
     */
    private function isStringList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && array_filter($value, 'is_string') === $value;
    }
}
