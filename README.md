# zenX One Page Checkout v1.0.15

One-page checkout for Zen Cart 2.0.0 through 2.2.3, managed in admin at
**Configuration > zenX One Page Checkout**.

Cart review, addresses, shipping, payment, order totals and place-order
on a single page — `index.php?main_page=zenx_checkout` — using the
store's already-installed shipping, payment and order-total modules.

## Features

- Single checkout page in a split-screen layout — left: contact,
  billing/shipping address, order comments, discount coupon; right:
  shipping method, payment method, cart/order summary, totals,
  place order. Stacks to one column on mobile.
- Optional **guest checkout** (no account required).
- Optional **terms acceptance** checkbox that must be ticked before the
  order can be placed.
- **Disabled by default.** Installing the plugin changes nothing for
  shoppers; the standard Zen Cart checkout keeps working until you turn
  the one page checkout on, and turning it off again is the rollback.
- Detects another one-page checkout (the `CHECKOUT_ONE_ENABLED`
  configuration key, e.g. Lat9's One-Page Checkout) and warns on the
  settings page if both are enabled at once.
- Encapsulated plugin, no core edits. Settings live in a hidden
  configuration group and are edited only on Configuration > zenX One Page
  Checkout.

## Install

1. Copy `ZenxOnePageCheckout` into `zc_plugins/`.
2. Admin > Modules > Plugin Manager > install **zenX One Page Checkout**.
3. Go to **Configuration > zenX One Page Checkout**, enable it, and test with the
   test URL shown there before pointing shoppers at it.

See `INSTRUCTIONS.md` for testing, switching over from another one-page
checkout, rollback, and uninstall.

## Settings

| Configuration key | Default | Meaning |
|---|---|---|
| `ZENX_OPC_ENABLED` | `false` | One page checkout page is available |
| `ZENX_OPC_ALLOW_GUEST` | `false` | Shoppers may check out without an account |
| `ZENX_OPC_REQUIRE_TERMS` | `false` | Terms checkbox must be ticked to place an order |
| `ZENX_OPC_ENABLE_SHIPPING_BILLING` | `true` | Same-as-shipping billing tick-box |
| `ZENX_OPC_GUEST_EMAIL_CONFIRMATION` | `true` | Guests re-enter email; must match |
| `ZENX_OPC_ENABLE_REGISTERED_ACCOUNTS` | `false` | Create Account option for guests |
| `ZENX_OPC_CONFIRMATION_REQUIRED` | `eway_rapid,stripepay,gps` | Payment codes that always stop on confirmation |
| `ZENX_OPC_PAYMENT_METHODS_THAT_SUBMIT` | `square_webPay` | Payment codes whose JS submits; never auto-submitted |
| `ZENX_OPC_PAYMENTS_DISALLOWED_FOR_GUEST` | `cod` | Payment codes hidden/rejected for guests |
| `ZENX_OPC_ORDER_TOTALS_DISALLOWED_FOR_GUEST` | `ot_gv,ot_sc` | Credit order-total codes hidden/rejected for guests |
| `ZENX_OPC_SHIPPING_TIMEOUT` | `30000` | AJAX refresh timeout in ms (0 = none) |
| `ZENX_OPC_LAYOUT` | `split` | `split`, `single` or `reversed` |
| `ZENX_OPC_ENABLE_CUSTOMERS_LIST` | *(empty)* | Optional customer IDs allowed to use it |
| `ZENX_OPC_DEBUG` | `false` | Debug log (no payment details) |
| `ZENX_OPC_DEBUG_CUSTOMERS` | *(empty)* | Optional customer IDs debug applies to |

Boolean values are stored as the strings `true` / `false`, matching Zen
Cart core convention. Credit-class selections (shipping insurance, store
credit, gift vouchers) have no Apply button: checking a box or editing an
amount refreshes totals automatically.

## Upgrading from v1.0.3 or earlier (plugin renamed in v1.0.4)

v1.0.4 ships under the new plugin folder `ZenxOnePageCheckout` (earlier releases used a different folder name). Upload `zc_plugins/ZenxOnePageCheckout/v1.0.4/`, then install it in Admin > Modules > Plugin Manager. The installer migrates the old registration automatically: the old plugin entry and admin page are removed, admin-profile access moves to the new zenX One Page Checkout page, and stored setting helpers are rewritten to the new names. Configuration keys, tables, settings and data are unchanged, so no setup is lost. The shopper-facing checkout page (`index.php?main_page=zenx_checkout`) and all `ZENX_OPC_*` settings are unchanged. After the new version shows as installed and enabled, delete the old plugin folder from `zc_plugins/`.

## License

GPL-2.0. See `LICENSE`.


Accepted zenX Quote checkouts keep their quoted fulfillment method in One Page Checkout: Store Pickup $0.00 for pickup, or Delivery at the quoted shipping amount; virtual/free-shipping shortcuts do not replace it.

## Compatibility and changelog

- **v1.0.15 (2026-12-23):** Zen Cart **2.0.0 through 2.2.3**, PHP 8.0 or later (Zen Cart 2.2.x itself requires PHP 8.2+). Installer compatibility for Zen Cart 2.0.0/2.0.1 (ScriptedInstallHelpers arrived in 2.0.1 and the configuration-group signature changed in 2.1.0). No settings, data or feature changes. Address overrides also applied on NOTIFY_ORDER_CART_AFTER_ADDRESSES_SET so edited/guest addresses reach shipping/tax quotes on Zen Cart 2.0.x (NOTIFY_ORDER_CART_ADDRESS_OVERRIDES arrived in 2.1.0).


## v1.0.16 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.
