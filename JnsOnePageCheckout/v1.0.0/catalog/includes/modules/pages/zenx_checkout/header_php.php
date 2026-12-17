<?php
/**
 * zenX One Page Checkout - page header
 *
 * One-page checkout built clean-room on Zen Cart core contracts (see
 * JnsOnePageCheckout helper for the design notes). In short:
 *  - cart summary with quantity edit / remove,
 *  - editable shipping + billing addresses (address-book defaults for
 *    logged-in customers, guest checkout when enabled),
 *  - live shipping quotes + order totals via AJAX (POST actions quote /
 *    totals / update_cart / zones, all CSRF-protected by core's
 *    securityToken check in init_sanitize, which requires the token that
 *    zen_draw_form() embeds and our JS submits with the form),
 *  - payment selection from core payment modules, coupon redeem field,
 *    credit-class selections (gift vouchers / store credit / ...),
 *  - order placement validates everything server-side, re-quotes shipping
 *    and verifies the selected method + cost, persists addresses to the
 *    address book (sendto/billto are address_book_ids in core), runs the
 *    payment module's pre_confirmation_check(), then renders a
 *    confirmation form posting process_button() to core checkout_process.
 *    Order creation itself is never forked.
 *
 * @copyright Copyright 2026 zenX
 * @license http://www.zen-cart.com/license/2_0.txt GNU Public License V2.0
 * @version zenX One Page Checkout v1.0.0
 */

// This should be first line of the script:
$zco_notifier->notify('NOTIFY_HEADER_START_ZENX_CHECKOUT');

require_once dirname(__DIR__, 3) . '/classes/JnsOnePageCheckout.php';

/* ----------------------------------------------------------------------
 * Master switch: when disabled (the default), shoppers simply keep using
 * the standard multi-step checkout.
 * ---------------------------------------------------------------------- */
if (!JnsOnePageCheckout::enabled()) {
    $messageStack->add_session(
        'header',
        JnsOnePageCheckout::text(
            'ZENX_OPC_ERROR_DISABLED',
            'One-page checkout is not available right now. Please use the standard checkout.'
        ),
        'caution'
    );
    zen_redirect(zen_href_link(FILENAME_CHECKOUT_SHIPPING, '', 'SSL'));
}

/* ----------------------------------------------------------------------
 * Cart must have something in it.
 * ---------------------------------------------------------------------- */
if (!isset($_SESSION['cart']) || !is_object($_SESSION['cart'])
    || $_SESSION['cart']->count_contents() <= 0) {
    $messageStack->add_session(
        'header',
        JnsOnePageCheckout::text('ZENX_OPC_CART_EMPTY_NOTICE', 'Your cart is empty.'),
        'caution'
    );
    zen_redirect(zen_href_link(FILENAME_SHOPPING_CART));
}

/* ----------------------------------------------------------------------
 * Who is checking out?
 * ---------------------------------------------------------------------- */
$zenxOpcLoggedIn = zen_is_logged_in();
if ($zenxOpcLoggedIn) {
    $customer = new Customer($_SESSION['customer_id']);
    if (zen_get_customer_validate_session((int)$_SESSION['customer_id']) === false) {
        $_SESSION['navigation']->set_snapshot(['mode' => 'SSL', 'page' => FILENAME_ZENX_CHECKOUT]);
        zen_redirect(zen_href_link(FILENAME_LOGIN, '', 'SSL'));
    }
} elseif (!JnsOnePageCheckout::allowGuest()) {
    // Send them to log in (social login included) and come back here.
    $_SESSION['navigation']->set_snapshot(['mode' => 'SSL', 'page' => FILENAME_ZENX_CHECKOUT]);
    zen_redirect(zen_href_link(FILENAME_LOGIN, '', 'SSL'));
} else {
    // Guest checkout: remember where to return after an optional login.
    $_SESSION['navigation']->set_snapshot(['mode' => 'SSL', 'page' => FILENAME_ZENX_CHECKOUT]);
}

// Validate cart contents for checkout, as core checkout_shipping does.
$_SESSION['valid_to_checkout'] = true;
$_SESSION['cart']->get_products(true);
if ($_SESSION['valid_to_checkout'] == false) {
    $messageStack->add_session('header', ERROR_CART_UPDATE, 'error');
    zen_redirect(zen_href_link(FILENAME_SHOPPING_CART));
}

// Keep the checkout cartID in sync, as core checkout does.
if (isset($_SESSION['cart']->cartID)) {
    if (!isset($_SESSION['cartID']) || $_SESSION['cart']->cartID != $_SESSION['cartID']) {
        $_SESSION['cartID'] = $_SESSION['cart']->cartID;
    }
}

// Language defines for shipping / payment / order-total modules.
require DIR_WS_MODULES . zen_get_module_directory('require_languages.php');

/* ----------------------------------------------------------------------
 * Small local helpers
 * ---------------------------------------------------------------------- */
// POST action normally; GET fallback lets no-JS buttons use formaction
// URLs (e.g. cart remove / coupon remove). Core CSRF still requires the
// securityToken in the POST body for either form.
$zenxOpcAction = isset($_POST['action']) && is_scalar($_POST['action'])
    ? (string)$_POST['action']
    : (isset($_GET['action']) && is_scalar($_GET['action']) && $_SERVER['REQUEST_METHOD'] === 'POST'
        ? (string)$_GET['action'] : '');
$zenxOpcIsAjax = !empty($_POST['ajax'])
    || (isset($_SERVER['HTTP_X_REQUESTED_WITH'])
        && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

$zenxOpcJson = static function (array $payload): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=' . (defined('CHARSET') ? CHARSET : 'UTF-8'));
    echo json_encode($payload);
    exit;
};

$zenxOpcPostString = static function (string $key): string {
    return isset($_POST[$key]) && is_scalar($_POST[$key]) ? trim((string)$_POST[$key]) : '';
};

/**
 * Build everything the template / AJAX reply needs for the current
 * addresses: shipping quote (full re-rate or cached selection), totals,
 * cart lines, payment + credit selections.
 */
$zenxOpcBuildState = static function (
    array $ship,
    array $bill,
    string $email,
    string $telephone,
    string $postedShippingId,
    bool $collectPosts,
    bool $fullQuote
): array {
    $errors = [];
    $notices = [];
    $addressReady = JnsOnePageCheckout::validateAddress($ship, 'shipping', 'quote') === []
        || JnsOnePageCheckout::cartIsVirtual();

    $quoteResult = [
        'quotes' => [],
        'methods' => [],
        'selected' => null,
        'virtual' => JnsOnePageCheckout::cartIsVirtual(),
        'free_shipping' => false,
        'has_methods' => false,
    ];
    if ($addressReady) {
        $usedCache = false;
        if (!$fullQuote && $postedShippingId !== '') {
            $usedCache = JnsOnePageCheckout::selectShippingFromCache($ship, $bill, $postedShippingId);
        }
        if ($usedCache) {
            // Totals-only refresh: shipping fragment is left as-is by JS.
            $quoteResult['selected'] = [
                'id' => $_SESSION['shipping']['id'],
                'title' => $_SESSION['shipping']['title'],
                'cost' => (float)$_SESSION['shipping']['cost'],
            ];
            $quoteResult['has_methods'] = true;
            $quoteResult['from_cache'] = true;
        } else {
            $quoteResult = JnsOnePageCheckout::quoteShipping(
                $ship,
                $bill,
                $email,
                $telephone,
                $postedShippingId
            );
        }
    } else {
        unset($_SESSION['shipping']);
    }

    $totalsResult = JnsOnePageCheckout::buildTotals($ship, $bill, $email, $telephone, $collectPosts);
    $errors = array_merge($errors, $totalsResult['errors']);
    $notices = array_merge($notices, $totalsResult['notices']);

    return [
        'address_ready' => $addressReady,
        'quote' => $quoteResult,
        // Totals-only refreshes leave the rendered shipping fragment alone.
        'shipping_html' => !empty($quoteResult['from_cache'])
            ? ''
            : JnsOnePageCheckout::renderShippingHtml($quoteResult, $addressReady),
        'totals' => $totalsResult,
        'cart_lines' => JnsOnePageCheckout::cartLines(),
        'payment_selection' => JnsOnePageCheckout::paymentSelection(),
        'credit_selection' => JnsOnePageCheckout::creditSelection(),
        'coupon_enabled' => JnsOnePageCheckout::couponModuleEnabled(),
        'coupon_code' => JnsOnePageCheckout::currentCouponCode(),
        'errors' => array_values(array_unique($errors)),
        'notices' => array_values(array_unique($notices)),
    ];
};

/* ----------------------------------------------------------------------
 * Defaults / posted values
 * ---------------------------------------------------------------------- */
$zenxOpcEntries = $zenxOpcLoggedIn
    ? JnsOnePageCheckout::addressBookEntries((int)$_SESSION['customer_id'])
    : [];
$zenxOpcContact = $zenxOpcLoggedIn
    ? JnsOnePageCheckout::customerContact((int)$_SESSION['customer_id'])
    : ['email_address' => '', 'telephone' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $zenxOpcShip = JnsOnePageCheckout::addressFromPost('ship');
    $zenxOpcBillSame = !empty($_POST['bill_same']);
    $zenxOpcBill = $zenxOpcBillSame
        ? $zenxOpcShip
        : JnsOnePageCheckout::addressFromPost('bill');
    $zenxOpcEmail = $zenxOpcLoggedIn
        ? $zenxOpcContact['email_address']
        : $zenxOpcPostString('email_address');
    $zenxOpcTelephone = $zenxOpcPostString('telephone');
    if ($zenxOpcTelephone === '' && $zenxOpcLoggedIn) {
        $zenxOpcTelephone = $zenxOpcContact['telephone'];
    }
    $zenxOpcComments = $zenxOpcPostString('comments');
    $zenxOpcPostedShipping = $zenxOpcPostString('shipping');
    $zenxOpcPostedPayment = $zenxOpcPostString('payment');
} else {
    $shipEntry = JnsOnePageCheckout::pickEntry($zenxOpcEntries, (int)($_SESSION['sendto'] ?? 0));
    $billEntry = JnsOnePageCheckout::pickEntry($zenxOpcEntries, (int)($_SESSION['billto'] ?? 0));
    $zenxOpcShip = $shipEntry ?? JnsOnePageCheckout::emptyAddress();
    $zenxOpcBill = $billEntry ?? JnsOnePageCheckout::emptyAddress();
    unset($zenxOpcShip['address_book_id'], $zenxOpcShip['is_default']);
    unset($zenxOpcBill['address_book_id'], $zenxOpcBill['is_default']);
    $zenxOpcBillSame = !$zenxOpcLoggedIn
        || ($shipEntry !== null && $billEntry !== null
            && (int)$shipEntry['address_book_id'] === (int)$billEntry['address_book_id']);
    if ($zenxOpcBillSame) {
        $zenxOpcBill = $zenxOpcShip;
    }
    $zenxOpcEmail = $zenxOpcContact['email_address'];
    $zenxOpcTelephone = $zenxOpcContact['telephone'];
    $zenxOpcComments = isset($_SESSION['comments']) ? (string)$_SESSION['comments'] : '';
    $zenxOpcPostedShipping = (string)($_SESSION['shipping']['id'] ?? '');
    $zenxOpcPostedPayment = (string)($_SESSION['payment'] ?? '');
}

$zenxOpcErrors = [];
$zenxOpcNotices = [];
$zenxOpcConfirmation = null;
$zenxOpcState = null;

/* ----------------------------------------------------------------------
 * AJAX: zone list for a country
 * ---------------------------------------------------------------------- */
if ($zenxOpcAction === 'zones') {
    $countryId = isset($_POST['country_id']) && is_scalar($_POST['country_id'])
        ? (int)$_POST['country_id'] : 0;
    $zones = [];
    if ($countryId > 0 && function_exists('zen_get_country_zones')) {
        foreach (zen_get_country_zones($countryId) as $zone) {
            $zones[] = [
                'id' => (int)$zone['id'],
                'text' => (string)$zone['text'],
                'code' => (string)($zone['zone_code'] ?? ''),
            ];
        }
    }
    $zenxOpcJson(['success' => true, 'zones' => $zones]);
}

/* ----------------------------------------------------------------------
 * Cart quantity edit / remove, shipping quote, totals refresh.
 * These share the same state builder; quote/update_cart re-rate shipping,
 * totals reuses the cached quote for a shipping/payment change.
 * ---------------------------------------------------------------------- */
if (in_array($zenxOpcAction, ['update_cart', 'quote', 'totals'], true)) {
    if ($zenxOpcAction === 'update_cart') {
        $zenxOpcNotices = array_merge(
            $zenxOpcNotices,
            JnsOnePageCheckout::updateCartFromPost()
        );
        if ($_SESSION['cart']->count_contents() <= 0) {
            if ($zenxOpcIsAjax) {
                $zenxOpcJson([
                    'success' => true,
                    'cart_empty' => true,
                    'cart_count' => 0,
                    'cart_html' => JnsOnePageCheckout::renderCartHtml([]),
                    'shipping_html' => '',
                    'totals_html' => '',
                    'messages_html' => JnsOnePageCheckout::renderMessagesHtml([], $zenxOpcNotices),
                    'errors' => [],
                    'notices' => $zenxOpcNotices,
                ]);
            }
            zen_redirect(zen_href_link(FILENAME_SHOPPING_CART));
        }
        // Cart contents changed: any selected shipping must be re-rated.
        $zenxOpcPostedShipping = (string)($_SESSION['shipping']['id'] ?? $zenxOpcPostedShipping);
    }

    $fullQuote = ($zenxOpcAction !== 'totals');
    $zenxOpcState = $zenxOpcBuildState(
        $zenxOpcShip,
        $zenxOpcBill,
        $zenxOpcEmail,
        $zenxOpcTelephone,
        $zenxOpcPostedShipping,
        true,
        $fullQuote
    );
    $zenxOpcErrors = array_merge($zenxOpcErrors, $zenxOpcState['errors']);
    $zenxOpcNotices = array_merge($zenxOpcNotices, $zenxOpcState['notices']);

    if ($zenxOpcIsAjax) {
        $zenxOpcJson([
            'success' => $zenxOpcErrors === [],
            'cart_empty' => false,
            'cart_count' => (int)$_SESSION['cart']->count_contents(),
            'cart_html' => JnsOnePageCheckout::renderCartHtml($zenxOpcState['cart_lines']),
            'shipping_html' => $zenxOpcState['shipping_html'],
            'shipping_from_cache' => !empty($zenxOpcState['quote']['from_cache']),
            'has_shipping_methods' => !empty($zenxOpcState['quote']['has_methods']),
            'selected_shipping' => $zenxOpcState['quote']['selected']['id'] ?? '',
            'totals_html' => $zenxOpcState['totals']['totals_html'],
            'grand_total' => $zenxOpcState['totals']['grand_total'],
            'grand_total_formatted' => $zenxOpcState['totals']['grand_total_formatted'],
            'credit_covers' => !empty($zenxOpcState['totals']['credit_covers']),
            'coupon_code' => $zenxOpcState['coupon_code'],
            'messages_html' => JnsOnePageCheckout::renderMessagesHtml($zenxOpcErrors, $zenxOpcNotices),
            'errors' => $zenxOpcErrors,
            'notices' => $zenxOpcNotices,
        ]);
    }
    // Non-AJAX fallback: fall through and render the page with the
    // refreshed quote/totals and the shopper's posted values.
}

/* ----------------------------------------------------------------------
 * Place order: validate everything server-side, persist addresses,
 * re-quote and verify the selected shipping method + cost, run payment
 * pre_confirmation_check(), then hand off to core checkout_process via a
 * confirmation form (rendered by the template).
 * ---------------------------------------------------------------------- */
if ($zenxOpcAction === 'place_order') {
    $virtual = JnsOnePageCheckout::cartIsVirtual();
    if ($virtual && $zenxOpcPostedShipping === '') {
        // No shipping section is rendered for virtual-only carts.
        $zenxOpcPostedShipping = 'free_free';
    }

    // --- Address + contact validation (full) ---
    if (!$virtual) {
        $zenxOpcErrors = array_merge($zenxOpcErrors, JnsOnePageCheckout::validateAddress(
            $zenxOpcShip,
            JnsOnePageCheckout::text('ZENX_OPC_SHIPPING_LABEL', 'shipping'),
            'full'
        ));
    }
    $zenxOpcErrors = array_merge($zenxOpcErrors, JnsOnePageCheckout::validateAddress(
        $zenxOpcBill,
        JnsOnePageCheckout::text('ZENX_OPC_BILLING_LABEL', 'billing'),
        'full'
    ));
    if (!$zenxOpcLoggedIn) {
        if ($zenxOpcEmail === '' || (function_exists('zen_validate_email') && !zen_validate_email($zenxOpcEmail))) {
            $zenxOpcErrors[] = JnsOnePageCheckout::text(
                'ZENX_OPC_ERROR_EMAIL',
                'Please enter a valid email address.'
            );
        }
    }
    $telephoneMin = 0;
    if (function_exists('zen_config')) {
        $value = zen_config('ENTRY_TELEPHONE_MIN_LENGTH');
        if ($value !== null && $value !== '') {
            $telephoneMin = (int)$value;
        }
    }
    if ($telephoneMin > 0 && mb_strlen($zenxOpcTelephone) < $telephoneMin) {
        $zenxOpcErrors[] = JnsOnePageCheckout::text(
            'ZENX_OPC_ERROR_TELEPHONE',
            'Please enter a valid telephone number.'
        );
    }
    if (JnsOnePageCheckout::requireTerms() && $zenxOpcPostString('conditions') !== '1') {
        $zenxOpcErrors[] = defined('ERROR_CONDITIONS_NOT_ACCEPTED')
            ? ERROR_CONDITIONS_NOT_ACCEPTED
            : JnsOnePageCheckout::text(
                'ZENX_OPC_TERMS_REQUIRED',
                'Please accept the terms and conditions to continue.'
            );
    }

    // Stock check, mirroring core checkout.
    if (defined('STOCK_CHECK') && STOCK_CHECK === 'true'
        && (!defined('STOCK_ALLOW_CHECKOUT') || STOCK_ALLOW_CHECKOUT !== 'true')) {
        foreach ($_SESSION['cart']->get_products() as $product) {
            $qtyAvailable = zen_get_products_stock($product['id']);
            if ($qtyAvailable - $product['quantity'] < 0
                || $qtyAvailable - $_SESSION['cart']->in_cart_mixed($product['id']) < 0) {
                $zenxOpcErrors[] = JnsOnePageCheckout::text(
                    'ZENX_OPC_ERROR_STOCK',
                    'Some items in your cart are no longer available in the quantity requested. Please review your cart.'
                );
                break;
            }
        }
    }

    // Store-specific observers can add validation (e.g. required
    // acknowledgment checkboxes) without this plugin hardcoding them.
    // Vapor-barrier acknowledgment, when the store provides the helper.
    if (function_exists('visqueen_acknowledgment_accepted')
        && !visqueen_acknowledgment_accepted()) {
        $zenxOpcErrors[] = defined('ERROR_VISQUEEN_ACK_NOT_ACCEPTED')
            ? ERROR_VISQUEEN_ACK_NOT_ACCEPTED
            : 'Please confirm the vapor barrier acknowledgment to continue.';
    }

    $zco_notifier->notify('NOTIFY_ZENX_OPC_BEFORE_PLACE_ORDER', null, $zenxOpcErrors);

    // --- Coupon / credit collection + preliminary totals ---
    // Runs even when other errors exist so coupon problems are reported in
    // the same pass; nothing is persisted yet.
    $preliminary = JnsOnePageCheckout::buildTotals(
        $zenxOpcShip,
        $zenxOpcBill,
        $zenxOpcEmail,
        $zenxOpcTelephone,
        true
    );
    $zenxOpcErrors = array_merge($zenxOpcErrors, $preliminary['errors']);
    $zenxOpcNotices = array_merge($zenxOpcNotices, $preliminary['notices']);
    $zenxOpcErrors = array_values(array_unique($zenxOpcErrors));

    if ($zenxOpcErrors === []) {
        // --- Persist customer + addresses ---
        $customerId = $zenxOpcLoggedIn ? (int)$_SESSION['customer_id'] : 0;
        if (!$zenxOpcLoggedIn) {
            $guestError = null;
            $customerId = JnsOnePageCheckout::createGuestCustomer(
                $zenxOpcBill,
                $zenxOpcEmail,
                $zenxOpcTelephone,
                $guestError
            );
            if ($customerId <= 0) {
                $zenxOpcErrors[] = $guestError;
            } else {
                $zenxOpcLoggedIn = true;
                $zenxOpcEntries = JnsOnePageCheckout::addressBookEntries($customerId);
            }
        }

        $sendtoId = 0;
        $billtoId = 0;
        if ($zenxOpcErrors === [] && $customerId > 0) {
            $addressError = null;
            $billtoId = JnsOnePageCheckout::findOrCreateAddress($customerId, $zenxOpcBill, $addressError);
            if ($billtoId <= 0) {
                $zenxOpcErrors[] = $addressError;
            } elseif ($virtual) {
                $sendtoId = 0;
            } elseif ($zenxOpcBillSame) {
                $sendtoId = $billtoId;
            } else {
                $sendtoId = JnsOnePageCheckout::findOrCreateAddress($customerId, $zenxOpcShip, $addressError);
                if ($sendtoId <= 0) {
                    $zenxOpcErrors[] = $addressError;
                }
            }
        }

        if ($zenxOpcErrors === [] && $customerId > 0) {
            if ($zenxOpcTelephone !== '') {
                JnsOnePageCheckout::updateCustomerTelephone($customerId, $zenxOpcTelephone);
            }
            $customer = new Customer($customerId);
            $GLOBALS['customer'] = $customer;

            // Session state core checkout_process expects.
            $_SESSION['sendto'] = $virtual ? false : $sendtoId;
            $_SESSION['billto'] = $billtoId;
            $_SESSION['comments'] = $zenxOpcComments;
            if ($zenxOpcPostString('conditions') === '1') {
                $_SESSION['conditions'] = '1';
            }
            if (isset($_SESSION['cart']->cartID)) {
                $_SESSION['cartID'] = $_SESSION['cart']->cartID;
            }

            // --- Fresh shipping quote against the persisted addresses ---
            // No address override here: this is exactly what
            // checkout_process will see. The selected method must exist in
            // this quote and its cost must match what the shopper was
            // shown (cached quote / session); client-posted costs are
            // never read at all.
            JnsOnePageCheckout::clearAddressOverride();
            require_once DIR_WS_CLASSES . 'order.php';
            $GLOBALS['order'] = new order();
            require_once DIR_WS_CLASSES . 'shipping.php';
            $freshShippingModules = new shipping();
            $GLOBALS['shipping_modules'] = $freshShippingModules;

            $freshMethods = [];
            if ($virtual || JnsOnePageCheckout::freeShippingEligible((int)$zenxOpcShip['country_id'])) {
                $freshMethods[] = [
                    'id' => 'free_free',
                    'module_id' => 'free',
                    'module' => defined('FREE_SHIPPING_TITLE') ? FREE_SHIPPING_TITLE : 'Free shipping',
                    'title' => defined('FREE_SHIPPING_TITLE') ? FREE_SHIPPING_TITLE : 'Free shipping',
                    'cost' => 0.0,
                    'cost_formatted' => '0',
                ];
            } else {
                $freshMethods = JnsOnePageCheckout::flattenQuotes($freshShippingModules->quote());
            }

            $freshSelected = null;
            foreach ($freshMethods as $method) {
                if ($method['id'] === $zenxOpcPostedShipping) {
                    $freshSelected = $method;
                    break;
                }
            }
            if ($freshSelected === null) {
                $zenxOpcErrors[] = $freshMethods === []
                    ? JnsOnePageCheckout::text(
                        'ZENX_OPC_SHIPPING_NONE_AVAILABLE',
                        'No shipping methods are available for this order online. Please contact the store to complete your order.'
                    )
                    : JnsOnePageCheckout::text(
                        'ZENX_OPC_SHIPPING_SELECT',
                        'Please select a shipping method.'
                    );
                unset($_SESSION['shipping']);
            } else {
                // What cost was the shopper shown for this method?
                $shownCost = null;
                $cache = $_SESSION['zenx_opc_quote_cache'] ?? null;
                if (is_array($cache) && ($cache['hash'] ?? '') === JnsOnePageCheckout::addressHash($zenxOpcShip, $zenxOpcBill)) {
                    foreach ((array)($cache['methods'] ?? []) as $cached) {
                        if ((string)$cached['id'] === $freshSelected['id']) {
                            $shownCost = (float)$cached['cost'];
                            break;
                        }
                    }
                }
                if ($shownCost === null
                    && (string)($_SESSION['shipping']['id'] ?? '') === $freshSelected['id']
                    && isset($_SESSION['shipping']['cost'])) {
                    $shownCost = (float)$_SESSION['shipping']['cost'];
                }
                // Always store the fresh server-side values.
                $_SESSION['shipping'] = [
                    'id' => $freshSelected['id'],
                    'title' => $freshSelected['title'],
                    'cost' => $freshSelected['cost'],
                ];
                if ($shownCost !== null && abs($shownCost - $freshSelected['cost']) > 0.005) {
                    $zenxOpcErrors[] = JnsOnePageCheckout::text(
                        'ZENX_OPC_ERROR_SHIPPING_COST_CHANGED',
                        'The shipping cost for the selected method has changed. Please review the updated shipping options and totals, then place your order again.'
                    );
                }
            }
        }

        if ($zenxOpcErrors === []) {
            // --- Final totals + credit-cover check on persisted data ---
            $GLOBALS['order'] = new order();
            $GLOBALS['shipping_modules'] = new shipping($_SESSION['shipping'] ?? null);
            require_once DIR_WS_CLASSES . 'order_total.php';
            $orderTotalModules = new order_total();
            $GLOBALS['order_total_modules'] = $orderTotalModules;
            $credit_covers = false;
            $orderTotalModules->pre_confirmation_check();
            $creditCovers = !empty($credit_covers);
            $finalTotals = $orderTotalModules->process();

            // --- Payment validation ---
            $paymentTitle = '';
            $formActionUrl = zen_href_link(FILENAME_CHECKOUT_PROCESS, '', 'SSL');
            $processButtonHtml = '';
            if ($creditCovers) {
                $_SESSION['payment'] = '';
                $paymentTitle = defined('PAYMENT_METHOD_GV')
                    ? PAYMENT_METHOD_GV
                    : JnsOnePageCheckout::text('ZENX_OPC_CREDIT_COVERS', 'Credit covers this order');
            } else {
                $selection = JnsOnePageCheckout::paymentSelection();
                $validPaymentIds = [];
                foreach ($selection as $item) {
                    if (isset($item['id'])) {
                        $validPaymentIds[] = (string)$item['id'];
                    }
                }
                if ($zenxOpcPostedPayment === '' || !in_array($zenxOpcPostedPayment, $validPaymentIds, true)) {
                    $zenxOpcErrors[] = defined('ERROR_NO_PAYMENT_MODULE_SELECTED')
                        ? ERROR_NO_PAYMENT_MODULE_SELECTED
                        : JnsOnePageCheckout::text(
                            'ZENX_OPC_PAYMENT_SELECT',
                            'Please select a payment method.'
                        );
                } else {
                    $_SESSION['payment'] = $zenxOpcPostedPayment;
                    require_once DIR_WS_CLASSES . 'payment.php';
                    $paymentModules = new payment($_SESSION['payment']);
                    $GLOBALS['payment_modules'] = $paymentModules;
                    $paymentModules->update_status();
                    if (!isset($GLOBALS[$_SESSION['payment']])
                        || !is_object($GLOBALS[$_SESSION['payment']])
                        || empty($GLOBALS[$_SESSION['payment']]->enabled)) {
                        $zenxOpcErrors[] = JnsOnePageCheckout::text(
                            'ZENX_OPC_ERROR_PAYMENT_UNAVAILABLE',
                            'The selected payment method is not available for this order. Please choose another payment method.'
                        );
                    } else {
                        // Core payment validation. Some modules redirect to
                        // checkout_payment on error (core behaviour); the
                        // session state above keeps that landing coherent.
                        $stackSizeBefore = $messageStack->size('checkout_payment');
                        $paymentModules->pre_confirmation_check();
                        if ($messageStack->size('checkout_payment') > $stackSizeBefore) {
                            $zenxOpcErrors[] = JnsOnePageCheckout::text(
                                'ZENX_OPC_ERROR_PAYMENT_DETAILS',
                                'Please check your payment details and try again.'
                            );
                        } else {
                            $paymentTitle = (string)$GLOBALS[$_SESSION['payment']]->title;
                            if (!empty($GLOBALS[$_SESSION['payment']]->form_action_url)) {
                                $formActionUrl = (string)$GLOBALS[$_SESSION['payment']]->form_action_url;
                            }
                            $processButtonHtml = (string)$paymentModules->process_button();
                        }
                    }
                }
            }

            if ($zenxOpcErrors === []) {
                $zenxOpcConfirmation = [
                    'form_action_url' => $formActionUrl,
                    'process_button_html' => $processButtonHtml,
                    // Auto-submit only when the payment module gave us no
                    // button/fields of its own to interact with.
                    'auto_submit' => trim($processButtonHtml) === '',
                    'payment_title' => $paymentTitle,
                    'credit_covers' => $creditCovers,
                    'shipping_title' => (string)($_SESSION['shipping']['title'] ?? ''),
                    'totals' => is_array($finalTotals) ? $finalTotals : [],
                    'totals_html' => JnsOnePageCheckout::renderTotalsHtml(
                        is_array($finalTotals) ? $finalTotals : []
                    ),
                    'ship' => $zenxOpcShip,
                    'bill' => $zenxOpcBill,
                    'virtual' => $virtual,
                ];
                $zco_notifier->notify('NOTIFY_ZENX_OPC_CONFIRMATION_READY', null, $zenxOpcConfirmation);
            }
        }
    }

    if ($zenxOpcConfirmation === null) {
        // Re-render the one-page form with errors and a fresh quote/totals
        // so the shopper reviews current shipping + totals before retrying.
        $zenxOpcState = $zenxOpcBuildState(
            $zenxOpcShip,
            $zenxOpcBill,
            $zenxOpcEmail,
            $zenxOpcTelephone,
            $zenxOpcPostedShipping,
            false,
            true
        );
        $zenxOpcNotices = array_merge($zenxOpcNotices, $zenxOpcState['notices']);
        $zenxOpcErrors = array_values(array_unique(array_merge(
            $zenxOpcErrors,
            $zenxOpcState['errors']
        )));
    }
}

/* ----------------------------------------------------------------------
 * Initial page load (or non-AJAX fallback already built its state)
 * ---------------------------------------------------------------------- */
if ($zenxOpcState === null && $zenxOpcConfirmation === null) {
    $zenxOpcState = $zenxOpcBuildState(
        $zenxOpcShip,
        $zenxOpcBill,
        $zenxOpcEmail,
        $zenxOpcTelephone,
        $zenxOpcPostedShipping,
        false,
        true
    );
    $zenxOpcErrors = array_values(array_unique(array_merge($zenxOpcErrors, $zenxOpcState['errors'])));
    $zenxOpcNotices = array_values(array_unique(array_merge($zenxOpcNotices, $zenxOpcState['notices'])));
}

/* ----------------------------------------------------------------------
 * Template variables
 * ---------------------------------------------------------------------- */
$zenxOpc = [
    'logged_in' => $zenxOpcLoggedIn,
    'allow_guest' => JnsOnePageCheckout::allowGuest(),
    'require_terms' => JnsOnePageCheckout::requireTerms(),
    'virtual' => JnsOnePageCheckout::cartIsVirtual(),
    'ship' => $zenxOpcShip,
    'bill' => $zenxOpcBill,
    'bill_same' => $zenxOpcBillSame,
    'email_address' => $zenxOpcEmail,
    'telephone' => $zenxOpcTelephone,
    'comments' => $zenxOpcComments,
    'entries' => $zenxOpcEntries,
    'countries' => function_exists('zen_get_countries') ? zen_get_countries() : [],
    'ship_zones' => function_exists('zen_get_country_zones')
        ? zen_get_country_zones((int)$zenxOpcShip['country_id']) : [],
    'bill_zones' => function_exists('zen_get_country_zones')
        ? zen_get_country_zones((int)$zenxOpcBill['country_id']) : [],
    'selected_payment' => $zenxOpcPostedPayment !== ''
        ? $zenxOpcPostedPayment
        : (string)($_SESSION['payment'] ?? ''),
    'social_html' => $zenxOpcLoggedIn ? '' : JnsOnePageCheckout::socialLoginHtml(),
    'errors' => $zenxOpcErrors,
    'notices' => $zenxOpcNotices,
    'state' => $zenxOpcState,
    'confirmation' => $zenxOpcConfirmation,
];

$breadcrumb->add(
    JnsOnePageCheckout::text('NAVBAR_TITLE', 'Checkout'),
    zen_href_link(FILENAME_ZENX_CHECKOUT, '', 'SSL')
);

// Quote/totals address overrides must not leak into the rest of the
// request (template, sideboxes, observers).
JnsOnePageCheckout::clearAddressOverride();

// This should be last line of the script:
$zco_notifier->notify('NOTIFY_HEADER_END_ZENX_CHECKOUT');
