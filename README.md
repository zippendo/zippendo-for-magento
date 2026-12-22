# Zippendo for Magento

Zippendo for Magento shows your customers live shipping rates at checkout and lets them choose a service point for
their parcel. It also sends each new order to [Zippendo](https://zippendo.com), the shipping app where you create
shipments and print labels, within seconds.

- **Live shipping rates.** The checkout shows one shipping method for each Zippendo shipping rule that matches the
  cart and the delivery address, at the price the rule sets.
- **Service points.** When a rate delivers to a service point, the shopper chooses one near the delivery address on
  the shipping step. Each point shows its carrier's logo when Zippendo has one, and with your own Google Maps key saved
  in Zippendo, a map beside the list. The chosen point shows on the order confirmation, in the order email, on the order in the
  shopper's account and in the Magento admin, and goes into the Zippendo shipment.
- **Orders within seconds.** A new or changed order shows up in Zippendo a few seconds after it is saved in Magento,
  instead of at the regular check about every 15 minutes.

The module needs a Zippendo account with your Magento webshop connected as an order channel. Shoppers' browsers never
contact Zippendo: your Magento server does, over HTTPS, with the checkout token you generate in Zippendo. To work out
a rate it sends the delivery address and the cart contents, never payment details or customer account data. The
carrier logos and your Google Maps key reach the checkout inside your store's own answers.

## Requirements

- Magento Open Source or Adobe Commerce 2.4.6 or later. The module's automated tests run on Magento Open Source
  2.4.6 with PHP 8.1, 2.4.8 with PHP 8.3 and 2.4.9 with PHP 8.5; the checkout is tested end to end on 2.4.8.
  Adobe Commerce as a Cloud Service does not run modules, so the module cannot be installed there.
- PHP 8.1 or later.
- Shell access to the Magento server to run Composer and `bin/magento`.

The service point list appears on Magento's standard checkout (Luma) and on themes built on it. A checkout that
replaces it (a one-step or headless checkout, express buttons such as PayPal Express or Apple Pay) still gets the
Zippendo rates, and Zippendo gives those orders the service point nearest the delivery address.

## Install

With Composer, from your Magento folder:

```sh
composer require zippendo/module-shipping
bin/magento module:enable Zippendo_Shipping
bin/magento setup:upgrade
bin/magento setup:di:compile               # production mode only
bin/magento setup:static-content:deploy    # production mode only
bin/magento cache:flush
```

Without Composer, download
[zippendo-for-magento.zip](https://github.com/zippendo/zippendo-for-magento/releases/latest/download/zippendo-for-magento.zip)
from the latest release and unzip it into `app/code/`, so the module ends up in `app/code/Zippendo/Shipping`. Then
run the same `bin/magento` commands.

Finish with `bin/magento cache:flush`. If you clean only some cache types, orders don't reach Zippendo within seconds
until the cache is flushed.

## Configure

1. In Zippendo, open your Magento webshop under **Order channels**, find the **Checkout token** card on the
   **Orders & checkout** tab and click **Generate token**. Copy the token straight away: Zippendo shows it only once.
2. In the Magento admin, go to **Stores → Configuration → Sales → Delivery Methods** (**Shipping Methods** on some
   stores) and open **Zippendo**. Set **Enabled** to **Yes**, paste the token into **Checkout token** and click
   **Save Config**.
3. Click **Test connection**. It shows the Zippendo organization the token belongs to.

**Title** is the name shown next to each Zippendo shipping method, and **Sort order** places Zippendo among your other
shipping methods. **Fallback rate** (off by default) offers a flat rate, at the cost you set in the base currency,
when Zippendo cannot be reached. With **Enabled** set to **No** and the token saved, the module shows no rates but
still sends new orders to Zippendo within seconds.

To show the service points on a map, save your own Google Maps key on the **Orders & checkout** tab of your Magento
webshop in Zippendo. When a shopper opens the service point list, their browser then loads the map from Google
(`maps.googleapis.com`, `maps.gstatic.com`, and the map's font from `fonts.googleapis.com` and `fonts.gstatic.com`)
with your key. The module adds these addresses to the checkout's content security policy, so Magento 2.4.7 and later
let the map load. A key you save or remove reaches the checkout within about 10 minutes.

Prices in your Zippendo shipping rules must be in the webshop's base currency. Rule changes reach the checkout within
about 10 minutes, or at once after **System → Cache Management → Flush Magento Cache**.

The full guide is in the [Zippendo docs](https://zippendo.com/docs/order-channels/magento-checkout).

## Update

With Composer:

```sh
composer update zippendo/module-shipping
bin/magento setup:upgrade
bin/magento setup:di:compile               # production mode only
bin/magento setup:static-content:deploy    # production mode only
bin/magento cache:flush
```

From the zip, delete `app/code/Zippendo/Shipping`, unzip the new release into `app/code/` and run the same
`bin/magento` commands. The release notes on GitHub list what changed.

## Uninstall

First check that every order placed so far is in Zippendo. The service point a shopper chose reaches Zippendo only
while the module is installed, so an order Zippendo imports afterwards arrives without it.

```sh
bin/magento module:disable Zippendo_Shipping
bin/magento setup:upgrade
composer remove zippendo/module-shipping   # or delete app/code/Zippendo/Shipping
bin/magento cache:flush
```

In production mode, run `setup:di:compile` and `setup:static-content:deploy` after `setup:upgrade` as when
installing. Disabling the module and running `setup:upgrade` removes the three columns it added to Magento's database
(the service point saved on carts and orders), so past orders no longer show their service point in Magento. Orders
Zippendo has already imported keep theirs. To keep a copy, run `bin/magento setup:upgrade --safe-mode=1`, which
Magento restores with `--data-restore=1` if you enable the module again.

Then, in Zippendo, open the Magento order channel and click **Revoke** on the **Checkout token** card (**Orders &
checkout** tab). The token stays saved in Magento's configuration, and it works until you revoke it.

## Support

Setting up the module, rates and service points: the
[Magento checkout guide](https://zippendo.com/docs/order-channels/magento-checkout), or write to
[support@zippendo.com](mailto:support@zippendo.com). Bugs in the module:
[GitHub issues](https://github.com/zippendo/zippendo-for-magento/issues). Please report security issues to
support@zippendo.com rather than in a public issue.

## License

MIT, see [LICENSE](LICENSE). Copyright (c) 2026 Zippendo ApS.
