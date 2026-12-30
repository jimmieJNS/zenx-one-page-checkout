<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/**
 * Configuration > zenX One Page Checkout: settings and status page.
 *
 * Saves the ZENX_OPC_* configuration keys (booleans as 'true'/'false',
 * comma-separated module/customer lists, AJAX timeout, layout). All POST
 * input is scalar-validated and the save is CSRF-token checked; nothing
 * is written unless every field validates.
 */
require 'includes/application_top.php';
global $db, $messageStack;

function zenx_opc_e($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/**
 * Read a POST field as a string, or null when it is absent or was
 * submitted as an array/object (which must never be cast to string).
 */
function zenx_opc_post_scalar($key)
{
    if (!isset($_POST[$key])) {
        return null;
    }
    return is_scalar($_POST[$key]) ? (string)$_POST[$key] : false;
}

/** Current stored value of a configuration key, or null if absent. */
function zenx_opc_config_value($key)
{
    global $db;
    $row = $db->Execute(
        "SELECT configuration_value FROM " . TABLE_CONFIGURATION
        . " WHERE configuration_key = '" . zen_db_input($key) . "' LIMIT 1"
    );
    return $row->EOF ? null : (string)$row->fields['configuration_value'];
}

function zenx_opc_is_on($value)
{
    return $value === 'true' || $value === '1';
}

function zenx_opc_save($key, $on)
{
    zenx_opc_save_value($key, $on ? 'true' : 'false');
}

function zenx_opc_save_value($key, $value)
{
    global $db;
    if (zenx_opc_config_value($key) === null) {
        // Key missing (e.g. removed by hand): recreate it in our hidden
        // group (found by title), falling back to group 1 if the group
        // is gone too.
        $group = $db->Execute(
            "SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP
            . " WHERE configuration_group_title = 'zenX One Page Checkout' LIMIT 1"
        );
        $groupId = $group->EOF ? 1 : (int)$group->fields['configuration_group_id'];
        $db->Execute(
            "INSERT INTO " . TABLE_CONFIGURATION
            . " (configuration_title, configuration_key, configuration_value, configuration_description,"
            . " configuration_group_id, sort_order, date_added) VALUES ('" . zen_db_input($key) . "', '"
            . zen_db_input($key) . "', '" . $value
            . "', 'Managed on Configuration > zenX One Page Checkout.', " . $groupId . ", 10, NOW())"
        );
    } else {
        $db->Execute(
            "UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" . $value . "'"
            . " WHERE configuration_key = '" . zen_db_input($key) . "'"
        );
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = zenx_opc_post_scalar('securityToken');
    $sessionToken = isset($_SESSION['securityToken']) && is_scalar($_SESSION['securityToken'])
        ? (string)$_SESSION['securityToken'] : '';
    if ($token === null || $token === false || $sessionToken === ''
        || !hash_equals($sessionToken, $token)) {
        $messageStack->add_session(TEXT_ZENX_OPC_TOKEN_ERROR, 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_ONE_PAGE_CHECKOUT));
    }

    $action = zenx_opc_post_scalar('action');
    if ($action !== 'save') {
        $messageStack->add_session(TEXT_ZENX_OPC_INVALID_VALUE, 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_ONE_PAGE_CHECKOUT));
    }

    // Booleans are checkboxes with explicit value="1": absent means off,
    // present must be exactly '1'. Lists are comma-separated codes/IDs,
    // timeout is a non-negative integer, layout is an allow-list.
    $boolFields = [
        'enabled' => 'ZENX_OPC_ENABLED',
        'allow_guest' => 'ZENX_OPC_ALLOW_GUEST',
        'require_terms' => 'ZENX_OPC_REQUIRE_TERMS',
        'shipping_billing' => 'ZENX_OPC_ENABLE_SHIPPING_BILLING',
        'guest_email_confirmation' => 'ZENX_OPC_GUEST_EMAIL_CONFIRMATION',
        'registered_accounts' => 'ZENX_OPC_ENABLE_REGISTERED_ACCOUNTS',
        'debug' => 'ZENX_OPC_DEBUG',
    ];
    $listFields = [
        'confirmation_required' => 'ZENX_OPC_CONFIRMATION_REQUIRED',
        'methods_that_submit' => 'ZENX_OPC_PAYMENT_METHODS_THAT_SUBMIT',
        'payments_disallowed_guest' => 'ZENX_OPC_PAYMENTS_DISALLOWED_FOR_GUEST',
        'totals_disallowed_guest' => 'ZENX_OPC_ORDER_TOTALS_DISALLOWED_FOR_GUEST',
        'customers_list' => 'ZENX_OPC_ENABLE_CUSTOMERS_LIST',
        'debug_customers' => 'ZENX_OPC_DEBUG_CUSTOMERS',
        'inhouse_model_prefix' => 'ZENX_OPC_INHOUSE_MODEL_PREFIX',
    ];
    $values = [];
    $valid = true;
    foreach ($boolFields as $field => $key) {
        $submitted = zenx_opc_post_scalar($field);
        if ($submitted === null) {
            $values[$key] = 'false';
        } elseif ($submitted === '1') {
            $values[$key] = 'true';
        } else {
            $valid = false;
        }
    }
    foreach ($listFields as $field => $key) {
        $submitted = zenx_opc_post_scalar($field);
        if ($submitted === null || $submitted === false
            || !preg_match('/^[A-Za-z0-9_,\- ]*$/', $submitted)) {
            $valid = false;
        } else {
            $parts = array_values(array_filter(array_map('trim', explode(',', $submitted)), static fn($v) => $v !== ''));
            $values[$key] = implode(',', $parts);
        }
    }
    $timeout = zenx_opc_post_scalar('shipping_timeout');
    if ($timeout === null || $timeout === false || !preg_match('/^\d{1,6}$/', trim($timeout))) {
        $valid = false;
    } else {
        $values['ZENX_OPC_SHIPPING_TIMEOUT'] = (string)(int)trim($timeout);
    }
    $layout = zenx_opc_post_scalar('layout');
    if (!in_array($layout, ['split', 'single', 'reversed'], true)) {
        $valid = false;
    } else {
        $values['ZENX_OPC_LAYOUT'] = $layout;
    }
    if (!$valid) {
        $messageStack->add_session(TEXT_ZENX_OPC_INVALID_VALUE, 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_ONE_PAGE_CHECKOUT));
    }

    foreach ($values as $key => $value) {
        zenx_opc_save_value($key, $value);
    }
    // Configuration is cached; make the change visible immediately.
    $db->Execute("DELETE FROM " . TABLE_DB_CACHE);
    $messageStack->add_session(TEXT_ZENX_OPC_SAVED, 'success');
    zen_redirect(zen_href_link(FILENAME_ZENX_ONE_PAGE_CHECKOUT));
}

$enabled = zenx_opc_is_on(zenx_opc_config_value('ZENX_OPC_ENABLED'));
$allowGuest = zenx_opc_is_on(zenx_opc_config_value('ZENX_OPC_ALLOW_GUEST'));
$requireTerms = zenx_opc_is_on(zenx_opc_config_value('ZENX_OPC_REQUIRE_TERMS'));
$shippingBilling = zenx_opc_config_value('ZENX_OPC_ENABLE_SHIPPING_BILLING');
$shippingBilling = $shippingBilling === null ? true : zenx_opc_is_on($shippingBilling);
$guestEmailConfirm = zenx_opc_config_value('ZENX_OPC_GUEST_EMAIL_CONFIRMATION');
$guestEmailConfirm = $guestEmailConfirm === null ? true : zenx_opc_is_on($guestEmailConfirm);
$registeredAccounts = zenx_opc_is_on(zenx_opc_config_value('ZENX_OPC_ENABLE_REGISTERED_ACCOUNTS'));
$debug = zenx_opc_is_on(zenx_opc_config_value('ZENX_OPC_DEBUG'));
$textValues = [
    'confirmation_required' => zenx_opc_config_value('ZENX_OPC_CONFIRMATION_REQUIRED') ?? 'eway_rapid,stripepay,gps',
    'methods_that_submit' => zenx_opc_config_value('ZENX_OPC_PAYMENT_METHODS_THAT_SUBMIT') ?? 'square_webPay',
    'payments_disallowed_guest' => zenx_opc_config_value('ZENX_OPC_PAYMENTS_DISALLOWED_FOR_GUEST') ?? 'cod',
    'totals_disallowed_guest' => zenx_opc_config_value('ZENX_OPC_ORDER_TOTALS_DISALLOWED_FOR_GUEST') ?? 'ot_gv,ot_sc',
    'customers_list' => zenx_opc_config_value('ZENX_OPC_ENABLE_CUSTOMERS_LIST') ?? '',
    'debug_customers' => zenx_opc_config_value('ZENX_OPC_DEBUG_CUSTOMERS') ?? '',
    'shipping_timeout' => zenx_opc_config_value('ZENX_OPC_SHIPPING_TIMEOUT') ?? '30000',
    'inhouse_model_prefix' => zenx_opc_config_value('ZENX_OPC_INHOUSE_MODEL_PREFIX') ?? '',
];
$layout = zenx_opc_config_value('ZENX_OPC_LAYOUT') ?? 'split';
if (!in_array($layout, ['split', 'single', 'reversed'], true)) {
    $layout = 'split';
}
$boolRender = [
    ['shipping_billing', $shippingBilling, 'TEXT_ZENX_OPC_SHIPPING_BILLING', 'TEXT_ZENX_OPC_SHIPPING_BILLING_HELP'],
    ['guest_email_confirmation', $guestEmailConfirm, 'TEXT_ZENX_OPC_GUEST_EMAIL_CONFIRM', 'TEXT_ZENX_OPC_GUEST_EMAIL_CONFIRM_HELP'],
    ['registered_accounts', $registeredAccounts, 'TEXT_ZENX_OPC_REGISTERED', 'TEXT_ZENX_OPC_REGISTERED_HELP'],
    ['debug', $debug, 'TEXT_ZENX_OPC_DEBUG', 'TEXT_ZENX_OPC_DEBUG_HELP'],
];
$textRender = [
    ['confirmation_required', 'TEXT_ZENX_OPC_CONFIRMATION_REQUIRED', 'TEXT_ZENX_OPC_CONFIRMATION_REQUIRED_HELP'],
    ['methods_that_submit', 'TEXT_ZENX_OPC_METHODS_THAT_SUBMIT', 'TEXT_ZENX_OPC_METHODS_THAT_SUBMIT_HELP'],
    ['payments_disallowed_guest', 'TEXT_ZENX_OPC_PAYMENTS_DISALLOWED_GUEST', 'TEXT_ZENX_OPC_PAYMENTS_DISALLOWED_GUEST_HELP'],
    ['totals_disallowed_guest', 'TEXT_ZENX_OPC_TOTALS_DISALLOWED_GUEST', 'TEXT_ZENX_OPC_TOTALS_DISALLOWED_GUEST_HELP'],
    ['shipping_timeout', 'TEXT_ZENX_OPC_TIMEOUT', 'TEXT_ZENX_OPC_TIMEOUT_HELP'],
    ['customers_list', 'TEXT_ZENX_OPC_CUSTOMERS_LIST', 'TEXT_ZENX_OPC_CUSTOMERS_LIST_HELP'],
    ['debug_customers', 'TEXT_ZENX_OPC_DEBUG_CUSTOMERS', 'TEXT_ZENX_OPC_DEBUG_CUSTOMERS_HELP'],
    ['inhouse_model_prefix', 'TEXT_ZENX_OPC_INHOUSE_PREFIX', 'TEXT_ZENX_OPC_INHOUSE_PREFIX_HELP'],
];

// Another one-page checkout (e.g. Lat9's One-Page Checkout) announces
// itself with the CHECKOUT_ONE_ENABLED configuration key.
$lat9Value = zenx_opc_config_value('CHECKOUT_ONE_ENABLED');
$lat9Detected = $lat9Value !== null || defined('CHECKOUT_ONE_ENABLED');
if ($lat9Value === null && defined('CHECKOUT_ONE_ENABLED')) {
    $lat9Value = (string)CHECKOUT_ONE_ENABLED;
}
$lat9On = $lat9Detected && zenx_opc_is_on($lat9Value);

$catalogBase = defined('HTTP_CATALOG_SERVER') && HTTP_CATALOG_SERVER !== ''
    ? HTTP_CATALOG_SERVER : HTTP_SERVER;
$testUrl = rtrim((string)$catalogBase, '/') . '/' . ltrim((string)DIR_WS_CATALOG, '/')
    . 'index.php?main_page=zenx_checkout';
$token = isset($_SESSION['securityToken']) && is_scalar($_SESSION['securityToken'])
    ? (string)$_SESSION['securityToken'] : '';

?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zxopc{--zx-card:#fff;--zx-text:#1c2b3a;--zx-muted:#5b6b7b;--zx-border:#cfdbe6;--zx-head:#eef4fa;--zx-accent:#1769c2;--zx-input:#fff}
.zxopc h1{margin-bottom:8px;color:var(--zx-text)}
.zxopc-badges{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px}
.zxopc-badge{display:inline-block;padding:3px 11px;border-radius:999px;font-weight:700;font-size:12px;border:1px solid var(--zx-border);background:var(--zx-head);color:var(--zx-text)}
.zxopc-badge.on{background:#e9f9ef;color:#147a39;border-color:#1a9e4b}
.zxopc-badge.off{background:#eef2f6;color:#43586b}
.zxopc-badge.warn{background:#fff4e5;color:#92400e;border-color:#d97706}
.zxopc-card{background:var(--zx-card);color:var(--zx-text);border:1px solid var(--zx-border);border-radius:10px;padding:14px 16px;margin:0 0 14px}
.zxopc-card p{color:var(--zx-text)}
.zxopc-toolbar{position:sticky;top:0;z-index:30;background:var(--zx-card);border:1px solid var(--zx-border);border-radius:10px;padding:10px 12px;margin:0 0 14px;box-shadow:0 2px 8px rgba(0,0,0,.08)}
.zxopc-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 10px}
.zxopc-tab{appearance:none;border:1px solid var(--zx-accent);background:var(--zx-card);color:var(--zx-accent);border-radius:999px;padding:7px 15px;font-weight:700;cursor:pointer}
.zxopc-tab:hover{background:var(--zx-head)}
.zxopc-tab.active{background:var(--zx-accent);color:#fff}
.zxopc-tools{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.zxopc-tools input[type=search]{flex:1 1 220px;max-width:420px;padding:7px 10px;border:1px solid var(--zx-border);border-radius:8px;background:var(--zx-input);color:var(--zx-text)}
.zxopc-unsaved{display:none;font-weight:700;color:#92400e}
.zxopc-unsaved.show{display:inline}
.zxopc-pane{display:none}
.zxopc-pane.active{display:block}
.zxopc.show-all .zxopc-pane{display:block}
.zxopc h2.zxopc-sec{font-size:17px;margin:0 0 4px;padding:8px 12px;background:var(--zx-head);color:var(--zx-text);border:1px solid var(--zx-border);border-radius:8px}
.zxopc-sec-help{color:var(--zx-muted);margin:8px 2px 12px}
.zxopc-row{display:grid;grid-template-columns:290px 1fr;gap:8px 18px;padding:10px 2px;border-bottom:1px solid var(--zx-border);align-items:start}
.zxopc-row:last-child{border-bottom:0}
.zxopc-label{font-weight:700;color:var(--zx-text)}
.zxopc-help{display:block;font-weight:400;color:var(--zx-muted);font-size:12px;margin-top:3px;line-height:1.45}
.zxopc-field input[type=text],.zxopc-field select{width:100%;max-width:640px;padding:7px 9px;border:1px solid var(--zx-border);border-radius:8px;background:var(--zx-input);color:var(--zx-text)}
.zxopc-field label{font-weight:400;color:var(--zx-text);margin-right:14px}
.zxopc-field code{word-break:break-all}
.zxopc-empty{display:none}
@media(max-width:760px){.zxopc-row{grid-template-columns:1fr}}
@media (prefers-color-scheme:dark){
.zxopc{--zx-card:#232b35;--zx-text:#e8eef5;--zx-muted:#a9b8c7;--zx-border:#3d4c5e;--zx-head:#2b3644;--zx-accent:#5b9bd9;--zx-input:#1b222c}
.zxopc-badge.on{background:#14301f;color:#7ee2a3;border-color:#1a9e4b}
.zxopc-badge.off{background:#2b3644;color:#c3d2e0}
.zxopc-badge.warn{background:#3a2a12;color:#f5c177;border-color:#d97706}
.zxopc-tab.active{background:#2f6fb3;color:#fff}
.zxopc-unsaved{color:#f5c177}
}
html[data-theme="dark"] .zxopc,body.dark .zxopc{--zx-card:#232b35;--zx-text:#e8eef5;--zx-muted:#a9b8c7;--zx-border:#3d4c5e;--zx-head:#2b3644;--zx-accent:#5b9bd9;--zx-input:#1b222c}
html[data-theme="dark"] .zxopc .zxopc-badge.on,body.dark .zxopc .zxopc-badge.on{background:#14301f;color:#7ee2a3}
html[data-theme="dark"] .zxopc .zxopc-badge.warn,body.dark .zxopc .zxopc-badge.warn{background:#3a2a12;color:#f5c177}
html[data-theme="dark"] .zxopc .zxopc-tab.active,body.dark .zxopc .zxopc-tab.active{background:#2f6fb3;color:#fff}
</style>
<noscript><style>.zxopc-pane{display:block}</style></noscript>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid zxopc" id="zxopcWrap">
  <h1><?php echo zenx_opc_e(HEADING_TITLE_ZENX_OPC); ?> <span class="zxopc-badge">v1.0.16</span></h1>
  <div class="zxopc-badges">
    <span class="zxopc-badge <?php echo $enabled ? 'on' : 'off'; ?>">One page checkout <?php echo $enabled ? 'ON' : 'off'; ?></span>
    <span class="zxopc-badge <?php echo $allowGuest ? 'on' : 'off'; ?>">Guest checkout <?php echo $allowGuest ? 'ON' : 'off'; ?></span>
    <span class="zxopc-badge <?php echo $requireTerms ? 'on' : 'off'; ?>">Terms <?php echo $requireTerms ? 'required' : 'not required'; ?></span>
    <span class="zxopc-badge">Layout: <?php echo zenx_opc_e($layout); ?></span>
    <span class="zxopc-badge <?php echo $debug ? 'warn' : 'off'; ?>">Debug <?php echo $debug ? 'ON' : 'off'; ?></span>
    <?php if ($lat9On) : ?><span class="zxopc-badge warn">Another one-page checkout is ON</span><?php endif; ?>
  </div>
  <div class="zxopc-card"><p style="margin:0"><?php echo zenx_opc_e(TEXT_ZENX_OPC_INTRO); ?></p></div>

  <div class="zxopc-toolbar">
    <nav class="zxopc-tabs" role="tablist" aria-label="One Page Checkout sections">
      <button type="button" class="zxopc-tab" role="tab" data-zxopc-tab="status">Status &amp; Test</button>
      <button type="button" class="zxopc-tab" role="tab" data-zxopc-tab="checkout">Checkout &amp; Guests</button>
      <button type="button" class="zxopc-tab" role="tab" data-zxopc-tab="payment">Payment &amp; Guest Rules</button>
      <button type="button" class="zxopc-tab" role="tab" data-zxopc-tab="advanced">Access &amp; Debug</button>
      <button type="button" class="zxopc-tab" role="tab" data-zxopc-tab="help">Help</button>
    </nav>
    <div class="zxopc-tools">
      <input type="search" id="zxopcSearch" placeholder="Search settings…" aria-label="Search settings">
      <button type="button" class="btn btn-default" id="zxopcExpand">Expand all</button>
      <button type="button" class="btn btn-default" id="zxopcCollapse" style="display:none">Collapse to tabs</button>
      <span class="zxopc-unsaved" id="zxopcUnsaved">Unsaved changes</span>
      <button type="submit" form="zxopcSettingsForm" class="btn btn-primary" style="margin-left:auto"><?php echo zenx_opc_e(TEXT_ZENX_OPC_SAVE); ?></button>
    </div>
  </div>

  <form id="zxopcSettingsForm" method="post" action="<?php echo zenx_opc_e(zen_href_link(FILENAME_ZENX_ONE_PAGE_CHECKOUT)); ?>">
    <input type="hidden" name="securityToken" value="<?php echo zenx_opc_e($token); ?>">
    <input type="hidden" name="action" value="save">

    <section class="zxopc-pane zxopc-card" id="status" role="tabpanel">
      <h2 class="zxopc-sec"><?php echo zenx_opc_e(TEXT_ZENX_OPC_STATUS_HEADING); ?></h2>
      <p class="zxopc-sec-help">Where the checkout stands right now, and the test page to try it on.</p>
      <div class="zxopc-row">
        <div class="zxopc-label">Checkout status<span class="zxopc-help"><?php echo zenx_opc_e(TEXT_ZENX_OPC_ENABLED_HELP); ?></span></div>
        <div class="zxopc-field">
          <?php if ($enabled) : ?>
            <div class="alert alert-success"><?php echo zenx_opc_e(TEXT_ZENX_OPC_STATUS_ON); ?></div>
          <?php else : ?>
            <div class="alert alert-info"><?php echo zenx_opc_e(TEXT_ZENX_OPC_STATUS_OFF); ?></div>
          <?php endif; ?>
          <?php if ($lat9On) : ?>
            <div class="alert alert-warning"><?php echo zenx_opc_e(TEXT_ZENX_OPC_LAT9_DETECTED_ON); ?></div>
          <?php elseif ($lat9Detected) : ?>
            <div class="alert alert-info"><?php echo zenx_opc_e(TEXT_ZENX_OPC_LAT9_DETECTED_OFF); ?></div>
          <?php endif; ?>
          <?php if ($allowGuest && !$enabled) : ?>
            <div class="alert alert-info"><?php echo zenx_opc_e(TEXT_ZENX_OPC_GUEST_WHILE_OFF); ?></div>
          <?php endif; ?>
        </div>
      </div>
      <div class="zxopc-row">
        <div class="zxopc-label">Test checkout<span class="zxopc-help"><?php echo zenx_opc_e(TEXT_ZENX_OPC_TEST_HELP); ?></span></div>
        <div class="zxopc-field">
          <a class="btn btn-default" href="<?php echo zenx_opc_e($testUrl); ?>" target="_blank" rel="noopener"><?php echo zenx_opc_e(TEXT_ZENX_OPC_TEST_LINK); ?></a><br>
          <code><?php echo zenx_opc_e($testUrl); ?></code>
        </div>
      </div>
    </section>

    <section class="zxopc-pane zxopc-card" id="checkout" role="tabpanel">
      <h2 class="zxopc-sec">Checkout &amp; guests</h2>
      <p class="zxopc-sec-help">Turn the one page checkout on, and how guests and addresses work on it.</p>
      <div class="zxopc-row">
        <div class="zxopc-label"><?php echo zenx_opc_e(TEXT_ZENX_OPC_ENABLED); ?><span class="zxopc-help"><?php echo zenx_opc_e(TEXT_ZENX_OPC_ENABLED_HELP); ?></span></div>
        <div class="zxopc-field"><label><input type="checkbox" name="enabled" value="1"<?php echo $enabled ? ' checked' : ''; ?>> <?php echo zenx_opc_e(TEXT_ZENX_OPC_ENABLED); ?></label></div>
      </div>
      <div class="zxopc-row">
        <div class="zxopc-label"><?php echo zenx_opc_e(TEXT_ZENX_OPC_ALLOW_GUEST); ?><span class="zxopc-help"><?php echo zenx_opc_e(TEXT_ZENX_OPC_ALLOW_GUEST_HELP); ?></span></div>
        <div class="zxopc-field"><label><input type="checkbox" name="allow_guest" value="1"<?php echo $allowGuest ? ' checked' : ''; ?>> <?php echo zenx_opc_e(TEXT_ZENX_OPC_ALLOW_GUEST); ?></label></div>
      </div>
      <div class="zxopc-row">
        <div class="zxopc-label"><?php echo zenx_opc_e(TEXT_ZENX_OPC_REQUIRE_TERMS); ?><span class="zxopc-help"><?php echo zenx_opc_e(TEXT_ZENX_OPC_REQUIRE_TERMS_HELP); ?></span></div>
        <div class="zxopc-field"><label><input type="checkbox" name="require_terms" value="1"<?php echo $requireTerms ? ' checked' : ''; ?>> <?php echo zenx_opc_e(TEXT_ZENX_OPC_REQUIRE_TERMS); ?></label></div>
      </div>
      <?php foreach (array_slice($boolRender, 0, 3) as [$field, $on, $label, $help]) : ?>
      <div class="zxopc-row">
        <div class="zxopc-label"><?php echo zenx_opc_e(constant($label)); ?><span class="zxopc-help"><?php echo zenx_opc_e(constant($help)); ?></span></div>
        <div class="zxopc-field"><label><input type="checkbox" name="<?php echo zenx_opc_e($field); ?>" value="1"<?php echo $on ? ' checked' : ''; ?>> <?php echo zenx_opc_e(constant($label)); ?></label></div>
      </div>
      <?php endforeach; ?>
      <div class="zxopc-row">
        <div class="zxopc-label"><label for="zenx-opc-layout"><?php echo zenx_opc_e(TEXT_ZENX_OPC_LAYOUT); ?></label><span class="zxopc-help"><?php echo zenx_opc_e(TEXT_ZENX_OPC_LAYOUT_HELP); ?></span></div>
        <div class="zxopc-field">
          <select id="zenx-opc-layout" name="layout" class="form-control">
            <?php foreach (['split', 'single', 'reversed'] as $option) : ?>
            <option value="<?php echo zenx_opc_e($option); ?>"<?php echo $layout === $option ? ' selected' : ''; ?>><?php echo zenx_opc_e(ucfirst($option)); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
    </section>

    <section class="zxopc-pane zxopc-card" id="payment" role="tabpanel">
      <h2 class="zxopc-sec">Payment &amp; guest rules</h2>
      <p class="zxopc-sec-help">Comma-separated payment / order-total module codes. These decide which methods stop on confirmation, which submit themselves, and what guests may not use.</p>
      <?php foreach (array_slice($textRender, 0, 4) as [$field, $label, $help]) : ?>
      <div class="zxopc-row">
        <div class="zxopc-label"><label for="zenx-opc-<?php echo zenx_opc_e($field); ?>"><?php echo zenx_opc_e(constant($label)); ?></label><span class="zxopc-help"><?php echo zenx_opc_e(constant($help)); ?></span></div>
        <div class="zxopc-field"><input type="text" id="zenx-opc-<?php echo zenx_opc_e($field); ?>" name="<?php echo zenx_opc_e($field); ?>" class="form-control" value="<?php echo zenx_opc_e($textValues[$field]); ?>"></div>
      </div>
      <?php endforeach; ?>
    </section>

    <section class="zxopc-pane zxopc-card" id="advanced" role="tabpanel">
      <h2 class="zxopc-sec">Access &amp; debug</h2>
      <p class="zxopc-sec-help">Who may use the one page checkout, in-house job handling, the totals-refresh time-out, and debug logging.</p>
      <?php foreach ([$textRender[5], $textRender[7], $textRender[4]] as [$field, $label, $help]) : ?>
      <div class="zxopc-row">
        <div class="zxopc-label"><label for="zenx-opc-<?php echo zenx_opc_e($field); ?>"><?php echo zenx_opc_e(constant($label)); ?></label><span class="zxopc-help"><?php echo zenx_opc_e(constant($help)); ?></span></div>
        <div class="zxopc-field"><input type="text" id="zenx-opc-<?php echo zenx_opc_e($field); ?>" name="<?php echo zenx_opc_e($field); ?>" class="form-control" value="<?php echo zenx_opc_e($textValues[$field]); ?>"></div>
      </div>
      <?php endforeach; ?>
      <?php [$field, $on, $label, $help] = $boolRender[3]; ?>
      <div class="zxopc-row">
        <div class="zxopc-label"><?php echo zenx_opc_e(constant($label)); ?><span class="zxopc-help"><?php echo zenx_opc_e(constant($help)); ?></span></div>
        <div class="zxopc-field"><label><input type="checkbox" name="<?php echo zenx_opc_e($field); ?>" value="1"<?php echo $on ? ' checked' : ''; ?>> <?php echo zenx_opc_e(constant($label)); ?></label></div>
      </div>
      <?php [$field, $label, $help] = $textRender[6]; ?>
      <div class="zxopc-row">
        <div class="zxopc-label"><label for="zenx-opc-<?php echo zenx_opc_e($field); ?>"><?php echo zenx_opc_e(constant($label)); ?></label><span class="zxopc-help"><?php echo zenx_opc_e(constant($help)); ?></span></div>
        <div class="zxopc-field"><input type="text" id="zenx-opc-<?php echo zenx_opc_e($field); ?>" name="<?php echo zenx_opc_e($field); ?>" class="form-control" value="<?php echo zenx_opc_e($textValues[$field]); ?>"></div>
      </div>
    </section>

    <section class="zxopc-pane zxopc-card" id="help" role="tabpanel">
      <h2 class="zxopc-sec">Help</h2>
      <p class="zxopc-sec-help">Enable, test, switch over, and roll back — from INSTRUCTIONS.md.</p>
      <div class="zxopc-row">
        <div class="zxopc-label">Enable and test<span class="zxopc-help">Installing changes nothing for shoppers; the checkout is disabled by default.</span></div>
        <div class="zxopc-field"><p style="margin:0">Tick <strong>Enable one page checkout</strong> on the Checkout &amp; Guests tab and save, then open the test URL on the Status &amp; Test tab with a product in your cart, signed in as a test customer. Place a complete test order end to end before pointing shoppers at it.</p></div>
      </div>
      <div class="zxopc-row">
        <div class="zxopc-label">Switching from another one-page checkout<span class="zxopc-help">Never run both as the shopper-facing checkout at the same time.</span></div>
        <div class="zxopc-field"><p style="margin:0">If another one-page checkout is installed, the Status tab warns you. Test this checkout first with the other one still enabled; only when testing passes, point your checkout links at <code>index.php?main_page=zenx_checkout</code> and disable the other checkout. Keep it installed until you are sure you will not switch back.</p></div>
      </div>
      <div class="zxopc-row">
        <div class="zxopc-label">Rollback<span class="zxopc-help">No files need to be removed and no orders are affected.</span></div>
        <div class="zxopc-field"><p style="margin:0">Untick <strong>Enable one page checkout</strong>, save, and point your checkout links back to the standard checkout (or re-enable the previous one-page checkout). Orders already placed stay in Admin &gt; Customers &gt; Orders either way.</p></div>
      </div>
      <div class="zxopc-row">
        <div class="zxopc-label">Guest checkout<span class="zxopc-help">Guest orders have no account for order-status lookups or reorders.</span></div>
        <div class="zxopc-field"><p style="margin:0">Guest checkout only takes effect while the one page checkout is enabled. Payment and credit methods guests may not use are set on the Payment &amp; Guest Rules tab.</p></div>
      </div>
    </section>

    <p class="zxopc-empty" id="zxopcNoMatch">No settings match that search.</p>
    <button type="submit" class="btn btn-primary"><?php echo zenx_opc_e(TEXT_ZENX_OPC_SAVE); ?></button>
  </form>
</div>
<script>
(function(){
  var wrap=document.getElementById('zxopcWrap');
  var tabs=[].slice.call(document.querySelectorAll('.zxopc-tab'));
  var panes=[].slice.call(document.querySelectorAll('.zxopc-pane'));
  var search=document.getElementById('zxopcSearch');
  var expandBtn=document.getElementById('zxopcExpand');
  var collapseBtn=document.getElementById('zxopcCollapse');
  var current='status';
  function show(id){
    if(!panes.some(function(p){return p.id===id;})) id='status';
    current=id;
    wrap.classList.remove('show-all');
    expandBtn.style.display=''; collapseBtn.style.display='none';
    panes.forEach(function(p){p.style.display='';p.classList.toggle('active',p.id===id);});
    tabs.forEach(function(t){var on=t.getAttribute('data-zxopc-tab')===id;t.classList.toggle('active',on);t.setAttribute('aria-selected',on?'true':'false');});
  }
  tabs.forEach(function(t){t.addEventListener('click',function(){
    var id=t.getAttribute('data-zxopc-tab');
    if(search.value){search.value='';applySearch('');}
    if(history.replaceState) history.replaceState(null,'','#'+id); else location.hash=id;
    show(id);
  });});
  expandBtn.addEventListener('click',function(){
    wrap.classList.add('show-all');
    panes.forEach(function(p){p.classList.add('active');});
    expandBtn.style.display='none'; collapseBtn.style.display='';
  });
  collapseBtn.addEventListener('click',function(){show(current);});
  function applySearch(q){
    q=(q||'').trim().toLowerCase();
    var rows=[].slice.call(document.querySelectorAll('.zxopc-row'));
    if(!q){
      rows.forEach(function(r){r.style.display='';});
      document.getElementById('zxopcNoMatch').style.display='none';
      show(current);
      return;
    }
    wrap.classList.add('show-all');
    expandBtn.style.display='none'; collapseBtn.style.display='';
    var any=false;
    panes.forEach(function(p){
      var hit=false;
      [].slice.call(p.querySelectorAll('.zxopc-row')).forEach(function(r){
        var m=r.textContent.toLowerCase().indexOf(q)>-1;
        r.style.display=m?'':'none';
        if(m) hit=true;
      });
      var headHit=(p.querySelector('.zxopc-sec')||{textContent:''}).textContent.toLowerCase().indexOf(q)>-1;
      if(headHit){hit=true;[].slice.call(p.querySelectorAll('.zxopc-row')).forEach(function(r){r.style.display='';});}
      p.classList.toggle('active',hit);
      p.style.display=hit?'':'none';
      if(hit) any=true;
    });
    document.getElementById('zxopcNoMatch').style.display=any?'none':'block';
  }
  search.addEventListener('input',function(){
    if(!search.value.trim()){panes.forEach(function(p){p.style.display='';});}
    applySearch(search.value);
  });
  var form=document.getElementById('zxopcSettingsForm');
  var dirty=false;
  function markDirty(){dirty=true;document.getElementById('zxopcUnsaved').classList.add('show');}
  form.addEventListener('input',markDirty);
  form.addEventListener('change',markDirty);
  form.addEventListener('submit',function(){dirty=false;});
  window.addEventListener('beforeunload',function(e){if(dirty){e.preventDefault();e.returnValue='';}});
  window.addEventListener('hashchange',function(){show(location.hash.replace('#',''));});
  show(location.hash.replace('#',''));
})();
</script>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
