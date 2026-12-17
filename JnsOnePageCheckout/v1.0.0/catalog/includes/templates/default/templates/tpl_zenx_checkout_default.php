<?php
/**
 * zenX One Page Checkout - template
 *
 * Renders either:
 *  - the one-page form in two columns (left: contact, addresses,
 *    comments, coupon; right: shipping, payment, summary/totals)
 *    with inline JS for AJAX quote/totals/cart refreshes, or
 *  - the confirmation form after a validated place-order POST, which
 *    posts the payment module's process_button() output to core
 *    checkout_process (auto-submitting when the module provides no
 *    button/fields of its own).
 *
 * No external assets; styling is zenx_checkout.css (per-page sheet, auto-loaded by the CSS loader).
 *
 * @copyright Copyright 2026 zenX
 * @license http://www.zen-cart.com/license/2_0.txt GNU Public License V2.0
 * @version zenX One Page Checkout v1.0.0
 */

if (!isset($zenxOpc) || !is_array($zenxOpc)) {
    return;
}
$opc = $zenxOpc;
$e = static fn($value): string => JnsOnePageCheckout::e($value);
$t = static fn(string $constant, string $fallback): string => JnsOnePageCheckout::text($constant, $fallback);
?>
<div class="centerColumn zenx-opc">
<?php if (!empty($opc['confirmation'])) {
    $confirmation = $opc['confirmation'];
    ?>
    <h1><?php echo $e($t('ZENX_OPC_CONFIRM_HEADING', 'Confirm your order')); ?></h1>
    <?php echo JnsOnePageCheckout::renderMessagesHtml($opc['errors'], $opc['notices']); ?>
    <div class="zenx-opc-confirmation">
        <div class="zenx-opc-confirm-addresses">
            <?php if (empty($confirmation['virtual'])) { ?>
            <section class="zenx-opc-card">
                <h2><?php echo $e($t('ZENX_OPC_HEADING_SHIPPING_ADDRESS', 'Shipping address')); ?></h2>
                <address><?php
                    $addr = JnsOnePageCheckout::orderAddress($confirmation['ship']);
                    echo zen_address_format($addr['format_id'], $addr, 1, ' ', '<br>');
                ?></address>
                <p class="zenx-opc-confirm-method">
                    <strong><?php echo $e($t('ZENX_OPC_HEADING_SHIPPING_METHOD', 'Shipping method')); ?>:</strong>
                    <?php echo nl2br($e($confirmation['shipping_title'])); ?>
                </p>
            </section>
            <?php } ?>
            <section class="zenx-opc-card">
                <h2><?php echo $e($t('ZENX_OPC_HEADING_BILLING_ADDRESS', 'Billing address')); ?></h2>
                <address><?php
                    $addr = JnsOnePageCheckout::orderAddress($confirmation['bill']);
                    echo zen_address_format($addr['format_id'], $addr, 1, ' ', '<br>');
                ?></address>
                <p class="zenx-opc-confirm-method">
                    <strong><?php echo $e($t('ZENX_OPC_HEADING_PAYMENT_METHOD', 'Payment method')); ?>:</strong>
                    <?php echo $e($confirmation['payment_title']); ?>
                </p>
            </section>
        </div>
        <section class="zenx-opc-card zenx-opc-confirm-totals">
            <h2><?php echo $e($t('ZENX_OPC_HEADING_ORDER_TOTALS', 'Order totals')); ?></h2>
            <?php echo $confirmation['totals_html']; ?>
        </section>
        <?php
        echo zen_draw_form(
            'checkout_confirmation',
            $confirmation['form_action_url'],
            'post',
            'id="zenx-opc-confirmation-form"'
        );
        // Payment module hidden fields / button, exactly as core
        // checkout_confirmation outputs process_button().
        echo $confirmation['process_button_html'];
        ?>
        <div class="zenx-opc-confirm-actions">
            <button type="submit" class="zenx-opc-button zenx-opc-button-primary" id="zenx-opc-confirm-button">
                <?php echo $e($confirmation['auto_submit']
                    ? $t('ZENX_OPC_PLACING_ORDER', 'Placing your order...')
                    : $t('ZENX_OPC_CONFIRM_ORDER', 'Confirm order')); ?>
            </button>
            <a class="zenx-opc-back-link" href="<?php echo $e(zen_href_link(FILENAME_ZENX_CHECKOUT, '', 'SSL')); ?>">
                <?php echo $e($t('ZENX_OPC_BACK_TO_CHECKOUT', 'Back to checkout')); ?>
            </a>
        </div>
        </form>
        <?php if (!empty($confirmation['auto_submit'])) { ?>
        <script>
        (function () {
            try { sessionStorage.removeItem('zenxOpcForm'); } catch (err) {}
            var form = document.getElementById('zenx-opc-confirmation-form');
            if (form) {
                // Payment module provided no fields/button of its own:
                // submit straight to core checkout_process.
                setTimeout(function () { form.submit(); }, 50);
            }
        })();
        </script>
        <?php } ?>
    </div>
<?php } else {
    $state = $opc['state'];
    $renderAddressFields = static function (
        string $prefix,
        array $addr,
        array $zones,
        array $countries
    ) use ($e, $t): void {
        $field = static function (
            string $name,
            string $label,
            string $value,
            string $autocomplete,
            bool $required = false,
            string $type = 'text'
        ) use ($prefix, $e): void {
            $id = 'zenx-opc-' . $prefix . '-' . str_replace('_', '-', $name);
            echo '<div class="zenx-opc-field">';
            echo '<label for="' . $e($id) . '">' . $e($label)
                . ($required ? ' <span class="zenx-opc-required" aria-hidden="true">*</span>' : '')
                . '</label>';
            echo '<input type="' . $e($type) . '" id="' . $e($id) . '"'
                . ' name="' . $e($prefix . '_' . $name) . '"'
                . ' value="' . $e($value) . '"'
                . ' autocomplete="' . $e($autocomplete) . '"'
                . ($required ? ' required' : '')
                . ' data-zenx-opc-address>';
            echo '</div>';
        };
        $section = ($prefix === 'ship') ? 'shipping' : 'billing';
        echo '<div class="zenx-opc-grid-2">';
        $field('firstname', $t('ZENX_OPC_FIRST_NAME', 'First name'), $addr['firstname'], $section . ' given-name', true);
        $field('lastname', $t('ZENX_OPC_LAST_NAME', 'Last name'), $addr['lastname'], $section . ' family-name', true);
        echo '</div>';
        $field('company', $t('ZENX_OPC_COMPANY', 'Company (optional)'), $addr['company'], $section . ' organization');
        $field('street_address', $t('ZENX_OPC_STREET_ADDRESS', 'Street address'), $addr['street_address'], $section . ' address-line1', true);
        $field('suburb', $t('ZENX_OPC_SUBURB', 'Address line 2 (optional)'), $addr['suburb'], $section . ' address-line2');
        echo '<div class="zenx-opc-grid-2">';
        $field('city', $t('ZENX_OPC_CITY', 'City'), $addr['city'], $section . ' address-level2', true);
        $field('postcode', $t('ZENX_OPC_POSTCODE', 'Postcode / ZIP'), $addr['postcode'], $section . ' postal-code', true);
        echo '</div>';

        $hasZones = $zones !== [];
        echo '<div class="zenx-opc-grid-2">';
        // Zone pulldown (shown when the country has zones)
        echo '<div class="zenx-opc-field" data-zenx-opc-zone-wrap="' . $e($prefix) . '"'
            . ($hasZones ? '' : ' hidden') . '>';
        echo '<label for="zenx-opc-' . $e($prefix) . '-zone-id">'
            . $e($t('ZENX_OPC_STATE', 'State / Zone')) . '</label>';
        echo '<select id="zenx-opc-' . $e($prefix) . '-zone-id"'
            . ' name="' . $e($prefix) . '_zone_id"'
            . ' autocomplete="' . $e($section) . ' address-level1"'
            . ' data-zenx-opc-address data-zenx-opc-zone-select="' . $e($prefix) . '"'
            . ($hasZones ? '' : ' disabled') . '>';
        echo '<option value="0">' . $e($t('ZENX_OPC_PLEASE_SELECT', 'Select...')) . '</option>';
        foreach ($zones as $zone) {
            echo '<option value="' . (int)$zone['id'] . '"'
                . ((int)$zone['id'] === (int)$addr['zone_id'] ? ' selected' : '')
                . '>' . $e($zone['text']) . '</option>';
        }
        echo '</select></div>';
        // Free-text state (shown when the country has no zone list)
        echo '<div class="zenx-opc-field" data-zenx-opc-state-wrap="' . $e($prefix) . '"'
            . ($hasZones ? ' hidden' : '') . '>';
        echo '<label for="zenx-opc-' . $e($prefix) . '-state">'
            . $e($t('ZENX_OPC_STATE', 'State / Zone')) . '</label>';
        echo '<input type="text" id="zenx-opc-' . $e($prefix) . '-state"'
            . ' name="' . $e($prefix) . '_state"'
            . ' value="' . $e($addr['state']) . '"'
            . ' autocomplete="' . $e($section) . ' address-level1"'
            . ' data-zenx-opc-address'
            . ($hasZones ? ' disabled' : '') . '>';
        echo '</div>';
        // Country
        echo '<div class="zenx-opc-field">';
        echo '<label for="zenx-opc-' . $e($prefix) . '-country-id">'
            . $e($t('ZENX_OPC_COUNTRY', 'Country')) . '</label>';
        echo '<select id="zenx-opc-' . $e($prefix) . '-country-id"'
            . ' name="' . $e($prefix) . '_country_id"'
            . ' autocomplete="' . $e($section) . ' country"'
            . ' data-zenx-opc-address data-zenx-opc-country="' . $e($prefix) . '">';
        foreach ($countries as $country) {
            echo '<option value="' . (int)$country['countries_id'] . '"'
                . ((int)$country['countries_id'] === (int)$addr['country_id'] ? ' selected' : '')
                . '>' . $e($country['countries_name']) . '</option>';
        }
        echo '</select></div>';
        echo '</div>';
    };
    ?>
    <h1><?php echo $e($t('ZENX_OPC_HEADING_CHECKOUT', 'Checkout')); ?></h1>

    <div id="zenx-opc-messages">
        <?php echo JnsOnePageCheckout::renderMessagesHtml($opc['errors'], $opc['notices']); ?>
        <?php
        global $messageStack;
        if (isset($messageStack) && is_object($messageStack)
            && $messageStack->size('checkout_payment') > 0) {
            echo $messageStack->output('checkout_payment');
        }
        ?>
    </div>

    <?php if ($opc['errors'] !== []) { ?>
    <script>
    (function () {
        var messages = document.getElementById('zenx-opc-messages');
        if (messages) { messages.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
    })();
    </script>
    <?php } ?>

    <?php if (!$opc['logged_in']) { ?>
    <section class="zenx-opc-card zenx-opc-login-card">
        <h2><?php echo $e($t('ZENX_OPC_LOGIN_HEADING', 'Returning customer?')); ?></h2>
        <p>
            <a class="zenx-opc-button zenx-opc-button-secondary"
               href="<?php echo $e(zen_href_link(FILENAME_LOGIN, '', 'SSL')); ?>">
                <?php echo $e($t('ZENX_OPC_LOGIN_BUTTON', 'Log in')); ?>
            </a>
        </p>
        <?php echo $opc['social_html']; ?>
        <p class="zenx-opc-guest-note">
            <?php echo $e($t('ZENX_OPC_GUEST_TEXT', 'Or check out as a guest below - no account needed.')); ?>
        </p>
    </section>
    <?php } ?>

    <?php
    echo zen_draw_form(
        'zenx_checkout',
        zen_href_link(FILENAME_ZENX_CHECKOUT, '', 'SSL'),
        'post',
        'id="zenx-opc-form" novalidate'
    );
    ?>
    <div class="zenx-opc-layout">
        <div class="zenx-opc-col zenx-opc-col-left">

            <fieldset class="zenx-opc-card">
                <legend><?php echo $e($t('ZENX_OPC_CONTACT', 'Contact information')); ?></legend>
                <div class="zenx-opc-grid-2">
                    <div class="zenx-opc-field">
                        <label for="zenx-opc-email"><?php echo $e($t('ZENX_OPC_EMAIL', 'Email address')); ?></label>
                        <input type="email" id="zenx-opc-email" name="email_address"
                               value="<?php echo $e($opc['email_address']); ?>"
                               autocomplete="email" required
                               <?php echo $opc['logged_in'] ? 'readonly' : ''; ?>>
                    </div>
                    <div class="zenx-opc-field">
                        <label for="zenx-opc-telephone"><?php echo $e($t('ZENX_OPC_TELEPHONE', 'Telephone')); ?></label>
                        <input type="tel" id="zenx-opc-telephone" name="telephone"
                               value="<?php echo $e($opc['telephone']); ?>"
                               autocomplete="tel">
                    </div>
                </div>
            </fieldset>

            <?php if (empty($opc['virtual'])) { ?>
            <fieldset class="zenx-opc-card">
                <legend><?php echo $e($t('ZENX_OPC_HEADING_SHIPPING_ADDRESS', 'Shipping address')); ?></legend>
                <?php if (count($opc['entries']) > 1) { ?>
                <div class="zenx-opc-field">
                    <label for="zenx-opc-ship-address-book"><?php echo $e($t('ZENX_OPC_SELECT_ADDRESS', 'Saved addresses')); ?></label>
                    <select id="zenx-opc-ship-address-book" data-zenx-opc-address-book="ship">
                        <option value=""><?php echo $e($t('ZENX_OPC_NEW_ADDRESS', 'Enter / edit address below')); ?></option>
                        <?php foreach ($opc['entries'] as $entry) { ?>
                        <option value="<?php echo (int)$entry['address_book_id']; ?>">
                            <?php echo $e(trim($entry['firstname'] . ' ' . $entry['lastname'] . ', '
                                . $entry['street_address'] . ', ' . $entry['city'] . ' ' . $entry['postcode'])); ?>
                        </option>
                        <?php } ?>
                    </select>
                </div>
                <?php } ?>
                <?php $renderAddressFields('ship', $opc['ship'], $opc['ship_zones'], $opc['countries']); ?>
            </fieldset>

            <?php } ?>

            <fieldset class="zenx-opc-card">
                <legend><?php echo $e($t('ZENX_OPC_HEADING_BILLING_ADDRESS', 'Billing address')); ?></legend>
                <?php if (empty($opc['virtual'])) { ?>
                <label class="zenx-opc-checkbox">
                    <input type="checkbox" name="bill_same" value="1" id="zenx-opc-bill-same"
                           <?php echo !empty($opc['bill_same']) ? 'checked' : ''; ?>>
                    <?php echo $e($t('ZENX_OPC_PAYMENT_BILLING_SAME', 'Same as shipping address')); ?>
                </label>
                <?php } ?>
                <div id="zenx-opc-bill-fields" <?php echo (!empty($opc['bill_same']) && empty($opc['virtual'])) ? 'hidden' : ''; ?>>
                    <?php if (count($opc['entries']) > 1) { ?>
                    <div class="zenx-opc-field">
                        <label for="zenx-opc-bill-address-book"><?php echo $e($t('ZENX_OPC_SELECT_ADDRESS', 'Saved addresses')); ?></label>
                        <select id="zenx-opc-bill-address-book" data-zenx-opc-address-book="bill">
                            <option value=""><?php echo $e($t('ZENX_OPC_NEW_ADDRESS', 'Enter / edit address below')); ?></option>
                            <?php foreach ($opc['entries'] as $entry) { ?>
                            <option value="<?php echo (int)$entry['address_book_id']; ?>">
                                <?php echo $e(trim($entry['firstname'] . ' ' . $entry['lastname'] . ', '
                                    . $entry['street_address'] . ', ' . $entry['city'] . ' ' . $entry['postcode'])); ?>
                            </option>
                            <?php } ?>
                        </select>
                    </div>
                    <?php } ?>
                    <?php $renderAddressFields('bill', $opc['bill'], $opc['bill_zones'], $opc['countries']); ?>
                </div>
            </fieldset>

            <fieldset class="zenx-opc-card">
                <legend><?php echo $e($t('ZENX_OPC_HEADING_COMMENTS', 'Order comments (optional)')); ?></legend>
                <label class="zenx-opc-visually-hidden" for="zenx-opc-comments">
                    <?php echo $e($t('ZENX_OPC_HEADING_COMMENTS', 'Order comments (optional)')); ?>
                </label>
                <textarea id="zenx-opc-comments" name="comments" rows="3"><?php echo $e($opc['comments']); ?></textarea>
                <?php
                // Observer-injected extra fields (e.g. store-specific
                // acknowledgments), validated via
                // NOTIFY_ZENX_OPC_BEFORE_PLACE_ORDER.
                global $zco_notifier;
                $zenxOpcExtraFields = '';
                if (isset($zco_notifier) && is_object($zco_notifier)) {
                    $zco_notifier->notify('NOTIFY_ZENX_OPC_EXTRA_FIELDS', null, $zenxOpcExtraFields);
                }
                echo $zenxOpcExtraFields;
                // Store acknowledgment integration: if the store provides
                // a vapor-barrier (Visqueen) opt-out helper, require its
                // checkbox here so checkout_process never bounces the order.
                if (function_exists('visqueen_optout_needed') && visqueen_optout_needed()) {
                    echo '<label class="zenx-opc-checkbox zenx-opc-visqueen">'
                        . '<input type="checkbox" name="visqueen_ack" value="1" id="zenx-opc-visqueen-ack">'
                        . '<span>' . $e(defined('TEXT_VISQUEEN_ACK_CONFIRM')
                            ? TEXT_VISQUEEN_ACK_CONFIRM
                            : 'I understand click-lock flooring over concrete needs a 6-mil vapor barrier, and I am choosing to proceed without one.')
                        . '</span></label>';
                }
                ?>
                <?php if (!empty($opc['require_terms'])) { ?>
                <label class="zenx-opc-checkbox zenx-opc-terms">
                    <input type="checkbox" name="conditions" value="1" id="zenx-opc-conditions">
                    <span>
                        <?php echo $e($t('ZENX_OPC_TERMS', 'I have read and agree to the')); ?>
                        <?php if (defined('FILENAME_CONDITIONS')) { ?>
                        <a href="<?php echo $e(zen_href_link(FILENAME_CONDITIONS)); ?>" target="_blank" rel="noopener">
                            <?php echo $e($t('ZENX_OPC_TERMS_LINK', 'terms and conditions')); ?>
                        </a>
                        <?php } else { ?>
                        <?php echo $e($t('ZENX_OPC_TERMS_LINK', 'terms and conditions')); ?>
                        <?php } ?>
                    </span>
                </label>
                <?php } ?>
            </fieldset>

            <?php if (!empty($state['coupon_enabled'])) { ?>
            <fieldset class="zenx-opc-card zenx-opc-coupon-card">
                <legend><?php echo $e($t('ZENX_OPC_HEADING_COUPON', 'Discount coupon')); ?></legend>
            <div class="zenx-opc-coupon">
                <?php if ($state['coupon_code'] !== '') { ?>
                <p class="zenx-opc-coupon-applied">
                    <?php echo $e($t('ZENX_OPC_COUPON_APPLIED_LABEL', 'Applied coupon:')); ?>
                    <strong><?php echo $e($state['coupon_code']); ?></strong>
                    <button type="submit" name="action" value="quote"
                            class="zenx-opc-button zenx-opc-button-small"
                            data-zenx-opc-remove-coupon
                            formaction="<?php echo $e(zen_href_link(
                                FILENAME_ZENX_CHECKOUT,
                                'action=quote&remove_coupon=1',
                                'SSL'
                            )); ?>">
                        <?php echo $e($t('ZENX_OPC_COUPON_REMOVE', 'Remove')); ?>
                    </button>
                </p>
                <?php } ?>
                <div class="zenx-opc-coupon-row">
                    <label class="zenx-opc-visually-hidden" for="zenx-opc-coupon-code">
                        <?php echo $e($t('ZENX_OPC_COUPON_CODE', 'Coupon code')); ?>
                    </label>
                    <input type="text" id="zenx-opc-coupon-code" name="dc_redeem_code" value=""
                           autocomplete="off"
                           placeholder="<?php echo $e($t('ZENX_OPC_COUPON_PLACEHOLDER', 'Enter coupon code')); ?>">
                    <button type="submit" name="action" value="quote"
                            class="zenx-opc-button zenx-opc-button-secondary"
                            data-zenx-opc-apply-coupon>
                        <?php echo $e($t('ZENX_OPC_COUPON_APPLY', 'Apply')); ?>
                    </button>
                </div>
            </div>
            </fieldset>
            <?php } ?>
        </div>

        <div class="zenx-opc-col zenx-opc-col-right">

            <?php if (empty($opc['virtual'])) { ?>
            <fieldset class="zenx-opc-card">
                <legend><?php echo $e($t('ZENX_OPC_HEADING_SHIPPING_METHOD', 'Shipping method')); ?></legend>
                <div id="zenx-opc-shipping">
                    <?php echo $state['shipping_html']; ?>
                </div>
                <noscript>
                    <button type="submit" name="action" value="quote" class="zenx-opc-button zenx-opc-button-secondary">
                        <?php echo $e($t('ZENX_OPC_UPDATE_SHIPPING', 'Update shipping options')); ?>
                    </button>
                </noscript>
            </fieldset>
            <?php } ?>

            <fieldset class="zenx-opc-card" id="zenx-opc-payment-card">
                <legend><?php echo $e($t('ZENX_OPC_HEADING_PAYMENT_METHOD', 'Payment method')); ?></legend>
                <div id="zenx-opc-credit-covers" class="zenx-opc-message zenx-opc-message-notice"
                     role="status" <?php echo empty($state['totals']['credit_covers']) ? 'hidden' : ''; ?>>
                    <?php echo $e($t(
                        'ZENX_OPC_CREDIT_COVERS_NOTICE',
                        'Your available credit covers this order in full - no payment method is needed.'
                    )); ?>
                </div>
                <div id="zenx-opc-payment-methods">
                <?php
                $paymentSelection = $state['payment_selection'];
                if ($paymentSelection === []) {
                    echo '<p class="zenx-opc-message zenx-opc-message-notice">'
                        . $e($t('ZENX_OPC_PAYMENT_NONE_AVAILABLE', 'No payment methods are available. Please contact the store.'))
                        . '</p>';
                }
                // Small service-fee note under payment methods that carry
                // a fee, read live from the ot_paymentmodulefee order-total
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
                            $t('ZENX_OPC_PAYMENT_SERVICE_FEE', '%s service fee'),
                            $feeText
                        );
                    }
                }
                foreach ($paymentSelection as $selection) {
                    $paymentId = (string)($selection['id'] ?? '');
                    $inputId = 'zenx-opc-pmt-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $paymentId);
                    $moduleTitle = (string)($selection['module'] ?? $paymentId);
                    if ($paymentId === 'authorizenet_accept' && strpos($moduleTitle, '<img') === false
                        && defined('DIR_WS_TEMPLATE') && defined('DIR_FS_CATALOG')
                        && is_file(DIR_FS_CATALOG . DIR_WS_TEMPLATE . 'images/icons/authorizenet-logo.png')) {
                        $moduleTitle .= ' <img src="' . DIR_WS_TEMPLATE . 'images/icons/authorizenet-logo.png" alt="Authorize.Net">';
                    }
                    if (($paymentId === 'jns_house_credit' || $paymentId === 'jnshousecredit')
                        && strpos($moduleTitle, '<img') === false) {
                        $moduleTitle = '<img src="zc_plugins/JnsOnePageCheckout/v1.0.0/catalog/includes/templates/default/images/house-credit-badge.svg" alt="House Credit"> ' . $moduleTitle;
                    }
                    // Logo-only display: when a module title carries a logo
                    // image, show just the logo(s) and drop the text beside
                    // it. The method name stays available to assistive tech
                    // (and as a tooltip) via aria-label/title. Methods
                    // without a logo keep their text title unchanged.
                    $methodName = html_entity_decode(strip_tags($moduleTitle), ENT_QUOTES, 'UTF-8');
                    $methodName = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $methodName));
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
                    echo '<div class="zenx-opc-payment-method">';
                    if (count($paymentSelection) > 1 && empty($selection['noradio'])) {
                        echo '<label class="zenx-opc-method" for="' . $e($inputId) . '"'
                            . ' title="' . $e($methodName) . '">'
                            . '<input type="radio" name="payment" id="' . $e($inputId) . '"'
                            . ' value="' . $e($paymentId) . '"'
                            . ' aria-label="' . $e($methodName) . '"'
                            . ($paymentId === $opc['selected_payment'] ? ' checked' : '')
                            . ' data-zenx-opc-payment>'
                            // Module titles may contain markup (icons), as in core.
                            . '<span class="zenx-opc-method-title">' . $moduleTitle
                            . ($feeNote !== '' ? '<span class="zenx-opc-payment-fee-note">' . $e($feeNote) . '</span>' : '')
                            . '</span>'
                            . '</label>';
                    } else {
                        echo '<input type="hidden" name="payment" value="' . $e($paymentId) . '">'
                            . '<div class="zenx-opc-method zenx-opc-method-static"'
                            . ' title="' . $e($methodName) . '" aria-label="' . $e($methodName) . '">'
                            . '<span class="zenx-opc-method-title">' . $moduleTitle
                            . ($feeNote !== '' ? '<span class="zenx-opc-payment-fee-note">' . $e($feeNote) . '</span>' : '')
                            . '</span>'
                            . '</div>';
                    }
                    if (!empty($selection['text'])) {
                        echo '<div class="zenx-opc-payment-text">' . $selection['text'] . '</div>';
                    }
                    if (isset($selection['error'])) {
                        echo '<div class="zenx-opc-message zenx-opc-message-error">' . $selection['error'] . '</div>';
                    } elseif (!empty($selection['fields']) && is_array($selection['fields'])) {
                        echo '<div class="zenx-opc-payment-fields">';
                        foreach ($selection['fields'] as $field) {
                            $tag = isset($field['tag']) ? (string)$field['tag'] : '';
                            echo '<div class="zenx-opc-field">';
                            if (trim((string)($field['title'] ?? '')) !== '') {
                                echo '<label' . ($tag !== '' ? ' for="' . $e($tag) . '"' : '') . '>'
                                    . (string)$field['title'] . '</label>';
                            }
                            // Field markup comes from the installed payment module.
                            echo (string)($field['field'] ?? '');
                            echo '</div>';
                        }
                        echo '</div>';
                    }
                    echo '</div>';
                }
                ?>
                </div>

                <?php foreach ($state['credit_selection'] as $selection) { ?>
                <div class="zenx-opc-credit-selection">
                    <h3><?php echo (string)($selection['module'] ?? ''); ?></h3>
                    <?php if (!empty($selection['redeem_instructions'])) { ?>
                    <div class="zenx-opc-credit-instructions"><?php echo $selection['redeem_instructions']; ?></div>
                    <?php } ?>
                    <?php if (!empty($selection['checkbox'])) { ?>
                    <div class="zenx-opc-credit-checkbox"><?php echo $selection['checkbox']; ?></div>
                    <?php } ?>
                    <?php foreach ((array)($selection['fields'] ?? []) as $field) { ?>
                    <div class="zenx-opc-field">
                        <?php if (trim((string)($field['title'] ?? '')) !== '') { ?>
                        <label<?php echo !empty($field['tag']) ? ' for="' . $e($field['tag']) . '"' : ''; ?>>
                            <?php echo (string)$field['title']; ?>
                        </label>
                        <?php } ?>
                        <?php echo (string)($field['field'] ?? ''); ?>
                    </div>
                    <?php } ?>
                </div>
                <?php } ?>
            </fieldset>

        <aside class="zenx-opc-summary">
            <section class="zenx-opc-card">
                <h2><?php echo $e($t('ZENX_OPC_ORDER_SUMMARY', 'Order summary')); ?></h2>
                <div id="zenx-opc-cart">
                    <?php echo JnsOnePageCheckout::renderCartHtml($state['cart_lines']); ?>
                </div>
                <noscript>
                    <button type="submit" name="action" value="update_cart"
                            class="zenx-opc-button zenx-opc-button-secondary">
                        <?php echo $e($t('ZENX_OPC_CART_UPDATE', 'Update cart')); ?>
                    </button>
                </noscript>
                <div id="zenx-opc-totals">
                    <?php echo $state['totals']['totals_html']; ?>
                </div>
                <div id="zenx-opc-busy" class="zenx-opc-busy" hidden aria-live="polite">
                    <?php echo $e($t('ZENX_OPC_UPDATING', 'Updating...')); ?>
                </div>
                <button type="submit" name="action" value="place_order"
                        class="zenx-opc-button zenx-opc-button-primary zenx-opc-place-order"
                        id="zenx-opc-place-order">
                    <?php echo $e($t('ZENX_OPC_PLACE_ORDER', 'Place order')); ?>
                </button>
                <p class="zenx-opc-standard-link">
                    <a href="<?php echo $e(zen_href_link(FILENAME_CHECKOUT_SHIPPING, '', 'SSL')); ?>">
                        <?php echo $e($t('ZENX_OPC_STANDARD_CHECKOUT', 'Use standard checkout instead')); ?>
                    </a>
                </p>
            </section>
        </aside>
        </div>
    </div>
    </form>

    <script>
    (function () {
        'use strict';
        var form = document.getElementById('zenx-opc-form');
        if (!form || !window.fetch || !window.FormData) { return; }
        var busy = document.getElementById('zenx-opc-busy');
        var placeOrder = document.getElementById('zenx-opc-place-order');
        var messages = document.getElementById('zenx-opc-messages');
        var inFlight = 0;
        var debounceTimer = null;
        var STORAGE_KEY = 'zenxOpcForm';
        // Address-book entries for the saved-address selectors.
        var entries = <?php echo json_encode(array_values(array_map(
            static function (array $entry): array {
                unset($entry['is_default']);
                return $entry;
            },
            $opc['entries']
        )), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

        function setBusy(on) {
            inFlight += on ? 1 : -1;
            if (inFlight < 0) { inFlight = 0; }
            if (busy) { busy.hidden = inFlight === 0; }
            if (placeOrder) { placeOrder.disabled = inFlight > 0; }
        }

        function saveForm() {
            // Persist shopper-entered checkout details (never payment
            // fields) so a page reload - e.g. a shipping module's
            // delivery-location picker - does not lose typed addresses.
            try {
                var data = {};
                form.querySelectorAll('input, select, textarea').forEach(function (el) {
                    if (!el.name || el.type === 'password' || el.type === 'hidden') { return; }
                    if (el.closest('#zenx-opc-payment-card')
                        && el.name !== 'dc_redeem_code' && el.name !== 'payment') { return; }
                    if (el.type === 'checkbox' || el.type === 'radio') {
                        if (el.checked) { data[el.name] = el.value; }
                    } else if (el.value !== '') {
                        data[el.name] = el.value;
                    }
                });
                sessionStorage.setItem(STORAGE_KEY, JSON.stringify(data));
            } catch (err) {}
        }

        function restoreForm() {
            var raw;
            try { raw = sessionStorage.getItem(STORAGE_KEY); } catch (err) { return false; }
            if (!raw) { return false; }
            var data;
            try { data = JSON.parse(raw); } catch (err) { return false; }
            var changed = false;
            Object.keys(data).forEach(function (name) {
                var els = form.querySelectorAll('[name="' + name.replace(/"/g, '\\"') + '"]');
                els.forEach(function (el) {
                    if (el.type === 'radio' || el.type === 'checkbox') {
                        if (el.value === data[name] && !el.checked) { el.checked = true; changed = true; }
                    } else if (el.value !== data[name]) {
                        el.value = data[name];
                        changed = true;
                    }
                });
            });
            return changed;
        }

        // Freight delivery-location picker: show only when the chosen
        // method is not pickup-only. Pickup selected = no freight
        // picker; freight selected = picker shows (its own controls
        // re-quote). Scripts inside AJAX fragments never run, so this
        // sync lives here and runs on load, on selection change, and
        // after every AJAX refresh.
        function syncFreightPicker() {
            var sel = form.querySelector('input[name="shipping"]:checked');
            var hide = false;
            if (sel) {
                var lab = sel.closest('label');
                var t = lab ? lab.textContent : '';
                hide = /pickup/i.test(sel.value || '')
                    || (/pickup/i.test(t) && !/freight/i.test(t));
            }
            form.querySelectorAll('[data-zenx-opc-freight-picker]').forEach(function (box) {
                box.hidden = hide;
            });
        }

        function applyResponse(data) {
            if (data.cart_empty) {
                window.location.href = <?php echo json_encode(
                    html_entity_decode(zen_href_link(FILENAME_SHOPPING_CART), ENT_QUOTES, 'UTF-8'),
                    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                ); ?>;
                return;
            }
            if (typeof data.cart_html === 'string') {
                document.getElementById('zenx-opc-cart').innerHTML = data.cart_html;
            }
            if (typeof data.shipping_html === 'string' && data.shipping_html !== ''
                && !data.shipping_from_cache) {
                var shipping = document.getElementById('zenx-opc-shipping');
                if (shipping) { shipping.innerHTML = data.shipping_html; }
            }
            if (typeof data.totals_html === 'string') {
                document.getElementById('zenx-opc-totals').innerHTML = data.totals_html;
            }
            if (typeof data.messages_html === 'string' && messages) {
                messages.innerHTML = data.messages_html;
            }
            var creditCovers = document.getElementById('zenx-opc-credit-covers');
            if (creditCovers) { creditCovers.hidden = !data.credit_covers; }
            var paymentMethods = document.getElementById('zenx-opc-payment-methods');
            if (paymentMethods) {
                paymentMethods.style.opacity = data.credit_covers ? '0.55' : '';
            }
            if (placeOrder && typeof data.has_shipping_methods === 'boolean') {
                placeOrder.disabled = !data.has_shipping_methods && !<?php echo !empty($opc['virtual']) ? 'true' : 'false'; ?>;
            }
            syncFreightPicker();
            saveForm();
        }

        function post(action, extra) {
            var body = new FormData(form);
            form.querySelectorAll('.zenx-opc-payment-fields input, .zenx-opc-payment-fields select, .zenx-opc-payment-fields textarea')
                .forEach(function (el) { if (el.name) { body.delete(el.name); } });
            body.set('action', action);
            body.set('ajax', '1');
            if (extra) {
                Object.keys(extra).forEach(function (key) { body.set(key, extra[key]); });
            }
            setBusy(true);
            return fetch(form.action, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (response) {
                return response.json();
            }).then(function (data) {
                applyResponse(data);
                return data;
            }).catch(function () {
                if (messages) {
                    messages.innerHTML = '<div class="zenx-opc-message zenx-opc-message-error" role="alert">'
                        + <?php echo json_encode($t(
                            'ZENX_OPC_ERROR_NETWORK',
                            'We could not update checkout. Please check your connection and try again.'
                        ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
                        + '</div>';
                }
            }).then(function () { setBusy(false); });
        }

        function scheduleQuote() {
            saveForm();
            window.clearTimeout(debounceTimer);
            debounceTimer = window.setTimeout(function () { post('quote'); }, 450);
        }

        // Address edits re-rate shipping + totals.
        form.addEventListener('change', function (event) {
            var el = event.target;
            if (el.matches('[data-zenx-opc-address]')) {
                if (el.matches('[data-zenx-opc-country]')) {
                    refreshZones(el.getAttribute('data-zenx-opc-country'), el.value)
                        .then(scheduleQuote);
                } else {
                    scheduleQuote();
                }
            } else if (el.matches('[data-zenx-opc-shipping]')) {
                syncFreightPicker();
                saveForm();
                post('totals');
            } else if (el.matches('[data-zenx-opc-payment]')) {
                saveForm();
                post('totals');
            } else if (el.matches('[data-zenx-opc-qty]')) {
                post('update_cart');
            } else if (el.id === 'zenx-opc-bill-same') {
                var billFields = document.getElementById('zenx-opc-bill-fields');
                if (billFields) { billFields.hidden = el.checked; }
                scheduleQuote();
            } else {
                saveForm();
            }
        });
        // Payment / credit field edits refresh totals (fees, credit amounts).
        form.addEventListener('change', function (event) {
            var el = event.target;
            if (el.closest('.zenx-opc-credit-selection')) {
                post('totals');
            }
        });

        form.addEventListener('click', function (event) {
            var remove = event.target.closest('[data-zenx-opc-remove]');
            if (remove) {
                event.preventDefault();
                post('update_cart', { remove_uprid: remove.getAttribute('data-zenx-opc-remove') });
                return;
            }
            if (event.target.closest('[data-zenx-opc-apply-coupon]')) {
                event.preventDefault();
                post('quote');
                return;
            }
            if (event.target.closest('[data-zenx-opc-remove-coupon]')) {
                event.preventDefault();
                var code = document.getElementById('zenx-opc-coupon-code');
                if (code) { code.value = ''; }
                post('quote', { remove_coupon: '1' });
            }
        });

        // Enter in the coupon box applies the coupon instead of ordering.
        form.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && event.target.id === 'zenx-opc-coupon-code') {
                event.preventDefault();
                post('quote');
            }
        });

        // Saved-address selectors fill the editable fields.
        form.querySelectorAll('[data-zenx-opc-address-book]').forEach(function (select) {
            select.addEventListener('change', function () {
                var prefix = select.getAttribute('data-zenx-opc-address-book');
                var entry = entries.filter(function (item) {
                    return String(item.address_book_id) === select.value;
                })[0];
                if (!entry) { return; }
                ['firstname', 'lastname', 'company', 'street_address', 'suburb',
                 'city', 'postcode', 'state'].forEach(function (field) {
                    var input = form.querySelector('[name="' + prefix + '_' + field + '"]');
                    if (input) { input.value = entry[field] || ''; }
                });
                var country = form.querySelector('[name="' + prefix + '_country_id"]');
                var applyZone = function () {
                    var zone = form.querySelector('[name="' + prefix + '_zone_id"]');
                    if (zone) { zone.value = String(entry.zone_id || 0); }
                };
                if (country && String(entry.country_id) !== country.value) {
                    country.value = String(entry.country_id);
                    refreshZones(prefix, country.value).then(function () {
                        applyZone();
                        scheduleQuote();
                    });
                } else {
                    applyZone();
                    scheduleQuote();
                }
            });
        });

        function refreshZones(prefix, countryId) {
            var body = new FormData(form);
            body.set('action', 'zones');
            body.set('ajax', '1');
            body.set('country_id', countryId);
            return fetch(form.action, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (response) { return response.json(); })
            .then(function (data) {
                var zones = data.zones || [];
                var wrap = form.querySelector('[data-zenx-opc-zone-wrap="' + prefix + '"]');
                var stateWrap = form.querySelector('[data-zenx-opc-state-wrap="' + prefix + '"]');
                var select = form.querySelector('[data-zenx-opc-zone-select="' + prefix + '"]');
                var stateInput = form.querySelector('[name="' + prefix + '_state"]');
                if (!select) { return; }
                var current = select.value;
                select.innerHTML = '<option value="0">'
                    + <?php echo json_encode($t('ZENX_OPC_PLEASE_SELECT', 'Select...'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
                    + '</option>';
                zones.forEach(function (zone) {
                    var option = document.createElement('option');
                    option.value = String(zone.id);
                    option.textContent = zone.text;
                    select.appendChild(option);
                });
                select.value = current;
                var hasZones = zones.length > 0;
                if (wrap) { wrap.hidden = !hasZones; }
                if (stateWrap) { stateWrap.hidden = hasZones; }
                select.disabled = !hasZones;
                if (stateInput) { stateInput.disabled = hasZones; }
            }).catch(function () {});
        }

        syncFreightPicker();

        // Restore typed details after a reload (e.g. freight picker) and
        // re-quote if anything differed from the server-rendered values.
        if (restoreForm()) {
            var billSame = document.getElementById('zenx-opc-bill-same');
            var billFields = document.getElementById('zenx-opc-bill-fields');
            if (billSame && billFields) { billFields.hidden = billSame.checked; }
            post('quote');
        }
    })();
    </script>
<?php } ?>
</div>
