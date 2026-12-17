<?php
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX One Page Checkout installer.
 *
 * Creates a hidden configuration group holding three boolean settings
 * (stored as the strings 'true' / 'false', matching Zen Cart core
 * convention, e.g. CHECKOUT_ONE_ENABLED) and registers the admin page
 * Tools > zenX One Page Checkout. Everything defaults to OFF: installing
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
    /** Preferred hidden configuration group id (next free zenX slot). */
    private const GROUP_ID = 909;
    private const GROUP_TITLE = 'zenX One Page Checkout';
    private const PAGE_KEY = 'toolsJnsOnePageCheckout';

    public static function settingDefs()
    {
        // key => [title, default, description]
        return [
            'ZENX_OPC_ENABLED' => [
                'zenX One Page Checkout Enabled',
                'false',
                'Managed on Tools > zenX One Page Checkout. When false, the zenx_checkout page is unavailable and the standard checkout is used.',
            ],
            'ZENX_OPC_ALLOW_GUEST' => [
                'Allow Guest Checkout',
                'false',
                'Managed on Tools > zenX One Page Checkout. When true, shoppers may check out without creating an account (only takes effect while the one page checkout is enabled).',
            ],
            'ZENX_OPC_REQUIRE_TERMS' => [
                'Require Terms Acceptance',
                'false',
                'Managed on Tools > zenX One Page Checkout. When true, the shopper must tick the terms checkbox before the order can be placed.',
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
                . " SET configuration_group_description = 'One page checkout settings (Tools > zenX One Page Checkout)', visible = 0"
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
                . " 'One page checkout settings (Tools > zenX One Page Checkout)', " . self::GROUP_ID . ", 0)"
            );
            return self::GROUP_ID;
        }

        // Preferred id is taken by something else: allocate a fresh group.
        $db->Execute(
            "INSERT INTO " . TABLE_CONFIGURATION_GROUP
            . " (configuration_group_title, configuration_group_description, sort_order, visible)"
            . " VALUES ('" . zen_db_input(self::GROUP_TITLE) . "',"
            . " 'One page checkout settings (Tools > zenX One Page Checkout)', " . self::GROUP_ID . ", 0)"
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
                $this->addConfigurationKey($key, [
                    'configuration_title' => $title,
                    'configuration_value' => $default,
                    'configuration_description' => $description,
                    'configuration_group_id' => $groupId,
                    'sort_order' => $sort,
                ]);
            }
            $sort++;
        }

        zen_deregister_admin_pages([self::PAGE_KEY]);
        zen_register_admin_page(
            self::PAGE_KEY,
            'BOX_TOOLS_ZENX_ONE_PAGE_CHECKOUT',
            'FILENAME_ZENX_ONE_PAGE_CHECKOUT',
            '',
            'tools',
            'Y',
            29
        );
        // Superuser profile by default; grant other profiles in
        // Admin Access if wanted.
        $db->Execute(
            "INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES
            . " (profile_id, page_key) VALUES (1, '" . self::PAGE_KEY . "')"
        );
    }

    protected function executeInstall()
    {
        $this->installSettings();
        parent::executeInstall();
    }

    protected function executeUpgrade($oldVersion)
    {
        // Same idempotent path as install: adds any new keys with their
        // defaults, preserves existing values, refreshes registration.
        $this->installSettings();
        parent::executeUpgrade($oldVersion);
    }

    protected function executeUninstall()
    {
        global $db;

        zen_deregister_admin_pages([self::PAGE_KEY]);
        $this->deleteConfigurationKeys(array_keys(self::settingDefs()));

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
