<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Fake;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Data\Form\FormKey\Validator;

/**
 * Accepts exactly one form key, as the session's would.
 */
class FakeFormKeyValidator extends Validator
{
    /**
     * Takes the one form key the session accepts.
     *
     * @param string $sessionFormKey
     */
    public function __construct(
        private readonly string $sessionFormKey = 'k3yOfThisSession'
    ) {
    }

    /**
     * Whether the request's `form_key` is the session's.
     *
     * @param RequestInterface $request
     * @return bool
     */
    public function validate(RequestInterface $request)
    {
        return $request->getParam('form_key') === $this->sessionFormKey;
    }
}
