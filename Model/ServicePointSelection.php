<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model;

use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Zippendo\Shipping\Model\Api\ResponseParser;
use Zippendo\Shipping\Model\Rates\MethodCode;
use Zippendo\Shipping\Model\ServicePoint\PointNotListedException;
use Zippendo\Shipping\Model\ServicePoint\PointSearch;
use Zippendo\Shipping\Model\ServicePoint\SelectionStorage;
use Zippendo\Shipping\Model\ServicePoint\UnavailableException;

/**
 * The service point a buyer chose for a service-point method (`p__…`), kept on the quote as JSON:
 * `{"methodCode","rateId","point","postalCode","countryCode"}`, the point as Zippendo sent it.
 *
 * A point from the browser is never trusted: `select()` stores it only when a search for that rate near the given
 * address lists it (the buyer's own search of the last ten minutes counts, through the answer cache). A choice
 * belongs to the address it was made for: `current()` reads it as none once the address it is compared with has
 * another country or postcode (spaces and case aside), and as none for another method when one is named. A stored
 * value that is not a choice this class wrote also reads as none.
 *
 * @phpstan-type Point array{servicePointId: string, name: string, address1: ?string, address2: ?string,
 *     postalCode: ?string, city: ?string, countryCode: ?string, lat: float, lng: float, distance: ?float,
 *     openingHours: ?list<string>}
 * @phpstan-type Selection array{methodCode: string, rateId: string, point: Point, postalCode: string,
 *     countryCode: string}
 */
class ServicePointSelection
{
    public const QUOTE_COLUMN = 'zippendo_service_point';
    public const ORDER_CODE_COLUMN = 'zippendo_service_code';
    public const ORDER_POINT_COLUMN = 'zippendo_service_point';

    /**
     * Takes the point search, the one-column quote writer, the answer parser and the method code reader.
     *
     * @param PointSearch $search
     * @param SelectionStorage $storage
     * @param ResponseParser $parser
     * @param MethodCode $methodCode
     */
    public function __construct(
        private readonly PointSearch $search,
        private readonly SelectionStorage $storage,
        private readonly ResponseParser $parser,
        private readonly MethodCode $methodCode
    ) {
    }

    /**
     * Stores the point on the quote once a search for the rate near the address lists it.
     *
     * @param Quote $quote
     * @param string $methodCode
     * @param string $pointId
     * @param string $countryCode
     * @param string $postalCode
     * @return Selection
     * @throws \InvalidArgumentException The method is not a Zippendo service-point method.
     * @throws UnavailableException Zippendo could not be asked; nothing is stored.
     * @throws PointNotListedException The search does not list the point; nothing is stored.
     */
    public function select(
        Quote $quote,
        string $methodCode,
        string $pointId,
        string $countryCode,
        string $postalCode
    ): array {
        $rateId = $this->methodCode->servicePointRateId($methodCode)
            ?? throw new \InvalidArgumentException('Not a Zippendo service point method.');
        $countryCode = strtoupper(trim($countryCode));
        $postalCode = trim($postalCode);
        $selection = [
            'methodCode' => $methodCode,
            'rateId' => $rateId,
            'point' => $this->listedPoint($quote, $rateId, $pointId, $countryCode, $postalCode),
            'postalCode' => $postalCode,
            'countryCode' => $countryCode,
        ];
        $this->write($quote, $this->encode($selection));
        return $selection;
    }

    /**
     * Checks that a search near the choice's address still lists its point.
     *
     * A cart kept for days can hold one that has closed since.
     *
     * @param Quote $quote
     * @param Selection $selection
     * @return void
     * @throws UnavailableException
     * @throws PointNotListedException
     */
    public function confirm(Quote $quote, array $selection): void
    {
        $this->listedPoint(
            $quote,
            $selection['rateId'],
            $selection['point']['servicePointId'],
            $selection['countryCode'],
            $selection['postalCode']
        );
    }

    /**
     * Removes the quote's choice, whatever method and address it was made for.
     *
     * @param Quote $quote
     * @return void
     */
    public function clear(Quote $quote): void
    {
        $this->write($quote, null);
    }

    /**
     * Puts an order's point back on a quote made from it (the admin's order edit).
     *
     * It is kept for the order's method and shipping address, so `current()` keeps it while neither changes. Only the
     * quote's data is set: Magento saves the quote it builds from an order once the order's fields are copied. An order
     * without a point, or whose code names another point or rate, leaves the quote as it is.
     *
     * @param Order $order
     * @param Quote $quote
     * @return void
     * @throws \JsonException
     */
    public function copyFromOrder(Order $order, Quote $quote): void
    {
        $methodCode = $this->methodCode->fromShippingMethod($order->getShippingMethod());
        $rateId = $methodCode === null ? null : $this->methodCode->servicePointRateId($methodCode);
        $stored = $order->getData(self::ORDER_POINT_COLUMN);
        $point = $this->point(is_string($stored) ? json_decode($stored, true) : null);
        if ($methodCode === null
            || $rateId === null
            || $point === null
            || $order->getData(self::ORDER_CODE_COLUMN) !== $rateId . '|' . $point['servicePointId']
        ) {
            return;
        }
        $address = $order->getShippingAddress();
        $quote->setData(self::QUOTE_COLUMN, $this->encode([
            'methodCode' => $methodCode,
            'rateId' => $rateId,
            'point' => $point,
            'postalCode' => trim((string) $address?->getPostcode()),
            'countryCode' => strtoupper(trim((string) $address?->getCountryId())),
        ]));
    }

    /**
     * The stored choice whatever address it was made for; `current()` is the one an order may use.
     *
     * @param Quote $quote
     * @return Selection|null
     */
    public function stored(Quote $quote): ?array
    {
        return $this->parse($quote->getData(self::QUOTE_COLUMN));
    }

    /**
     * The stored choice, if it was made for this address (and this method, when one is named).
     *
     * @param Quote $quote
     * @param string|null $countryCode
     * @param string|null $postalCode
     * @param string|null $methodCode
     * @return Selection|null
     */
    public function current(
        Quote $quote,
        ?string $countryCode,
        ?string $postalCode,
        ?string $methodCode = null
    ): ?array {
        $selection = $this->stored($quote);
        if ($selection === null
            || ($methodCode !== null && $selection['methodCode'] !== $methodCode)
            || strtoupper(trim((string) $countryCode)) !== strtoupper($selection['countryCode'])
            || $this->postcodeKey((string) $postalCode) !== $this->postcodeKey($selection['postalCode'])
        ) {
            return null;
        }
        return $selection;
    }

    /**
     * The JSON a choice or a point is stored as, on the quote and on the order.
     *
     * ASCII-only JSON, so a quote or order table still on 3-byte utf8 takes any point name, and with the fraction of
     * whole coordinates and distances kept, so the value reads back as it was written.
     *
     * @param Point|Selection $value
     * @return string
     * @throws \JsonException
     */
    public function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The point as the search for this rate near the address lists it.
     *
     * @param Quote $quote
     * @param string $rateId
     * @param string $pointId
     * @param string $countryCode
     * @param string $postalCode
     * @return Point
     * @throws UnavailableException
     * @throws PointNotListedException
     */
    private function listedPoint(
        Quote $quote,
        string $rateId,
        string $pointId,
        string $countryCode,
        string $postalCode
    ): array {
        foreach ($this->search->find($quote->getStoreId(), $rateId, $countryCode, $postalCode) as $point) {
            if ($point['servicePointId'] === $pointId) {
                return $point;
            }
        }
        throw new PointNotListedException();
    }

    /**
     * Sets the quote's choice and writes that column alone to the database.
     *
     * @param Quote $quote
     * @param string|null $json
     * @return void
     */
    private function write(Quote $quote, ?string $json): void
    {
        $quote->setData(self::QUOTE_COLUMN, $json);
        $this->storage->persist($quote);
    }

    /**
     * A stored value as a choice; null for anything this class did not write.
     *
     * @param mixed $stored
     * @return Selection|null
     */
    private function parse(mixed $stored): ?array
    {
        $selection = is_string($stored) ? json_decode($stored, true) : null;
        if (!is_array($selection)) {
            return null;
        }
        $methodCode = $selection['methodCode'] ?? null;
        $rateId = $selection['rateId'] ?? null;
        $postalCode = $selection['postalCode'] ?? null;
        $countryCode = $selection['countryCode'] ?? null;
        $point = $this->point($selection['point'] ?? null);
        if (!is_string($methodCode)
            || !is_string($rateId)
            || $this->methodCode->servicePointRateId($methodCode) !== $rateId
            || !is_string($postalCode)
            || !is_string($countryCode)
            || $point === null
        ) {
            return null;
        }
        return [
            'methodCode' => $methodCode,
            'rateId' => $rateId,
            'point' => $point,
            'postalCode' => $postalCode,
            'countryCode' => $countryCode,
        ];
    }

    /**
     * A stored point checked against the API's point contract; null when it breaks it.
     *
     * @param mixed $point
     * @return Point|null
     */
    private function point(mixed $point): ?array
    {
        return $this->parser->servicePoints(['servicePoints' => [$point]])[0] ?? null;
    }

    /**
     * A postcode compared without spaces and case, so `SW1A 1AA` and `sw1a1aa` match.
     *
     * @param string $postalCode
     * @return string
     */
    private function postcodeKey(string $postalCode): string
    {
        return strtoupper((string) preg_replace('/\s+/u', '', $postalCode));
    }
}
