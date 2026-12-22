<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model;

use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Model\RatesConfigProvider;
use Zippendo\Shipping\Test\Unit\Fake\FakeScopeConfig;

class RatesConfigProviderTest extends TestCase
{
    /**
     * Hands the checkout the optional-postcode countries of the store it runs in.
     *
     * @return void
     * @test
     */
    #[Test]
    public function givesTheCheckoutsStoreItsOptionalPostcodeCountries(): void
    {
        $scopeConfig = (new FakeScopeConfig())
            ->set(Config::XML_PATH_OPTIONAL_POSTCODE_COUNTRIES, 'IE,HK', ScopeInterface::SCOPE_STORE, 3);
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(3);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $this->assertSame(
            ['zippendoRates' => ['postcodeOptional' => ['IE', 'HK']]],
            (new RatesConfigProvider(new Config($scopeConfig), $storeManager))->getConfig()
        );
    }
}
