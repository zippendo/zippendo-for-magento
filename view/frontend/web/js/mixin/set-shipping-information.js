// The store refuses "Next" when a fresh search no longer lists the chosen service point
// (Plugin/Checkout/ShippingInformationManagementPlugin). Luma shows the refusal itself; this hands it to the picker,
// which drops the point. Wrapping core's action reaches every save processor a store has registered.
define(["mage/utils/wrapper", "Zippendo_Shipping/js/model/service-point-state"], (wrapper, state) => (action) =>
  wrapper.wrap(action, (original) => {
    const saved = original()
    if (saved && typeof saved.fail === "function") saved.fail((response) => state.saveFailed(response))
    return saved
  }))
