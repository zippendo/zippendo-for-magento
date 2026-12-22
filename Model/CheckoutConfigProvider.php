<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Phrase;
use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Model\ServicePoint\CheckoutQuote;
use Zippendo\Shipping\Model\ServicePoint\PickerFormat;
use Zippendo\Shipping\Model\ServicePoint\PointNotListedException;

/**
 * `window.checkoutConfig.zippendoServicePoint` for the service-point picker on Luma's shipping step: its texts in the
 * store view's language (with the two "Next" shows: choose a point, or another method when none is near), that
 * language as a tag for the picker's number and date formats, the code of the store's refusal of a point that is no
 * longer listed (`PointNotListedException::CODE`), and the cart's stored choice with the address it was made for, so
 * a reload shows it without asking the store again. Reading the choice never stops the checkout page: on any failure
 * the picker starts with none.
 *
 * The texts are the picker's inline keys (its `INLINE_STRING_KEYS`), each a literal `__()` so `i18n:collect-phrases`
 * finds it; `Test/Unit/_files/picker-strings.json` pins them from both sides. Magento keys one dictionary by English,
 * shared by every module, so the plural forms that read alike in English share one translation, and a word core shows
 * too (Close, Change, Closed, Cancel) is asked for under a phrase of the module's own: a translation of the bare word
 * would become every module's on a store view without a language pack.
 */
class CheckoutConfigProvider implements ConfigProviderInterface
{
    /**
     * Takes the store view's locale, the session cart, the stored choice and the picker's answer format.
     *
     * @param ResolverInterface $locale
     * @param CheckoutQuote $checkoutQuote
     * @param ServicePointSelection $selection
     * @param PickerFormat $format
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResolverInterface $locale,
        private readonly CheckoutQuote $checkoutQuote,
        private readonly ServicePointSelection $selection,
        private readonly PickerFormat $format,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * The picker's `window.checkoutConfig.zippendoServicePoint`: texts, locale, refusal code and stored choice.
     *
     * @return array{zippendoServicePoint: array{locale: string, strings: array<string, string>, requirePoint: string,
     *     noPoint: string, unavailableCode: int, stored: array{selection: array{rateId: string,
     *     point: array<string, mixed>},
     *     countryCode: string, postalCode: string}|null}}
     */
    public function getConfig(): array
    {
        return [
            'zippendoServicePoint' => [
                'locale' => str_replace('_', '-', (string) $this->locale->getLocale()),
                'strings' => $this->strings(),
                'requirePoint' => (string) __('Choose a service point for this delivery.'),
                'noPoint' => (string) __(
                    'There is no service point near this address. Choose another shipping method.'
                ),
                'unavailableCode' => PointNotListedException::CODE,
                'stored' => $this->stored(),
            ],
        ];
    }

    /**
     * The picker's inline texts by key, translated into the store view's language.
     *
     * @return array<string, string>
     */
    private function strings(): array
    {
        $several = (string) __('{count} service points found.');
        return [
            'choose_point' => (string) __('Choose a service point'),
            'title' => (string) __('Pickup at a service point'),
            'close' => $this->own(__('Close (service point picker)'), 'Close'),
            'selected' => (string) __('Service point:'),
            'change' => $this->own(__('Change (service point picker)'), 'Change'),
            'search' => (string) __('Find service points'),
            'searching' => (string) __('Searching…'),
            'address_postcode_required' => (string) __(
                'Enter your postcode in the shipping address to see service points.'
            ),
            'search_error' => (string) __('Service points could not be loaded. Try again.'),
            'results_one' => (string) __('{count} service point found.'),
            'results_few' => $several,
            'results_many' => $several,
            'results_other' => $several,
            'no_results' => (string) __('No service points found near {postcode}.'),
            'opening_hours' => (string) __('Opening hours'),
            'closed' => $this->own(__('Closed (service point opening hours)'), 'Closed'),
            'choose' => (string) __('Use this service point'),
            'saving' => (string) __('Saving…'),
            'save_error' => (string) __('Your service point could not be saved. Try again.'),
            'unavailable' => (string) __('This service point is no longer available. Choose another one.'),
            'choose_again' => (string) __('Your shipping method or address changed. Choose a service point again.'),
            'saved' => (string) __('Service point saved.'),
            'cancel' => $this->own(__('Cancel (service point picker)'), 'Cancel'),
        ];
    }

    /**
     * A text asked for under the module's own phrase: its translation, or the picker's English where none applies
     * (the English store views keep the phrase as written).
     *
     * @param Phrase $phrase
     * @param string $english
     * @return string
     */
    private function own(Phrase $phrase, string $english): string
    {
        $text = (string) $phrase;
        return $text === $phrase->getText() ? $english : $text;
    }

    /**
     * The cart's stored choice as the picker reads it; null when there is none or it cannot be read.
     *
     * @return array{selection: array{rateId: string, point: array<string, mixed>}, countryCode: string,
     *     postalCode: string}|null
     */
    private function stored(): ?array
    {
        try {
            $quote = $this->checkoutQuote->withItems();
            $selection = $quote === null ? null : $this->selection->stored($quote);
        } catch (\Throwable $error) {
            $this->logger->warning('The stored Zippendo service point was not read for the checkout.', [
                'error' => $error::class . ': ' . $error->getMessage(),
            ]);
            return null;
        }
        if ($selection === null) {
            return null;
        }
        return [
            'selection' => $this->format->selection($selection),
            'countryCode' => $selection['countryCode'],
            'postalCode' => $selection['postalCode'],
        ];
    }
}
