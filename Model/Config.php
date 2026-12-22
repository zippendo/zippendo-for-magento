<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * The module's settings under `carriers/zippendo`, read at the scope a caller names (the current store by default,
 * a website or the default scope for the admin's connection test), and the one core setting the rates follow: the
 * countries whose postcode the store makes optional.
 */
class Config
{
    public const XML_PATH_ACTIVE = 'carriers/zippendo/active';
    public const XML_PATH_API_URL = 'carriers/zippendo/api_url';
    public const XML_PATH_CHECKOUT_TOKEN = 'carriers/zippendo/checkout_token';
    public const XML_PATH_OPTIONAL_POSTCODE_COUNTRIES = 'general/country/optional_zip_countries';

    /**
     * Takes Magento's scoped configuration.
     *
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * Whether the Zippendo carrier offers rates at checkout in this scope.
     *
     * @param string $scopeType
     * @param int|string|null $scopeCode
     * @return bool
     */
    public function isActive(
        string $scopeType = ScopeInterface::SCOPE_STORE,
        int|string|null $scopeCode = null
    ): bool {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ACTIVE, $scopeType, $scopeCode);
    }

    /**
     * The Zippendo API address for this scope, trimmed; the default comes from etc/config.xml.
     *
     * @param string $scopeType
     * @param int|string|null $scopeCode
     * @return string
     */
    public function getApiUrl(
        string $scopeType = ScopeInterface::SCOPE_STORE,
        int|string|null $scopeCode = null
    ): string {
        return trim((string) $this->scopeConfig->getValue(self::XML_PATH_API_URL, $scopeType, $scopeCode));
    }

    /**
     * The checkout token saved for this scope, trimmed; empty when none is saved.
     *
     * Already decrypted: the `backend_model` on the path in etc/config.xml makes Magento decrypt it when config loads,
     * as core carriers rely on; decrypting it again would return an empty string.
     *
     * @param string $scopeType
     * @param int|string|null $scopeCode
     * @return string
     */
    public function getCheckoutToken(
        string $scopeType = ScopeInterface::SCOPE_STORE,
        int|string|null $scopeCode = null
    ): string {
        return trim((string) $this->scopeConfig->getValue(self::XML_PATH_CHECKOUT_TOKEN, $scopeType, $scopeCode));
    }

    /**
     * The store's connection as a cache key names it: a SHA-256 over the token's own SHA-256 and the API address.
     *
     * A new token or address gives another value, so nothing kept for the old connection applies to it, and the token
     * never appears in a key.
     *
     * @param int|string|null $storeId
     * @return string 64 hex characters.
     */
    public function connectionKey(int|string|null $storeId = null): string
    {
        return hash('sha256', implode("\n", [
            hash('sha256', $this->getCheckoutToken(ScopeInterface::SCOPE_STORE, $storeId)),
            $this->getApiUrl(ScopeInterface::SCOPE_STORE, $storeId),
        ]));
    }

    /**
     * The countries whose postcode the store view makes optional (Ireland, Hong Kong, Macau and Panama by default).
     *
     * Read as core's DirectoryHelper reads it, but at the given store rather than the current one.
     *
     * @param int|string|null $storeId
     * @return list<string> ISO 3166-1 alpha-2 codes.
     */
    public function getOptionalPostcodeCountries(int|string|null $storeId = null): array
    {
        $value = (string) $this->scopeConfig->getValue(
            self::XML_PATH_OPTIONAL_POSTCODE_COUNTRIES,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        $codes = array_map('trim', explode(',', $value));
        return array_values(array_filter($codes, static fn (string $code): bool => $code !== ''));
    }
}
