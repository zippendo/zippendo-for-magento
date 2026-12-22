// The picker's host on Luma (the service point picker's `PickerHost`): the module's service-point endpoints for
// the method the picker shows under, the address the checkout has, and the choice stored on the page.
define(["jquery", "mage/url", "Zippendo_Shipping/js/model/service-point-state", "mage/cookies"], ($, url, state) => {
  // Slowest store answer measured: 5.1 s with the API silent, 8.5 s on a cold cache; plus one wait on the session lock.
  const TIMEOUT_MS = 15000

  // The select endpoint answers 422 only for a point the fresh search near the address no longer lists (Select.php).
  const refusal = (action, xhr) => {
    const error = new Error(`Zippendo service point ${action}: HTTP ${xhr.status}`)
    if (action === "select" && xhr.status === 422) error.reason = "unavailable"
    return error
  }

  const readable = (point) =>
    Boolean(point) && typeof point.id === "string" && point.id !== "" && typeof point.name === "string"

  // As the picker reads an answer: a point it cannot show is dropped, a rate it cannot read is a failed search. An
  // answer with nothing to show fails, so "Next" lets the buyer through instead of asking for a point no one can pick.
  const outcomeOf = (answer) => {
    if (answer && answer.kind === "none") return "none"
    if (!answer || answer.kind !== "found" || !Array.isArray(answer.rates) || answer.rates.length === 0) return "failed"
    const rates = answer.rates
    const ratesRead = rates.every(
      (rate) => Boolean(rate) && typeof rate.rateId === "string" && rate.rateId !== "" && Array.isArray(rate.points)
    )
    return ratesRead && rates.some((rate) => rate.points.some(readable)) ? "found" : "failed"
  }

  const post = (action, data) =>
    new Promise((resolve, reject) => {
      $.ajax({
        url: url.build(`zippendo/servicepoint/${action}`),
        type: "POST",
        dataType: "json",
        timeout: TIMEOUT_MS,
        data: $.extend({ form_key: $.mage.cookies.get("form_key") }, data)
      })
        .done((answer) => resolve(answer))
        .fail((xhr) => reject(refusal(action, xhr)))
    })

  /**
   * @param {{ rate: function(): ?{rateId: string, label: string}, destination: function(): {countryCode: string,
   *   postalCode: string}, searched: function(("searching"|"found"|"none"|"failed")): void }} checkout
   */
  return (checkout) => {
    let searches = 0

    return {
      loadSelection() {
        const chosen = state.chosen()
        const fits = Boolean(chosen) && state.sameDestination(chosen, checkout.destination())
        return Promise.resolve(fits ? chosen.selection : null)
      },

      saveSelection(selection) {
        const destination = checkout.destination()
        if (selection === null) {
          state.chosen(null)
          return post("select", { pointId: "" }).then(() => undefined)
        }
        return post("select", {
          methodCode: selection.rateId,
          pointId: selection.point.id,
          countryCode: destination.countryCode,
          postalCode: destination.postalCode
        }).then((answer) => {
          state.chosen({
            selection: (answer || {}).selection || selection,
            countryCode: destination.countryCode,
            postalCode: destination.postalCode
          })
        })
      },

      search(query) {
        const run = ++searches
        const rate = checkout.rate()
        checkout.searched("searching")
        if (!rate) return Promise.resolve({ kind: "none" })
        const latest = () => run === searches
        return post("search", {
          methodCode: rate.rateId,
          countryCode: query.countryCode,
          postalCode: query.postalCode
        }).then(
          (answer) => {
            // The store does not know the method's title (its rates are kept only on the page).
            if (answer && answer.kind === "found" && Array.isArray(answer.rates)) {
              answer.rates.forEach((found) => {
                if (found && !found.label) found.label = rate.label
              })
            }
            if (latest()) checkout.searched(outcomeOf(answer))
            return answer
          },
          (error) => {
            if (latest()) checkout.searched("failed")
            throw error
          }
        )
      }
    }
  }
})
