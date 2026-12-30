<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX One Page Checkout installer.
 *
 * Creates a hidden configuration group holding the checkout settings
 * (stored as the strings 'true' / 'false', matching Zen Cart core
 * convention, e.g. CHECKOUT_ONE_ENABLED) and registers the admin page
 * Configuration > zenX One Page Checkout. Everything defaults to OFF: installing
 * this plugin changes nothing for shoppers until the store owner enables
 * it on that page.
 *
 * Upgrade-safe: existing configuration values are never overwritten, and
 * the admin page registration is rebuilt idempotently. Uninstall removes
 * the configuration keys, the (then empty) configuration group, and the
 * admin page registration. No orders, customers or other store data are
 * touched in either direction.
 */
class ScriptedInstaller extends ScriptedInstallBase
{

    /** ScriptedInstallHelpers (addConfigurationKey/deleteConfigurationKeys)
     *  arrived in Zen Cart 2.0.1; on 2.0.0 do the same work directly. */
    private function zenxAddConfigurationKey(string $key, array $properties): void
    {
        if (method_exists($this, 'addConfigurationKey')) {
            $this->addConfigurationKey($key, $properties);
            return;
        }
        global $db;
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION
            : (defined('DB_PREFIX') ? (string)DB_PREFIX : '') . 'configuration';
        $exists = $db->Execute("SELECT configuration_id FROM " . $configTable
            . " WHERE configuration_key = '" . $db->prepare_input($key) . "' LIMIT 1");
        if (!$exists->EOF) return;
        $data = ['configuration_key' => $key, 'date_added' => 'now()'];
        foreach (['configuration_title', 'configuration_value', 'configuration_description',
                  'configuration_group_id', 'sort_order', 'use_function', 'set_function',
                  'val_function'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform($configTable, $data);
    }

    private function zenxDeleteConfigurationKeys(array $keys): void
    {
        if (method_exists($this, 'deleteConfigurationKeys')) {
            $this->deleteConfigurationKeys($keys);
            return;
        }
        if (empty($keys)) return;
        global $db;
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION
            : (defined('DB_PREFIX') ? (string)DB_PREFIX : '') . 'configuration';
        $list = implode("','", array_map(static fn ($v) => $db->prepare_input((string)$v), $keys));
        $db->Execute("DELETE FROM " . $configTable
            . " WHERE configuration_key IN ('" . $list . "')");
    }
    /** Preferred hidden configuration group id (next free zenX slot). */
    private const GROUP_ID = 909;
    private const GROUP_TITLE = 'zenX One Page Checkout';
    private const PAGE_KEY = 'configZenxOnePageCheckout';
    /** Pre-v1.0.2 Tools-menu page key, migrated on install/upgrade. */
    private const OLD_PAGE_KEY = 'toolsZenxOnePageCheckout';

    public static function settingDefs()
    {
        // key => [title, default, description]
        return [
            'ZENX_OPC_ENABLED' => [
                'zenX One Page Checkout Enabled',
                'false',
                'Managed on Configuration > zenX One Page Checkout. When false, the zenx_checkout page is unavailable and the standard checkout is used.',
            ],
            'ZENX_OPC_ALLOW_GUEST' => [
                'Allow Guest Checkout',
                'false',
                'Managed on Configuration > zenX One Page Checkout. When true, shoppers may check out without creating an account (only takes effect while the one page checkout is enabled).',
            ],
            'ZENX_OPC_REQUIRE_TERMS' => [
                'Require Terms Acceptance',
                'false',
                'Managed on Configuration > zenX One Page Checkout. When true, the shopper must tick the terms checkbox before the order can be placed.',
            ],
            'ZENX_OPC_ENABLE_SHIPPING_BILLING' => [
                'Enable Shipping = Billing',
                'true',
                'Managed on Configuration > zenX One Page Checkout. When true, shoppers can tick Same as shipping address for billing.',
            ],
            'ZENX_OPC_GUEST_EMAIL_CONFIRMATION' => [
                'Guest Checkout: Require Email Confirmation',
                'true',
                'Managed on Configuration > zenX One Page Checkout. Guests must re-enter their email address and it must match.',
            ],
            'ZENX_OPC_ENABLE_REGISTERED_ACCOUNTS' => [
                'Enable Account Registration',
                'false',
                'Managed on Configuration > zenX One Page Checkout. When true, a Create Account option is shown to guests on the checkout page.',
            ],
            'ZENX_OPC_CONFIRMATION_REQUIRED' => [
                'Payment Methods Requiring Confirmation',
                'eway_rapid,stripepay,gps',
                'Managed on Configuration > zenX One Page Checkout. Comma-separated payment module codes that always stop on the confirmation step instead of auto-submitting.',
            ],
            'ZENX_OPC_PAYMENT_METHODS_THAT_SUBMIT' => [
                'Payment Methods Handling Form Submittal',
                'square_webPay',
                'Managed on Configuration > zenX One Page Checkout. Comma-separated payment module codes whose own JavaScript submits the confirmation form; zenX never auto-submits for them.',
            ],
            'ZENX_OPC_PAYMENTS_DISALLOWED_FOR_GUEST' => [
                'Guest Checkout: Disallowed Payment Methods',
                'cod',
                'Managed on Configuration > zenX One Page Checkout. Comma-separated payment module codes hidden from, and rejected for, guest shoppers.',
            ],
            'ZENX_OPC_ORDER_TOTALS_DISALLOWED_FOR_GUEST' => [
                'Guest Checkout: Disallowed Credit Order-Totals',
                'ot_gv,ot_sc',
                'Managed on Configuration > zenX One Page Checkout. Comma-separated credit-class order-total codes hidden from, and rejected for, guest shoppers.',
            ],
            'ZENX_OPC_SHIPPING_TIMEOUT' => [
                'Update Shipping AJAX Time-out (ms)',
                '30000',
                'Managed on Configuration > zenX One Page Checkout. Milliseconds before a shipping/totals AJAX refresh is aborted; 0 disables the timeout.',
            ],
            'ZENX_OPC_LAYOUT' => [
                'Checkout Layout',
                'split',
                'Managed on Configuration > zenX One Page Checkout. split, single or reversed.',
            ],
            'ZENX_OPC_ENABLE_CUSTOMERS_LIST' => [
                'Enable: Customer List',
                '',
                'Managed on Configuration > zenX One Page Checkout. Optional comma-separated customer IDs; when set, only those customers get the one-page checkout.',
            ],
            'ZENX_OPC_DEBUG' => [
                'Enable One-Page Checkout Debug',
                'false',
                'Managed on Configuration > zenX One Page Checkout. Logs checkout actions/errors (never payment details) to logs/zenx_opc_debug.log.',
            ],
            'ZENX_OPC_INHOUSE_MODEL_PREFIX' => [
                'In-House Job Product Model Prefix',
                '',
                'Optional. When set (e.g. INST-), a cart containing a product whose model starts with this prefix is treated as an in-house/installation job: the address section is labelled Job site address and the method section Delivery method instead of Shipping. Blank (default) disables this. A labor-only (virtual) cart already hides the shipping-method section.',
            ],
            'ZENX_OPC_DEBUG_CUSTOMERS' => [
                'Debug: Customer List',
                '',
                'Managed on Configuration > zenX One Page Checkout. Optional comma-separated customer IDs; when set, debug logging only applies to those customers.',
            ],
        ];
    }

    /**
     * Resolve the hidden configuration group id, creating the group if
     * needed. Prefers GROUP_ID, but if that id is already taken by an
     * unrelated group (possible on stores with other plugins), a new
     * group is allocated instead of hijacking the existing one.
     */
    private function resolveGroupId()
    {
        global $db;

        $byTitle = $db->Execute(
            "SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP
            . " WHERE configuration_group_title = '" . zen_db_input(self::GROUP_TITLE) . "' LIMIT 1"
        );
        if (!$byTitle->EOF) {
            $groupId = (int)$byTitle->fields['configuration_group_id'];
            $db->Execute(
                "UPDATE " . TABLE_CONFIGURATION_GROUP
                . " SET configuration_group_description = 'One page checkout settings (Configuration > zenX One Page Checkout)', visible = 0"
                . " WHERE configuration_group_id = " . $groupId
            );
            return $groupId;
        }

        $byId = $db->Execute(
            "SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP
            . " WHERE configuration_group_id = " . self::GROUP_ID . " LIMIT 1"
        );
        if ($byId->EOF) {
            $db->Execute(
                "INSERT INTO " . TABLE_CONFIGURATION_GROUP
                . " (configuration_group_id, configuration_group_title, configuration_group_description, sort_order, visible)"
                . " VALUES (" . self::GROUP_ID . ", '" . zen_db_input(self::GROUP_TITLE) . "',"
                . " 'One page checkout settings (Configuration > zenX One Page Checkout)', " . self::GROUP_ID . ", 0)"
            );
            return self::GROUP_ID;
        }

        // Preferred id is taken by something else: allocate a fresh group.
        $db->Execute(
            "INSERT INTO " . TABLE_CONFIGURATION_GROUP
            . " (configuration_group_title, configuration_group_description, sort_order, visible)"
            . " VALUES ('" . zen_db_input(self::GROUP_TITLE) . "',"
            . " 'One page checkout settings (Configuration > zenX One Page Checkout)', " . self::GROUP_ID . ", 0)"
        );
        return (int)$db->insert_ID();
    }

    private function installSettings()
    {
        global $db;

        $groupId = $this->resolveGroupId();
        $sort = 10;
        foreach (self::settingDefs() as $key => [$title, $default, $description]) {
            // Check first so an upgrade/reinstall never resets a value
            // the store owner has already chosen.
            $check = $db->Execute(
                "SELECT configuration_id FROM " . TABLE_CONFIGURATION
                . " WHERE configuration_key = '" . zen_db_input($key) . "' LIMIT 1"
            );
            if ($check->EOF) {
                $this->zenxAddConfigurationKey($key, [
                    'configuration_title' => $title,
                    'configuration_value' => $default,
                    'configuration_description' => $description,
                    'configuration_group_id' => $groupId,
                    'sort_order' => $sort,
                ]);
            }
            $sort++;
        }

        // v1.0.6: the old 5000 ms AJAX timeout aborted live freight
        // re-rates before totals could update (picking vendor pickup
        // left the freight total on screen). Move stores still on
        // that old default to 30000; any other chosen value is kept.
        $db->Execute(
            "UPDATE " . TABLE_CONFIGURATION
            . " SET configuration_value = '30000'"
            . " WHERE configuration_key = 'ZENX_OPC_SHIPPING_TIMEOUT'"
            . " AND configuration_value = '5000'"
        );

        // Refresh stored descriptions so they name the Configuration
        // menu location (values are never touched).
        $db->Execute(
            "UPDATE " . TABLE_CONFIGURATION
            . " SET configuration_description = REPLACE(configuration_description,"
            . " 'Tools > zenX One Page Checkout', 'Configuration > zenX One Page Checkout')"
            . " WHERE configuration_key LIKE 'ZENX_OPC_%'"
        );
        // Preserve any profile grants from the old Tools-menu page key.
        $profileIds = [1];
        $grants = $db->Execute(
            "SELECT profile_id FROM " . TABLE_ADMIN_PAGES_TO_PROFILES
            . " WHERE page_key IN ('" . self::OLD_PAGE_KEY . "', '" . self::PAGE_KEY . "')"
        );
        while (!$grants->EOF) {
            $profileIds[] = (int)$grants->fields['profile_id'];
            $grants->MoveNext();
        }
        zen_deregister_admin_pages([self::OLD_PAGE_KEY, self::PAGE_KEY]);
        zen_register_admin_page(
            self::PAGE_KEY,
            'BOX_CONFIGURATION_ZENX_ONE_PAGE_CHECKOUT',
            'FILENAME_ZENX_ONE_PAGE_CHECKOUT',
            '',
            'configuration',
            'Y',
            918
        );
        foreach (array_unique($profileIds) as $profileId) {
            $db->Execute(
                "INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES
                . " (profile_id, page_key) VALUES (" . $profileId . ", '" . self::PAGE_KEY . "')"
            );
        }
    }

    /**
     * v1.0.4 rename migration. Releases up to v1.0.3 shipped under
     * the legacy plugin folder/identity named in $legacy below;
     * v1.0.4 ships as ZenxOnePageCheckout with zenx_* names throughout.
     * Configuration keys, tables and stored data did not change, so
     * all merchant settings and data carry over untouched. This
     * removes the legacy plugin registration and admin page(s),
     * moves admin-profile access to the new page key, and rewrites
     * any stored set_function strings that named renamed helpers.
     * The legacy strings in this one method are the only place the
     * old identity remains in the package, and they exist solely to
     * find and migrate it. After installing v1.0.4 the old plugin
     * folder can be deleted.
     */
    private function migrateRenamedPlugin(): void
    {
        global $db;
        $legacy = [
            'unique_key' => 'JnsOnePageCheckout',
            'page_keys' => ['configJnsOnePageCheckout', 'toolsJnsOnePageCheckout', 'toolsZenxOnePageCheckout'],
            'set_function' => [],
        ];
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $tableExists = static function (string $table) use ($db): bool {
            $row = $db->Execute(
                "SELECT TABLE_NAME FROM information_schema.TABLES" .
                " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" .
                zen_db_input($table) . "' LIMIT 1"
            );
            return !$row->EOF;
        };
        $pluginTable = defined('TABLE_PLUGIN_CONTROL')
            ? TABLE_PLUGIN_CONTROL : $prefix . 'plugin_control';
        if ($tableExists($pluginTable)) {
            $db->Execute(
                "DELETE FROM " . $pluginTable .
                " WHERE unique_key = '" . zen_db_input($legacy['unique_key']) . "'"
            );
        }
        $profilesTable = defined('TABLE_ADMIN_PAGES_TO_PROFILES')
            ? TABLE_ADMIN_PAGES_TO_PROFILES : $prefix . 'admin_pages_to_profiles';
        foreach ($legacy['page_keys'] as $legacyPage) {
            if ($tableExists($profilesTable)) {
                $db->Execute(
                    "INSERT IGNORE INTO " . $profilesTable . " (profile_id, page_key)" .
                    " SELECT profile_id, 'configZenxOnePageCheckout' FROM " . $profilesTable .
                    " WHERE page_key = '" . zen_db_input($legacyPage) . "'"
                );
                $db->Execute(
                    "DELETE FROM " . $profilesTable .
                    " WHERE page_key = '" . zen_db_input($legacyPage) . "'"
                );
            }
        }
        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages($legacy['page_keys']);
        }
        $configTable = defined('TABLE_CONFIGURATION')
            ? TABLE_CONFIGURATION : $prefix . 'configuration';
        if ($tableExists($configTable)) {
            foreach ($legacy['set_function'] as $oldFn => $newFn) {
                $db->Execute(
                    "UPDATE " . $configTable .
                    " SET set_function = REPLACE(set_function, '" .
                    zen_db_input($oldFn) . "', '" . zen_db_input($newFn) . "')" .
                    " WHERE set_function LIKE '%" . zen_db_input($oldFn) . "%'"
                );
            }
        }
    }

    private function registerRenamedAdminPage(): void
    {
        global $db;
        zen_deregister_admin_pages(['configZenxOnePageCheckout']);
        zen_register_admin_page('configZenxOnePageCheckout', 'BOX_CONFIGURATION_ZENX_ONE_PAGE_CHECKOUT',
            'FILENAME_ZENX_ONE_PAGE_CHECKOUT', '', 'configuration', 'Y', 918);
        $profilesTable = defined('TABLE_ADMIN_PAGES_TO_PROFILES')
            ? TABLE_ADMIN_PAGES_TO_PROFILES
            : (defined('DB_PREFIX') ? (string)DB_PREFIX : '') . 'admin_pages_to_profiles';
        $db->Execute("INSERT IGNORE INTO " . $profilesTable .
            " (profile_id, page_key) VALUES (1, 'configZenxOnePageCheckout')");
    }

    protected function executeInstall()
    {
        $this->migrateRenamedPlugin();
        $this->installSettings();
        parent::executeInstall();
    }

    protected function executeUpgrade($oldVersion = null)
    {
        $this->migrateRenamedPlugin();
        $this->registerRenamedAdminPage();
        // Same idempotent path as install: adds any new keys with their
        // defaults, preserves existing values, refreshes registration.
        $this->installSettings();
        parent::executeUpgrade($oldVersion);
    }

    protected function executeUninstall()
    {
        global $db;

        zen_deregister_admin_pages([self::OLD_PAGE_KEY, self::PAGE_KEY]);
        $this->zenxDeleteConfigurationKeys(array_keys(self::settingDefs()));

        // Remove our configuration group only if it is now empty, so a
        // group that somehow gained foreign keys is left alone.
        $group = $db->Execute(
            "SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP
            . " WHERE configuration_group_title = '" . zen_db_input(self::GROUP_TITLE) . "' LIMIT 1"
        );
        if (!$group->EOF) {
            $groupId = (int)$group->fields['configuration_group_id'];
            $remaining = $db->Execute(
                "SELECT configuration_id FROM " . TABLE_CONFIGURATION
                . " WHERE configuration_group_id = " . $groupId . " LIMIT 1"
            );
            if ($remaining->EOF) {
                $db->Execute(
                    "DELETE FROM " . TABLE_CONFIGURATION_GROUP
                    . " WHERE configuration_group_id = " . $groupId
                );
            }
        }

        parent::executeUninstall();
    }
}
