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
 * @version zenX One Page Checkout v1.0.0
 */

if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

/**
 * Observer that injects the shopper's in-progress addresses into every
 * core order object built during a quote/totals request. Attached and
 * detached by JnsOnePageCheckout::setAddressOverride() /
 * clearAddressOverride(); it is never left attached for order placement,
 * where the persisted address-book entries are used instead.
 */
class JnsOnePageCheckoutAddressObserver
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
            // $param2 = tax country id, $param3 = tax zone id (by reference).
            // Core cannot derive these from address-book ids while the
            // shopper is editing (guest / unsaved address), so supply the
            // values implied by STORE_PRODUCT_TAX_BASIS and the overrides.
            $param2 = $this->taxCountryId;
            $param3 = $this->taxZoneId;
        }
    }
}

class JnsOnePageCheckout
{
    /** @var JnsOnePageCheckoutAddressObserver|null */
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
        return self::configBool('ZENX_OPC_ENABLED', false);
    }

    public static function allowGuest(): bool
    {
        return self::configBool('ZENX_OPC_ALLOW_GUEST', false);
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
                $parts[] = strtolower(trim((string)($addr[$field] ?? '')));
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

        $observer = new JnsOnePageCheckoutAddressObserver();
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
            $addr['state'] = trim((string)$row['entry_state']) !== ''
                ? (string)$row['entry_state']
                : (string)($row['zone_code'] ?? '');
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
        return isset($_SESSION['cart']) && is_object($_SESSION['cart'])
            && method_exists($_SESSION['cart'], 'get_content_type')
            && $_SESSION['cart']->get_content_type() === 'virtual';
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
     * Payment module selection list (core payment::selection()).
     * Store credit / house credit modules installed as payment modules
     * appear here naturally.
     */
    public static function paymentSelection(): array
    {
        require_once DIR_WS_CLASSES . 'payment.php';
        $paymentModules = new payment();
        $GLOBALS['payment_modules'] = $paymentModules;
        $selection = $paymentModules->selection();
        return is_array($selection) ? $selection : [];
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
        return array_values(array_filter($selection, static function ($item): bool {
            return !is_array($item) || (($item['id'] ?? '') !== 'ot_coupon');
        }));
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
        if (class_exists('JnsSocialLoginManager')
            && method_exists('JnsSocialLoginManager', 'buttonsHtml')
            && (!method_exists('JnsSocialLoginManager', 'enabled') || JnsSocialLoginManager::enabled())) {
            $html = (string)JnsSocialLoginManager::buttonsHtml();
        }
        if ($html === '' && defined('FILENAME_JNS_SOCIAL_LOGIN')) {
            $html = '<p class="zenx-opc-social">'
                . '<a class="zenx-opc-button zenx-opc-button-secondary" href="'
                . self::e(zen_href_link(FILENAME_JNS_SOCIAL_LOGIN, '', 'SSL')) . '">'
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
                $isFreightPicker = str_contains((string)$quote['html_input'], 'jns-freight-location');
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
                $html .= '<label class="zenx-opc-method" for="' . self::e($inputId) . '">'
                    . '<input type="radio" name="shipping" id="' . self::e($inputId) . '"'
                    . ' value="' . self::e($methodId) . '"'
                    . ($methodId === $selectedId ? ' checked' : '')
                    . ' data-zenx-opc-shipping>'
                    . '<span class="zenx-opc-method-title">' . nl2br(self::e($method['title'])) . '</span>'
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
