<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\Rates;

use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Quote\Model\Quote\Item\AbstractItem;
use Magento\Store\Model\ScopeInterface;

/**
 * Turns Magento's rate request into the `{destination, cart}` body of Zippendo's checkout rates request: shippable
 * rows only, prices excluding tax and before discounts as the checkout API asks, a per-unit price derived from the
 * row total so the items add up to the subtotal, and no weight made up for an item without one.
 *
 * The cart's weight and quantity are the package's, as Magento's shipping total computed them for every carrier
 * (decimal quantities, bundle children shipped separately, virtual rows left out), converted to grams once. The
 * per-item rows list top-level rows only (a configurable or bundle is its parent row), and their SKUs decide the
 * rules' product conditions, so a row keeps its `sku` as Magento has it. Prices are the quote's base-currency amounts,
 * sent in hundredths whatever the currency, which is how the API reads them.
 */
class RequestBuilder
{
    private const GRAMS_PER_POUND = 453.59237;
    private const GRAMS_PER_KILOGRAM = 1000.0;

    /**
     * Takes the scoped configuration the store's weight unit is read from.
     *
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * The `{destination, cart}` body Zippendo's checkout rates take for this rate request.
     *
     * @param RateRequest $request
     * @param string $currency The store's base currency: Magento reads a carrier's prices in it.
     * @return array{
     *     destination: array{countryCode: string, postalCode: string, city?: string, address1?: string},
     *     cart: array{currency: string, subtotalCents: int, totalWeightGrams: int, totalQuantity: int,
     *         items: list<array{sku?: string, quantity: int, priceCents: int, grams?: int}>}
     * }
     */
    public function fromRateRequest(RateRequest $request, string $currency): array
    {
        return [
            'destination' => $this->destination($request),
            'cart' => $this->cart($request, $currency),
        ];
    }

    /**
     * The delivery country, postcode, city and first street line, leaving out the empty ones.
     *
     * @param RateRequest $request
     * @return array{countryCode: string, postalCode: string, city?: string, address1?: string}
     */
    private function destination(RateRequest $request): array
    {
        $destination = [
            'countryCode' => strtoupper(trim((string) $request->getDestCountryId())),
            'postalCode' => trim((string) $request->getDestPostcode()),
        ];
        $city = trim((string) $request->getDestCity());
        if ($city !== '') {
            $destination['city'] = $city;
        }
        // The API takes the first street line only. Read as data: core passes the lines joined with newlines, as
        // documented, but a request built elsewhere may carry the address's array of lines.
        $street = $request->getData('dest_street');
        $lines = is_array($street) ? array_values($street) : explode("\n", (string) $street);
        $address1 = trim((string) ($lines[0] ?? ''));
        if ($address1 !== '') {
            $destination['address1'] = $address1;
        }
        return $destination;
    }

    /**
     * The cart for the rates request, with one row per top-level item.
     *
     * Weight and quantity are the totals core computed for every carrier; the subtotal is the module's own sum over
     * the rows listed, before discounts.
     *
     * @param RateRequest $request
     * @param string $currency
     * @return array{currency: string, subtotalCents: int, totalWeightGrams: int, totalQuantity: int,
     *     items: list<array{sku?: string, quantity: int, priceCents: int, grams?: int}>}
     */
    private function cart(RateRequest $request, string $currency): array
    {
        $gramsPerUnit = $this->gramsPerWeightUnit($request->getStoreId());
        $items = [];
        $subtotalCents = 0;
        $rowsWeight = 0.0;
        $rowsQuantity = 0.0;

        foreach ($request->getAllItems() ?: [] as $item) {
            if (!$item instanceof AbstractItem) {
                continue;
            }
            /** @var AbstractItem|null $parent core documents a parent always, but a top-level row has none */
            $parent = $item->getParentItem();
            if ($parent !== null || $item->getProduct()->isVirtual()) {
                continue;
            }
            $qty = (float) $item->getQty();
            if ($qty <= 0) {
                continue;
            }
            $quantity = $this->wholeUnits($qty);
            $lineCents = (int) round((float) $item->getBaseRowTotal() * 100);
            $mapped = [];
            // Read as data: AbstractItem declares neither field, and a loaded row's weight is a decimal string,
            // not the float its subclasses document.
            $sku = trim((string) $item->getData('sku'));
            if ($sku !== '') {
                $mapped['sku'] = $sku;
            }
            $mapped['quantity'] = $quantity;
            $mapped['priceCents'] = (int) round($lineCents / $quantity);
            $weight = $item->getData('weight');
            if (is_numeric($weight)) {
                $mapped['grams'] = (int) round((float) $weight * $gramsPerUnit);
                $rowsWeight += (float) $weight * $qty;
            }

            $items[] = $mapped;
            $subtotalCents += $lineCents;
            $rowsQuantity += $qty;
        }

        // Core sets both on every request it builds; the rows stand in only for a request built without them.
        $packageWeight = $request->getData('package_weight');
        $packageQty = $request->getData('package_qty');
        $cartWeight = is_numeric($packageWeight) ? (float) $packageWeight : $rowsWeight;

        return [
            'currency' => $currency,
            'subtotalCents' => $subtotalCents,
            'totalWeightGrams' => (int) round($cartWeight * $gramsPerUnit),
            'totalQuantity' => $this->wholeUnits(is_numeric($packageQty) ? (float) $packageQty : $rowsQuantity),
            'items' => $items,
        ];
    }

    /**
     * The API counts whole units; a decimal quantity (sold by weight or length) still counts as at least one.
     *
     * @param float $quantity
     * @return int
     */
    private function wholeUnits(float $quantity): int
    {
        return $quantity > 0 ? max(1, (int) round($quantity)) : 0;
    }

    /**
     * Grams per unit of the store's weight setting: pounds for `lbs`, kilograms otherwise.
     *
     * @param int|string|null $storeId
     * @return float
     */
    private function gramsPerWeightUnit(int|string|null $storeId): float
    {
        $unit = $this->scopeConfig->getValue(
            DirectoryHelper::XML_PATH_WEIGHT_UNIT,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        // Magento offers only kgs and lbs; anything else reads as kilograms, as the order import does (toWeightUnit).
        return strtolower(trim((string) $unit)) === 'lbs' ? self::GRAMS_PER_POUND : self::GRAMS_PER_KILOGRAM;
    }
}
