// biome-ignore lint/correctness/noUnusedVariables: Magento wraps this file and passes `config` to require.config.
const config = {
  shim: {
    "Zippendo_Shipping/js/service-point-picker": {
      exports: "ZippendoServicePointPicker"
    }
  },
  config: {
    mixins: {
      "Magento_Checkout/js/view/shipping": {
        "Zippendo_Shipping/js/mixin/shipping-validation": true
      },
      "Magento_Checkout/js/model/shipping-save-processor/payload-extender": {
        "Zippendo_Shipping/js/mixin/payload-extender": true
      },
      "Magento_Checkout/js/action/set-shipping-information": {
        "Zippendo_Shipping/js/mixin/set-shipping-information": true
      },
      "Magento_Checkout/js/model/shipping-rates-validator": {
        "Zippendo_Shipping/js/mixin/shipping-rates-validator": true
      },
      "Magento_Checkout/js/view/shipping-information": {
        "Zippendo_Shipping/js/mixin/shipping-information": true
      }
    }
  }
}
