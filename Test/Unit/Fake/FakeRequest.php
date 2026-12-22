<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Fake;

use Magento\Framework\App\RequestInterface;

/**
 * A request carrying the given parameters, as a form-encoded POST body reads through `getParam()`.
 */
class FakeRequest implements RequestInterface
{
    /**
     * Takes the parameters a form-encoded POST would carry.
     *
     * @param array<string,mixed> $params
     */
    public function __construct(
        private array $params = []
    ) {
    }

    /**
     * The module's route front name.
     *
     * @return string
     */
    public function getModuleName()
    {
        return 'zippendo';
    }

    /**
     * Ignored: the request always belongs to the module.
     *
     * @param string $name
     * @return $this
     */
    public function setModuleName($name)
    {
        return $this;
    }

    /**
     * No action name: the controllers never read it.
     *
     * @return string
     */
    public function getActionName()
    {
        return '';
    }

    /**
     * Ignored: the controllers never read the action name.
     *
     * @param string $name
     * @return $this
     */
    public function setActionName($name)
    {
        return $this;
    }

    /**
     * The parameter as given, or the default when it is missing.
     *
     * @param string $key
     * @param mixed $defaultValue
     * @return mixed
     */
    public function getParam($key, $defaultValue = null)
    {
        return $this->params[$key] ?? $defaultValue;
    }

    /**
     * Replaces every parameter.
     *
     * @param array<string,mixed> $params
     * @return $this
     */
    public function setParams(array $params)
    {
        $this->params = $params;
        return $this;
    }

    /**
     * Every parameter as given.
     *
     * @return array<string, mixed>
     */
    public function getParams()
    {
        return $this->params;
    }

    /**
     * No cookies: always the default.
     *
     * @param string $name
     * @param mixed $default
     * @return mixed
     */
    public function getCookie($name, $default)
    {
        return $default;
    }

    /**
     * Always https, as a storefront request is.
     *
     * @return bool
     */
    public function isSecure()
    {
        return true;
    }
}
