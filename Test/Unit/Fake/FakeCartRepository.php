<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Fake;

use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;

/**
 * Holds active carts by id; any other id is missing, as the real repository answers.
 */
class FakeCartRepository implements CartRepositoryInterface
{
    /** @var array<int, CartInterface> */
    private array $carts = [];

    /**
     * Makes the cart the active one under this id.
     *
     * @param int $cartId
     * @param CartInterface $cart
     * @return self
     */
    public function add(int $cartId, CartInterface $cart): self
    {
        $this->carts[$cartId] = $cart;
        return $this;
    }

    /**
     * The active cart under this id, as getActive() answers it.
     *
     * @param int|string $cartId
     * @return CartInterface
     * @throws NoSuchEntityException
     */
    public function get($cartId)
    {
        return $this->getActive($cartId);
    }

    /**
     * Not used by the module.
     *
     * @param SearchCriteriaInterface $searchCriteria
     * @return never
     * @throws \LogicException
     */
    public function getList(SearchCriteriaInterface $searchCriteria)
    {
        throw new \LogicException('Not used.');
    }

    /**
     * Not used by the module.
     *
     * @param int $customerId
     * @param array<int> $sharedStoreIds
     * @return never
     * @throws \LogicException
     */
    public function getForCustomer($customerId, array $sharedStoreIds = [])
    {
        throw new \LogicException('Not used.');
    }

    /**
     * The cart added under this id; any other id is missing, as the real repository answers.
     *
     * @param int|string $cartId
     * @param array<int> $sharedStoreIds
     * @return CartInterface
     * @throws NoSuchEntityException
     */
    public function getActive($cartId, array $sharedStoreIds = [])
    {
        return $this->carts[(int) $cartId] ?? throw NoSuchEntityException::singleField('cartId', $cartId);
    }

    /**
     * Not used by the module.
     *
     * @param int $customerId
     * @param array<int> $sharedStoreIds
     * @return never
     * @throws \LogicException
     */
    public function getActiveForCustomer($customerId, array $sharedStoreIds = [])
    {
        throw new \LogicException('Not used.');
    }

    /**
     * The plugin only reads carts, so a save fails the test.
     *
     * @param CartInterface $quote
     * @return never
     * @throws \LogicException
     */
    public function save(CartInterface $quote)
    {
        throw new \LogicException('The plugin must not save the cart.');
    }

    /**
     * Not used by the module.
     *
     * @param CartInterface $quote
     * @return never
     * @throws \LogicException
     */
    public function delete(CartInterface $quote)
    {
        throw new \LogicException('Not used.');
    }
}
