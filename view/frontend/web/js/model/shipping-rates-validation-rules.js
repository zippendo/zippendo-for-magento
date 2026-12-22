// The address fields Zippendo's rates depend on: Luma re-estimates the rates when one of them changes.
define([], () => ({
  getRules() {
    return {
      country_id: { required: true },
      postcode: { required: true }
    }
  }
}))
