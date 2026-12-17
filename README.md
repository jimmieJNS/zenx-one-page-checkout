# zenX One Page Checkout v1.0.0

One-page checkout for Zen Cart 2.2.x (2.2.0–2.2.2), managed in admin at
**Tools > zenX One Page Checkout**.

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
  configuration group and are edited only on Tools > zenX One Page
  Checkout.

## Install

1. Copy `JnsOnePageCheckout` into `zc_plugins/`.
2. Admin > Modules > Plugin Manager > install **zenX One Page Checkout**.
3. Go to **Tools > zenX One Page Checkout**, enable it, and test with the
   test URL shown there before pointing shoppers at it.

See `INSTRUCTIONS.md` for testing, switching over from another one-page
checkout, rollback, and uninstall.

## Settings

| Configuration key | Default | Meaning |
|---|---|---|
| `ZENX_OPC_ENABLED` | `false` | One page checkout page is available |
| `ZENX_OPC_ALLOW_GUEST` | `false` | Shoppers may check out without an account |
| `ZENX_OPC_REQUIRE_TERMS` | `false` | Terms checkbox must be ticked to place an order |

Values are stored as the strings `true` / `false`, matching Zen Cart
core convention.

## License

GPL-2.0. See `LICENSE`.
