<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model;

use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Test\Unit\Fake\FakeScopeConfig;

class ConfigTest extends TestCase
{
    /**
     * Each setting is read at the scope asked for; the default scope does not see a store's value.
     *
     * @return void
     * @test
     */
    #[Test]
    public function readsTheNamedScope(): void
    {
        $config = new Config((new FakeScopeConfig())
            ->set(Config::XML_PATH_ACTIVE, '1', ScopeInterface::SCOPE_STORE, 2)
            ->set(Config::XML_PATH_API_URL, 'https://api.zippendo.com', ScopeInterface::SCOPE_WEBSITE, 1)
            ->set(Config::XML_PATH_CHECKOUT_TOKEN, 'zck_cmabc_x', ScopeInterface::SCOPE_WEBSITE, 1));

        $this->assertTrue($config->isActive(ScopeInterface::SCOPE_STORE, 2));
        $this->assertFalse($config->isActive());
        $this->assertSame('https://api.zippendo.com', $config->getApiUrl(ScopeInterface::SCOPE_WEBSITE, 1));
        $this->assertSame('zck_cmabc_x', $config->getCheckoutToken(ScopeInterface::SCOPE_WEBSITE, 1));
    }

    /**
     * Spaces and a line break around a pasted token are dropped, and an unset address reads empty.
     *
     * @return void
     * @test
     */
    #[Test]
    public function trimsAPastedTokenAndAnswersEmptyWhenUnset(): void
    {
        $config = new Config((new FakeScopeConfig())->set(Config::XML_PATH_CHECKOUT_TOKEN, " zck_cmabc_x\n"));

        $this->assertSame('zck_cmabc_x', $config->getCheckoutToken());
        $this->assertSame('', $config->getApiUrl());
    }

    /**
     * The connection key changes with the store's token or API address, and never holds the token.
     *
     * @return void
     * @test
     */
    #[Test]
    public function keysTheConnectionByTheTokenAndAddressWithoutTheToken(): void
    {
        $scopeConfig = (new FakeScopeConfig())
            ->set(Config::XML_PATH_API_URL, 'https://api.zippendo.com', ScopeInterface::SCOPE_STORE, 2)
            ->set(Config::XML_PATH_CHECKOUT_TOKEN, 'zck_cmabc_s3cret', ScopeInterface::SCOPE_STORE, 2);
        $config = new Config($scopeConfig);
        $key = $config->connectionKey(2);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $key);
        $this->assertSame($key, $config->connectionKey(2));
        $scopeConfig->set(Config::XML_PATH_CHECKOUT_TOKEN, 'zck_cmabc_n3w', ScopeInterface::SCOPE_STORE, 2);
        $rotated = $config->connectionKey(2);
        $scopeConfig->set(Config::XML_PATH_API_URL, 'https://staging.zippendo.com', ScopeInterface::SCOPE_STORE, 2);
        $moved = $config->connectionKey(2);
        $this->assertCount(3, array_unique([$key, $rotated, $moved]));
    }

    /**
     * The store's optional-postcode countries as a list, read at the given store; none when the setting is empty.
     *
     * @return void
     * @test
     */
    #[Test]
    public function listsTheStoresOptionalPostcodeCountries(): void
    {
        $config = new Config((new FakeScopeConfig())
            ->set(Config::XML_PATH_OPTIONAL_POSTCODE_COUNTRIES, 'IE, HK,,MO,PA ', ScopeInterface::SCOPE_STORE, 2));

        $this->assertSame(['IE', 'HK', 'MO', 'PA'], $config->getOptionalPostcodeCountries(2));
        $this->assertSame([], $config->getOptionalPostcodeCountries(1));
    }
}
