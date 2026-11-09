<?php
/**
 * What the abandoned-cart cron does with a cart a recovery link restored
 * (1.6.12) - the same rule as the Magento extension 1.4.13
 * (Model/Cart/ReabandonRule): store parity. (PrestaShop has no recovery-copy
 * lineage yet - see docs/ECOMMERCE_PARITY.md.)
 *
 *  - An ordinary cart, or a MERGED cart (the visitor's cart already had
 *    products and received the saved ones): NORMAL - a plain cart/abandon
 *    after the abandonment time, no marker, no cap.
 *  - A restored copy (the saved products went into an empty cart of another
 *    session) that goes idle: REABANDON - ONE cart/abandon marked
 *    `reabandonedAfterRecovery: true` with `originalSessionId` (the session
 *    of the cart first abandoned), so journeys can branch on it.
 *  - Any further idle copy of the same original within WINDOW_DAYS of that
 *    reminder: SUPPRESS - marked abandoned, nothing sent. At most one more
 *    reminder per original cart.
 *
 * The plugin never marked a restored cart abandoned when it was restored
 * (the Magento 1.4.8-1.4.12 "pre-flag"), so there is nothing to clean up on
 * upgrade; 1.6.11 and older simply sent every restored cart that went idle
 * again as an ordinary abandonment, with no cap and no marker.
 *
 * An order placed from any copy still recovers the ORIGINAL, once
 * (Joryio_Cart::take_recovered_cart_claim names the original; the backend
 * counts a re-abandoned copy's own conversion as the same recovery).
 *
 * Pure: tests/reabandon-test.php.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Reabandon_Rule {

    const NORMAL = 'normal';
    const REABANDON = 'reabandon';
    const SUPPRESS = 'suppress';

    /** One re-abandon reminder per original holds this long. */
    const WINDOW_DAYS = 30;

    /**
     * @param object|array $cart the joryio_carts row (restored_from, restore_merged, id)
     * @param bool         $sent_for_original a re-abandon was sent for its original within WINDOW_DAYS
     * @return string
     */
    public static function decide($cart, $sent_for_original) {
        $cart = (array) $cart;
        $original = (int) ($cart['restored_from'] ?? 0);
        // Not restored, or the restore went back into the original's own row
        // (its owner, signed in): an ordinary cart.
        if ($original <= 0 || $original === (int) ($cart['id'] ?? 0) || !empty($cart['restore_merged'])) {
            return self::NORMAL;
        }

        return $sent_for_original ? self::SUPPRESS : self::REABANDON;
    }

    /**
     * 1.6.23 (owner QA 2026-11-01): the field every cart event and cart/abandon
     * of an unmerged restored copy carries - the session id of the cart it was
     * restored from (the same wire name on every store). Empty for any other
     * cart.
     *
     * @param string|null $original_session_id
     * @return array
     */
    public static function copy_marker($original_session_id) {
        $original_session_id = (string) $original_session_id;
        return $original_session_id === '' ? array() : array('restoredFromSessionId' => $original_session_id);
    }

    /**
     * The cart/abandon fields of a re-abandon (wire names shared by every store).
     */
    public static function markers($original_session_id) {
        return array(
            'reabandonedAfterRecovery' => true,
            'originalSessionId' => (string) $original_session_id,
        );
    }
}
