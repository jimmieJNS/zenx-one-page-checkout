<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX One Page Checkout - catalog extra datafiles
 *
 * Defines the page name for the one-page checkout. The page itself lives in
 * includes/modules/pages/zenx_checkout/header_php.php with its template at
 * includes/templates/default/templates/tpl_zenx_checkout_default.php
 * (encapsulated-plugin "default" template fallback).
 *
 * Configuration keys (created by the plugin installer, read via
 * ZenxOnePageCheckout::configBool()):
 *   ZENX_OPC_ENABLED       - master switch; when off, the page redirects
 *                            shoppers to the standard checkout_shipping page.
 *   ZENX_OPC_ALLOW_GUEST   - allow checkout without an account (a guest
 *                            customer record is created at order placement,
 *                            because core checkout_process requires a
 *                            logged-in customer).
 *   ZENX_OPC_REQUIRE_TERMS - require the terms-and-conditions checkbox
 *                            (in addition to core DISPLAY_CONDITIONS_ON_CHECKOUT).
 *
 * @copyright Copyright 2026 zenX
 * @license http://www.zen-cart.com/license/2_0.txt GNU Public License V2.0
 * @version zenX One Page Checkout v1.0.1
 */

if (!defined('FILENAME_ZENX_CHECKOUT')) {
    define('FILENAME_ZENX_CHECKOUT', 'zenx_checkout');
}
