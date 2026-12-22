// The service-point picker under a selected Zippendo service-point method on Luma's shipping step. The picker bundle
// loads on the first such method, so a checkout without one never fetches it; the picker loads its map script only
// once a search answer carries the merchant's Google Maps key.
define([
  "require",
  "uiComponent",
  "ko",
  "Magento_Checkout/js/model/quote",
  "Zippendo_Shipping/js/model/service-point-state",
  "Zippendo_Shipping/js/model/service-point-host"
], (require, Component, ko, quote, state, createHost) => {
  let mounts = 0

  return Component.extend({
    defaults: {
      template: "Zippendo_Shipping/service-point"
    },

    /** Runs each time Luma draws the methods form, on the element the picker lives in. */
    mount(element) {
      const config = state.config
      if (!config) return
      const token = ++mounts
      let picker = null
      let loading = false
      let disposed = false
      let current = null

      const owns = () => state.owner === token
      const host = createHost({
        rate: () => current,
        destination: () => state.destinationOf(quote.shippingAddress()),
        searched: (outcome) => {
          if (!owns()) return
          state.searchFailed(outcome === "failed")
          state.noPoints(outcome === "none")
        }
      })
      let subscriptions = []

      // Removing the picker removes whatever in it had focus, which would leave a keyboard or screen reader user at
      // the top of the page: the shipping methods step takes focus instead.
      const keepFocus = (focused) => {
        if (!focused || focused === document.body) return
        if (focused.isConnected && !element.contains(focused)) return
        const step = document.getElementById("checkout-step-shipping_method")
        if (!step) return
        if (!step.hasAttribute("tabindex")) step.setAttribute("tabindex", "-1")
        step.focus()
      }

      // Without a picker nothing is marked or required, so the buyer checks out as before.
      const off = () => {
        if (disposed) return
        disposed = true
        for (const subscription of subscriptions) subscription.dispose()
        if (owns()) {
          state.owner = null
          state.rate(null)
          state.searchFailed(false)
          state.noPoints(false)
        }
        const mounted = picker
        const focused = document.activeElement
        picker = null
        try {
          if (mounted) mounted.destroy()
          keepFocus(focused)
        } catch (_error) {
          // Already off; Luma's own teardown goes on.
        }
      }

      // Luma calls these inside its own observable notifications, where a throw would stop the subscribers after ours
      // (its rate reload among them).
      const guarded =
        (update) =>
        (...args) => {
          try {
            update(...args)
          } catch (_error) {
            off()
          }
        }

      const show = guarded(() => {
        const method = quote.shippingMethod()
        current = state.isPointMethod(method) ? { rateId: method.method_code, label: method.method_title || "" } : null
        if (!picker) {
          if (current && !loading) load()
          return
        }
        state.owner = token
        picker.setRate(current)
        state.rate(current ? current.rateId : null)
      })

      const load = () => {
        loading = true
        require(["Zippendo_Shipping/js/service-point-picker"], guarded((bundle) => {
          if (disposed) return
          picker = bundle.mountInlinePicker(element, {
            host,
            translate: (key) => config.strings[key],
            locale: config.locale,
            mapScriptUrl: require.toUrl("Zippendo_Shipping/js/service-point-picker-map.js"),
            accentButtonSelector: "#shipping-method-buttons-container .action.primary"
          })
          picker.setDestination(state.destinationOf(quote.shippingAddress()))
          show()
        }), () => {
          loading = false
        })
      }

      subscriptions = [
        quote.shippingMethod.subscribe(show),
        state.refusals.subscribe(
          guarded(() => {
            if (picker && owns()) picker.selectionUnavailable()
          })
        ),
        quote.shippingAddress.subscribe(
          guarded((address) => {
            if (picker) picker.setDestination(state.destinationOf(address))
          })
        )
      ]

      ko.utils.domNodeDisposal.addDisposeCallback(element, off)

      show()
    }
  })
})
