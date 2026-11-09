<?php
/**
 * Joryio Cart Restore - what a cart recovery link puts back, and what the
 * shopper is told (1.6.9). Pure: tests/cart-restore-test.php runs it with
 * fake add-to-cart / coupon callables.
 *
 * The same truthful-message rule as the Magento extension (1.4.8, D215):
 * a success message only when the cart has products. 1.6.8 and older said
 * nothing when no item could be re-added (all out of stock, deleted or
 * unavailable), sent the shopper to an empty checkout, and still marked the
 * cart recovered. Now:
 *  - nothing re-added: an error "The products in this cart are no longer
 *    available." (Magento's wording), no coupon applied, and the caller
 *    leaves the cart's status alone and sends the shopper to the cart page;
 *  - some re-added: the count as before, plus "No longer available, so not
 *    added: <names>.";
 *  - WooCommerce's own per-item add_to_cart() errors are replaced by that one
 *    notice (the caller restores the notices from before the attempt).
 *
 * 1.6.10 - the Magento 1.4.8 behaviour (D215), decided by plan():
 *  - a request the browser did not make as a page navigation (the link as an
 *    <img>, <iframe> or fetch on another site; Fetch Metadata headers) changes
 *    nothing;
 *  - the visitor's cart is never emptied: the saved products are ADDED to it.
 *    Without asking only into an EMPTY cart of a visitor who is not signed in,
 *    or of the cart's own customer; into a cart that already has products, or
 *    a signed-in visitor's cart for a guest's saved cart, only after a
 *    confirmation page POSTs back with a WordPress nonce;
 *  - a saved cart of a registered customer opened while a DIFFERENT customer
 *    is signed in is refused, naming nobody; opened signed out, the products
 *    are copied (the plugin never copies personal details) with an invitation
 *    to sign in;
 *  - opened again: the same browser goes to the cart it already restored
 *    (nothing doubled), another device gets the products again while the
 *    saved cart has not become an order; after the order, "You already
 *    completed this order.";
 *  - the link no longer marks the cart recovered: the ORDER does, carrying
 *    `recoveredCart` (Joryio_Events::on_order_created), as Magento's does.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Cart_Restore {

    /**
     * Re-add a saved cart's items.
     *
     * @param array    $cart_data    the saved cart payload ('items', 'couponCodes')
     * @param callable $add          fn($product_id, $qty, $variation_id, $variation): bool
     * @param callable $apply_coupon fn($code): bool
     * @return array{restored:int, skipped:string[], notices:array<int, array{0:string, 1:string}>}
     */
    public static function restore($cart_data, $add, $apply_coupon) {
        $restored = 0;
        $skipped = array();

        foreach ((array) ($cart_data['items'] ?? array()) as $item) {
            $ok = false;
            try {
                $ok = (bool) call_user_func(
                    $add,
                    $item['productId'] ?? 0,
                    $item['quantity'] ?? 1,
                    $item['variationId'] ?? 0,
                    $item['variation'] ?? array()
                );
            } catch (Exception $e) {
                $ok = false;
            }
            if ($ok) {
                $restored++;
            } else {
                $name = trim((string) ($item['name'] ?? ''));
                $skipped[] = $name !== '' ? $name : __('a product', 'joryio');
            }
        }

        if ($restored > 0) {
            foreach ((array) ($cart_data['couponCodes'] ?? array()) as $code) {
                call_user_func($apply_coupon, $code);
            }
        }

        return array(
            'restored' => $restored,
            'skipped' => $skipped,
            'notices' => self::notices($restored, $skipped),
        );
    }

    /**
     * The notices for an outcome, in order: [type, message].
     *
     * @return array<int, array{0:string, 1:string}>
     */
    public static function notices($restored, array $skipped) {
        if ($restored <= 0) {
            return array(array('error', __('The products in this cart are no longer available.', 'joryio')));
        }

        $notices = array(array(
            'success',
            sprintf(
                /* translators: %d: number of products restored to the cart */
                _n('%d item has been restored to your cart.', '%d items have been restored to your cart.', $restored, 'joryio'),
                $restored
            ),
        ));
        if ($skipped) {
            $notices[] = array(
                'notice',
                /* translators: %s: comma-separated names of the products that are no longer available */
                sprintf(__('No longer available, so not added: %s.', 'joryio'), implode(', ', $skipped)),
            );
        }

        return $notices;
    }

    const IGNORE = 'ignore';
    const EXPIRED_FORM = 'expired_form';
    const INVALID = 'invalid';
    const ORDERED = 'ordered';
    const EMPTY_SAVED = 'empty';
    const ALREADY = 'already';
    const OTHER_ACCOUNT = 'other_account';
    const CONFIRM = 'confirm';
    const RESTORE = 'restore';
    /** 1.6.17: too many restores with one link in an hour (Joryio_Restore_Link_Rule::rate). */
    const RATE_LIMITED = 'rate_limited';

    /**
     * What a recovery link does for this visitor.
     *
     * @param array $ctx {
     *   fetch_mode, fetch_dest: Sec-Fetch-Mode / Sec-Fetch-Dest ('' when not sent)
     *   post: bool, the confirmation form; nonce_ok: bool, its nonce
     *   row: null|array{id:int, status:string, user_id:int, items:array}  the saved cart
     *   visitor: int  signed-in user id, 0 when nobody
     *   restored_from: int  the saved cart this session already restored (0: none)
     *   cart_count: int  products in the visitor's cart now
     *   cart_has_saved: bool  the visitor's cart already holds every saved line
     * }
     * @return array{0:string, 1:bool} [action, invite sign-in]
     */
    public static function plan(array $ctx) {
        $post = !empty($ctx['post']);
        if (!$post && self::is_background_request($ctx['fetch_mode'] ?? '', $ctx['fetch_dest'] ?? '')) {
            return array(self::IGNORE, false);
        }
        if ($post && empty($ctx['nonce_ok'])) {
            return array(self::EXPIRED_FORM, false);
        }
        $row = $ctx['row'] ?? null;
        if (!$row) {
            return array(self::INVALID, false);
        }
        if (($row['status'] ?? '') === 'converted') {
            return array(self::ORDERED, false);
        }
        if (empty($row['items'])) {
            return array(self::EMPTY_SAVED, false);
        }
        $count = (int) ($ctx['cart_count'] ?? 0);
        if ((int) ($ctx['restored_from'] ?? 0) === (int) $row['id'] && $count > 0) {
            return array(self::ALREADY, false);
        }
        $owner = (int) ($row['user_id'] ?? 0);
        $visitor = (int) ($ctx['visitor'] ?? 0);
        if ($owner > 0 && $visitor > 0 && $visitor !== $owner) {
            return array(self::OTHER_ACCOUNT, false);
        }
        if ($count > 0 && !empty($ctx['cart_has_saved'])) {
            // e.g. the customer's persistent cart, loaded at sign-in.
            return array(self::ALREADY, false);
        }
        $needs_confirm = $count > 0 || ($visitor > 0 && $owner === 0);
        if ($needs_confirm && !$post) {
            return array(self::CONFIRM, false);
        }

        return array(self::RESTORE, $owner > 0 && $visitor === 0);
    }

    /**
     * Loaded by another page (an image, frame or fetch), not opened as a page.
     * A click in an email is a navigation to a document and is unaffected; a
     * browser that sends no Fetch Metadata is treated as a navigation.
     */
    public static function is_background_request($mode, $dest) {
        $mode = strtolower(trim((string) $mode));
        $dest = strtolower(trim((string) $dest));

        return ($mode !== '' && $mode !== 'navigate') || ($dest !== '' && $dest !== 'document');
    }

    /**
     * Whether the visitor's cart already holds every saved line (product,
     * variation, at least the saved quantity).
     *
     * @param array $saved_items  saved cart 'items'
     * @param array $cart_lines   [[product_id, variation_id, quantity], ...]
     */
    public static function cart_has_saved(array $saved_items, array $cart_lines) {
        if (!$saved_items) {
            return false;
        }
        foreach ($saved_items as $item) {
            $found = false;
            foreach ($cart_lines as $line) {
                if ((int) $line[0] === (int) ($item['productId'] ?? 0)
                    && (int) $line[1] === (int) ($item['variationId'] ?? 0)
                    && (float) $line[2] >= (float) ($item['quantity'] ?? 1)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return false;
            }
        }

        return true;
    }

    /**
     * The message for every action but RESTORE / CONFIRM / IGNORE: [type, text].
     */
    public static function message($action) {
        switch ($action) {
            case self::EXPIRED_FORM:
                return array('error', __('Your session has expired. Please open the cart link again.', 'joryio'));
            case self::INVALID:
                return array('error', __('Cart recovery link has expired.', 'joryio'));
            case self::ORDERED:
                return array('notice', __('You already completed this order.', 'joryio'));
            case self::EMPTY_SAVED:
                return array('error', __('Your cart could not be restored.', 'joryio'));
            case self::ALREADY:
                return array('success', __('Your cart has been restored.', 'joryio'));
            case self::OTHER_ACCOUNT:
                return array('error', __('This cart belongs to a different account. Sign out to open it as a guest.', 'joryio'));
            case self::RATE_LIMITED:
                return array('error', __('Too many attempts with this cart link. Please try again later.', 'joryio'));
        }

        return array('', '');
    }

    /**
     * 1.6.17: the page a recovery link opens when it can restore without
     * asking. Opening the link changes nothing; this page's script
     * (assets/js/cart-restore.js, an external file - no inline script) POSTs
     * the form back with the nonce, and the button does the same where no
     * script runs. A link preview or an email scanner that runs no script
     * restores nothing.
     *
     * @param string   $action_url  the recovery URL (the form posts back to it)
     * @param string   $nonce_field the output of wp_nonce_field(..., false)
     * @param callable $esc_html, $esc_url
     * @param string   $script_tag  the tag loading assets/js/cart-restore.js,
     *                              from wp_get_script_tag() (an external file)
     */
    public static function restore_page_html($action_url, $nonce_field, $esc_html, $esc_url, $script_tag) {
        return '<p>' . call_user_func($esc_html, __('Restoring your saved cart...', 'joryio')) . '</p>'
            . '<form id="joryio-cart-restore-form" method="post" action="' . call_user_func($esc_url, $action_url) . '">'
            . $nonce_field
            . '<input type="hidden" name="joryio_restore_confirm" value="1" />'
            . '<p><button type="submit" class="button">' . call_user_func($esc_html, __('Restore my cart', 'joryio')) . '</button></p>'
            . '</form>'
            . $script_tag;
    }

    /**
     * The markup the restore and confirmation pages may hold: wp_kses() runs
     * over them before wp_die() prints them. Only what the two pages above
     * build - their form, its hidden fields and buttons, the product list,
     * and the external cart-restore.js tag (no inline script).
     *
     * @return array
     */
    public static function allowed_html() {
        return array(
            'p' => array(),
            'ul' => array(),
            'li' => array(),
            'a' => array('href' => true),
            'form' => array('id' => true, 'method' => true, 'action' => true),
            'input' => array('type' => true, 'name' => true, 'value' => true, 'id' => true),
            'button' => array('type' => true, 'class' => true),
            'script' => array('src' => true, 'defer' => true, 'type' => true, 'id' => true),
        );
    }

    /**
     * The confirmation page body (escaped here; printed by wp_die()).
     *
     * @param string   $action_url the recovery URL (the form posts back to it)
     * @param array    $items      saved cart items (name, quantity)
     * @param string   $nonce_field the output of wp_nonce_field(..., false)
     * @param callable $esc_html, $esc_url
     * @param string   $cart_url
     */
    public static function confirmation_html($action_url, array $items, $nonce_field, $esc_html, $esc_url, $cart_url) {
        $lines = '';
        foreach ($items as $item) {
            $lines .= '<li>' . call_user_func($esc_html, (string) ($item['name'] ?? '')) . ' &times; '
                . call_user_func($esc_html, (string) (0 + ($item['quantity'] ?? 1))) . '</li>';
        }

        return '<p>' . call_user_func($esc_html, __('Add these products from your saved cart to your current cart?', 'joryio')) . '</p>'
            . '<ul>' . $lines . '</ul>'
            . '<form method="post" action="' . call_user_func($esc_url, $action_url) . '">'
            . $nonce_field
            . '<input type="hidden" name="joryio_restore_confirm" value="1" />'
            . '<p><button type="submit" class="button">' . call_user_func($esc_html, __('Add to my cart', 'joryio')) . '</button> '
            . '<a href="' . call_user_func($esc_url, $cart_url) . '">' . call_user_func($esc_html, __('No, go to my cart', 'joryio')) . '</a></p>'
            . '</form>';
    }
}
