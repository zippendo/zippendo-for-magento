<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Block\Adminhtml;

use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * Renders the "Test connection" button on Stores → Configuration → Sales → Delivery Methods → Zippendo, wired
 * to `view/adminhtml/web/js/test-connection.js` with the scope the admin is editing.
 */
class TestConnectionButton extends Field
{
    private const CHECKOUT_TOKEN_FIELD_ID = 'carriers_zippendo_checkout_token';

    /**
     * @var string
     */
    protected $_template = 'Zippendo_Shipping::system/config/test-connection.phtml';

    /**
     * A button has no value to inherit, so the scope label and "Use default" checkbox are dropped.
     *
     * @param AbstractElement $element
     * @return string
     */
    public function render(AbstractElement $element): string
    {
        $element->unsScope()->unsCanUseWebsiteValue()->unsCanUseDefaultValue();
        return parent::render($element);
    }

    /**
     * The `data-mage-init` value: the endpoint, the token field to read, and the scope being edited.
     *
     * @return string
     * @throws \JsonException
     */
    public function getWidgetInit(): string
    {
        return json_encode([
            'Zippendo_Shipping/js/test-connection' => [
                'url' => $this->getUrl('zippendo/connection/test'),
                'tokenFieldId' => self::CHECKOUT_TOKEN_FIELD_ID,
                'website' => (int) $this->getRequest()->getParam('website', 0),
                'store' => (int) $this->getRequest()->getParam('store', 0),
            ],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Renders the button template where the field would show an input.
     *
     * @param AbstractElement $element
     * @return string
     */
    protected function _getElementHtml(AbstractElement $element): string
    {
        return $this->_toHtml();
    }
}
