<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Plugin\Checkout;

use Magento\Checkout\Api\Data\ShippingInformationInterface;
use Magento\Checkout\Api\ShippingInformationManagementInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\AddressInterface;
use Magento\Quote\Model\Quote;
use Zippendo\Shipping\Model\Carrier\Zippendo;
use Zippendo\Shipping\Model\Rates\MethodCode;
use Zippendo\Shipping\Model\ServicePoint\UnavailableException;
use Zippendo\Shipping\Model\ServicePointSelection;

/**
 * Refuses to leave the shipping step on a Zippendo service-point method without a point chosen for that method and the
 * address being saved, but only for a buyer who had the picker: the request carries the `zippendo_picker` extension
 * attribute as true, which the Luma checkout's picker sets. Every other caller of this method goes through without a
 * point (GraphQL's setShippingMethodsOnCart, the Braintree wallet buttons, headless REST, other checkouts), and the
 * order observer gives the order the bare rate, so Zippendo picks the point nearest the address. The marker, not the
 * area, decides: Luma and the wallets post the same REST call. A point a search near the address no longer lists is
 * refused too; when Zippendo cannot be asked, the chosen point stands.
 */
class ShippingInformationManagementPlugin
{
    /**
     * Takes the cart repository, the stored choice and the method code reader.
     *
     * @param CartRepositoryInterface $quoteRepository
     * @param ServicePointSelection $selection
     * @param MethodCode $methodCode
     */
    public function __construct(
        private readonly CartRepositoryInterface $quoteRepository,
        private readonly ServicePointSelection $selection,
        private readonly MethodCode $methodCode
    ) {
    }

    /**
     * Refuses Next on a service-point method without a point for it and the address, or a closed one.
     *
     * @param ShippingInformationManagementInterface $subject
     * @param int|string $cartId
     * @param ShippingInformationInterface $addressInformation
     * @return null
     * @throws LocalizedException
     */
    public function beforeSaveAddressInformation(
        ShippingInformationManagementInterface $subject,
        $cartId,
        ShippingInformationInterface $addressInformation
    ) {
        if ($addressInformation->getExtensionAttributes()?->getZippendoPicker() !== true) {
            return null;
        }
        $methodCode = (string) $addressInformation->getShippingMethodCode();
        $decoded = $this->methodCode->decode($methodCode);
        if ($addressInformation->getShippingCarrierCode() !== Zippendo::CODE
            || $decoded === null
            || !$decoded['servicePoint']
        ) {
            return null;
        }
        // The interface promises an address, but a REST body without one leaves it null; core then refuses the
        // request itself ("The shipping address is missing"), which names the actual problem.
        /** @var AddressInterface|null $address */
        $address = $addressInformation->getShippingAddress();
        if ($address === null) {
            return null;
        }
        try {
            $quote = $this->quoteRepository->getActive((int) $cartId);
        } catch (\Throwable) {
            // The cart is checkout's to report; it loads it next and fails with its own message.
            return null;
        }
        $selection = $quote instanceof Quote
            ? $this->selection->current($quote, $address->getCountryId(), $address->getPostcode(), $methodCode)
            : null;
        if (!$quote instanceof Quote || $selection === null) {
            throw new LocalizedException(__('Choose a service point for this delivery.'));
        }
        try {
            $this->selection->confirm($quote, $selection);
        } catch (UnavailableException) {
            // The point was listed when the buyer chose it; a Zippendo outage must not stop the checkout.
            return null;
        }
        return null;
    }
}
