// Only the request Luma's "Next" sends says the buyer had the picker, and only then does the store refuse it without a
// point. Every other caller of the same save on this page (PayPal Fastlane, which picks the first rate and saves it
// itself; wallet buttons) passes through here too, unmarked, so Zippendo picks the nearest point.
define(["mage/utils/wrapper", "Magento_Checkout/js/model/quote", "Zippendo_Shipping/js/model/service-point-state"], (
  wrapper,
  quote,
  state
) =>
  (extender) =>
    wrapper.wrap(extender, (original, payload) => {
      const extended = original(payload)
      // Core posts the payload it passed in and ignores what the extender returns, so the marker goes on that one.
      if (state.fromNext && state.pickerFor(quote.shippingMethod())) {
        const information = payload.addressInformation
        information.extension_attributes = information.extension_attributes || {}
        information.extension_attributes.zippendo_picker = true
      }
      return extended
    }))
