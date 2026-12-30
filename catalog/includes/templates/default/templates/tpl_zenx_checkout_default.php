<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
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
 * @version zenX One Page Checkout v1.0.1
 */

if (!isset($zenxOpc) || !is_array($zenxOpc)) {
    return;
}
$opc = $zenxOpc;
$e = static fn($value): string => ZenxOnePageCheckout::e($value);
$t = static fn(string $constant, string $fallback): string => ZenxOnePageCheckout::text($constant, $fallback);
?>
<div class="centerColumn zenx-opc">
<?php if (!empty($opc['confirmation'])) {
    $confirmation = $opc['confirmation'];
    ?>
    <h1><?php echo $e($t('ZENX_OPC_CONFIRM_HEADING', 'Confirm your order')); ?></h1>
    <?php echo ZenxOnePageCheckout::renderMessagesHtml($opc['errors'], $opc['notices']); ?>
    <div class="zenx-opc-confirmation">
        <div class="zenx-opc-confirm-addresses">
            <?php if (empty($confirmation['virtual'])) { ?>
            <section class="zenx-opc-card">
                <h2><?php echo $e(!empty($confirmation['inhouse']) ? $t('ZENX_OPC_HEADING_JOB_SITE_ADDRESS', 'Job site address') : $t('ZENX_OPC_HEADING_SHIPPING_ADDRESS', 'Shipping address')); ?></h2>
                <address><?php
                    $addr = ZenxOnePageCheckout::orderAddress($confirmation['ship']);
                    echo zen_address_format($addr['format_id'], $addr, 1, ' ', '<br>');
                ?></address>
                <p class="zenx-opc-confirm-method">
                    <strong><?php echo $e(!empty($confirmation['inhouse']) ? $t('ZENX_OPC_HEADING_DELIVERY_METHOD', 'Delivery method') : $t('ZENX_OPC_HEADING_SHIPPING_METHOD', 'Shipping method')); ?>:</strong>
                    <?php echo nl2br($e($confirmation['shipping_title'])); ?>
                </p>
            </section>
            <?php } ?>
            <section class="zenx-opc-card">
                <h2><?php echo $e($t('ZENX_OPC_HEADING_BILLING_ADDRESS', 'Billing address')); ?></h2>
                <address><?php
                    $addr = ZenxOnePageCheckout::orderAddress($confirmation['bill']);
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
            'id="zenx-opc-confirmation-form"' . (!empty($confirmation['self_submit']) ? ' data-zenx-opc-self-submit="1"' : '')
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
        <?php echo ZenxOnePageCheckout::renderMessagesHtml($opc['errors'], $opc['notices']); ?>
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
        <?php if (!empty($opc['enable_registered_accounts']) && defined('FILENAME_CREATE_ACCOUNT')) { ?>
        <p>
            <a class="zenx-opc-button zenx-opc-button-secondary"
               href="<?php echo $e(zen_href_link(FILENAME_CREATE_ACCOUNT, '', 'SSL')); ?>">
                <?php echo $e($t('ZENX_OPC_CREATE_ACCOUNT', 'Create an Account')); ?>
            </a>
        </p>
        <?php } ?>
        <?php echo $opc['social_html']; ?>
        <p class="zenx-opc-guest-note">
            <?php echo $e($t('ZENX_OPC_GUEST_TEXT', 'Or check out as a guest below - no account needed.')); ?>
        </p>
    </section>
    <?php } ?>

    <?php
    // Form name is core's checkout_payment: payment-module scripts
    // (card tokenizers etc.) look their fields up in
    // document.forms['checkout_payment'], and a different name left
    // them unable to read the card owner or write the token nonce.
    echo zen_draw_form(
        'checkout_payment',
        zen_href_link(FILENAME_ZENX_CHECKOUT, '', 'SSL'),
        'post',
        'id="zenx-opc-form" novalidate'
    );
    ?>
    <div class="zenx-opc-layout zenx-opc-layout-<?php echo $e($opc['layout'] ?? 'split'); ?>">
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
                    <?php if (!$opc['logged_in'] && !empty($opc['guest_email_confirmation'])) { ?>
                    <div class="zenx-opc-field">
                        <label for="zenx-opc-email-confirm"><?php echo $e($t('ZENX_OPC_EMAIL_CONFIRM', 'Confirm email address')); ?></label>
                        <input type="email" id="zenx-opc-email-confirm" name="email_confirm"
                               value="" autocomplete="email" required>
                    </div>
                    <?php } ?>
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
                <legend><?php echo $e(!empty($opc['inhouse']) ? $t('ZENX_OPC_HEADING_JOB_SITE_ADDRESS', 'Job site address') : $t('ZENX_OPC_HEADING_SHIPPING_ADDRESS', 'Shipping address')); ?></legend>
                <?php if (count($opc['entries']) >= 1) { ?>
                <div class="zenx-opc-field">
                    <label for="zenx-opc-ship-address-book"><?php echo $e($t('ZENX_OPC_SELECT_ADDRESS', 'Saved addresses')); ?></label>
                    <select id="zenx-opc-ship-address-book" name="ship_address_book_id" data-zenx-opc-address-book="ship">
                        <option value=""><?php echo $e($t('ZENX_OPC_NEW_ADDRESS', 'Enter / edit address below')); ?></option>
                        <?php foreach ($opc['entries'] as $entry) { ?>
                        <option value="<?php echo (int)$entry['address_book_id']; ?>"<?php echo (int)$entry['address_book_id'] === (int)($opc['ship_entry_id'] ?? 0) ? ' selected' : ''; ?>>
                            <?php echo $e(trim($entry['firstname'] . ' ' . $entry['lastname'] . ', '
                                . $entry['street_address'] . ', ' . $entry['city'] . ' ' . $entry['postcode'])); ?>
                        </option>
                        <?php } ?>
                    </select>
                    <p class="zenx-opc-address-help"><?php echo $e($t('ZENX_OPC_ADDRESS_EDIT_HELP', 'Pick a saved address, or edit the fields below.')); ?>
                    <?php if (defined('FILENAME_ADDRESS_BOOK')) { ?><a href="<?php echo $e(zen_href_link(FILENAME_ADDRESS_BOOK, '', 'SSL')); ?>"><?php echo $e($t('ZENX_OPC_MANAGE_ADDRESSES', 'Manage addresses in My Account')); ?></a><?php } ?></p>
                </div>
                <?php } ?>
                <?php $renderAddressFields('ship', $opc['ship'], $opc['ship_zones'], $opc['countries']); ?>
            </fieldset>

            <?php } ?>

            <fieldset class="zenx-opc-card">
                <legend><?php echo $e($t('ZENX_OPC_HEADING_BILLING_ADDRESS', 'Billing address')); ?></legend>
                <?php if (empty($opc['virtual']) && !empty($opc['enable_shipping_billing'])) { ?>
                <label class="zenx-opc-checkbox">
                    <input type="checkbox" name="bill_same" value="1" id="zenx-opc-bill-same"
                           <?php echo !empty($opc['bill_same']) ? 'checked' : ''; ?>>
                    <?php echo $e(!empty($opc['inhouse']) ? $t('ZENX_OPC_PAYMENT_BILLING_SAME_JOB_SITE', 'Same as job site address') : $t('ZENX_OPC_PAYMENT_BILLING_SAME', 'Same as shipping address')); ?>
                </label>
                <?php } ?>
                <div id="zenx-opc-bill-fields" <?php echo (!empty($opc['bill_same']) && empty($opc['virtual'])) ? 'hidden' : ''; ?>>
                    <?php if (count($opc['entries']) >= 1) { ?>
                    <div class="zenx-opc-field">
                        <label for="zenx-opc-bill-address-book"><?php echo $e($t('ZENX_OPC_SELECT_ADDRESS', 'Saved addresses')); ?></label>
                        <select id="zenx-opc-bill-address-book" name="bill_address_book_id" data-zenx-opc-address-book="bill">
                            <option value=""><?php echo $e($t('ZENX_OPC_NEW_ADDRESS', 'Enter / edit address below')); ?></option>
                            <?php foreach ($opc['entries'] as $entry) { ?>
                            <option value="<?php echo (int)$entry['address_book_id']; ?>"<?php echo (int)$entry['address_book_id'] === (int)($opc['bill_entry_id'] ?? 0) ? ' selected' : ''; ?>>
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
                <legend><?php echo $e(!empty($opc['inhouse']) ? $t('ZENX_OPC_HEADING_DELIVERY_METHOD', 'Delivery method') : $t('ZENX_OPC_HEADING_SHIPPING_METHOD', 'Shipping method')); ?></legend>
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
                <?php echo ZenxOnePageCheckout::renderPaymentHtml($state['payment_selection'], (string)$opc['selected_payment']); ?>
                </div>

                <div id="zenx-opc-credit-selections">
                <?php echo ZenxOnePageCheckout::renderCreditSelectionHtml($state['credit_selection']); ?>
                </div>
            </fieldset>

        <aside class="zenx-opc-summary">
            <section class="zenx-opc-card">
                <h2><?php echo $e($t('ZENX_OPC_ORDER_SUMMARY', 'Order summary')); ?></h2>
                <div id="zenx-opc-cart">
                    <?php echo ZenxOnePageCheckout::renderCartHtml($state['cart_lines']); ?>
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
                        id="opc-order-review" data-zenx-opc-place-order="1">
                    <?php echo $e($t('ZENX_OPC_PLACE_ORDER', 'Place order')); ?>
                </button>
            </section>
        </aside>
        </div>
    </div>
    </form>

    <script>
    (function () {
        'use strict';
        // Core payment fields call methodSelect('pmt-<code>') on
        // focus (jscript_pmt_support, loaded only on core
        // checkout_payment); provide it here so focusing a card
        // field selects its method instead of throwing.
        if (typeof window.methodSelect !== 'function') {
            window.methodSelect = function (theMethod) {
                var radio = document.getElementById(theMethod);
                if (radio && !radio.checked) { radio.click(); }
            };
        }
        var form = document.getElementById('zenx-opc-form');
        if (!form || !window.fetch || !window.FormData) { return; }
        var busy = document.getElementById('zenx-opc-busy');
        var placeOrder = document.getElementById('opc-order-review');
        var messages = document.getElementById('zenx-opc-messages');
        var inFlight = 0;
        var postSeq = 0;
        var debounceTimer = null;
        var creditTimer = null;
        var AJAX_TIMEOUT = <?php echo (int)($opc['shipping_timeout'] ?? 30000); ?>;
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
                    // Never persist the shipping choice in browser
                    // storage: the server session owns it, and a stale
                    // saved carrier restored on the next visit skips
                    // the cheapest rate and re-posts itself.
                    if (el.name === 'shipping') { return; }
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
            // Legacy saves carried a shipping choice; ignore it (the
            // server-rendered selection stands) and rewrite storage
            // without it so it cannot come back.
            if (Object.prototype.hasOwnProperty.call(data, 'shipping')) {
                delete data.shipping;
                try { sessionStorage.setItem(STORAGE_KEY, JSON.stringify(data)); } catch (err) {}
            }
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
                var totalsBox = document.getElementById('zenx-opc-totals');
                totalsBox.innerHTML = data.totals_html;
                totalsBox.classList.remove('zenx-opc-totals-updated');
                void totalsBox.offsetWidth;
                totalsBox.classList.add('zenx-opc-totals-updated');
            }
            if (typeof data.credit_html === 'string') {
                var creditBox = document.getElementById('zenx-opc-credit-selections');
                var active = document.activeElement;
                var typingAmount = active && creditBox && creditBox.contains(active)
                    && (active.type === 'text' || active.type === 'number');
                if (creditBox && !typingAmount) {
                    creditBox.innerHTML = data.credit_html;
                }
            }
            if (typeof data.messages_html === 'string' && messages) {
                messages.innerHTML = data.messages_html;
            }
            // Payment methods can appear/disappear when the billing
            // address changes (zone-restricted modules). Replace the
            // list only when the set of method ids actually changed,
            // so entered card details are never wiped by a totals
            // refresh that changed nothing. Scripts inside the new
            // markup (card tokenizers) are re-created so they run -
            // innerHTML alone leaves them inert.
            if (typeof data.payment_html === 'string' && Array.isArray(data.payment_ids)) {
                var paymentBox = document.getElementById('zenx-opc-payment-methods');
                if (paymentBox) {
                    var currentIds = [];
                    paymentBox.querySelectorAll('input[name="payment"]').forEach(function (el) {
                        currentIds.push(el.value);
                    });
                    if (currentIds.join(',') !== data.payment_ids.join(',')) {
                        paymentBox.innerHTML = data.payment_html;
                        paymentBox.querySelectorAll('script').forEach(function (oldScript) {
                            var script = document.createElement('script');
                            Array.prototype.forEach.call(oldScript.attributes, function (attr) {
                                script.setAttribute(attr.name, attr.value);
                            });
                            script.textContent = oldScript.textContent;
                            oldScript.parentNode.replaceChild(script, oldScript);
                        });
                    }
                }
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
            // Only the newest request may apply its response: a slow
            // freight re-rate started before the shopper picked a
            // different carrier must not land afterwards and put the
            // old carrier back.
            var seq = ++postSeq;
            var body = new FormData(form);
            form.querySelectorAll('.zenx-opc-payment-fields input, .zenx-opc-payment-fields select, .zenx-opc-payment-fields textarea')
                .forEach(function (el) { if (el.name) { body.delete(el.name); } });
            body.set('action', action);
            body.set('ajax', '1');
            if (extra) {
                Object.keys(extra).forEach(function (key) { body.set(key, extra[key]); });
            }
            setBusy(true);
            var controller = (window.AbortController && AJAX_TIMEOUT > 0) ? new AbortController() : null;
            var abortTimer = controller ? window.setTimeout(function () { controller.abort(); }, AJAX_TIMEOUT) : null;
            return fetch(form.getAttribute('action'), {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                signal: controller ? controller.signal : undefined,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (response) {
                return response.json();
            }).then(function (data) {
                if (seq === postSeq) { applyResponse(data); }
                return data;
            }).catch(function () {
                if (seq !== postSeq) { return; }
                if (messages) {
                    messages.innerHTML = '<div class="zenx-opc-message zenx-opc-message-error" role="alert">'
                        + <?php echo json_encode($t(
                            'ZENX_OPC_ERROR_NETWORK',
                            'We could not update checkout. Please check your connection and try again.'
                        ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
                        + '</div>';
                }
            }).then(function () { if (abortTimer) { window.clearTimeout(abortTimer); } setBusy(false); });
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
                // A freight carrier pick re-quotes in full so the
                // delivery-location box re-renders with that
                // carrier's terminal; a totals-only refresh would
                // leave the previous carrier's terminal showing.
                // Parcel/pickup picks keep the fast cached totals.
                var lab = el.closest('label');
                if (/freight/i.test(el.value || '')
                    || (lab && /^Freight\s/.test(lab.textContent.trim()))) {
                    post('quote');
                } else {
                    post('totals');
                }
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
        // Credit-class selections (shipping insurance, store credit, gift
        // vouchers, ...) have no Apply button: checking a box refreshes
        // totals immediately, editing an amount refreshes debounced.
        form.addEventListener('change', function (event) {
            var el = event.target;
            if (el.closest('.zenx-opc-credit-selection')) {
                saveForm();
                post('totals');
            }
        });
        form.addEventListener('input', function (event) {
            var el = event.target;
            if (el.closest('.zenx-opc-credit-selection')
                && (el.type === 'text' || el.type === 'number')) {
                window.clearTimeout(creditTimer);
                creditTimer = window.setTimeout(function () { post('totals'); }, 600);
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

        // Typing in an address field means it is no longer exactly the
        // saved address chosen above.
        ['ship', 'bill'].forEach(function (prefix) {
            form.querySelectorAll('[name^="' + prefix + '_"]').forEach(function (input) {
                if (input.name === prefix + '_address_book_id') { return; }
                input.addEventListener('input', function () {
                    var select = form.querySelector('[data-zenx-opc-address-book="' + prefix + '"]');
                    if (select) { select.value = ''; }
                });
            });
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
            return fetch(form.getAttribute('action'), {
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
