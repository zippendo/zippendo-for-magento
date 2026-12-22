<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\Carrier;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Quote\Model\Quote\Address\RateResult\ErrorFactory;
use Magento\Quote\Model\Quote\Address\RateResult\Method;
use Magento\Quote\Model\Quote\Address\RateResult\MethodFactory;
use Magento\Shipping\Model\Carrier\AbstractCarrier;
use Magento\Shipping\Model\Carrier\CarrierInterface;
use Magento\Shipping\Model\Rate\Result;
use Magento\Shipping\Model\Rate\ResultFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Model\Api\AnswerCache;
use Zippendo\Shipping\Model\Api\Client;
use Zippendo\Shipping\Model\Api\FailureContext;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Model\Rates\MethodCode;
use Zippendo\Shipping\Model\Rates\RequestBuilder;

/**
 * The Zippendo carrier: one shipping method per rate Zippendo quotes for the cart and address, from the channel's
 * shipping rules, asked with the checkout token of the quote's store. Method codes come from `MethodCode`.
 *
 * Never breaks a checkout: any failure on the way to Zippendo (unreachable, refused, unreadable, or anything else
 * thrown) gives the merchant's flat fallback rate when it is on, else no Zippendo method, and the other carriers
 * still show. Prices are the store's base currency, which is what Magento reads a carrier's prices in, so a rate
 * in any other currency is dropped rather than shown at the wrong price. Every Zippendo method is free when the rate
 * request carries Magento's free-shipping flag, which its own Free Shipping method reads too: a cart price rule frees
 * the shipment, or every item ships free. A cart where only some items ship free pays the full price, unlike Flat Rate
 * and Table Rates, which count free items one by one.
 */
class Zippendo extends AbstractCarrier implements CarrierInterface
{
    public const CODE = 'zippendo';
    public const FALLBACK_METHOD = 'fallback';

    /**
     * @var string
     */
    protected $_code = self::CODE;

    /**
     * Takes core's carrier dependencies plus the Zippendo client, its answer cache and the request builder.
     *
     * @param ScopeConfigInterface $scopeConfig
     * @param ErrorFactory $rateErrorFactory
     * @param LoggerInterface $logger
     * @param ResultFactory $rateResultFactory
     * @param MethodFactory $rateMethodFactory
     * @param Client $client
     * @param RequestBuilder $requestBuilder
     * @param AnswerCache $ratesCache
     * @param StoreManagerInterface $storeManager
     * @param MethodCode $methodCode
     * @param Config $config
     * @param FailureContext $failureContext
     * @param array<string,mixed> $data
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        ErrorFactory $rateErrorFactory,
        LoggerInterface $logger,
        private readonly ResultFactory $rateResultFactory,
        private readonly MethodFactory $rateMethodFactory,
        private readonly Client $client,
        private readonly RequestBuilder $requestBuilder,
        private readonly AnswerCache $ratesCache,
        private readonly StoreManagerInterface $storeManager,
        private readonly MethodCode $methodCode,
        private readonly Config $config,
        private readonly FailureContext $failureContext,
        array $data = []
    ) {
        parent::__construct($scopeConfig, $rateErrorFactory, $logger, $data);
    }

    /**
     * One method per Zippendo rate for the cart and address; the fallback rate when Zippendo fails.
     *
     * False while the carrier is off, and before the buyer has typed a postcode unless the store makes the country's
     * postcode optional.
     *
     * @param RateRequest $request
     * @return Result|false
     */
    public function collectRates(RateRequest $request)
    {
        if (!$this->getConfigFlag('active')) {
            return false;
        }
        $country = strtoupper(trim((string) $request->getDestCountryId()));
        if ($country === '') {
            return false;
        }
        // The cart page estimates before the buyer types a postcode, so there is nothing to quote yet; in a country
        // whose postcode the store makes optional, an address may never have one, and Zippendo quotes it without.
        if (trim((string) $request->getDestPostcode()) === ''
            && !in_array($country, $this->config->getOptionalPostcodeCountries($request->getStoreId()), true)
        ) {
            return false;
        }

        try {
            $baseCurrency = $this->baseCurrency($request);
            $rates = $this->rates($request, $baseCurrency);
            if ($rates !== null) {
                return $this->methods($rates, $baseCurrency, $this->isFree($request));
            }
        } catch (\Throwable $error) {
            $this->logFailure($error);
        }
        return $this->fallback($request);
    }

    /**
     * The fallback rate, the only Zippendo method with a fixed code a cart price rule can name.
     *
     * Zippendo's methods are made per quote from the channel's rules, so their codes are not known ahead.
     *
     * @return array<string, string>
     */
    public function getAllowedMethods()
    {
        return [self::FALLBACK_METHOD => $this->fallbackTitle()];
    }

    /**
     * The base currency of the quote's store, the currency Magento reads carrier prices in.
     *
     * @param RateRequest $request
     * @return string
     * @throws \UnexpectedValueException
     */
    private function baseCurrency(RateRequest $request): string
    {
        // The store manager is typed to StoreInterface, which has no base currency; only the Store model does.
        $store = $this->storeManager->getStore($request->getStoreId());
        if (!$store instanceof Store) {
            throw new \UnexpectedValueException('The quote\'s store has no base currency.');
        }
        return (string) $store->getBaseCurrencyCode();
    }

    /**
     * The rates for this cart from the cache, or from Zippendo, caching its answer or its failure.
     *
     * @param RateRequest $request
     * @param string $baseCurrency
     * @return list<array{rateId: string, label: string, description: ?string, priceCents: int, currency: string,
     *     isServicePoint: bool}>|null Null while Zippendo is failing for this cart.
     * @throws \Throwable
     */
    private function rates(RateRequest $request, string $baseCurrency): ?array
    {
        $storeId = $request->getStoreId();
        $payload = $this->requestBuilder->fromRateRequest($request, $baseCurrency);
        $cached = $this->ratesCache->loadRates($payload, $storeId);
        if ($cached !== null) {
            return $cached === false ? null : $cached;
        }

        try {
            $rates = $this->client->forStore($storeId)->rates($payload['destination'], $payload['cart']);
        } catch (\Throwable $error) {
            $this->ratesCache->saveFailure($payload, $storeId);
            $this->ratesCache->pauseOnOutage($storeId, $error);
            throw $error;
        }
        $this->ratesCache->saveRates($payload, $storeId, $rates);
        return $rates;
    }

    /**
     * Turns each rate in the base currency into a method, at no cost when the request is free.
     *
     * @param array $rates
     * @param string $baseCurrency
     * @param bool $free
     * @phpstan-param list<array{rateId: string, label: string, description: ?string, priceCents: int, currency: string,
     *     isServicePoint: bool}> $rates
     * @return Result
     */
    private function methods(array $rates, string $baseCurrency, bool $free): Result
    {
        $result = $this->rateResultFactory->create();
        foreach ($rates as $rate) {
            // The API never converts: a rate carries its rule's currency. Rule currencies are free three-letter
            // strings (types/shipping-rule.ts), so `dkk` is DKK.
            if (strcasecmp($rate['currency'], $baseCurrency) !== 0) {
                $this->_logger->warning('Zippendo rate dropped: its currency is not the store base currency.', [
                    'rateId' => $rate['rateId'],
                    'currency' => $rate['currency'],
                    'baseCurrency' => $baseCurrency,
                ]);
                continue;
            }
            $code = $this->methodCode->encode($rate['rateId'], $rate['isServicePoint']);
            if ($code === null) {
                $this->_logger->warning('Zippendo rate skipped: its id cannot be a Magento method code.', [
                    'rateId' => $rate['rateId'],
                ]);
                continue;
            }
            // The API sends hundredths for every currency (checkout-rates.ts), so this is its exact inverse.
            $result->append($this->method($code, $rate['label'], $free ? 0.0 : $rate['priceCents'] / 100.0));
        }
        return $result;
    }

    /**
     * The merchant's flat fallback rate, when it is on and its cost is a number of zero or more.
     *
     * @param RateRequest $request
     * @return Result|false
     */
    private function fallback(RateRequest $request)
    {
        if (!$this->getConfigFlag('fallback_enabled')) {
            return false;
        }
        $price = $this->getConfigData('fallback_price');
        // The admin field validates only in the browser; an unreadable price must not become free shipping.
        if (!is_numeric($price) || (float) $price < 0) {
            $this->_logger->warning('Zippendo fallback rate not offered: its cost is not a number of zero or more.');
            return false;
        }
        $result = $this->rateResultFactory->create();
        $result->append($this->method(
            self::FALLBACK_METHOD,
            $this->fallbackTitle(),
            $this->isFree($request) ? 0.0 : (float) $price
        ));
        return $result;
    }

    /**
     * The fallback rate's label; "Standard delivery" in the store's language when none is set.
     *
     * @return string
     */
    private function fallbackTitle(): string
    {
        $title = trim((string) $this->getConfigData('fallback_title'));
        return $title !== '' ? $title : (string) __('Standard delivery');
    }

    /**
     * A rate method under the Zippendo carrier, its price also its cost.
     *
     * @param string $code
     * @param string $title
     * @param float $price
     * @return Method
     */
    private function method(string $code, string $title, float $price): Method
    {
        $method = $this->rateMethodFactory->create();
        $method->setCarrier(self::CODE);
        $method->setCarrierTitle((string) $this->getConfigData('title'));
        $method->setMethod($code);
        $method->setMethodTitle($title);
        $method->setPrice($price);
        $method->setCost($price);
        return $method;
    }

    /**
     * Whether the rate request carries Magento's free-shipping flag for the whole shipment.
     *
     * The shipping total sets the flag as an int (`Quote\Address\Total\Shipping::collect`), so it is read for truth, as
     * Magento's own Freeshipping carrier reads it. Item-level free shipping (free boxes) is not applied.
     *
     * @param RateRequest $request
     * @return bool
     */
    private function isFree(RateRequest $request): bool
    {
        return (bool) $request->getFreeShipping();
    }

    /**
     * Logs why Zippendo's rates were not available, with its status and error code, never the token.
     *
     * @param \Throwable $error
     * @return void
     */
    private function logFailure(\Throwable $error): void
    {
        $this->_logger->warning(
            'Zippendo rates were not available; the fallback rate applies when it is on.',
            $this->failureContext->of($error)
        );
    }
}
