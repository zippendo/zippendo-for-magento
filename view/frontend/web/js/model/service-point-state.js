// What the checkout's Zippendo parts share: the picker component, its host and the two checkout mixins. Page-level, so
// a picker mounted again (Luma redraws the methods form when its rates reload) starts from the last save.
define(["ko"], (ko) => {
  const config = (window.checkoutConfig || {}).zippendoServicePoint || null

  const key = (value) =>
    String(value === null || value === undefined ? "" : value)
      .replace(/\s+/g, "")
      .toUpperCase()

  const destinationOf = (address) => {
    const fields = address || {}
    return {
      countryCode: fields.countryId ? String(fields.countryId) : "",
      postalCode: fields.postcode ? String(fields.postcode) : ""
    }
  }

  // As the store compares them (ServicePointSelection::current): spaces and case aside.
  const sameDestination = (a, b) => key(a.countryCode) === key(b.countryCode) && key(a.postalCode) === key(b.postalCode)

  // Magento's REST error body (`{ message, code, parameters }`), read as core's error processor reads it.
  const refusalCode = (response) => {
    try {
      const body = JSON.parse(response && response.responseText)
      return body && typeof body.code === "number" ? body.code : null
    } catch (_error) {
      return null
    }
  }

  const isPointMethod = (method) =>
    Boolean(method) &&
    method.carrier_code === "zippendo" &&
    typeof method.method_code === "string" &&
    method.method_code.indexOf("p__") === 0

  const state = {
    config,
    /** The method code the mounted picker shows under, else null. */
    rate: ko.observable(null),
    /** The mounted picker's latest search failed or found the service switched off: it offers no point. */
    searchFailed: ko.observable(false),
    /** The mounted picker's latest search found no point near the address: the buyer must choose another method. */
    noPoints: ko.observable(false),
    /** `{ selection, countryCode, postalCode }`: the stored choice and the address it was made for. */
    chosen: ko.observable(config ? config.stored : null),
    /** Counts the store's refusals of the chosen point as no longer listed; the mounted picker drops it on each. */
    refusals: ko.observable(0),
    owner: null,
    /** True only while Luma's "Next" sends the shipping step: the marker goes on that request alone. */
    fromNext: false,
    destinationOf,
    sameDestination,
    isPointMethod,

    /**
     * The buyer can choose a point for this method on this page. A picker that cannot search holds no one back: the
     * request then carries no marker, and Zippendo picks the point nearest the address.
     */
    pickerFor(method) {
      return isPointMethod(method) && state.rate() === method.method_code && !state.searchFailed()
    },

    hasChoiceFor(method, address) {
      const chosen = state.chosen()
      if (!chosen || !chosen.selection) return false
      return chosen.selection.rateId === method.method_code && sameDestination(chosen, destinationOf(address))
    },

    needsPoint(method, address) {
      return state.pickerFor(method) && !state.hasChoiceFor(method, address)
    },

    /**
     * A failed save of the shipping step. When the store refused it because a fresh search no longer lists the chosen
     * point, the choice goes, so the buyer is asked for another point instead of seeing the refused one as chosen.
     */
    saveFailed(response) {
      if (!config || refusalCode(response) !== config.unavailableCode) return
      state.chosen(null)
      state.refusals(state.refusals() + 1)
    }
  }

  return state
})
