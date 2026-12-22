// Asks Luma for rates once the address has every field Zippendo's rates depend on. The postcode is not needed in a
// country whose postcode the store makes optional (`zippendoRates.postcodeOptional`): the carrier quotes those without.
define(["mageUtils", "Zippendo_Shipping/js/model/shipping-rates-validation-rules"], (utils, rules) => {
  const postcodeOptional = (countryId) => {
    const config = window.checkoutConfig && window.checkoutConfig.zippendoRates
    return Boolean(config) && Array.isArray(config.postcodeOptional) && config.postcodeOptional.includes(countryId)
  }
  return {
    validate(address) {
      return Object.entries(rules.getRules()).every(
        ([field, rule]) =>
          !rule.required ||
          !utils.isEmpty(address[field]) ||
          (field === "postcode" && postcodeOptional(address.country_id))
      )
    }
  }
})
