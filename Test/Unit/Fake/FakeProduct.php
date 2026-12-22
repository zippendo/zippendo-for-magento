<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Fake;

use Magento\Framework\DataObject;

/**
 * Stands in for a catalog product on a quote item: the real one asks its product type whether it is virtual.
 */
class FakeProduct extends DataObject
{
    /**
     * A product that ships.
     *
     * @return self
     */
    public static function physical(): self
    {
        return new self(['is_virtual' => false]);
    }

    /**
     * A product that never ships, such as a gift card or a service.
     *
     * @return self
     */
    public static function virtual(): self
    {
        return new self(['is_virtual' => true]);
    }

    /**
     * Whether the product was made with virtual().
     *
     * @return bool
     */
    public function isVirtual(): bool
    {
        return (bool) $this->getData('is_virtual');
    }
}
