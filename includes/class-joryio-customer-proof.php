<?php
/**
 * Signed proof of the logged-in customer for the storefront identify (1.6.6+).
 *
 * The browser cannot be trusted to say who is logged in, so the plugin signs
 * it on the server and Joryio verifies it before joining the visitor to the
 * contact holding `woocommerce_customer:<user id>` (never by email - email
 * and phone are not unique in Joryio). Wire, shared with the Magento
 * extension and the PrestaShop module and checked by the backend
 * (store-customer-proof.util.ts):
 *
 *   proof   = "v1.<customerId>.<exp>.<nonce>.<sig>"
 *   message = "joryio-customer-proof.v1.<platform>.<customerId>.<exp>.<nonce>.<visitorId>"
 *   key     = HMAC-SHA256(key = plugin API key, data = KEY_CONTEXT), raw
 *   sig     = hex HMAC-SHA256(key, message)
 *
 * Handed out only by the logged-in-only, no-store admin-ajax action
 * `joryio_customer_proof` (never printed into a page a cache could serve to
 * someone else). Each proof is single use and lives TTL seconds, and is
 * bound to the visitor id the storefront script POSTs with the request: a
 * proof replayed with another visitor id fails Joryio's check.
 *
 * No WordPress calls in here (tests/customer-proof-test.php).
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Customer_Proof {

    const VERSION = 'v1';
    const KEY_CONTEXT = 'joryio-storefront-customer-proof-v1';
    /** Under the backend's one-hour maximum. */
    const TTL = 3000;

    /**
     * @param string $plugin_key
     * @param string $platform    magento | woocommerce | prestashop
     * @param string $customer_id
     * @param int    $exp         unix seconds
     * @param string $nonce       lowercase hex, 16-64 chars
     * @param string $visitorId the storefront visitor id (joryio_client_id)
     * @return string
     */
    public static function sign($plugin_key, $platform, $customer_id, $exp, $nonce, $visitorId) {
        $key = hash_hmac('sha256', self::KEY_CONTEXT, (string) $plugin_key, true);
        $message = 'joryio-customer-proof.' . self::VERSION . '.' . $platform . '.' . $customer_id . '.' . (int) $exp . '.' . $nonce . '.' . $visitorId;
        return self::VERSION . '.' . $customer_id . '.' . (int) $exp . '.' . $nonce . '.' . hash_hmac('sha256', $message, $key);
    }

    /**
     * A fresh proof for a logged-in customer, or null when there is nothing
     * to sign (no key, no user).
     *
     * @param string $plugin_key
     * @param string $platform
     * @param mixed  $customer_id
     * @param mixed  $visitorId the storefront visitor id from the customer's own request
     * @param int    $now unix seconds
     * @return string|null
     */
    public static function issue($plugin_key, $platform, $customer_id, $visitorId, $now) {
        $id = trim((string) $customer_id);
        if ((string) $plugin_key === '' || $id === '' || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) || preg_match('/^0+$/', $id)) {
            return null;
        }
        $vid = is_string($visitorId) ? $visitorId : '';
        if (!self::is_visitor_id($vid)) {
            return null;
        }
        try {
            $nonce = bin2hex(random_bytes(16));
        } catch (\Throwable $e) {
            return null;
        }
        return self::sign($plugin_key, $platform, $id, (int) $now + self::TTL, $nonce, $vid);
    }

    /**
     * A visitor id the tracker mints (jry_ + uuid / hex); never the shared
     * 'jry_anon' of a browser with storage blocked.
     *
     * @param string $vid
     * @return bool
     */
    public static function is_visitor_id($vid)
    {
        return is_string($vid) && $vid !== 'jry_anon' && (bool) preg_match('/^[A-Za-z0-9_-]{8,128}$/', $vid);
    }
}
