<?php
/**
 * zenX One Page Checkout - catalog helper
 *
 * Clean-room implementation built on Zen Cart core checkout contracts:
 *
 *  - $_SESSION['sendto'] / $_SESSION['billto'] are integer address_book_id
 *    values in Zen Cart 2.2.x (includes/classes/order.php casts them to int
 *    and resolves delivery/billing from the customer's address book). There
 *    is no array form, so edited addresses are materialised as address-book
 *    entries at order placement - exactly what the core
 *    checkout_shipping_address / checkout_payment_address pages do.
 *  - While the shopper is still editing (shipping quotes / totals refresh),
 *    nothing is written to the database. Instead the edited addresses are
 *    fed to the core order class through its own observer hooks
 *    (NOTIFY_ORDER_CART_ADDRESS_OVERRIDES and
 *    NOTIFY_ORDER_CART_AFTER_ADDRESSES_SET, the same hooks core provides
 *    for guest-checkout / edit-orders style address overrides). Shipping,
 *    payment and order-total modules therefore see the edited destination
 *    via $order->delivery / $order->billing, which is where core modules
 *    (and zenX Shipping) read it from.
 *  - Order creation is never forked: after server-side validation the
 *    shopper is handed a confirmation form that posts the selected payment
 *    module's process_button() output to core FILENAME_CHECKOUT_PROCESS
 *    (or the module's form_action_url), mirroring checkout_confirmation.
 *  - Client-submitted totals/costs are never trusted. Shipping methods and
 *    costs always come from a fresh server-side quote; the selected method
 *    is re-verified against a fresh quote at order placement.
 *
 * @copyright Copyright 2026 zenX
 * @license http://www.zen-cart.com/license/2_0.txt GNU Public License V2.0
 * @version zenX One Page Checkout v1.0.1
 */

if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

/**
 * Observer that injects the shopper's in-progress addresses into every
 * core order object built during a quote/totals request. Attached and
 * detached by ZenxOnePageCheckout::setAddressOverride() /
 * clearAddressOverride(); it is never left attached for order placement,
 * where the persisted address-book entries are used instead.
 */
class ZenxOnePageCheckoutAddressObserver
{
    /** @var array|null delivery address in core order format */
    public $delivery;
    /** @var array|null billing address in core order format */
    public $billing;
    /** @var array|null customer address in core order format */
    public $customer;
    /** @var int tax country derived from the override addresses */
    public $taxCountryId = 0;
    /** @var int tax zone derived from the override addresses */
    public $taxZoneId = 0;
    /** @var bool leave delivery alone for virtual-only carts */
    public $virtualCart = false;

    public function update(&$class, $eventID, $param1, &$param2, &$param3, &$param4, &$param5)
    {
        if ($eventID === 'NOTIFY_ORDER_CART_ADDRESS_OVERRIDES') {
            // $param2 = customer override, $param3 = delivery, $param4 = billing
            if (is_array($this->customer) && $this->customer !== []) {
                $param2 = $this->customer;
            }
            if (!$this->virtualCart && is_array($this->delivery) && $this->delivery !== []) {
                $param3 = $this->delivery;
            }
            if (is_array($this->billing) && $this->billing !== []) {
                $param4 = $this->billing;
            }
        } elseif ($eventID === 'NOTIFY_ORDER_CART_AFTER_ADDRESSES_SET') {
            // Zen Cart 2.0.x has no NOTIFY_ORDER_CART_ADDRESS_OVERRIDES
            // (added in 2.1.0), so apply the edited addresses to the order
            // object here as well. On 2.1+ they are already applied and
            // re-applying the same values is a no-op.
            if (is_object($class)) {
                if (is_array($this->customer) && $this->customer !== []) {
                    $class->customer = $this->customer;
                }
                if (!$this->virtualCart && is_array($this->delivery) && $this->delivery !== []) {
                    $class->delivery = $this->delivery;
                }
                if (is_array($this->billing) && $this->billing !== []) {
                    $class->billing = $this->billing;
                }
            }
            // $param2 = tax country id, $param3 = tax zone id (by reference).
            // Core cannot derive these from address-book ids while the
            // shopper is editing (guest / unsaved address), so supply the
            // values implied by STORE_PRODUCT_TAX_BASIS and the overrides.
            $param2 = $this->taxCountryId;
            $param3 = $this->taxZoneId;
        } elseif ($eventID === 'ZEN_GET_TAX_LOCATIONS') {
            // $param2 = tax address array (by reference). Order-total
            // modules (e.g. tariff / extra-order-fee) call core
            // zen_get_tax_locations() while totals are built, and core
            // reads $_SESSION['sendto'] / $_SESSION['billto'] directly -
            // keys OPC does not set until order placement, so a logged-in
            // shopper still editing addresses hit "Undefined array key
            // billto" and the module taxed at country/zone 0. Answer with
            // the same override tax country/zone used for the order.
            $param2 = [
                'country_id' => $this->taxCountryId,
                'zone_id' => $this->taxZoneId,
            ];
        }
    }
}

class ZenxOnePageCheckout
{
    /** @var ZenxOnePageCheckoutAddressObserver|null */
    private static $observer = null;

    /* ------------------------------------------------------------------
     * Configuration / text
     * ------------------------------------------------------------------ */

    /**
     * Read a boolean configuration key. Installer-created keys become
     * constants via the configuration table; zen_config() is consulted as a
     * fallback so the page also works if the value only exists in the DB.
     * Accepts 'true'/'false', '1'/'0', 1/0 and real booleans.
     */
    public static function configBool(string $key, bool $default = false): bool
    {
        $value = null;
        if (defined($key)) {
            $value = constant($key);
        } elseif (function_exists('zen_config')) {
            $value = zen_config($key);
        }
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower(trim((string)$value)), ['true', '1', 'yes', 'on'], true);
    }

    public static function enabled(): bool
    {
        // Default OFF: until the installer creates ZENX_OPC_ENABLED and the
        // store owner turns it on, shoppers keep using standard checkout.
        if (!self::configBool('ZENX_OPC_ENABLED', false)) {
            return false;
        }
        $list = self::configList('ZENX_OPC_ENABLE_CUSTOMERS_LIST', '');
        if ($list !== []) {
            return in_array((string)(int)($_SESSION['customer_id'] ?? 0), $list, true);
        }
        return true;
    }

    public static function allowGuest(): bool
    {
        return self::configBool('ZENX_OPC_ALLOW_GUEST', false);
    }

    public static function configString(string $key, string $default = ''): string
    {
        $value = null;
        if (defined($key)) {
            $value = constant($key);
        } elseif (function_exists('zen_config')) {
            $value = zen_config($key);
        }
        return $value === null ? $default : trim((string)$value);
    }

    /** @return string[] */
    public static function configList(string $key, string $default = ''): array
    {
        $raw = self::configString($key, $default);
        if ($raw === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn($v) => $v !== ''));
    }

    public static function configInt(string $key, int $default = 0): int
    {
        $raw = self::configString($key, '');
        return $raw === '' || !is_numeric($raw) ? $default : (int)$raw;
    }

    public static function enableShippingBilling(): bool
    {
        return self::configBool('ZENX_OPC_ENABLE_SHIPPING_BILLING', true);
    }

    public static function guestEmailConfirmation(): bool
    {
        return self::configBool('ZENX_OPC_GUEST_EMAIL_CONFIRMATION', true);
    }

    public static function enableRegisteredAccounts(): bool
    {
        return self::configBool('ZENX_OPC_ENABLE_REGISTERED_ACCOUNTS', false);
    }

    /** @return string[] */
    public static function confirmationRequired(): array
    {
        return self::configList('ZENX_OPC_CONFIRMATION_REQUIRED', 'eway_rapid,stripepay,gps');
    }

    /** @return string[] */
    public static function paymentMethodsThatSubmit(): array
    {
        return self::configList('ZENX_OPC_PAYMENT_METHODS_THAT_SUBMIT', 'square_webPay');
    }

    public static function shippingTimeout(): int
    {
        return max(0, self::configInt('ZENX_OPC_SHIPPING_TIMEOUT', 30000));
    }

    public static function layout(): string
    {
        $layout = strtolower(self::configString('ZENX_OPC_LAYOUT', 'split'));
        return in_array($layout, ['split', 'single', 'reversed'], true) ? $layout : 'split';
    }

    public static function isGuestShopper(): bool
    {
        if (!empty($_SESSION['zenx_opc_guest_customer_id'])) {
            return true;
        }
        return !(function_exists('zen_is_logged_in') && zen_is_logged_in());
    }

    public static function debugLog(string $event, array $context = []): void
    {
        if (!self::configBool('ZENX_OPC_DEBUG', false)) {
            return;
        }
        $list = self::configList('ZENX_OPC_DEBUG_CUSTOMERS', '');
        $customerId = (int)($_SESSION['customer_id'] ?? 0);
        if ($list !== [] && !in_array((string)$customerId, $list, true)) {
            return;
        }
        // Never log addresses, emails or payment fields.
        $safe = [];
        foreach (['action', 'shipping', 'payment', 'errors', 'grand_total'] as $key) {
            if (isset($context[$key]) && is_scalar($context[$key])) {
                $safe[$key] = (string)$context[$key];
            }
        }
        $dir = defined('DIR_FS_CATALOG') ? DIR_FS_CATALOG . 'logs/' : '';
        if ($dir !== '' && is_dir($dir) && is_writable($dir)) {
            @file_put_contents(
                $dir . 'zenx_opc_debug.log',
                gmdate('Y-m-d H:i:s') . ' customer=' . $customerId . ' ' . $event
                    . ($safe ? ' ' . json_encode($safe) : '') . PHP_EOL,
                FILE_APPEND | LOCK_EX
            );
        }
    }

    public static function requireTerms(): bool
    {
        if (self::configBool('ZENX_OPC_REQUIRE_TERMS', false)) {
            return true;
        }
        // Respect the core conditions-on-checkout setting as well.
        return defined('DISPLAY_CONDITIONS_ON_CHECKOUT')
            && DISPLAY_CONDITIONS_ON_CHECKOUT === 'true';
    }

    /**
     * Language string with an English fallback, so the page works before a
     * lang.zenx_checkout.php file is installed and is fully translatable
     * once one defines the ZENX_OPC_* constants.
     */
    public static function text(string $constant, string $fallback): string
    {
        return defined($constant) ? (string)constant($constant) : $fallback;
    }

    public static function e($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, defined('CHARSET') ? CHARSET : 'UTF-8');
    }

    /* ------------------------------------------------------------------
     * Address handling
     *
     * Normalised address shape used throughout this class:
     *   firstname, lastname, company, street_address, suburb, city,
     *   postcode, state, zone_id, country_id
     * ------------------------------------------------------------------ */

    public static function emptyAddress(): array
    {
        return [
            'firstname' => '',
            'lastname' => '',
            'company' => '',
            'street_address' => '',
            'suburb' => '',
            'city' => '',
            'postcode' => '',
            'state' => '',
            'zone_id' => 0,
            'country_id' => defined('STORE_COUNTRY') ? (int)STORE_COUNTRY : 0,
        ];
    }

    /**
     * Pull one address out of $_POST. Field names are prefixed:
     * ship_firstname, ship_lastname, ... / bill_firstname, ...
     */
    public static function addressFromPost(string $prefix): array
    {
        $get = static function (string $field) use ($prefix): string {
            $key = $prefix . '_' . $field;
            return isset($_POST[$key]) && is_scalar($_POST[$key])
                ? trim((string)$_POST[$key])
                : '';
        };
        $addr = self::emptyAddress();
        $addr['firstname'] = $get('firstname');
        $addr['lastname'] = $get('lastname');
        $addr['company'] = $get('company');
        $addr['street_address'] = $get('street_address');
        $addr['suburb'] = $get('suburb');
        $addr['city'] = $get('city');
        $addr['postcode'] = $get('postcode');
        $addr['state'] = $get('state');
        $addr['zone_id'] = isset($_POST[$prefix . '_zone_id']) && is_scalar($_POST[$prefix . '_zone_id'])
            ? (int)$_POST[$prefix . '_zone_id']
            : 0;
        $country = isset($_POST[$prefix . '_country_id']) && is_scalar($_POST[$prefix . '_country_id'])
            ? (int)$_POST[$prefix . '_country_id']
            : 0;
        if ($country > 0) {
            $addr['country_id'] = $country;
        }
        return self::resolveZone($addr);
    }

    /**
     * Make zone_id / state consistent with the country:
     *  - a posted zone_id must belong to the country, otherwise it is dropped;
     *  - a free-text state matching a zone code/name resolves to that zone;
     *  - when a zone is known, state carries the zone code (falling back to
     *    the zone name), mirroring how core stores address-book entries.
     */
    public static function resolveZone(array $addr): array
    {
        global $db;
        $countryId = (int)($addr['country_id'] ?? 0);
        $zoneId = (int)($addr['zone_id'] ?? 0);
        $state = trim((string)($addr['state'] ?? ''));
        if ($countryId <= 0 || !isset($db) || !is_object($db)) {
            $addr['zone_id'] = $zoneId;
            $addr['state'] = $state;
            return $addr;
        }
        if ($zoneId > 0) {
            $sql = "SELECT zone_code, zone_name FROM " . TABLE_ZONES
                . " WHERE zone_id = " . $zoneId
                . " AND zone_country_id = " . $countryId . " LIMIT 1";
            $result = $db->Execute($sql);
            if (!$result->EOF) {
                $addr['zone_id'] = $zoneId;
                $addr['state'] = $result->fields['zone_code'] !== ''
                    ? $result->fields['zone_code']
                    : $result->fields['zone_name'];
                return $addr;
            }
            $zoneId = 0; // zone does not belong to the posted country
        }
        if ($state !== '') {
            $sql = "SELECT zone_id, zone_code, zone_name FROM " . TABLE_ZONES
                . " WHERE zone_country_id = " . $countryId
                . " AND (zone_code = :state: OR zone_name = :state:) LIMIT 1";
            $sql = $db->bindVars($sql, ':state:', $state, 'string');
            $result = $db->Execute($sql);
            if (!$result->EOF) {
                $addr['zone_id'] = (int)$result->fields['zone_id'];
                $addr['state'] = $result->fields['zone_code'] !== ''
                    ? $result->fields['zone_code']
                    : $result->fields['zone_name'];
                return $addr;
            }
        }
        $addr['zone_id'] = 0;
        $addr['state'] = $state;
        return $addr;
    }

    /** Does the country have a zone list the shopper must pick from? */
    public static function countryHasZones(int $countryId): bool
    {
        if ($countryId <= 0 || !function_exists('zen_get_country_zones')) {
            return false;
        }
        return zen_get_country_zones($countryId) !== [];
    }

    /** Is the country a real, active country? */
    public static function countryExists(int $countryId): bool
    {
        global $db;
        if ($countryId <= 0 || !isset($db) || !is_object($db)) {
            return false;
        }
        $result = $db->Execute(
            "SELECT countries_id FROM " . TABLE_COUNTRIES
            . " WHERE countries_id = " . $countryId . " AND status != 0 LIMIT 1"
        );
        return !$result->EOF;
    }

    private static function minLength(string $configKey, int $default): int
    {
        if (function_exists('zen_config')) {
            $value = zen_config($configKey);
            if ($value !== null && $value !== '') {
                return (int)$value;
            }
        }
        if (defined($configKey)) {
            return (int)constant($configKey);
        }
        return $default;
    }

    /**
     * Validate an address.
     *
     * $level 'quote' only requires what shipping/tax calculation needs
     * (city, postcode, state/zone, country); $level 'full' requires a
     * complete deliverable/billable address for order placement.
     *
     * @return string[] error messages (empty = valid)
     */
    public static function validateAddress(array $addr, string $label, string $level = 'full'): array
    {
        $errors = [];
        $full = ($level === 'full');

        if (!self::countryExists((int)$addr['country_id'])) {
            $errors[] = sprintf(
                self::text('ZENX_OPC_ERROR_COUNTRY', 'Please select a valid country.'),
                $label
            );
        }
        if (mb_strlen(trim((string)$addr['city'])) < max(1, self::minLength('ENTRY_CITY_MIN_LENGTH', 2))) {
            $errors[] = sprintf(
                self::text('ZENX_OPC_ERROR_CITY', 'Please enter your city.'),
                $label
            );
        }
        if (mb_strlen(trim((string)$addr['postcode'])) < max(1, self::minLength('ENTRY_POSTCODE_MIN_LENGTH', 3))) {
            $errors[] = sprintf(
                self::text('ZENX_OPC_ERROR_POSTCODE', 'Please enter your postal code.'),
                $label
            );
        }
        $stateRequired = !defined('ACCOUNT_STATE') || ACCOUNT_STATE === 'true';
        if ($stateRequired && self::countryHasZones((int)$addr['country_id']) && (int)$addr['zone_id'] <= 0) {
            $errors[] = sprintf(
                self::text('ZENX_OPC_ERROR_STATE', 'Please select your state/province.'),
                $label
            );
        } elseif ($stateRequired && $full && trim((string)$addr['state']) === ''
            && !self::countryHasZones((int)$addr['country_id'])) {
            // Countries without a zone list: free-text state/region, only
            // enforced at order placement so quoting is never blocked by it.
            $errors[] = sprintf(
                self::text('ZENX_OPC_ERROR_STATE_TEXT', 'Please enter your state/region.'),
                $label
            );
        }

        if ($full) {
            if (mb_strlen(trim((string)$addr['firstname'])) < max(1, self::minLength('ENTRY_FIRST_NAME_MIN_LENGTH', 2))) {
                $errors[] = sprintf(
                    self::text('ZENX_OPC_ERROR_FIRST_NAME', 'Please enter your first name.'),
                    $label
                );
            }
            if (mb_strlen(trim((string)$addr['lastname'])) < max(1, self::minLength('ENTRY_LAST_NAME_MIN_LENGTH', 2))) {
                $errors[] = sprintf(
                    self::text('ZENX_OPC_ERROR_LAST_NAME', 'Please enter your last name.'),
                    $label
                );
            }
            if (mb_strlen(trim((string)$addr['street_address'])) < max(1, self::minLength('ENTRY_STREET_ADDRESS_MIN_LENGTH', 5))) {
                $errors[] = sprintf(
                    self::text('ZENX_OPC_ERROR_STREET_ADDRESS', 'Please enter your street address.'),
                    $label
                );
            }
        }
        // Lang-file strings have no %s placeholder for the address label,
        // so prefix it here (sprintf above is then a no-op for them).
        return array_map(
            static fn(string $error): string => ucfirst($label) . ' address: ' . $error,
            $errors
        );
    }

    /** Stable hash of the addresses a quote was calculated for. */
    public static function addressHash(array $ship, array $bill): string
    {
        $parts = [];
        foreach ([$ship, $bill] as $addr) {
            foreach (['firstname', 'lastname', 'company', 'street_address', 'suburb', 'city', 'postcode', 'state'] as $field) {
                $value = strtolower(trim((string)($addr[$field] ?? '')));
                // Address-book entries may store the state name
                // ("Florida") while the posted form resolves to the
                // zone code ("FL") for the same zone_id. The zone_id
                // below already identifies the state, so hashing the
                // free-text form too made every totals refresh miss
                // the quote cache and re-rate freight from scratch
                // (slow enough to hit the AJAX timeout, leaving the
                // old freight total on screen after picking pickup).
                if ($field === 'state' && (int)($addr['zone_id'] ?? 0) > 0) {
                    $value = '';
                }
                $parts[] = $value;
            }
            $parts[] = (string)(int)($addr['zone_id'] ?? 0);
            $parts[] = (string)(int)($addr['country_id'] ?? 0);
        }
        return hash('sha256', implode('|', $parts));
    }

    /**
     * Convert a normalised address to the array shape core's order class
     * uses for $order->delivery / billing / customer (see order::getAddress()).
     */
    public static function orderAddress(array $addr, string $email = '', string $telephone = ''): array
    {
        $countryId = (int)($addr['country_id'] ?? 0);
        $country = ['id' => $countryId, 'title' => '', 'iso_code_2' => '', 'iso_code_3' => ''];
        $formatId = 0;
        if ($countryId > 0 && function_exists('zen_get_countries')) {
            $info = zen_get_countries($countryId, true);
            if (is_array($info)) {
                $country['title'] = $info['countries_name'] ?? '';
                $country['iso_code_2'] = $info['countries_iso_code_2'] ?? '';
                $country['iso_code_3'] = $info['countries_iso_code_3'] ?? '';
            }
            global $db;
            if (isset($db) && is_object($db)) {
                $result = $db->Execute(
                    "SELECT address_format_id FROM " . TABLE_COUNTRIES
                    . " WHERE countries_id = " . $countryId . " LIMIT 1"
                );
                if (!$result->EOF) {
                    $formatId = (int)$result->fields['address_format_id'];
                }
            }
        }
        $firstname = trim((string)($addr['firstname'] ?? ''));
        $lastname = trim((string)($addr['lastname'] ?? ''));
        $state = trim((string)($addr['state'] ?? ''));
        $out = [
            'firstname' => $firstname,
            'lastname' => $lastname,
            // Some shipping modules read delivery['name']; core's own
            // getAddress() does not provide it, so supply it harmlessly.
            'name' => trim($firstname . ' ' . $lastname),
            'company' => trim((string)($addr['company'] ?? '')),
            'street_address' => trim((string)($addr['street_address'] ?? '')),
            'suburb' => trim((string)($addr['suburb'] ?? '')),
            'city' => trim((string)($addr['city'] ?? '')),
            'postcode' => trim((string)($addr['postcode'] ?? '')),
            'state' => $state,
            'state_code' => $state,
            'zone_id' => (int)($addr['zone_id'] ?? 0),
            'country' => $country,
            'country_id' => $countryId,
            'format_id' => $formatId,
        ];
        if ($email !== '') {
            $out['email_address'] = $email;
        }
        if ($telephone !== '') {
            $out['telephone'] = $telephone;
        }
        return $out;
    }

    /**
     * Attach the address override observer for quote/totals calculations.
     * Tax country/zone follow STORE_PRODUCT_TAX_BASIS, mirroring core's
     * order::determineTaxAddressZones() logic against the edited addresses.
     */
    public static function setAddressOverride(array $ship, array $bill, string $email = '', string $telephone = ''): void
    {
        global $zco_notifier;
        self::clearAddressOverride();

        $observer = new ZenxOnePageCheckoutAddressObserver();
        $observer->delivery = self::orderAddress($ship);
        $observer->billing = self::orderAddress($bill);
        $observer->customer = self::orderAddress($bill, $email, $telephone);
        $observer->virtualCart = isset($_SESSION['cart']) && is_object($_SESSION['cart'])
            && method_exists($_SESSION['cart'], 'get_content_type')
            && $_SESSION['cart']->get_content_type() === 'virtual';

        $basis = defined('STORE_PRODUCT_TAX_BASIS') ? STORE_PRODUCT_TAX_BASIS : 'Shipping';
        $taxAddr = $ship;
        if ($basis === 'Billing' || $observer->virtualCart) {
            $taxAddr = $bill;
        } elseif ($basis === 'Store') {
            $storeZone = defined('STORE_ZONE') ? (int)STORE_ZONE : 0;
            $taxAddr = ((int)($bill['zone_id'] ?? 0) === $storeZone && $storeZone !== 0) ? $bill : $ship;
        }
        $observer->taxCountryId = (int)($taxAddr['country_id'] ?? 0);
        $observer->taxZoneId = (int)($taxAddr['zone_id'] ?? 0);

        self::$observer = $observer;
        if (isset($zco_notifier) && is_object($zco_notifier) && method_exists($zco_notifier, 'attach')) {
            $zco_notifier->attach($observer, [
                'NOTIFY_ORDER_CART_ADDRESS_OVERRIDES',
                'NOTIFY_ORDER_CART_AFTER_ADDRESSES_SET',
                'ZEN_GET_TAX_LOCATIONS',
            ]);
        }
    }

    public static function clearAddressOverride(): void
    {
        global $zco_notifier;
        if (self::$observer !== null
            && isset($zco_notifier) && is_object($zco_notifier) && method_exists($zco_notifier, 'detach')) {
            $zco_notifier->detach(self::$observer, [
                'NOTIFY_ORDER_CART_ADDRESS_OVERRIDES',
                'NOTIFY_ORDER_CART_AFTER_ADDRESSES_SET',
                'ZEN_GET_TAX_LOCATIONS',
            ]);
        }
        self::$observer = null;
    }

    /* ------------------------------------------------------------------
     * Address book / customer persistence (order placement only)
     * ------------------------------------------------------------------ */

    /**
     * The logged-in customer's address-book entries in normalised shape,
     * each with 'address_book_id' and 'is_default'.
     */
    public static function addressBookEntries(int $customerId): array
    {
        global $db;
        $entries = [];
        if ($customerId <= 0 || !isset($db) || !is_object($db)) {
            return $entries;
        }
        $defaultId = (int)($_SESSION['customer_default_address_id'] ?? 0);
        $sql = "SELECT ab.address_book_id, ab.entry_firstname, ab.entry_lastname,
                       ab.entry_company, ab.entry_street_address, ab.entry_suburb,
                       ab.entry_city, ab.entry_postcode, ab.entry_state,
                       ab.entry_zone_id, ab.entry_country_id, z.zone_code
                  FROM " . TABLE_ADDRESS_BOOK . " ab
                  LEFT JOIN " . TABLE_ZONES . " z
                    ON (ab.entry_zone_id = z.zone_id AND z.zone_country_id = ab.entry_country_id)
                 WHERE ab.customers_id = " . $customerId . "
                 ORDER BY ab.address_book_id";
        $result = $db->Execute($sql);
        foreach ($result as $row) {
            $addr = self::emptyAddress();
            $addr['firstname'] = (string)$row['entry_firstname'];
            $addr['lastname'] = (string)$row['entry_lastname'];
            $addr['company'] = (string)($row['entry_company'] ?? '');
            $addr['street_address'] = (string)$row['entry_street_address'];
            $addr['suburb'] = (string)($row['entry_suburb'] ?? '');
            $addr['city'] = (string)$row['entry_city'];
            $addr['postcode'] = (string)$row['entry_postcode'];
            $addr['zone_id'] = (int)$row['entry_zone_id'];
            // Prefer the zone code when a zone is known: the posted
            // form resolves to the code, and keeping the address-book
            // state name here ("Florida" vs "FL") broke quote-cache
            // matching for the totals refresh.
            $addr['state'] = (string)($row['zone_code'] ?? '') !== ''
                ? (string)$row['zone_code']
                : (string)($row['entry_state'] ?? '');
            $addr['country_id'] = (int)$row['entry_country_id'];
            $addr['address_book_id'] = (int)$row['address_book_id'];
            $addr['is_default'] = ((int)$row['address_book_id'] === $defaultId);
            $entries[] = $addr;
        }
        return $entries;
    }

    /** Pick an entry by id, falling back to the default, then the first. */
    public static function pickEntry(array $entries, int $wantedId): ?array
    {
        $default = null;
        foreach ($entries as $entry) {
            if ((int)$entry['address_book_id'] === $wantedId && $wantedId > 0) {
                return $entry;
            }
            if (!empty($entry['is_default'])) {
                $default = $entry;
            }
        }
        return $default ?? ($entries[0] ?? null);
    }

    private static function addressBookSqlData(int $customerId, array $addr): array
    {
        $data = [
            ['fieldName' => 'customers_id', 'value' => $customerId, 'type' => 'integer'],
            ['fieldName' => 'entry_firstname', 'value' => $addr['firstname'], 'type' => 'stringIgnoreNull'],
            ['fieldName' => 'entry_lastname', 'value' => $addr['lastname'], 'type' => 'stringIgnoreNull'],
            ['fieldName' => 'entry_street_address', 'value' => $addr['street_address'], 'type' => 'stringIgnoreNull'],
            ['fieldName' => 'entry_suburb', 'value' => $addr['suburb'], 'type' => 'stringIgnoreNull'],
            ['fieldName' => 'entry_postcode', 'value' => $addr['postcode'], 'type' => 'stringIgnoreNull'],
            ['fieldName' => 'entry_city', 'value' => $addr['city'], 'type' => 'stringIgnoreNull'],
            ['fieldName' => 'entry_country_id', 'value' => (int)$addr['country_id'], 'type' => 'integer'],
        ];
        if (!defined('ACCOUNT_COMPANY') || ACCOUNT_COMPANY === 'true') {
            $data[] = ['fieldName' => 'entry_company', 'value' => $addr['company'], 'type' => 'stringIgnoreNull'];
        }
        if (!defined('ACCOUNT_STATE') || ACCOUNT_STATE === 'true') {
            if ((int)$addr['zone_id'] > 0) {
                $data[] = ['fieldName' => 'entry_zone_id', 'value' => (int)$addr['zone_id'], 'type' => 'integer'];
                $data[] = ['fieldName' => 'entry_state', 'value' => '', 'type' => 'stringIgnoreNull'];
            } else {
                $data[] = ['fieldName' => 'entry_zone_id', 'value' => 0, 'type' => 'integer'];
                $data[] = ['fieldName' => 'entry_state', 'value' => $addr['state'], 'type' => 'stringIgnoreNull'];
            }
        }
        return $data;
    }

    private static function sameAddress(array $a, array $b): bool
    {
        foreach (['firstname', 'lastname', 'company', 'street_address', 'suburb', 'city', 'postcode'] as $field) {
            if (strcasecmp(trim((string)($a[$field] ?? '')), trim((string)($b[$field] ?? ''))) !== 0) {
                return false;
            }
        }
        if ((int)($a['country_id'] ?? 0) !== (int)($b['country_id'] ?? 0)) {
            return false;
        }
        if ((int)($a['zone_id'] ?? 0) > 0 || (int)($b['zone_id'] ?? 0) > 0) {
            return (int)($a['zone_id'] ?? 0) === (int)($b['zone_id'] ?? 0);
        }
        return strcasecmp(trim((string)($a['state'] ?? '')), trim((string)($b['state'] ?? ''))) === 0;
    }

    /**
     * Resolve an edited address to an address_book_id for order placement.
     * An exact existing entry is reused; otherwise a new entry is inserted
     * (core checkout address pages behave the same way). If the address
     * book is full, an entry created earlier in this checkout session is
     * updated in place; failing that, an error is returned rather than
     * silently overwriting one of the customer's saved addresses.
     *
     * @return int address_book_id, or 0 with $error set
     */
    public static function findOrCreateAddress(int $customerId, array $addr, ?string &$error = null): int
    {
        global $db;
        $error = null;
        $entries = self::addressBookEntries($customerId);
        foreach ($entries as $entry) {
            if (self::sameAddress($entry, $addr)) {
                return (int)$entry['address_book_id'];
            }
        }
        $max = defined('MAX_ADDRESS_BOOK_ENTRIES') ? (int)MAX_ADDRESS_BOOK_ENTRIES : 0;
        if ($max <= 0 || count($entries) < $max) {
            $db->perform(TABLE_ADDRESS_BOOK, self::addressBookSqlData($customerId, $addr));
            $newId = (int)$db->insert_ID();
            if ($newId > 0) {
                $_SESSION['zenx_opc_created_address_ids'] = array_values(array_unique(array_merge(
                    (array)($_SESSION['zenx_opc_created_address_ids'] ?? []),
                    [$newId]
                )));
            }
            return $newId;
        }
        $defaultId = (int)($_SESSION['customer_default_address_id'] ?? 0);
        foreach ((array)($_SESSION['zenx_opc_created_address_ids'] ?? []) as $createdId) {
            $createdId = (int)$createdId;
            if ($createdId > 0 && $createdId !== $defaultId) {
                foreach ($entries as $entry) {
                    if ((int)$entry['address_book_id'] === $createdId) {
                        $data = self::addressBookSqlData($customerId, $addr);
                        $db->perform(
                            TABLE_ADDRESS_BOOK,
                            $data,
                            'update',
                            'address_book_id = ' . $createdId . ' AND customers_id = ' . $customerId . ' LIMIT 1'
                        );
                        return $createdId;
                    }
                }
            }
        }
        $error = self::text(
            'ZENX_OPC_ERROR_ADDRESS_BOOK_FULL',
            'Your address book is full, so this new address cannot be saved. Please choose one of your saved addresses, or remove an old address from your address book and try again.'
        );
        return 0;
    }

    /** Contact details for the logged-in customer (email / telephone). */
    public static function customerContact(int $customerId): array
    {
        global $db;
        $contact = ['email_address' => '', 'telephone' => ''];
        if ($customerId <= 0 || !isset($db) || !is_object($db)) {
            return $contact;
        }
        $result = $db->Execute(
            "SELECT customers_email_address, customers_telephone FROM " . TABLE_CUSTOMERS
            . " WHERE customers_id = " . $customerId . " LIMIT 1"
        );
        if (!$result->EOF) {
            $contact['email_address'] = (string)$result->fields['customers_email_address'];
            $contact['telephone'] = (string)$result->fields['customers_telephone'];
        }
        return $contact;
    }

    public static function updateCustomerTelephone(int $customerId, string $telephone): void
    {
        global $db;
        if ($customerId <= 0 || $telephone === '' || !isset($db) || !is_object($db)) {
            return;
        }
        $db->perform(
            TABLE_CUSTOMERS,
            [['fieldName' => 'customers_telephone', 'value' => $telephone, 'type' => 'stringIgnoreNull']],
            'update',
            'customers_id = ' . $customerId . ' LIMIT 1'
        );
    }

    /**
     * Create (and log in) a guest customer record at order placement.
     * Core checkout_process refuses orders without a logged-in customer and
     * core order creation reads addresses from the address book, so a real
     * customer record is required; it gets a random password the shopper
     * never sees (they can use password reset later if they want the
     * account). The billing address becomes the primary address.
     *
     * @return int customer id, or 0 with $error set
     */
    public static function createGuestCustomer(array $bill, string $email, string $telephone, ?string &$error = null): int
    {
        global $db;
        $error = null;

        if (defined('CUSTOMERS_ACTIVATION_REQUIRED') && CUSTOMERS_ACTIVATION_REQUIRED === 'true') {
            $error = self::text(
                'ZENX_OPC_ERROR_GUEST_ACTIVATION',
                'This store requires account activation before checkout. Please create an account and activate it, then complete your order.'
            );
            return 0;
        }

        $sql = "SELECT customers_id FROM " . TABLE_CUSTOMERS
            . " WHERE customers_email_address = :emailAddress: LIMIT 1";
        $sql = $db->bindVars($sql, ':emailAddress:', $email, 'string');
        $existing = $db->Execute($sql);
        if (!$existing->EOF) {
            $error = self::text(
                'ZENX_OPC_ERROR_GUEST_EMAIL_EXISTS',
                'An account already exists for that email address. Please log in to complete your order.'
            );
            return 0;
        }

        $authorization = 0;
        if (function_exists('zen_config')) {
            $value = zen_config('CUSTOMERS_APPROVAL_AUTHORIZATION');
            if ($value !== null && $value !== '') {
                $authorization = (int)$value;
            }
        }

        $customer = new Customer();
        $customer->create([
            'firstname' => $bill['firstname'],
            'lastname' => $bill['lastname'],
            'email_address' => $email,
            'nick' => '',
            'telephone' => $telephone,
            'fax' => '',
            'newsletter' => 0,
            'email_format' => 'TEXT',
            'password' => bin2hex(random_bytes(24)),
            'customers_authorization' => $authorization,
            'ip_address' => function_exists('zen_get_ip_address')
                ? zen_get_ip_address()
                : (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            'street_address' => $bill['street_address'],
            'postcode' => $bill['postcode'],
            'city' => $bill['city'],
            'country' => (int)$bill['country_id'],
            'company' => $bill['company'],
            'suburb' => $bill['suburb'],
            'zone_id' => (int)$bill['zone_id'],
            'state' => $bill['state'],
            'gender' => '',
            'dob' => '',
            'customers_referral' => '',
        ]);
        $customerId = (int)$customer->getCurrentCustomerId();
        if ($customerId <= 0) {
            $error = self::text(
                'ZENX_OPC_ERROR_GUEST_CREATE',
                'We could not set up guest checkout. Please create an account or contact the store.'
            );
            return 0;
        }
        // Log the guest in without restoring a saved cart (the session cart
        // is the order being placed).
        $customer->login($customerId, false);
        $GLOBALS['customer'] = $customer;
        $_SESSION['zenx_opc_guest_customer_id'] = $customerId;
        return $customerId;
    }

    /* ------------------------------------------------------------------
     * Cart
     * ------------------------------------------------------------------ */

    public static function cartIsVirtual(): bool
    {
        // An accepted quote has a priced fulfillment method (Store
        // Pickup $0 or quoted delivery), so never hide/replace it
        // with the virtual/free-shipping shortcut.
        if (!empty($_SESSION['zenx_quote_checkout']['quote_id'])) return false;
        return isset($_SESSION['cart']) && is_object($_SESSION['cart'])
            && method_exists($_SESSION['cart'], 'get_content_type')
            && $_SESSION['cart']->get_content_type() === 'virtual';
    }

    /**
     * In-house / installation-job cart: the cart contains a product whose
     * model starts with the configured prefix (ZENX_OPC_INHOUSE_MODEL_PREFIX,
     * blank = feature off, the generic-package default). Such orders are
     * not parcel shipments: the address section is the job site and the
     * method section is delivery. A labor-only cart is virtual, so the
     * shipping-method section is already hidden for it; a mixed
     * materials+labor cart keeps the delivery-method choice so the
     * delivery charge is still selected and priced, never silently dropped.
     */
    public static function cartIsInhouse(): bool
    {
        $prefix = self::configString('ZENX_OPC_INHOUSE_MODEL_PREFIX', '');
        if ($prefix === '' || !isset($_SESSION['cart']) || !is_object($_SESSION['cart'])) {
            return false;
        }
        $contents = is_array($_SESSION['cart']->contents ?? null) ? $_SESSION['cart']->contents : [];
        $ids = [];
        foreach (array_keys($contents) as $uprid) {
            $id = function_exists('zen_get_prid') ? (int)zen_get_prid((string)$uprid) : (int)$uprid;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === [] || !isset($GLOBALS['db']) || !is_object($GLOBALS['db'])) {
            return false;
        }
        $result = $GLOBALS['db']->Execute(
            "SELECT products_model FROM " . TABLE_PRODUCTS .
            " WHERE products_id IN (" . implode(',', $ids) . ")"
        );
        while (!$result->EOF) {
            if (stripos((string)$result->fields['products_model'], $prefix) === 0) {
                return true;
            }
            $result->MoveNext();
        }
        return false;
    }

    /**
     * Apply posted cart quantity edits / removals.
     * Accepts cart_quantity[uprid]=qty and cart_delete[uprid]=1 (or a
     * single remove_uprid). Only uprids already in the cart are touched.
     *
     * @return string[] notices/errors
     */
    public static function updateCartFromPost(): array
    {
        $messages = [];
        if (!isset($_SESSION['cart']) || !is_object($_SESSION['cart'])) {
            return $messages;
        }
        $contents = is_array($_SESSION['cart']->contents ?? null) ? $_SESSION['cart']->contents : [];

        $remove = [];
        if (isset($_POST['cart_delete']) && is_array($_POST['cart_delete'])) {
            foreach ($_POST['cart_delete'] as $uprid => $flag) {
                if ((string)$flag === '1') {
                    $remove[] = (string)$uprid;
                }
            }
        }
        // $_REQUEST so the no-JS remove button can pass it via formaction.
        if (isset($_REQUEST['remove_uprid']) && is_scalar($_REQUEST['remove_uprid'])
            && (string)$_REQUEST['remove_uprid'] !== '') {
            $remove[] = (string)$_REQUEST['remove_uprid'];
        }
        foreach (array_unique($remove) as $uprid) {
            if (isset($contents[$uprid])) {
                $_SESSION['cart']->remove($uprid);
                unset($contents[$uprid]);
            }
        }

        if (isset($_POST['cart_quantity']) && is_array($_POST['cart_quantity'])) {
            foreach ($_POST['cart_quantity'] as $uprid => $qty) {
                $uprid = (string)$uprid;
                if (!isset($contents[$uprid]) || !is_scalar($qty)) {
                    continue;
                }
                $qty = trim((string)$qty);
                if ($qty === '' || !is_numeric($qty)) {
                    $messages[] = self::text(
                        'ZENX_OPC_ERROR_CART_QTY',
                        'Please enter a valid quantity for each item.'
                    );
                    continue;
                }
                $qty = (float)$qty;
                if ($qty <= 0) {
                    $_SESSION['cart']->remove($uprid);
                } elseif ((float)($contents[$uprid]['qty'] ?? 0) !== $qty) {
                    $_SESSION['cart']->update_quantity($uprid, $qty);
                }
            }
        }
        if (method_exists($_SESSION['cart'], 'cleanup')) {
            $_SESSION['cart']->cleanup();
        }
        // Any previously quoted shipping no longer describes this cart.
        unset($_SESSION['zenx_opc_quote_cache']);
        return array_values(array_unique($messages));
    }

    /** Cart lines for display, with attribute names resolved. */
    public static function cartLines(): array
    {
        global $currencies;
        $lines = [];
        if (!isset($_SESSION['cart']) || !is_object($_SESSION['cart'])) {
            return $lines;
        }
        $products = $_SESSION['cart']->get_products();
        if (!is_array($products)) {
            return $lines;
        }
        foreach ($products as $product) {
            $attributes = [];
            if (!empty($product['attributes']) && is_array($product['attributes'])) {
                $prid = function_exists('zen_get_prid') ? zen_get_prid($product['id']) : (int)$product['id'];
                foreach ($product['attributes'] as $optionId => $valueId) {
                    if (is_array($valueId)) {
                        continue; // text/file attributes: value shown by core cart page
                    }
                    if (function_exists('zen_get_attribute_details')) {
                        $details = zen_get_attribute_details((int)$prid, (int)$optionId, (int)$valueId);
                        if (is_object($details) && !$details->EOF) {
                            $attributes[] = [
                                'option' => (string)($details->fields['products_options_name'] ?? ''),
                                'value' => (string)($details->fields['products_options_values_name'] ?? ''),
                            ];
                        }
                    }
                }
            }
            $unitPrice = (float)($product['final_price'] ?? $product['price'] ?? 0);
            $qty = (float)($product['quantity'] ?? 0);
            $lines[] = [
                'id' => (string)$product['id'],
                'name' => (string)$product['name'],
                'model' => (string)($product['model'] ?? ''),
                'image' => (string)($product['image'] ?? ''),
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'unit_price_formatted' => isset($currencies) && is_object($currencies)
                    ? $currencies->format($unitPrice) : (string)$unitPrice,
                'line_total' => $unitPrice * $qty,
                'line_total_formatted' => isset($currencies) && is_object($currencies)
                    ? $currencies->format($unitPrice * $qty) : (string)($unitPrice * $qty),
                'attributes' => $attributes,
            ];
        }
        return $lines;
    }

    /* ------------------------------------------------------------------
     * Shipping quotes
     * ------------------------------------------------------------------ */

    /**
     * Core ot_shipping free-shipping eligibility (free over $X), mirroring
     * checkout_shipping: destination rule + cart total + any cart-level
     * exclusion the store's cart class provides.
     */
    public static function freeShippingEligible(int $deliveryCountryId): bool
    {
        if (!empty($_SESSION['zenx_quote_checkout']['quote_id'])) return false;
        if (!defined('MODULE_ORDER_TOTAL_SHIPPING_FREE_SHIPPING')
            || MODULE_ORDER_TOTAL_SHIPPING_FREE_SHIPPING !== 'true'
            || !defined('MODULE_ORDER_TOTAL_SHIPPING_FREE_SHIPPING_OVER')) {
            return false;
        }
        $pass = false;
        $destination = defined('MODULE_ORDER_TOTAL_SHIPPING_DESTINATION')
            ? MODULE_ORDER_TOTAL_SHIPPING_DESTINATION : 'both';
        if ($destination === 'national') {
            $pass = defined('STORE_COUNTRY') && $deliveryCountryId === (int)STORE_COUNTRY;
        } elseif ($destination === 'international') {
            $pass = defined('STORE_COUNTRY') && $deliveryCountryId !== (int)STORE_COUNTRY;
        } elseif ($destination === 'both') {
            $pass = true;
        }
        if (!$pass || !isset($_SESSION['cart']) || !is_object($_SESSION['cart'])) {
            return false;
        }
        if (method_exists($_SESSION['cart'], 'exclude_free_shipping_items')
            && $_SESSION['cart']->exclude_free_shipping_items() > 0) {
            return false;
        }
        return $_SESSION['cart']->show_total() >= (float)MODULE_ORDER_TOTAL_SHIPPING_FREE_SHIPPING_OVER;
    }

    /**
     * Quote shipping for the edited addresses and select a method.
     *
     * Selection order: the shopper's posted method if it is in the fresh
     * quote, else the method already in the session if still offered, else
     * the cheapest (store pickup excluded unless it is the only option,
     * mirroring core shipping::cheapest()).
     *
     * Sets $_SESSION['shipping'] from server-side quote values only, and
     * caches the quote (with the address hash) so totals refreshes and the
     * place-order cost check can compare against it.
     *
     * @return array{quotes:array,methods:array,selected:?array,virtual:bool,
     *               free_shipping:bool,has_methods:bool}
     *         methods is a flat list: id, module_id, module, title, cost,
     *         cost_formatted. quotes is the raw core quote array (module
     *         title, error/notice text, html_input, methods) for rendering
     *         freight / pickup / call-for-shipping states.
     */
    public static function quoteShipping(array $ship, array $bill, string $email, string $telephone, string $postedMethodId): array
    {
        $virtual = self::cartIsVirtual();
        $freeShipping = !$virtual && self::freeShippingEligible((int)$ship['country_id']);

        self::setAddressOverride($ship, $bill, $email, $telephone);
        require_once DIR_WS_CLASSES . 'order.php';
        $GLOBALS['order'] = new order();
        require_once DIR_WS_CLASSES . 'shipping.php';
        $shippingModules = new shipping();
        $GLOBALS['shipping_modules'] = $shippingModules;

        $quotes = [];
        if ($virtual) {
            $quotes[] = [
                'id' => 'free',
                'module' => self::text('ZENX_OPC_SHIPPING_NOT_REQUIRED', 'No shipping required'),
                'methods' => [[
                    'id' => 'free',
                    'title' => defined('FREE_SHIPPING_TITLE') ? FREE_SHIPPING_TITLE : 'Free shipping',
                    'cost' => 0,
                ]],
            ];
        } elseif ($freeShipping) {
            // Core checkout_shipping offers only the free method when the
            // order qualifies (ot_shipping would zero any paid method too).
            $quotes[] = [
                'id' => 'free',
                'module' => defined('FREE_SHIPPING_TITLE') ? FREE_SHIPPING_TITLE : 'Free shipping',
                'methods' => [[
                    'id' => 'free',
                    'title' => defined('FREE_SHIPPING_TITLE') ? FREE_SHIPPING_TITLE : 'Free shipping',
                    'cost' => 0,
                ]],
            ];
        } else {
            $quotes = $shippingModules->quote();
            if (!is_array($quotes)) {
                $quotes = [];
            }
        }

        $methods = self::flattenQuotes($quotes);

        $selected = null;
        foreach ([$postedMethodId, (string)($_SESSION['shipping']['id'] ?? '')] as $wanted) {
            if ($wanted === '') {
                continue;
            }
            foreach ($methods as $method) {
                if ($method['id'] === $wanted) {
                    $selected = $method;
                    break 2;
                }
            }
        }
        if ($selected === null && $methods !== []) {
            $nonPickup = array_values(array_filter(
                $methods,
                static fn(array $m): bool => $m['module_id'] !== 'storepickup'
                    && empty($m['pickup_only'])
            ));
            $pool = $nonPickup !== [] ? $nonPickup : $methods;
            $selected = $pool[0];
            foreach ($pool as $method) {
                if ($method['cost'] < $selected['cost']) {
                    $selected = $method;
                }
            }
        }

        if ($selected !== null) {
            $_SESSION['shipping'] = [
                'id' => $selected['id'],
                'title' => $selected['title'],
                'cost' => $selected['cost'],
            ];
        } else {
            unset($_SESSION['shipping']);
        }

        $_SESSION['zenx_opc_quote_cache'] = [
            'hash' => self::addressHash($ship, $bill),
            'methods' => array_map(
                static fn(array $m): array => ['id' => $m['id'], 'title' => $m['title'], 'cost' => $m['cost']],
                $methods
            ),
        ];

        return [
            'quotes' => $quotes,
            'methods' => $methods,
            'selected' => $selected,
            'virtual' => $virtual,
            'free_shipping' => $freeShipping,
            'has_methods' => $methods !== [],
        ];
    }

    /** Flatten a core shipping quote array into a selectable method list. */
    public static function flattenQuotes(array $quotes): array
    {
        global $currencies;
        $methods = [];
        foreach ($quotes as $quote) {
            if (empty($quote['methods']) || !is_array($quote['methods'])) {
                continue;
            }
            foreach ($quote['methods'] as $method) {
                if (!isset($method['id'], $method['title'], $method['cost'])) {
                    continue;
                }
                $cost = (float)$method['cost'];
                $methods[] = [
                    'id' => (string)$quote['id'] . '_' . (string)$method['id'],
                    'module_id' => (string)$quote['id'],
                    'module' => (string)($quote['module'] ?? $quote['id']),
                    'title' => (string)$method['title'],
                    'cost' => $cost,
                    // Modules that bundle pickup methods with carrier
                    // methods (zenX Shipping) flag them so the
                    // cheapest-default pool can exclude pickup.
                    'pickup_only' => !empty($method['_zenx_pickup_only']),
                    'cost_formatted' => isset($currencies) && is_object($currencies)
                        ? $currencies->format($cost) : (string)$cost,
                ];
            }
        }
        return $methods;
    }

    /**
     * Re-select a shipping method from the cached quote for a totals-only
     * refresh (shipping radio / payment change), without re-rating.
     * Returns false when there is no usable cache for these addresses, in
     * which case the caller must do a full quote.
     */
    public static function selectShippingFromCache(array $ship, array $bill, string $methodId): bool
    {
        if (self::cartIsVirtual()) {
            $_SESSION['shipping'] = [
                'id' => 'free_free',
                'title' => defined('FREE_SHIPPING_TITLE') ? FREE_SHIPPING_TITLE : 'Free shipping',
                'cost' => 0,
            ];
            return true;
        }
        $cache = $_SESSION['zenx_opc_quote_cache'] ?? null;
        if (!is_array($cache) || ($cache['hash'] ?? '') !== self::addressHash($ship, $bill)
            || empty($cache['methods']) || !is_array($cache['methods'])) {
            return false;
        }
        foreach ($cache['methods'] as $method) {
            if ((string)$method['id'] === $methodId) {
                $_SESSION['shipping'] = [
                    'id' => (string)$method['id'],
                    'title' => (string)$method['title'],
                    'cost' => (float)$method['cost'],
                ];
                return true;
            }
        }
        return false;
    }

    /* ------------------------------------------------------------------
     * Coupon + order totals
     * ------------------------------------------------------------------ */

    public static function couponModuleEnabled(): bool
    {
        // ot_coupon has no ->enabled property in Zen Cart 2.2; its status
        // lives in configuration. (Checking ->enabled silently disabled
        // coupon handling entirely — found in staging test Dec 2026.)
        if (!isset($GLOBALS['ot_coupon']) || !is_object($GLOBALS['ot_coupon'])) {
            return false;
        }
        if (isset($GLOBALS['ot_coupon']->enabled)) {
            return !empty($GLOBALS['ot_coupon']->enabled);
        }
        return defined('MODULE_ORDER_TOTAL_COUPON_STATUS')
            && MODULE_ORDER_TOTAL_COUPON_STATUS === 'true';
    }

    /** Currently applied coupon code, from $_SESSION['cc_id']. */
    public static function currentCouponCode(): string
    {
        global $db;
        if (empty($_SESSION['cc_id']) || !isset($db) || !is_object($db)) {
            return '';
        }
        $result = $db->Execute(
            "SELECT coupon_code FROM " . TABLE_COUPONS
            . " WHERE coupon_id = " . (int)$_SESSION['cc_id'] . " LIMIT 1"
        );
        return $result->EOF ? '' : (string)$result->fields['coupon_code'];
    }

    /**
     * Handle coupon apply/remove/revalidate without ever triggering
     * ot_coupon::collect_posts(), which redirects to checkout_payment on
     * error (fatal for AJAX and for staying on this page). Validation uses
     * the module's own performValidations(), and the applied coupon lives
     * in $_SESSION['cc_id'] exactly as in core checkout.
     *
     * Must be called after the order_total class has been instantiated
     * (so $GLOBALS['ot_coupon'] exists) and after $GLOBALS['order'] is set
     * (address-based coupon restrictions read it).
     *
     * @return array{errors:string[],notices:string[]}
     */
    public static function handleCouponPost(): array
    {
        $errors = [];
        $notices = [];
        if (!self::couponModuleEnabled()) {
            return ['errors' => $errors, 'notices' => $notices];
        }
        $coupon = $GLOBALS['ot_coupon'];

        if (!empty($_REQUEST['remove_coupon'])) {
            unset($_SESSION['cc_id']);
            $notices[] = self::text('ZENX_OPC_COUPON_REMOVED', 'Coupon removed.');
            return ['errors' => $errors, 'notices' => $notices];
        }

        $postedCode = isset($_POST['dc_redeem_code']) && is_scalar($_POST['dc_redeem_code'])
            ? trim((string)$_POST['dc_redeem_code'])
            : '';

        // A newly typed code is an apply request (Apply button, Enter key,
        // or placing the order with a code in the box).
        if ($postedCode !== '' && strcasecmp($postedCode, self::currentCouponCode()) !== 0) {
            $couponId = $coupon->performValidations($postedCode);
            $validationErrors = method_exists($coupon, 'getValidationErrors')
                ? (array)$coupon->getValidationErrors() : [];
            if (!empty($validationErrors) || empty($couponId)) {
                // Keep any previously applied coupon; report the failure.
                $errors = array_merge($errors, array_map('strval', $validationErrors));
                if ($errors === []) {
                    $errors[] = sprintf(
                        self::text('ZENX_OPC_ERROR_COUPON_INVALID', 'The coupon code "%s" is not valid for this order.'),
                        $postedCode
                    );
                }
            } else {
                $_SESSION['cc_id'] = (int)$couponId;
                $notices[] = defined('TEXT_VALID_COUPON')
                    ? TEXT_VALID_COUPON
                    : sprintf(self::text('ZENX_OPC_COUPON_APPLIED', 'Coupon applied: %s'), $postedCode);
            }
            return ['errors' => $errors, 'notices' => $notices];
        }

        // No new code: revalidate the applied coupon against the current
        // cart/address so a coupon that no longer qualifies (minimum
        // order, zone restriction, ...) is dropped with a notice instead
        // of silently discounting - or redirecting away, as core does.
        if (!empty($_SESSION['cc_id'])) {
            $code = self::currentCouponCode();
            if ($code === '') {
                unset($_SESSION['cc_id']);
            } else {
                $couponId = $coupon->performValidations($code);
                $validationErrors = method_exists($coupon, 'getValidationErrors')
                    ? (array)$coupon->getValidationErrors() : [];
                if (!empty($validationErrors) || empty($couponId)) {
                    unset($_SESSION['cc_id']);
                    $errors = array_merge($errors, array_map('strval', $validationErrors));
                    $notices[] = self::text(
                        'ZENX_OPC_COUPON_NO_LONGER_VALID',
                        'The applied coupon is no longer valid for this order and has been removed.'
                    );
                }
            }
        }
        return ['errors' => $errors, 'notices' => $notices];
    }

    /**
     * Build order totals for the edited addresses with the currently
     * selected shipping method / payment / coupon / credit selections.
     *
     * Follows the core checkout_payment / checkout_confirmation sequence:
     * order -> shipping module -> order_total collect_posts() ->
     * pre_confirmation_check() (sets $credit_covers) -> process().
     * Coupon handling is intercepted first (see handleCouponPost()).
     *
     * @return array{totals:array,totals_html:string,grand_total:float,
     *               grand_total_formatted:string,credit_covers:bool,
     *               errors:string[],notices:string[]}
     */
    public static function buildTotals(array $ship, array $bill, string $email, string $telephone, bool $collectPosts): array
    {
        global $currencies, $credit_covers;
        $errors = [];
        $notices = [];

        self::setAddressOverride($ship, $bill, $email, $telephone);
        require_once DIR_WS_CLASSES . 'order.php';
        $GLOBALS['order'] = new order();
        require_once DIR_WS_CLASSES . 'shipping.php';
        $GLOBALS['shipping_modules'] = new shipping($_SESSION['shipping'] ?? null);
        require_once DIR_WS_CLASSES . 'order_total.php';
        $orderTotalModules = new order_total();
        $GLOBALS['order_total_modules'] = $orderTotalModules;

        if ($collectPosts) {
            $couponResult = self::handleCouponPost();
            $errors = array_merge($errors, $couponResult['errors']);
            $notices = array_merge($notices, $couponResult['notices']);

            // Let every other credit class (gift vouchers, store credit,
            // ...) collect its posted values, but keep ot_coupon out of
            // collect_posts(): it redirects to checkout_payment on error.
            self::sanitizeGuestCreditPosts();
            $savedDcRedeem = $_POST['dc_redeem_code'] ?? null;
            $savedDiscountCoupon = $GLOBALS['discount_coupon'] ?? null;
            unset($_POST['dc_redeem_code']);
            $GLOBALS['discount_coupon'] = null;
            $orderTotalModules->collect_posts();
            if ($savedDcRedeem !== null) {
                $_POST['dc_redeem_code'] = $savedDcRedeem;
            }
            $GLOBALS['discount_coupon'] = $savedDiscountCoupon;
        }

        $credit_covers = false;
        $orderTotalModules->pre_confirmation_check();
        $creditCovers = !empty($credit_covers);
        $totals = $orderTotalModules->process();
        if (!is_array($totals)) {
            $totals = [];
        }
        $grandTotal = (float)($GLOBALS['order']->info['total'] ?? 0);

        return [
            'totals' => $totals,
            'totals_html' => self::renderTotalsHtml($totals),
            'grand_total' => $grandTotal,
            'grand_total_formatted' => isset($currencies) && is_object($currencies)
                ? $currencies->format($grandTotal) : (string)$grandTotal,
            'credit_covers' => $creditCovers,
            'errors' => $errors,
            'notices' => $notices,
        ];
    }

    /* ------------------------------------------------------------------
     * Payment / credit selection
     * ------------------------------------------------------------------ */

    /**
     * Sync the shopper's payment choice into $_SESSION['payment']
     * BEFORE any totals are built, and return the effective choice.
     *
     * Core checkout sets $_SESSION['payment'] on the checkout_payment
     * page, so by checkout_confirmation every order-total module can
     * see it. Payment-dependent order totals (e.g. a payment-module
     * service fee such as ot_paymentmodulefee, which only applies
     * when $_SESSION['payment'] is in its configured module list)
     * therefore work in core - but on this page the choice arrives
     * with each AJAX totals/quote POST and was previously only stored
     * in the session at place-order, after the totals (including the
     * final confirmation totals) had already been built. Clicking
     * Authorize.Net / PayPal refreshed the totals without the fee,
     * and the fee then appeared only when core checkout_process
     * recomputed the order.
     *
     * On a POST the posted choice is authoritative (no radio checked
     * posts nothing, which clears any stale session choice so no fee
     * is shown for a method that is not selected). On a plain page
     * load the session choice stands, so a returning shopper sees the
     * same fee the checked radio implies. Either way the candidate
     * must be an installed payment module (MODULE_PAYMENT_INSTALLED)
     * and not guest-disallowed; anything else clears the session
     * choice instead of trusting a client-supplied code. Full
     * validation against the live selection list still happens at
     * place-order, exactly as before.
     */
    public static function syncSelectedPayment(string $postedPayment, bool $isPost): string
    {
        $candidate = $isPost
            ? trim($postedPayment)
            : trim((string)($_SESSION['payment'] ?? ''));
        if ($candidate !== '') {
            $installed = [];
            foreach (explode(';', self::configString('MODULE_PAYMENT_INSTALLED', '')) as $file) {
                $code = trim($file);
                if (str_ends_with($code, '.php')) {
                    $code = substr($code, 0, -4);
                }
                if ($code !== '') {
                    $installed[] = $code;
                }
            }
            $disallowed = self::isGuestShopper()
                ? self::configList('ZENX_OPC_PAYMENTS_DISALLOWED_FOR_GUEST', 'cod')
                : [];
            if (!in_array($candidate, $installed, true)
                || in_array($candidate, $disallowed, true)) {
                $candidate = '';
            }
        }
        if ($candidate === '') {
            unset($_SESSION['payment']);
        } else {
            $_SESSION['payment'] = $candidate;
        }
        return $candidate;
    }

    /**
     * Payment module selection list (core payment::selection()).
     * Store credit / house credit modules installed as payment modules
     * appear here naturally.
     */
    public static function paymentSelection(): array
    {
        // A shopper who has not entered a billing state yet (every
        // guest on first load, whose blank address defaults to the
        // store country with zone 0) must still SEE zone-restricted
        // payment methods: core modules check the billing zone in
        // update_status(), and zone 0 matches no geo zone, so e.g. a
        // card module restricted to the store's region silently
        // vanished from guest checkout and never came back (the
        // payment list was not refreshed by AJAX either). While the
        // billing zone is unknown, present the store zone for the
        // selection list only; place-order re-validates against the
        // persisted billing address, so a method the real address
        // excludes is still refused there.
        $restoreZone = null;
        $zoneSubstituted = false;
        if (isset($GLOBALS['order']) && is_object($GLOBALS['order'])
            && isset($GLOBALS['order']->billing) && is_array($GLOBALS['order']->billing)
            && empty($GLOBALS['order']->billing['zone_id'])
            && defined('STORE_ZONE') && (int)STORE_ZONE > 0
            && defined('STORE_COUNTRY')
            && (int)($GLOBALS['order']->billing['country']['id'] ?? 0) === (int)STORE_COUNTRY) {
            $restoreZone = $GLOBALS['order']->billing['zone_id'] ?? null;
            $GLOBALS['order']->billing['zone_id'] = (int)STORE_ZONE;
            $zoneSubstituted = true;
        }
        try {
            require_once DIR_WS_CLASSES . 'payment.php';
            $paymentModules = new payment();
            $GLOBALS['payment_modules'] = $paymentModules;
            $selection = $paymentModules->selection();
        } finally {
            if ($zoneSubstituted) {
                $GLOBALS['order']->billing['zone_id'] = $restoreZone;
            }
        }
        if (!is_array($selection)) {
            return [];
        }
        if (self::isGuestShopper()) {
            $disallowed = self::configList('ZENX_OPC_PAYMENTS_DISALLOWED_FOR_GUEST', 'cod');
            if ($disallowed !== []) {
                $selection = array_values(array_filter($selection, static function ($item) use ($disallowed): bool {
                    return !is_array($item) || !in_array((string)($item['id'] ?? ''), $disallowed, true);
                }));
            }
        }
        // Core payment::selection() returns modules in
        // MODULE_PAYMENT_INSTALLED order and never sorts, so a module
        // installed later (appended to that list) shows last no matter
        // what its Sort Order of Display setting says. Honour each
        // module's sort_order here, stable for ties / unknown values.
        $decorated = [];
        foreach (array_values($selection) as $index => $item) {
            $sortOrder = null;
            if (is_array($item)) {
                $id = (string)($item['id'] ?? '');
                if ($id !== '' && isset($GLOBALS[$id]) && is_object($GLOBALS[$id])
                    && isset($GLOBALS[$id]->sort_order)
                    && is_numeric($GLOBALS[$id]->sort_order)) {
                    $sortOrder = (float)$GLOBALS[$id]->sort_order;
                }
            }
            $decorated[] = ['index' => $index, 'sort' => $sortOrder, 'item' => $item];
        }
        usort($decorated, static function (array $a, array $b): int {
            if ($a['sort'] === null && $b['sort'] === null) {
                return $a['index'] <=> $b['index'];
            }
            if ($a['sort'] === null) {
                return 1;
            }
            if ($b['sort'] === null) {
                return -1;
            }
            $bySort = $a['sort'] <=> $b['sort'];
            return $bySort !== 0 ? $bySort : ($a['index'] <=> $b['index']);
        });
        return array_map(static fn(array $row) => $row['item'], $decorated);
    }


    /**
     * Payment-method list HTML. Shared by the initial page render and
     * the AJAX refresh, so a method that appears/disappears when the
     * billing address changes (zone-restricted modules) is rendered
     * exactly the same way both times. Radio ids use core's
     * pmt-<code> convention: payment-module scripts (core
     * methodSelect(), card tokenizers) look the radio up by that id,
     * and a prefixed id left them unable to tell the method was
     * selected, so card payment never tokenized on this page.
     */
    public static function renderPaymentHtml(array $paymentSelection, string $selectedPayment): string
    {
        $html = '';
        if ($paymentSelection === []) {
            $html .= '<p class="zenx-opc-message zenx-opc-message-notice">'
                . self::e(self::text('ZENX_OPC_PAYMENT_NONE_AVAILABLE', 'No payment methods are available. Please contact the store.'))
                . '</p>';
        }
        // Small service-fee note under payment methods that carry a
        // fee, read live from the ot_paymentmodulefee order-total
        // config (module list + matching fee list) so only methods
        // with a real configured fee are labeled, at the exact
        // configured rate. No config / fee disabled = no notes.
        $paymentFeeNotes = [];
        if (defined('MODULE_ORDER_TOTAL_PAYMENTMODULEFEE_STATUS')
            && MODULE_ORDER_TOTAL_PAYMENTMODULEFEE_STATUS === 'true'
            && defined('MODULE_ORDER_TOTAL_PAYMENTMODULEFEE_FEE_ALLOW')
            && MODULE_ORDER_TOTAL_PAYMENTMODULEFEE_FEE_ALLOW === 'true'
            && defined('MODULE_ORDER_TOTAL_PAYMENTMODULEFEE_PAYMENT_MODULES')
            && defined('MODULE_ORDER_TOTAL_PAYMENTMODULEFEE_FEE')) {
            $feeModules = array_map('trim', explode(',', MODULE_ORDER_TOTAL_PAYMENTMODULEFEE_PAYMENT_MODULES));
            $feeValues = array_map('trim', explode(',', MODULE_ORDER_TOTAL_PAYMENTMODULEFEE_FEE));
            foreach ($feeModules as $feeIndex => $feeModule) {
                $feeValue = $feeValues[$feeIndex] ?? '';
                if ($feeModule === '' || $feeValue === '' || (float)$feeValue <= 0) {
                    continue;
                }
                $feeText = substr($feeValue, -1) === '%'
                    ? '+' . $feeValue
                    : '+$' . number_format((float)$feeValue, 2);
                $paymentFeeNotes[$feeModule] = sprintf(
                    self::text('ZENX_OPC_PAYMENT_SERVICE_FEE', '%s service fee'),
                    $feeText
                );
            }
        }
        foreach ($paymentSelection as $selection) {
            if (!is_array($selection)) {
                continue;
            }
            $paymentId = (string)($selection['id'] ?? '');
            $inputId = 'pmt-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $paymentId);
            $moduleTitle = (string)($selection['module'] ?? $paymentId);
            if ($paymentId === 'authorizenet_accept' && strpos($moduleTitle, '<img') === false
                && defined('DIR_WS_TEMPLATE') && defined('DIR_FS_CATALOG')
                && is_file(DIR_FS_CATALOG . DIR_WS_TEMPLATE . 'images/icons/authorizenet-logo.png')) {
                $moduleTitle .= ' <img src="' . DIR_WS_TEMPLATE . 'images/icons/authorizenet-logo.png" alt="Authorize.Net">';
            }
            if (in_array($paymentId, ['zenx_house_credit', 'zenxhousecredit', 'jns_house_credit', 'jnshousecredit'], true)
                && strpos($moduleTitle, '<img') === false) {
                $moduleTitle = '<img src="zc_plugins/ZenxOnePageCheckout/v1.0.15/catalog/includes/templates/default/images/house-credit-badge.svg" alt="House Credit"> ' . $moduleTitle;
            }
            // Logo-only display: when a module title carries a logo
            // image, show just the logo(s) and drop the text beside
            // it. The method name stays available to assistive tech
            // (and as a tooltip) via aria-label/title. Methods
            // without a logo keep their text title unchanged.
            $methodName = html_entity_decode(strip_tags($moduleTitle), ENT_QUOTES, 'UTF-8');
            $methodName = trim((string)preg_replace('/[\s\x{00A0}]+/u', ' ', $methodName));
            if (preg_match_all('/<img\b[^>]*>/i', $moduleTitle, $logoMatches)) {
                $logoAlts = [];
                foreach ($logoMatches[0] as $logoTag) {
                    if (preg_match('/\balt\s*=\s*(["\'])(.*?)\1/i', $logoTag, $altMatch)) {
                        $alt = trim(html_entity_decode($altMatch[2], ENT_QUOTES, 'UTF-8'));
                        if ($alt !== '' && stripos($methodName, $alt) === false) {
                            $logoAlts[] = $alt;
                        }
                    }
                }
                if ($logoAlts !== []) {
                    $methodName = $methodName === ''
                        ? implode(', ', $logoAlts)
                        : trim($methodName . ' (' . implode(', ', $logoAlts) . ')');
                }
                $moduleTitle = implode(' ', $logoMatches[0]);
            }
            if ($methodName === '') {
                $methodName = ucwords(str_replace(['_', '-'], ' ', $paymentId));
            }
            $feeNote = $paymentFeeNotes[$paymentId] ?? '';
            $html .= '<div class="zenx-opc-payment-method">';
            if (count($paymentSelection) > 1 && empty($selection['noradio'])) {
                $html .= '<label class="zenx-opc-method" for="' . self::e($inputId) . '"'
                    . ' title="' . self::e($methodName) . '">'
                    . '<input type="radio" name="payment" id="' . self::e($inputId) . '"'
                    . ' value="' . self::e($paymentId) . '"'
                    . ' aria-label="' . self::e($methodName) . '"'
                    . ($paymentId === $selectedPayment ? ' checked' : '')
                    . ' data-zenx-opc-payment>'
                    // Module titles may contain markup (icons), as in core.
                    . '<span class="zenx-opc-method-title">' . $moduleTitle
                    . ($feeNote !== '' ? '<span class="zenx-opc-payment-fee-note">' . self::e($feeNote) . '</span>' : '')
                    . '</span>'
                    . '</label>';
            } else {
                $html .= '<input type="hidden" name="payment" id="' . self::e($inputId) . '" value="' . self::e($paymentId) . '">'
                    . '<div class="zenx-opc-method zenx-opc-method-static"'
                    . ' title="' . self::e($methodName) . '" aria-label="' . self::e($methodName) . '">'
                    . '<span class="zenx-opc-method-title">' . $moduleTitle
                    . ($feeNote !== '' ? '<span class="zenx-opc-payment-fee-note">' . self::e($feeNote) . '</span>' : '')
                    . '</span>'
                    . '</div>';
            }
            if (!empty($selection['text'])) {
                $html .= '<div class="zenx-opc-payment-text">' . $selection['text'] . '</div>';
            }
            if (isset($selection['error'])) {
                $html .= '<div class="zenx-opc-message zenx-opc-message-error">' . $selection['error'] . '</div>';
            } elseif (!empty($selection['fields']) && is_array($selection['fields'])) {
                $html .= '<div class="zenx-opc-payment-fields">';
                foreach ($selection['fields'] as $field) {
                    if (!is_array($field)) {
                        continue;
                    }
                    $tag = isset($field['tag']) ? (string)$field['tag'] : '';
                    $html .= '<div class="zenx-opc-field">';
                    if (trim((string)($field['title'] ?? '')) !== '') {
                        $html .= '<label' . ($tag !== '' ? ' for="' . self::e($tag) . '"' : '') . '>'
                            . (string)$field['title'] . '</label>';
                    }
                    // Field markup comes from the installed payment module.
                    $html .= (string)($field['field'] ?? '');
                    $html .= '</div>';
                }
                $html .= '</div>';
            }
            $html .= '</div>';
        }
        return $html;
    }

    /**
     * Server-side enforcement for guest-disallowed credit order-totals:
     * strip their posted fields before collect_posts() can apply them.
     */
    public static function sanitizeGuestCreditPosts(): void
    {
        if (!self::isGuestShopper()) {
            return;
        }
        $disallowed = self::configList('ZENX_OPC_ORDER_TOTALS_DISALLOWED_FOR_GUEST', 'ot_gv,ot_sc,ot_zenx_store_credit');
        // ot_sc (old third-party module) and ot_zenx_store_credit (zenX
        // Store Credit & Rewards) post the same opt_credit/storecredit
        // fields, so either code in the guest-disallowed list strips them.
        if (in_array('ot_sc', $disallowed, true) || in_array('ot_zenx_store_credit', $disallowed, true)) {
            unset($_POST['opt_credit'], $_POST['storecredit']);
            unset($_SESSION['storecredit']);
        }
        if (in_array('ot_gv', $disallowed, true)) {
            unset($_POST['gv_redeem_code'], $_POST['cot_gv'], $_POST['opt_gv']);
        }
        foreach ($disallowed as $code) {
            unset($_POST[$code]);
        }
    }

    /**
     * Credit-class selections (gift vouchers, store credit order-total
     * modules, ...) excluding ot_coupon, whose redeem field this page
     * renders itself so it can be applied via AJAX.
     */
    public static function creditSelection(): array
    {
        if (!isset($GLOBALS['order_total_modules']) || !is_object($GLOBALS['order_total_modules'])) {
            require_once DIR_WS_CLASSES . 'order_total.php';
            $GLOBALS['order_total_modules'] = new order_total();
        }
        $selection = $GLOBALS['order_total_modules']->credit_selection();
        if (!is_array($selection)) {
            return [];
        }
        $disallowed = self::isGuestShopper()
            ? self::configList('ZENX_OPC_ORDER_TOTALS_DISALLOWED_FOR_GUEST', 'ot_gv,ot_sc,ot_zenx_store_credit')
            : [];
        return array_values(array_filter($selection, static function ($item) use ($disallowed): bool {
            if (!is_array($item)) {
                return true;
            }
            $id = (string)($item['id'] ?? '');
            return $id !== 'ot_coupon' && !in_array($id, $disallowed, true);
        }));
    }

    /**
     * Credit-class selections (shipping insurance, store credit, gift
     * vouchers, ...) with no Apply button: checking a box or editing an
     * amount auto-refreshes totals via AJAX. Shared by the initial render
     * and AJAX replies so the applied/checked state stays in sync.
     */
    public static function renderCreditSelectionHtml(array $selection): string
    {
        $html = '';
        foreach ($selection as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = (string)($item['id'] ?? '');
            $fieldsHtml = '';
            $applied = false;
            foreach ((array)($item['fields'] ?? []) as $field) {
                if (!is_array($field)) {
                    continue;
                }
                $fieldHtml = (string)($field['field'] ?? '');
                if (preg_match('/type="checkbox"[^>]*checked/', $fieldHtml)) {
                    $applied = true;
                }
                $fieldsHtml .= '<div class="zenx-opc-field">';
                if (trim((string)($field['title'] ?? '')) !== '') {
                    $fieldsHtml .= '<label'
                        . (!empty($field['tag']) ? ' for="' . self::e($field['tag']) . '"' : '')
                        . '>' . (string)$field['title'] . '</label>';
                }
                $fieldsHtml .= $fieldHtml . '</div>';
            }
            if (!empty($item['checkbox'])) {
                if (preg_match('/type="checkbox"[^>]*checked/', (string)$item['checkbox'])) {
                    $applied = true;
                }
                $fieldsHtml .= '<div class="zenx-opc-credit-checkbox">' . (string)$item['checkbox'] . '</div>';
            }
            $html .= '<div class="zenx-opc-credit-selection' . ($applied ? ' zenx-opc-credit-applied' : '') . '"'
                . ' data-zenx-opc-credit="' . self::e($id) . '">'
                . '<h3>' . (string)($item['module'] ?? '') . '</h3>';
            if (!empty($item['redeem_instructions'])) {
                $html .= '<div class="zenx-opc-credit-instructions">'
                    . (string)$item['redeem_instructions'] . '</div>';
            }
            $html .= $fieldsHtml;
            if ($applied) {
                $html .= '<p class="zenx-opc-credit-applied-note">'
                    . self::e(self::text('ZENX_OPC_CREDIT_APPLIED', 'Applied - totals updated.'))
                    . '</p>';
            }
            $html .= '</div>';
        }
        return $html;
    }

    /* ------------------------------------------------------------------
     * Social login area
     * ------------------------------------------------------------------ */

    /**
     * Sign-in / social-login area for guests. If a social-login plugin is
     * present (its page constant is defined, and optionally its manager
     * class with a buttonsHtml() method), its buttons are used; otherwise
     * a plain log-in link is shown. An observer can replace the whole area
     * via NOTIFY_ZENX_OPC_SOCIAL_LOGIN_AREA.
     */
    public static function socialLoginHtml(): string
    {
        global $zco_notifier;
        $html = '';
        // The companion manager class is not auto-loaded on this page;
        // load it from its plugin folder when present.
        if (!class_exists('ZenxSocialLoginManager') && !class_exists('JnsSocialLoginManager')
            && defined('DIR_FS_CATALOG')) {
            foreach (glob(DIR_FS_CATALOG . 'zc_plugins/*/v*/catalog/includes/classes/*SocialLoginManager.php') ?: [] as $managerFile) {
                require_once $managerFile;
                break;
            }
        }
        // Dual-read the social-login companion under either its
        // current or its pre-rename class/constant names.
        foreach (['ZenxSocialLoginManager', 'JnsSocialLoginManager'] as $socialClass) {
            if (class_exists($socialClass)
                && method_exists($socialClass, 'buttonsHtml')
                && (!method_exists($socialClass, 'enabled') || $socialClass::enabled())) {
                $html = (string)$socialClass::buttonsHtml();
                break;
            }
        }
        $socialPage = defined('FILENAME_ZENX_SOCIAL_LOGIN')
            ? FILENAME_ZENX_SOCIAL_LOGIN
            : (defined('FILENAME_JNS_SOCIAL_LOGIN') ? FILENAME_JNS_SOCIAL_LOGIN : null);
        if ($html === '' && $socialPage !== null) {
            // The bare social page has no action and errors; the login
            // page is where the social buttons live.
            $html = '<p class="zenx-opc-social">'
                . '<a class="zenx-opc-button zenx-opc-button-secondary" href="'
                . self::e(zen_href_link(FILENAME_LOGIN, '', 'SSL')) . '">'
                . self::e(self::text('ZENX_OPC_SOCIAL_LOGIN', 'Sign in with a social account'))
                . '</a></p>';
        }
        if (isset($zco_notifier) && is_object($zco_notifier) && method_exists($zco_notifier, 'notify')) {
            $zco_notifier->notify('NOTIFY_ZENX_OPC_SOCIAL_LOGIN_AREA', null, $html);
        }
        return $html;
    }

    /* ------------------------------------------------------------------
     * HTML fragments (shared by the initial page render and AJAX replies,
     * so both always show identical markup)
     * ------------------------------------------------------------------ */

    public static function renderMessagesHtml(array $errors, array $notices): string
    {
        $html = '';
        foreach ($errors as $error) {
            $html .= '<div class="zenx-opc-message zenx-opc-message-error" role="alert">'
                . self::e($error) . '</div>';
        }
        foreach ($notices as $notice) {
            $html .= '<div class="zenx-opc-message zenx-opc-message-notice" role="status">'
                . self::e($notice) . '</div>';
        }
        return $html;
    }

    public static function renderCartHtml(array $lines): string
    {
        if ($lines === []) {
            return '<p class="zenx-opc-empty">'
                . self::e(self::text('ZENX_OPC_CART_EMPTY', 'Your cart is empty.'))
                . '</p>';
        }
        $html = '<ul class="zenx-opc-cart-lines">';
        foreach ($lines as $line) {
            $qty = $line['quantity'];
            $qtyDisplay = (floor($qty) === (float)$qty) ? (string)(int)$qty : rtrim(rtrim((string)$qty, '0'), '.');
            $html .= '<li class="zenx-opc-cart-line">';
            if ($line['image'] !== '' && function_exists('zen_image') && defined('DIR_WS_IMAGES')) {
                $html .= '<span class="zenx-opc-cart-image">'
                    . zen_image(DIR_WS_IMAGES . $line['image'], $line['name'], 56, 56)
                    . '</span>';
            }
            $html .= '<span class="zenx-opc-cart-details">'
                . '<span class="zenx-opc-cart-name">' . self::e($line['name']) . '</span>';
            if ($line['model'] !== '') {
                $html .= '<span class="zenx-opc-cart-model">' . self::e($line['model']) . '</span>';
            }
            foreach ($line['attributes'] as $attribute) {
                $html .= '<span class="zenx-opc-cart-attribute">'
                    . self::e($attribute['option']) . ': ' . self::e($attribute['value'])
                    . '</span>';
            }
            $html .= '<span class="zenx-opc-cart-unit">'
                . self::e($line['unit_price_formatted']) . ' '
                . self::e(self::text('ZENX_OPC_EACH', 'each'))
                . '</span></span>';
            $html .= '<span class="zenx-opc-cart-qty">'
                . '<label class="zenx-opc-visually-hidden" for="zenx-opc-qty-' . self::e($line['id']) . '">'
                . self::e(self::text('ZENX_OPC_CART_QTY', 'Quantity')) . '</label>'
                . '<input type="number" min="0" step="any" inputmode="decimal"'
                . ' id="zenx-opc-qty-' . self::e($line['id']) . '"'
                . ' name="cart_quantity[' . self::e($line['id']) . ']"'
                . ' value="' . self::e($qtyDisplay) . '" data-zenx-opc-qty>'
                . '<button type="submit" name="action" value="update_cart"'
                . (defined('FILENAME_ZENX_CHECKOUT') && function_exists('zen_href_link')
                    ? ' formaction="' . self::e(zen_href_link(
                        FILENAME_ZENX_CHECKOUT,
                        'action=update_cart&remove_uprid=' . urlencode($line['id']),
                        'SSL'
                    )) . '"'
                    : '')
                . ' class="zenx-opc-cart-remove" data-zenx-opc-remove="' . self::e($line['id']) . '"'
                . ' aria-label="' . self::e(self::text('ZENX_OPC_CART_REMOVE', 'Remove')) . '">'
                . self::e(self::text('ZENX_OPC_CART_REMOVE', 'Remove'))
                . '</button></span>';
            $html .= '<span class="zenx-opc-cart-total">' . self::e($line['line_total_formatted']) . '</span>';
            $html .= '</li>';
        }
        $html .= '</ul>';
        return $html;
    }

    /**
     * Shipping methods fragment. Renders every state a shipping module can
     * return: selectable methods (parcel, freight, pickup, ...), module
     * error/notice text (call-for-shipping, no service, ...), module
     * html_input (e.g. a freight delivery-location picker), and the
     * no-methods-at-all case.
     */
    public static function renderShippingHtml(array $quoteResult, bool $addressReady): string
    {
        global $currencies;
        if (!$addressReady) {
            return '<p class="zenx-opc-shipping-placeholder">'
                . self::e(self::text(
                    'ZENX_OPC_SHIPPING_ENTER_ADDRESS',
                    'Enter your shipping address above to see shipping options.'
                ))
                . '</p>';
        }
        $quotes = $quoteResult['quotes'] ?? [];
        $selectedId = $quoteResult['selected']['id'] ?? '';
        // A freight delivery-location picker (module html_input) only
        // applies when a freight method is chosen: with a pickup-only
        // method selected it starts hidden, and the template JS keeps
        // it in sync as the selection changes. One or the other.
        $selectedTitle = '';
        foreach ($quotes as $quote) {
            foreach (($quote['methods'] ?? []) as $method) {
                if (((string)($quote['id'] ?? '') . '_' . (string)($method['id'] ?? '')) === $selectedId) {
                    $selectedTitle = (string)($method['title'] ?? '');
                }
            }
        }
        $pickupOnlySelected = $selectedId !== ''
            && (preg_match('/pickup/i', $selectedId) === 1
                || (preg_match('/pickup/i', $selectedTitle) === 1
                    && preg_match('/freight/i', $selectedTitle) !== 1));
        $html = '';
        $renderedMethods = 0;

        foreach ($quotes as $quote) {
            $moduleTitle = (string)($quote['module'] ?? '');
            $methods = (isset($quote['methods']) && is_array($quote['methods'])) ? $quote['methods'] : [];
            $error = isset($quote['error']) ? trim((string)$quote['error']) : '';

            if ($methods === [] && $error === '' && empty($quote['html_input'])) {
                continue;
            }
            $html .= '<div class="zenx-opc-shipping-module">';
            if ($moduleTitle !== '' && count($quotes) > 1) {
                $html .= '<h3 class="zenx-opc-shipping-module-title">' . self::e($moduleTitle) . '</h3>';
            }
            if ($error !== '') {
                // Module error/notice text (call for shipping, pickup-only
                // notices, service unavailable, ...). Escaped: titles and
                // notices are plain text in core shipping modules.
                $html .= '<div class="zenx-opc-message zenx-opc-message-notice zenx-opc-shipping-notice" role="status">'
                    . nl2br(self::e($error)) . '</div>';
            }
            if (!empty($quote['html_input'])) {
                // Trusted installed-module markup (e.g. freight
                // delivery-location picker), as core templates output it.
                // The freight picker starts hidden when a pickup-only
                // method is selected; template JS syncs on change and
                // after AJAX refreshes (scripts inside AJAX fragments
                // do not run, so the module's own inline sync cannot).
                $isFreightPicker = str_contains((string)$quote['html_input'], 'zenx-freight-location')
                    || str_contains((string)$quote['html_input'], 'jns-freight-location'); // pre-rename picker class
                $html .= '<div class="zenx-opc-shipping-html-input"'
                    . ($isFreightPicker ? ' data-zenx-opc-freight-picker' : '')
                    . ($isFreightPicker && $pickupOnlySelected ? ' hidden' : '')
                    . '>' . $quote['html_input'] . '</div>';
            }
            foreach ($methods as $method) {
                if (!isset($method['id'], $method['title'], $method['cost'])) {
                    continue;
                }
                $methodId = (string)$quote['id'] . '_' . (string)$method['id'];
                $cost = (float)$method['cost'];
                $costFormatted = $cost == 0.0
                    ? self::text('ZENX_OPC_FREE_SHIPPING', 'Free')
                    : (isset($currencies) && is_object($currencies) ? $currencies->format($cost) : (string)$cost);
                $inputId = 'zenx-opc-shipping-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $methodId);
                // A shipping title may carry simple formatting: a
                // multi-shipment title puts each shipment on its
                // own lines with bold headings, a pickup address
                // sits on its own line. Escape everything, then
                // restore only that safe subset (no attributes),
                // so the breaks render instead of showing as
                // literal tags or gluing the lines together.
                $titleHtml = strtr(nl2br(self::e($method['title'])), [
                    '&lt;strong&gt;' => '<strong>',
                    '&lt;/strong&gt;' => '</strong>',
                    '&lt;em&gt;' => '<em>',
                    '&lt;/em&gt;' => '</em>',
                    '&lt;br&gt;' => '<br>',
                    '&lt;br /&gt;' => '<br>',
                    '&lt;br/&gt;' => '<br>',
                    '&amp;nbsp;' => '&nbsp;',
                ]);
                $html .= '<label class="zenx-opc-method" for="' . self::e($inputId) . '">'
                    . '<input type="radio" name="shipping" id="' . self::e($inputId) . '"'
                    . ' value="' . self::e($methodId) . '"'
                    . ($methodId === $selectedId ? ' checked' : '')
                    . ' data-zenx-opc-shipping>'
                    . '<span class="zenx-opc-method-title">' . $titleHtml . '</span>'
                    . '<span class="zenx-opc-method-cost">' . self::e($costFormatted) . '</span>'
                    . '</label>';
                $renderedMethods++;
            }
            $html .= '</div>';
        }

        if ($renderedMethods === 0 && $html === '') {
            $html = '<div class="zenx-opc-message zenx-opc-message-notice" role="status">'
                . self::e(self::text(
                    'ZENX_OPC_SHIPPING_NONE_AVAILABLE',
                    'No shipping methods are available for this order online. Please contact the store to complete your order.'
                ))
                . '</div>';
        }
        return $html;
    }

    public static function renderTotalsHtml(array $totals): string
    {
        if ($totals === []) {
            return '';
        }
        $html = '<table class="zenx-opc-totals-table"><tbody>';
        foreach ($totals as $row) {
            $code = preg_replace('/[^A-Za-z0-9_-]/', '-', (string)($row['code'] ?? ''));
            $isGrand = (($row['code'] ?? '') === 'ot_total');
            // Title/text come from installed order-total modules and may
            // contain markup, exactly as core checkout outputs them.
            $html .= '<tr class="zenx-opc-total-row zenx-opc-total-' . self::e($code)
                . ($isGrand ? ' zenx-opc-total-grand' : '') . '">'
                . '<th scope="row">' . (string)($row['title'] ?? '') . '</th>'
                . '<td>' . (string)($row['text'] ?? '') . '</td>'
                . '</tr>';
        }
        $html .= '</tbody></table>';
        return $html;
    }
}
