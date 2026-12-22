<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * `window.checkoutConfig.zippendoRates` for Luma's rate re-estimation: the countries whose postcode the store makes
 * optional, so the module's rates validator asks for rates there without one, as the carrier then quotes them. Nothing
 * else: every other rate setting stays on the server.
 */
class RatesConfigProvider implements ConfigProviderInterface
{
    /**
     * Takes the module's settings and the store the checkout runs in.
     *
     * @param Config $config
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * The countries whose postcode is optional in the checkout's store view.
     *
     * @return array{zippendoRates: array{postcodeOptional: list<string>}}
     */
    public function getConfig(): array
    {
        $storeId = $this->storeManager->getStore()->getId();
        return [
            'zippendoRates' => ['postcodeOptional' => $this->config->getOptionalPostcodeCountries($storeId)],
        ];
    }
}
