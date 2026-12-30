# zenX One Page Checkout — Instructions

For Zen Cart 2.0.0 through 2.2.3. Encapsulated plugin; no core files are edited.

## Install

1. Back up your store files and database first (as with any plugin).
2. Copy the `ZenxOnePageCheckout` folder into `zc_plugins/` so you have
   `zc_plugins/ZenxOnePageCheckout/v1.0.16/manifest.php`.
3. Admin > Modules > Plugin Manager > **zenX One Page Checkout** >
   Install.
4. Go to **Configuration > zenX One Page Checkout**.

Installing changes nothing for shoppers. The one page checkout is
**disabled by default**, guest checkout is off, and terms acceptance is
off. The standard Zen Cart checkout is untouched.

## Enable and test

1. On **Configuration > zenX One Page Checkout**, tick **Enable one page
   checkout** and save.
2. Open the test URL shown on that page —
   `index.php?main_page=zenx_checkout` — with a product in your cart,
   signed in as a test customer.
3. Place a complete test order end to end: address, shipping method,
   payment method, coupon (if you use them), totals, and confirm the
   order appears correctly in Admin > Customers > Orders and the
   confirmation email arrives.
4. Test the combinations you plan to use before going live:
   - a shippable product and (if you sell them) a virtual/download
     product;
   - each payment method you accept, including a declined/failed
     payment;
   - guest checkout on and off;
   - terms acceptance on (order must be blocked until ticked).
5. Only then point your store's checkout links/buttons at the one page
   checkout (template/header changes are yours to make — this plugin
   does not rewrite your template's checkout links for you).

## Settings

All on **Configuration > zenX One Page Checkout**:

- **Enable one page checkout** (`ZENX_OPC_ENABLED`, default `false`) —
  when off, `main_page=zenx_checkout` is unavailable and shoppers use
  the standard checkout.
- **Allow guest checkout** (`ZENX_OPC_ALLOW_GUEST`, default `false`) —
  shoppers may order without an account. Only takes effect while the
  one page checkout is enabled. Guest shoppers have no account, so they
  cannot sign in later to view order status or reorder.
- **Require terms acceptance** (`ZENX_OPC_REQUIRE_TERMS`, default
  `false`) — the terms checkbox must be ticked before an order can be
  placed. Check your terms page content before enabling this.

## Switching over from another one-page checkout (e.g. Lat9 OPC)

If another one-page checkout is installed, the settings page detects its
`CHECKOUT_ONE_ENABLED` configuration key and warns you if it is enabled.

Do the switch-over in this order, and only with the store owner's
approval at each step:

1. Install zenX One Page Checkout and enable it (above). Leave the
   other checkout **enabled** for now.
2. Test zenX One Page Checkout thoroughly via its test URL, including
   real payment methods in test/sandbox mode where available. During
   this period shoppers still reach whichever checkout your store's
   links point to — do not change links yet.
3. When testing passes and the owner approves the switch: update your
   checkout links to `index.php?main_page=zenx_checkout`, then disable
   the other checkout by setting **Configuration > One-Page Checkout
   Settings > Enable One-Page Checkout** (`CHECKOUT_ONE_ENABLED`) to
   `false`. Do not uninstall it yet.
4. Place another live test order through the normal shopper path
   (cart > checkout button) and confirm everything still works.
5. Keep the old checkout installed but disabled for a settling-in
   period. Uninstall it later, once you are certain you will not switch
   back — uninstalling is the step that is hard to undo.

Never run both one-page checkouts as the shopper-facing checkout at the
same time: different links can send shoppers to different checkouts,
which makes support and debugging miserable.

## Rollback

- **Fast rollback:** Configuration > zenX One Page Checkout > untick **Enable
  one page checkout** > Save, and point your checkout links back to the
  standard checkout (or re-enable the previous one-page checkout by
  setting `CHECKOUT_ONE_ENABLED` back to `true`). No files need to be
  removed and no orders are affected.
- Orders already placed through the one page checkout are ordinary Zen
  Cart orders; they stay in Admin > Customers > Orders either way.

## Upgrading from v1.0.3 or earlier (plugin renamed in v1.0.4)

v1.0.4 ships under the new plugin folder `ZenxOnePageCheckout` (earlier releases used a different folder name). Upload `zc_plugins/ZenxOnePageCheckout/v1.0.4/`, then install it in Admin > Modules > Plugin Manager. The installer migrates the old registration automatically: the old plugin entry and admin page are removed, admin-profile access moves to the new zenX One Page Checkout page, and stored setting helpers are rewritten to the new names. Configuration keys, tables, settings and data are unchanged, so no setup is lost. The shopper-facing checkout page (`index.php?main_page=zenx_checkout`) and all `ZENX_OPC_*` settings are unchanged. After the new version shows as installed and enabled, delete the old plugin folder from `zc_plugins/`.

## Uninstall / purge

1. Disable the one page checkout first (above) and make sure no store
   links point at `main_page=zenx_checkout`.
2. Admin > Modules > Plugin Manager > **zenX One Page Checkout** >
   Uninstall. This removes the three `ZENX_OPC_*` configuration keys,
   the hidden configuration group (if empty), and the Tools menu page
   registration.
3. Delete `zc_plugins/ZenxOnePageCheckout/` from the server to purge the
   files.
4. Nothing else is left behind: the plugin creates no database tables,
   and uninstalling does not touch orders, customers, or products.

Upgrading to a newer version preserves your existing settings; new
settings (if any) are added with their defaults.

## Limitations

- The plugin provides the checkout page; it does not change your
  template's cart/checkout buttons or links. Pointing shoppers at
  `main_page=zenx_checkout` is a template decision.
- Only the store's installed and enabled shipping, payment, and
  order-total modules are offered. A module that assumes the standard
  multi-step checkout flow (custom confirmation-page hooks, unusual
  session state) may need testing before you rely on it here — test
  every payment method you accept.
- Guest checkout creates orders without a customer account; account-only
  features (order history, address book, reorders) do not apply to
  those orders.
- English language strings are included
  (`catalog/includes/languages/english/zenx_checkout.php`); other
  languages need translating from that file.
- Admin settings page is granted to the superuser profile by default;
  grant other admin profiles access under Admin Access if needed.

## Security notes

- The settings page requires an admin login with access to the page,
  checks a CSRF token on every save, and validates every submitted
  value as a scalar before writing; an invalid submission saves
  nothing.
- Checkout stays disabled until an admin explicitly enables it, and
  guest checkout and terms enforcement are separate opt-ins.
- Payment details are handled by your installed payment modules exactly
  as in the standard checkout; this plugin does not store card data.
  Keep your store on HTTPS for the whole checkout, as with any
  checkout.
- Test on a staging copy first, especially before switching over from
  another one-page checkout on a live store.


Accepted zenX Quote checkouts keep their quoted fulfillment method in One Page Checkout: Store Pickup $0.00 for pickup, or Delivery at the quoted shipping amount; virtual/free-shipping shortcuts do not replace it.

## Compatibility and changelog

- **v1.0.15 (2026-12-23):** Zen Cart **2.0.0 through 2.2.3**, PHP 8.0 or later (Zen Cart 2.2.x itself requires PHP 8.2+). Installer compatibility for Zen Cart 2.0.0/2.0.1 (ScriptedInstallHelpers arrived in 2.0.1 and the configuration-group signature changed in 2.1.0). No settings, data or feature changes. Address overrides also applied on NOTIFY_ORDER_CART_AFTER_ADDRESSES_SET so edited/guest addresses reach shipping/tax quotes on Zen Cart 2.0.x (NOTIFY_ORDER_CART_ADDRESS_OVERRIDES arrived in 2.1.0).


## v1.0.16 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.
