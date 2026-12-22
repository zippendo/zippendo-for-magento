<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Zippendo\Shipping\Model\Api\ApiException;
use Zippendo\Shipping\Model\Api\Client;

/**
 * The admin's "Test connection": pings Zippendo with the token typed into the form, or the one saved for the scope
 * being edited when the field still shows the saved value masked. The answer names the organisation and store URL
 * Zippendo knows the token by, or the translated reason it failed; it never repeats the token.
 */
class ConnectionCheck
{
    /**
     * Takes the API client and the saved configuration a masked token falls back to.
     *
     * @param Client $client
     * @param Config $config
     */
    public function __construct(
        private readonly Client $client,
        private readonly Config $config
    ) {
    }

    /**
     * Pings Zippendo with the typed token, or the scope's saved one when the field is empty or masked.
     *
     * @param string $typedToken The checkout token field as the form holds it.
     * @param int $websiteId The website being edited, 0 for none.
     * @param int $storeId The store view being edited, 0 for none.
     * @return array{success: bool, message: string}
     */
    public function run(string $typedToken, int $websiteId, int $storeId): array
    {
        [$scopeType, $scopeCode] = match (true) {
            $storeId > 0 => [ScopeInterface::SCOPE_STORE, $storeId],
            $websiteId > 0 => [ScopeInterface::SCOPE_WEBSITE, $websiteId],
            default => [ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null],
        };
        $typedToken = trim($typedToken);
        // An obscure field shows a saved value as asterisks; Magento's Encrypted backend reads them as "unchanged".
        $token = $typedToken === '' || preg_match('/^\*+$/', $typedToken) === 1
            ? $this->config->getCheckoutToken($scopeType, $scopeCode)
            : $typedToken;

        try {
            $answer = $this->client->withConnection($this->config->getApiUrl($scopeType, $scopeCode), $token)->ping();
        } catch (ApiException $error) {
            return ['success' => false, 'message' => (string) __('Connection failed: %1', $error->getMessage())];
        }

        $message = $answer['siteUrl'] === null
            ? __('Connected to %1.', $answer['orgName'])
            : __('Connected to %1 (%2).', $answer['orgName'], $answer['siteUrl']);
        return ['success' => true, 'message' => (string) $message];
    }
}
