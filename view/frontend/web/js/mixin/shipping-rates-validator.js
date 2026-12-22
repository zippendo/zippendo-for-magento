// Registers Zippendo with Luma's rate re-estimation as the core validator loads. The shipping step and the cart's
// estimate read the carriers' rules once, when they bind the address fields, so a carrier registered later (a layout
// component under step-config, Magento_OfflineShipping's way, can load after that read) never has the country watched,
// and with no other carrier active a buyer's first postcode asks for no rates.
define([
  "Magento_Checkout/js/model/shipping-rates-validation-rules",
  "Zippendo_Shipping/js/model/shipping-rates-validator",
  "Zippendo_Shipping/js/model/shipping-rates-validation-rules"
], (ratesValidationRules, zippendoValidator, zippendoRules) => (ratesValidator) => {
  // Both registrations read the page's active carriers.
  if (window.checkoutConfig && Array.isArray(window.checkoutConfig.activeCarriers)) {
    ratesValidator.registerValidator("zippendo", zippendoValidator)
    ratesValidationRules.registerRules("zippendo", zippendoRules)
  }
  return ratesValidator
})
