// Luma's payment step names the shipping method in its sidebar ("Zippendo - PostNord Pakkeshop") but not the point the
// parcel goes to; this adds the chosen point's name the way core joins its own parts, so the buyer sees the point before
// placing the order. A choice made for another method or address is not this order's, so it stays out.
define(["Magento_Checkout/js/model/quote", "Zippendo_Shipping/js/model/service-point-state"], (quote, state) =>
  (view) =>
    view.extend({
      getShippingMethodTitle() {
        const title = this._super()
        const method = quote.shippingMethod()
        if (!state.isPointMethod(method) || !state.hasChoiceFor(method, quote.shippingAddress())) return title
        const point = state.chosen().selection.point
        return point && point.name ? `${title} - ${point.name}` : title
      }
    }))
