<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\HTTP\ClientFactory;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Model\Api\CheckoutKey;
use Zippendo\Shipping\Model\Api\Client;
use Zippendo\Shipping\Model\Api\ResponseParser;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Model\ConnectionCheck;
use Zippendo\Shipping\Test\Unit\Fake\FakeHttpClient;
use Zippendo\Shipping\Test\Unit\Fake\FakeScopeConfig;

class ConnectionCheckTest extends TestCase
{
    private const SAVED_TOKEN = 'zck_cmsaved_s3cret';

    private const PING = '{"channelId":"cmabc","siteUrl":"https://butik.dk","orgName":"Anna\'s Butik ApS"}';

    /**
     * The saved settings: the production API address and a token at the default scope.
     *
     * @var FakeScopeConfig
     */
    private FakeScopeConfig $scopeConfig;

    /**
     * Saves the production API address and a token at the default scope.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->scopeConfig = (new FakeScopeConfig())
            ->set(Config::XML_PATH_API_URL, 'https://api.zippendo.com', ScopeConfigInterface::SCOPE_TYPE_DEFAULT)
            ->set(Config::XML_PATH_CHECKOUT_TOKEN, self::SAVED_TOKEN, ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
    }

    /**
     * A good token answers success with the organisation and the channel's store URL.
     *
     * @return void
     * @test
     */
    #[Test]
    public function answersOrgNameAndSiteUrl(): void
    {
        $result = $this->check(FakeHttpClient::answering(200, self::PING))->run('', 0, 0);

        $this->assertSame(
            ['success' => true, 'message' => "Connected to Anna's Butik ApS (https://butik.dk)."],
            $result
        );
    }

    /**
     * A channel without a store URL is named by its organisation alone.
     *
     * @return void
     * @test
     */
    #[Test]
    public function answersOrgNameWhenTheChannelHasNoSiteUrl(): void
    {
        $http = FakeHttpClient::answering(200, '{"channelId":"cmabc","orgName":"Anna"}');

        $this->assertSame(['success' => true, 'message' => 'Connected to Anna.'], $this->check($http)->run('', 0, 0));
    }

    /**
     * A token typed in the field is checked, trimmed, instead of the saved one.
     *
     * @return void
     * @test
     */
    #[Test]
    public function usesTheTypedTokenOverTheSavedOne(): void
    {
        $http = FakeHttpClient::answering(200, self::PING);

        $this->check($http)->run(' zck_cmtyped_x ', 0, 0);

        $this->assertSame('Bearer zck_cmtyped_x', $http->lastRequest()['headers']['Authorization']);
    }

    /**
     * The masked placeholder checks the saved token, as the admin has not changed it.
     *
     * @return void
     * @test
     */
    #[Test]
    public function usesTheSavedTokenWhenTheFieldShowsTheObscuredValue(): void
    {
        $http = FakeHttpClient::answering(200, self::PING);

        $this->check($http)->run('******', 0, 0);

        $this->assertSame('Bearer ' . self::SAVED_TOKEN, $http->lastRequest()['headers']['Authorization']);
    }

    /**
     * The address and token come from the scope the admin has open: default, website or store view.
     *
     * @param int $websiteId
     * @param int $storeId
     * @param string $scopeType The scope the settings are saved at.
     * @param int|null $scopeCode The website or store id; null for the default scope.
     * @return void
     * @test
     * @dataProvider editedScopes
     */
    #[Test]
    #[DataProvider('editedScopes')]
    public function readsTheScopeTheAdminIsEditing(
        int $websiteId,
        int $storeId,
        string $scopeType,
        ?int $scopeCode
    ): void {
        $this->scopeConfig
            ->set(Config::XML_PATH_API_URL, 'https://scoped.zippendo.test', $scopeType, $scopeCode)
            ->set(Config::XML_PATH_CHECKOUT_TOKEN, 'zck_cmscoped_x', $scopeType, $scopeCode);
        $http = FakeHttpClient::answering(200, self::PING);

        $this->check($http)->run('', $websiteId, $storeId);

        $request = $http->lastRequest();
        $this->assertSame('https://scoped.zippendo.test/checkout/ping', $request['url']);
        $this->assertSame('Bearer zck_cmscoped_x', $request['headers']['Authorization']);
    }

    /**
     * Each scope the configuration page can edit, as website and store ids and the scope they read.
     *
     * @return array<string, array{int, int, string, ?int}>
     */
    public static function editedScopes(): array
    {
        return [
            'default' => [0, 0, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null],
            'website' => [2, 0, ScopeInterface::SCOPE_WEBSITE, 2],
            'store view' => [0, 5, ScopeInterface::SCOPE_STORE, 5],
        ];
    }

    /**
     * A refused token answers the buyer-facing reason and never repeats the token.
     *
     * @return void
     * @test
     */
    #[Test]
    public function answersTheFailureWithoutEchoingTheToken(): void
    {
        $http = FakeHttpClient::answering(401, '{"code":"CHECKOUT_TOKEN_INVALID","error":"x","message":"y"}');

        $result = $this->check($http)->run('zck_cmtyped_typedsecret', 0, 0);

        $this->assertFalse($result['success']);
        $this->assertSame(
            'Connection failed: The checkout token is no longer valid. Create a new one on the Magento order '
            . 'channel in Zippendo and paste it here.',
            $result['message']
        );
        $this->assertStringNotContainsString('typedsecret', $result['message']);
    }

    /**
     * The check over this HTTP fake and the saved settings.
     *
     * @param FakeHttpClient $http
     * @return ConnectionCheck
     */
    private function check(FakeHttpClient $http): ConnectionCheck
    {
        $factory = $this->createMock(ClientFactory::class);
        $factory->method('create')->willReturn($http);
        $config = new Config($this->scopeConfig);
        $client = new Client(
            $factory,
            $config,
            new ResponseParser(),
            new CheckoutKey(),
            $this->createMock(LoggerInterface::class)
        );
        return new ConnectionCheck($client, $config);
    }
}
