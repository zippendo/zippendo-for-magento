<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Controller\Adminhtml\Connection;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\HTTP\ClientFactory;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Shipping\Model\Config as ShippingConfig;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Controller\Adminhtml\Connection\Test as TestConnection;
use Zippendo\Shipping\Model\Api\CheckoutKey;
use Zippendo\Shipping\Model\Api\Client;
use Zippendo\Shipping\Model\Api\ResponseParser;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Model\ConnectionCheck;
use Zippendo\Shipping\Test\Unit\Fake\FakeHttpClient;
use Zippendo\Shipping\Test\Unit\Fake\FakeJsonFactory;
use Zippendo\Shipping\Test\Unit\Fake\FakeRequest;
use Zippendo\Shipping\Test\Unit\Fake\FakeScopeConfig;

class TestTest extends TestCase
{
    private const PING = '{"channelId":"cmabc","siteUrl":"https://butik.dk","orgName":"Anna\'s Butik ApS"}';

    /**
     * The ACL resource is the `carriers` section's, so whoever can edit the token can test it.
     *
     * @return void
     * @test
     */
    #[Test]
    public function needsTheSameAclResourceAsTheDeliveryMethodsPage(): void
    {
        $module = dirname((string) (new \ReflectionClass(ShippingConfig::class))->getFileName(), 2);
        $system = simplexml_load_file($module . '/etc/adminhtml/system.xml');

        $this->assertNotFalse($system);
        $resource = $system->xpath('//section[@id="carriers"]/resource');
        $this->assertSame(TestConnection::ADMIN_RESOURCE, (string) ($resource[0] ?? ''));
    }

    /**
     * The action takes POST and not GET, so a link or an image tag cannot trigger the call.
     *
     * @return void
     * @test
     */
    #[Test]
    public function answersOnlyAPost(): void
    {
        $controller = $this->controller(FakeHttpClient::answering(200, self::PING), []);

        $this->assertInstanceOf(HttpPostActionInterface::class, $controller);
        $this->assertNotInstanceOf(HttpGetActionInterface::class, $controller);
    }

    /**
     * A typed token goes out as the bearer, and the answer names the organisation and store URL.
     *
     * @return void
     * @test
     */
    #[Test]
    public function answersTheCheckOfTheTypedToken(): void
    {
        $http = FakeHttpClient::answering(200, self::PING);

        $answer = FakeJsonFactory::render(
            $this->controller($http, ['checkout_token' => 'zck_cmtyped_x', 'website' => '0', 'store' => '0'])->execute()
        );

        $this->assertSame(
            [
                'status' => 200,
                'body' => ['success' => true, 'message' => "Connected to Anna's Butik ApS (https://butik.dk)."],
            ],
            $answer
        );
        $this->assertSame('Bearer zck_cmtyped_x', $http->lastRequest()['headers']['Authorization'] ?? null);
    }

    /**
     * A masked field sends the token saved for store 3, not the default scope's.
     *
     * @return void
     * @test
     */
    #[Test]
    public function checksTheSavedTokenOfTheStoreBeingEditedWhenTheFieldIsMasked(): void
    {
        $http = FakeHttpClient::answering(200, self::PING);

        $this->controller($http, ['checkout_token' => '******', 'website' => '1', 'store' => '3'])->execute();

        $this->assertSame('Bearer zck_cmstore_s3cret', $http->lastRequest()['headers']['Authorization'] ?? null);
    }

    /**
     * A refused token answers 200 with success false and a message that does not repeat it.
     *
     * @return void
     * @test
     */
    #[Test]
    public function answersAFailureWithoutTheToken(): void
    {
        $answer = FakeJsonFactory::render(
            $this->controller(FakeHttpClient::answering(401, '{}'), ['checkout_token' => 'zck_cmtyped_x'])->execute()
        );

        $this->assertSame(200, $answer['status']);
        $this->assertSame(false, $answer['body']['success'] ?? null);
        $this->assertStringNotContainsString('zck_cmtyped_x', (string) ($answer['body']['message'] ?? ''));
    }

    /**
     * The action over this HTTP fake, with tokens saved for the default scope and for store 3.
     *
     * @param FakeHttpClient $http
     * @param array<string,string> $params The POST parameters.
     * @return TestConnection
     */
    private function controller(FakeHttpClient $http, array $params): TestConnection
    {
        $scopeConfig = (new FakeScopeConfig())
            ->set(Config::XML_PATH_API_URL, 'https://api.zippendo.com', ScopeConfigInterface::SCOPE_TYPE_DEFAULT)
            ->set(Config::XML_PATH_CHECKOUT_TOKEN, 'zck_cmdefault_s3cret', ScopeConfigInterface::SCOPE_TYPE_DEFAULT)
            ->set(Config::XML_PATH_API_URL, 'https://api.zippendo.com', ScopeInterface::SCOPE_STORE, 3)
            ->set(Config::XML_PATH_CHECKOUT_TOKEN, 'zck_cmstore_s3cret', ScopeInterface::SCOPE_STORE, 3);
        $factory = $this->createMock(ClientFactory::class);
        $factory->method('create')->willReturn($http);
        $config = new Config($scopeConfig);
        $client = new Client(
            $factory,
            $config,
            new ResponseParser(),
            new CheckoutKey(),
            $this->createMock(LoggerInterface::class)
        );
        /** @var Context $context */
        $context = (new ObjectManager($this))->getObject(Context::class, ['request' => new FakeRequest($params)]);
        return new TestConnection($context, new FakeJsonFactory(), new ConnectionCheck($client, $config));
    }
}
