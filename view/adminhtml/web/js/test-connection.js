// The Delivery Methods page's "Test connection" button: posts the checkout token field as it stands (the server
// uses the saved token while the field shows it masked) and shows the answer under the button.
define(["jquery", "mage/translate"], ($, $t) => (config, element) => {
  const result = $(element).parent().find('[data-role="zippendo-connection-result"]')

  const show = (message, success) => {
    result
      .removeClass("message-success message-error")
      .addClass(success ? "message message-success" : "message message-error")
      .text(message)
  }

  $(element).on("click", () => {
    const tokenField = document.getElementById(config.tokenFieldId)
    result.removeClass("message message-success message-error").text("")
    $.ajax({
      url: config.url,
      type: "POST",
      dataType: "json",
      showLoader: true,
      data: {
        form_key: window.FORM_KEY,
        checkout_token: tokenField ? tokenField.value : "",
        website: config.website,
        store: config.store
      }
    })
      .done((response) => show(response.message, response.success === true))
      .fail(() => show($t("Connection failed. Reload the page and try again."), false))
  })
})
