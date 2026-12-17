<?php
/**
 * Tools > zenX One Page Checkout: settings and status page.
 *
 * Saves three boolean configuration keys (ZENX_OPC_ENABLED,
 * ZENX_OPC_ALLOW_GUEST, ZENX_OPC_REQUIRE_TERMS) as the strings
 * 'true' / 'false'. All POST input is scalar-validated and the save is
 * CSRF-token checked; nothing is written unless every field validates.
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
    global $db;
    $value = $on ? 'true' : 'false';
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
            . "', 'Managed on Tools > zenX One Page Checkout.', " . $groupId . ", 10, NOW())"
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

    // Each toggle is a checkbox with explicit value="1": absent means
    // off, present must be exactly the scalar '1', anything else
    // (including an array) rejects the whole save.
    $fields = [
        'enabled' => 'ZENX_OPC_ENABLED',
        'allow_guest' => 'ZENX_OPC_ALLOW_GUEST',
        'require_terms' => 'ZENX_OPC_REQUIRE_TERMS',
    ];
    $values = [];
    $valid = true;
    foreach ($fields as $field => $key) {
        $submitted = zenx_opc_post_scalar($field);
        if ($submitted === null) {
            $values[$key] = false;
        } elseif ($submitted === '1') {
            $values[$key] = true;
        } else {
            $valid = false;
        }
    }
    if (!$valid) {
        $messageStack->add_session(TEXT_ZENX_OPC_INVALID_VALUE, 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_ONE_PAGE_CHECKOUT));
    }

    foreach ($values as $key => $on) {
        zenx_opc_save($key, $on);
    }
    // Configuration is cached; make the change visible immediately.
    $db->Execute("DELETE FROM " . TABLE_DB_CACHE);
    $messageStack->add_session(TEXT_ZENX_OPC_SAVED, 'success');
    zen_redirect(zen_href_link(FILENAME_ZENX_ONE_PAGE_CHECKOUT));
}

$enabled = zenx_opc_is_on(zenx_opc_config_value('ZENX_OPC_ENABLED'));
$allowGuest = zenx_opc_is_on(zenx_opc_config_value('ZENX_OPC_ALLOW_GUEST'));
$requireTerms = zenx_opc_is_on(zenx_opc_config_value('ZENX_OPC_REQUIRE_TERMS'));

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
    <button type="submit" class="btn btn-primary"><?php echo zenx_opc_e(TEXT_ZENX_OPC_SAVE); ?></button>
  </form>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
