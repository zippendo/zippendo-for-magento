<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Block\Adminhtml;

use Magento\Backend\Block\Template\Context;
use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Framework\App\ObjectManager as AppObjectManager;
use Magento\Framework\Json\Helper\Data as JsonHelper;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Block\Adminhtml\TestConnectionButton;
use Zippendo\Shipping\Test\Unit\Fake\FakeRequest;

class TestConnectionButtonTest extends TestCase
{
    /**
     * The global ObjectManager before the test, which prepareObjectManager() replaces.
     *
     * @var mixed
     */
    private mixed $globalObjectManager;

    /**
     * Keeps the global ObjectManager, which the test's prepareObjectManager() replaces.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->globalObjectManager = (new \ReflectionProperty(AppObjectManager::class, '_instance'))->getValue();
    }

    /**
     * Puts the global ObjectManager back, so later tests do not inherit the prepared one.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        (new \ReflectionProperty(AppObjectManager::class, '_instance'))->setValue(null, $this->globalObjectManager);
    }

    /**
     * The widget init names the URL of `zippendo/connection/test`, the token input's id, the website and the store.
     *
     * @return void
     * @test
     */
    #[Test]
    public function wiresTheButtonToTheTestEndpointTheTokenFieldAndTheScopeBeingEdited(): void
    {
        $url = $this->createMock(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(
            fn (string $route): string => 'https://butik.dk/admin/' . $route . '/key/abc/'
        );
        $objectManager = new ObjectManager($this);
        // Core's block constructors fetch these helpers from the global ObjectManager when not given them.
        $objectManager->prepareObjectManager([
            [JsonHelper::class, $this->createStub(JsonHelper::class)],
            [DirectoryHelper::class, $this->createStub(DirectoryHelper::class)],
            [SecureHtmlRenderer::class, $this->createStub(SecureHtmlRenderer::class)],
        ]);
        /** @var Context $context */
        $context = $objectManager->getObject(Context::class, [
            'urlBuilder' => $url,
            'request' => new FakeRequest(['website' => '1', 'store' => '3']),
        ]);
        /** @var TestConnectionButton $button */
        $button = $objectManager->getObject(TestConnectionButton::class, ['context' => $context]);

        $this->assertSame(
            ['Zippendo_Shipping/js/test-connection' => [
                'url' => 'https://butik.dk/admin/zippendo/connection/test/key/abc/',
                'tokenFieldId' => $this->checkoutTokenFieldId(),
                'website' => 1,
                'store' => 3,
            ]],
            json_decode($button->getWidgetInit(), true)
        );
    }

    /**
     * The id Magento gives the checkout token's input: section, group and field id of `etc/adminhtml/system.xml`.
     *
     * @return string
     */
    private function checkoutTokenFieldId(): string
    {
        $system = simplexml_load_file(dirname(__DIR__, 4) . '/etc/adminhtml/system.xml');
        $field = $system === false ? null : ($system->xpath('//section/group/field[@id="checkout_token"]')[0] ?? null);
        $group = $field?->xpath('..')[0] ?? null;
        $section = $group?->xpath('..')[0] ?? null;
        if ($field === null || $group === null || $section === null) {
            $this->fail('etc/adminhtml/system.xml has no checkout_token field in a group and section.');
        }
        return $section['id'] . '_' . $group['id'] . '_' . $field['id'];
    }
}
