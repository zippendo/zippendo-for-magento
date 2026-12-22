<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Fake;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ScopeInterface as AppScope;
use Magento\Store\Model\ScopeInterface;

/**
 * Answers only the exact (path, scope type, scope code) a value was set for, so a test fails when code reads the
 * wrong scope instead of silently inheriting.
 */
class FakeScopeConfig implements ScopeConfigInterface
{
    /** @var array<string, mixed> */
    private array $values = [];

    /**
     * Sets a value for this exact path, scope type and scope code.
     *
     * @param string $path
     * @param mixed $value
     * @param string $scopeType
     * @param int|string|null $scopeCode
     * @return self
     */
    public function set(
        string $path,
        mixed $value,
        string $scopeType = ScopeInterface::SCOPE_STORE,
        int|string|null $scopeCode = null
    ): self {
        $this->values[$this->key($path, $scopeType, $scopeCode)] = $value;
        return $this;
    }

    /**
     * The value set for this exact path and scope; null for any other.
     *
     * @param string $path
     * @param string $scopeType
     * @param int|string|null $scopeCode
     * @return mixed
     */
    public function getValue($path, $scopeType = ScopeConfigInterface::SCOPE_TYPE_DEFAULT, $scopeCode = null)
    {
        return $this->values[$this->key($path, $scopeType, $scopeCode)] ?? null;
    }

    /**
     * Whether the value set for this exact path and scope is truthy.
     *
     * @param string $path
     * @param string $scopeType
     * @param int|string|null $scopeCode
     * @return bool
     */
    public function isSetFlag($path, $scopeType = ScopeConfigInterface::SCOPE_TYPE_DEFAULT, $scopeCode = null)
    {
        return (bool) $this->getValue($path, $scopeType, $scopeCode);
    }

    /**
     * The key a value is kept under; a scope object is refused, since the module passes ids and codes.
     *
     * @param string $path
     * @param string $scopeType
     * @param int|string|AppScope|null $scopeCode
     * @return string
     * @throws \LogicException
     */
    private function key(string $path, string $scopeType, int|string|AppScope|null $scopeCode): string
    {
        if ($scopeCode instanceof AppScope) {
            throw new \LogicException('FakeScopeConfig answers scope ids and codes, not scope objects.');
        }
        return $scopeType . '|' . ($scopeCode ?? '') . '|' . $path;
    }
}
