<?php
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
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid">
  <h1><?php echo zenx_opc_e(HEADING_TITLE_ZENX_OPC); ?></h1>
  <p><?php echo zenx_opc_e(TEXT_ZENX_OPC_INTRO); ?></p>

  <h2><?php echo zenx_opc_e(TEXT_ZENX_OPC_STATUS_HEADING); ?></h2>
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
  <p>
    <a class="btn btn-default" href="<?php echo zenx_opc_e($testUrl); ?>"
       target="_blank" rel="noopener"><?php echo zenx_opc_e(TEXT_ZENX_OPC_TEST_LINK); ?></a><br>
    <code><?php echo zenx_opc_e($testUrl); ?></code>
  </p>
  <p class="help-block"><?php echo zenx_opc_e(TEXT_ZENX_OPC_TEST_HELP); ?></p>

  <form method="post" action="<?php echo zenx_opc_e(zen_href_link(FILENAME_ZENX_ONE_PAGE_CHECKOUT)); ?>">
    <input type="hidden" name="securityToken" value="<?php echo zenx_opc_e($token); ?>">
    <input type="hidden" name="action" value="save">
    <div class="checkbox">
      <label>
        <input type="checkbox" name="enabled" value="1"<?php echo $enabled ? ' checked' : ''; ?>>
        <strong><?php echo zenx_opc_e(TEXT_ZENX_OPC_ENABLED); ?></strong>
      </label>
      <p class="help-block"><?php echo zenx_opc_e(TEXT_ZENX_OPC_ENABLED_HELP); ?></p>
    </div>
    <div class="checkbox">
      <label>
        <input type="checkbox" name="allow_guest" value="1"<?php echo $allowGuest ? ' checked' : ''; ?>>
        <strong><?php echo zenx_opc_e(TEXT_ZENX_OPC_ALLOW_GUEST); ?></strong>
      </label>
      <p class="help-block"><?php echo zenx_opc_e(TEXT_ZENX_OPC_ALLOW_GUEST_HELP); ?></p>
    </div>
    <div class="checkbox">
      <label>
        <input type="checkbox" name="require_terms" value="1"<?php echo $requireTerms ? ' checked' : ''; ?>>
        <strong><?php echo zenx_opc_e(TEXT_ZENX_OPC_REQUIRE_TERMS); ?></strong>
      </label>
      <p class="help-block"><?php echo zenx_opc_e(TEXT_ZENX_OPC_REQUIRE_TERMS_HELP); ?></p>
    </div>
    <?php foreach ($boolRender as [$field, $on, $label, $help]) : ?>
    <div class="checkbox">
      <label>
        <input type="checkbox" name="<?php echo zenx_opc_e($field); ?>" value="1"<?php echo $on ? ' checked' : ''; ?>>
        <strong><?php echo zenx_opc_e(constant($label)); ?></strong>
      </label>
      <p class="help-block"><?php echo zenx_opc_e(constant($help)); ?></p>
    </div>
    <?php endforeach; ?>
    <div class="form-group">
      <label for="zenx-opc-layout"><strong><?php echo zenx_opc_e(TEXT_ZENX_OPC_LAYOUT); ?></strong></label>
      <select id="zenx-opc-layout" name="layout" class="form-control">
        <?php foreach (['split', 'single', 'reversed'] as $option) : ?>
        <option value="<?php echo zenx_opc_e($option); ?>"<?php echo $layout === $option ? ' selected' : ''; ?>><?php echo zenx_opc_e(ucfirst($option)); ?></option>
        <?php endforeach; ?>
      </select>
      <p class="help-block"><?php echo zenx_opc_e(TEXT_ZENX_OPC_LAYOUT_HELP); ?></p>
    </div>
    <?php foreach ($textRender as [$field, $label, $help]) : ?>
    <div class="form-group">
      <label for="zenx-opc-<?php echo zenx_opc_e($field); ?>"><strong><?php echo zenx_opc_e(constant($label)); ?></strong></label>
      <input type="text" id="zenx-opc-<?php echo zenx_opc_e($field); ?>"
             name="<?php echo zenx_opc_e($field); ?>" class="form-control"
             value="<?php echo zenx_opc_e($textValues[$field]); ?>">
      <p class="help-block"><?php echo zenx_opc_e(constant($help)); ?></p>
    </div>
    <?php endforeach; ?>
    <button type="submit" class="btn btn-primary"><?php echo zenx_opc_e(TEXT_ZENX_OPC_SAVE); ?></button>
  </form>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
