// "Next" on the shipping step waits for a service point while the picker offers one for the selected method, and only
// the request it sends carries the picker's marker (payload-extender.js).
define(["Magento_Checkout/js/model/quote", "Zippendo_Shipping/js/model/service-point-state"], (quote, state) =>
  (Shipping) =>
    Shipping.extend({
      initialize() {
        this._super()
        state.chosen.subscribe(() => this.errorValidationMessage(false))
        return this
      },

      validateShippingInformation() {
        if (!this._super()) return false
        if (state.config && state.needsPoint(quote.shippingMethod(), quote.shippingAddress())) {
          this.errorValidationMessage(state.noPoints() ? state.config.noPoint : state.config.requirePoint)
          return false
        }
        return true
      },

      // Core sends the save synchronously from here (set-shipping-information → the default save processor, which
      // runs the payload extender before posting), so the flag is down again before any other caller can save.
      setShippingInformation() {
        state.fromNext = true
        try {
          return this._super()
        } finally {
          state.fromNext = false
        }
      }
    }))
