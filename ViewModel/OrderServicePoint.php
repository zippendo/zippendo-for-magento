<?php

declare(strict_types=1);

namespace Zippendo\Shipping\ViewModel;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Locale\ListsInterface;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Model\ServicePointSelection;

/**
 * The service point an order was placed with, as lines every surface shows alike: the admin order page, the
 * customer's order and print pages, the success page and the order emails. One parser for all of them.
 *
 * The stored value is JSON written at order time; it is read as untrusted. An order with no point, a value that is
 * not JSON and a point without a name all give null, so a template renders nothing for them. Nothing here throws:
 * a broken point or an order that cannot be loaded costs the buyer a missing box, never the page or the email.
 *
 * Layouts name where the order comes from, because the surfaces differ: an email carries `order` or `order_id`
 * (as the core item renderers read them), the account and admin pages the registry's `current_order`, the success
 * page the checkout session's last order.
 */
class OrderServicePoint implements ArgumentInterface
{
    public const SOURCE_REGISTRY = 'registry';
    public const SOURCE_CHECKOUT_SESSION = 'checkout_session';

    /**
     * Takes where each surface's order comes from, and the store's locale for country names.
     *
     * @param OrderRepositoryInterface $orders
     * @param Registry $registry
     * @param CheckoutSession $checkoutSession
     * @param ListsInterface $lists
     * @param ScopeConfigInterface $scopeConfig
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly OrderRepositoryInterface $orders,
        private readonly Registry $registry,
        private readonly CheckoutSession $checkoutSession,
        private readonly ListsInterface $lists,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * The point of the order the block's layout data names; null when there is none or it fails.
     *
     * @param array<string,mixed> $blockData The block's layout data.
     * @return array{name: string, lines: list<string>}|null
     */
    public function forLayout(array $blockData): ?array
    {
        try {
            return $this->forOrder($this->orderFor($blockData));
        } catch (\Throwable $exception) {
            $this->logger->warning('Zippendo service point: the order could not be loaded for display.', [
                'exception' => $exception::class,
            ]);
            return null;
        }
    }

    /**
     * The order's point as its name and address lines; null without a named point.
     *
     * Address lines in display order: street, "postcode city", then the country named in the order's store locale.
     *
     * @param OrderInterface|null $order
     * @return array{name: string, lines: list<string>}|null
     */
    public function forOrder(?OrderInterface $order): ?array
    {
        if (!$order instanceof DataObject) {
            return null;
        }
        $stored = $order->getData(ServicePointSelection::ORDER_POINT_COLUMN);
        $point = is_string($stored) && $stored !== '' ? json_decode($stored, true) : null;
        $name = is_array($point) ? $this->text($point['name'] ?? null) : null;
        if ($name === null) {
            return null;
        }

        $lines = array_filter([
            $this->text($point['address1'] ?? null),
            $this->text($point['address2'] ?? null),
            $this->text(trim(($this->text($point['postalCode'] ?? null) ?? '') . ' '
                . ($this->text($point['city'] ?? null) ?? ''))),
            $this->countryName($this->text($point['countryCode'] ?? null), $order->getStoreId()),
        ], static fn (?string $line): bool => $line !== null);

        return ['name' => $name, 'lines' => array_values($lines)];
    }

    /**
     * The order the layout data names: an email's order or order id, else the registry or the session.
     *
     * @param array<string,mixed> $blockData
     * @return OrderInterface|null
     */
    private function orderFor(array $blockData): ?OrderInterface
    {
        $order = $blockData['order'] ?? null;
        if ($order instanceof OrderInterface) {
            return $order;
        }
        // A custom email template may only pass scalars, so the order arrives as its id.
        $orderId = (int) ($blockData['order_id'] ?? 0);
        if ($orderId > 0) {
            return $this->orders->get($orderId);
        }
        $current = match ($blockData['order_source'] ?? null) {
            self::SOURCE_REGISTRY => $this->registry->registry('current_order'),
            self::SOURCE_CHECKOUT_SESSION => $this->checkoutSession->getLastRealOrder(),
            default => null,
        };
        return $current instanceof OrderInterface ? $current : null;
    }

    /**
     * The country's name in the store's locale; its code when Magento has no name for it.
     *
     * @param string|null $code
     * @param int|string|null $storeId
     * @return string|null
     */
    private function countryName(?string $code, int|string|null $storeId): ?string
    {
        if ($code === null) {
            return null;
        }
        $code = strtoupper($code);
        $locale = $this->scopeConfig->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $storeId);
        try {
            $name = $this->lists->getCountryTranslation($code, is_string($locale) ? $locale : null);
        } catch (\Throwable) {
            $name = null;
        }
        return is_string($name) && $name !== '' ? $name : $code;
    }

    /**
     * A trimmed, non-empty string; null for anything else.
     *
     * @param mixed $value
     * @return string|null
     */
    private function text(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        return $value === '' ? null : $value;
    }
}
