<?php
/**
 * 1.6.15 - the cap on checkout opt-in ticks sent before an order ("Record
 * consent immediately"). Security review 2026-10-27: at a guest checkout
 * anyone can type anyone's email; a bot could tick the box over and over for
 * a list of strangers. A tick is sent to Joryio at once only while this
 * visitor - counted per IP address, per checkout session AND per email the
 * tick is for - has sent fewer than the limit in the last hour (setting "Opt-in ticks per shopper per
 * hour", default 3). Over it the tick is not sent and the session's
 * cart/abandon carries no consent; the box state still travels with the
 * order, so a real shopper loses nothing.
 *
 * Nothing here is keyed on what the shopper controls alone: the IP is the
 * connection's own (REMOTE_ADDR; X-Forwarded-For and friends only when the
 * store says it sits behind a trusted proxy - filter
 * `joryio_trust_forwarded_ip`), and a rotated or missing session does not
 * reset the IP or the email counter. Joryio applies the same cap again on
 * intake (per store, set in Joryio) - that is the real enforcement point;
 * this is the first of two layers. The counting rule is pure (over_limit);
 * the counters live in transients.
 *
 * Mirrors the Magento extension's Model\ConsentTickLimiter (store parity).
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Consent_Limiter {

    const OPTION = 'joryio_consent_tick_limit';
    const DEFAULT_LIMIT = 3;
    const MIN_LIMIT = 1;
    const MAX_LIMIT = 100;
    const WINDOW = 3600;
    /** How long a limited session's box state is kept off its cart/abandon. */
    const LIMITED_TTL = 172800;

    const IP_PREFIX = 'joryio_ccip_';
    const SESSION_PREFIX = 'joryio_ccss_';
    const EMAIL_PREFIX = 'joryio_ccem_';
    const LIMITED_PREFIX = 'joryio_ccl_';

    /**
     * The limit an option value means (default 3, 1-100).
     *
     * @param mixed $value
     * @return int
     */
    public static function limit_of($value) {
        if (!is_numeric($value) || (int) $value != $value) {
            return self::DEFAULT_LIMIT;
        }

        return max(self::MIN_LIMIT, min(self::MAX_LIMIT, (int) $value));
    }

    /**
     * Is one more tick over the limit? The counts are this hour's ticks so
     * far (before this one). Pure.
     *
     * @param int $ip_count
     * @param int $session_count
     * @param int $limit
     * @return bool
     */
    public static function over_limit($ip_count, $session_count, $limit, $email_count = 0) {
        return (int) $ip_count >= (int) $limit || (int) $session_count >= (int) $limit || (int) $email_count >= (int) $limit;
    }

    /**
     * Count a tick for this visitor if it is under the limit. False = over:
     * the tick must not be sent, and the session is marked so its
     * cart/abandon carries no consent either.
     *
     * @param string $ip         The shopper's IP ('' when unknown)
     * @param string $session_id The WooCommerce session id
     * @param string $email      The email the tick is for (the session's own)
     * @return bool
     */
    public function allow($ip, $session_id, $email = '') {
        $limit = self::limit_of(get_option(self::OPTION, self::DEFAULT_LIMIT));
        $ip_key = $ip === '' ? '' : self::IP_PREFIX . md5($ip);
        $session_key = self::SESSION_PREFIX . md5((string) $session_id);
        $email = strtolower(trim((string) $email));
        $email_key = $email === '' ? '' : self::EMAIL_PREFIX . md5($email);
        $ip_count = $ip_key === '' ? 0 : $this->count($ip_key);
        $email_count = $email_key === '' ? 0 : $this->count($email_key);
        if (self::over_limit($ip_count, $this->count($session_key), $limit, $email_count)) {
            set_transient(self::LIMITED_PREFIX . md5((string) $session_id), 1, self::LIMITED_TTL);

            return false;
        }
        if ($ip_key !== '') {
            $this->hit($ip_key);
        }
        if ($email_key !== '') {
            $this->hit($email_key);
        }
        $this->hit($session_key);

        return true;
    }

    /**
     * Did this session go over the limit? (its cart/abandon then carries no consent)
     *
     * @param string $session_id
     * @return bool
     */
    public function is_limited($session_id) {
        return (bool) get_transient(self::LIMITED_PREFIX . md5((string) $session_id));
    }

    /**
     * The shopper's IP: the connection's REMOTE_ADDR. A forwarded header
     * (X-Forwarded-For, X-Real-IP, CF-Connecting-IP) is set by the client
     * unless a proxy the store trusts overwrites it, so it is used only when
     * the store says so: `add_filter('joryio_trust_forwarded_ip', '__return_true')`
     * (WooCommerce's own resolution then applies). '' when not an IP.
     *
     * @return string
     */
    public static function shopper_ip() {
        $ip = '';
        $trust = function_exists('apply_filters') ? (bool) apply_filters('joryio_trust_forwarded_ip', false) : false;
        if ($trust && class_exists('WC_Geolocation') && method_exists('WC_Geolocation', 'get_ip_address')) {
            $ip = (string) WC_Geolocation::get_ip_address();
        } elseif (isset($_SERVER['REMOTE_ADDR'])) {
            $ip = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']));
        }
        $ip = trim($ip);

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    /**
     * @param string $key
     * @return int
     */
    private function count($key) {
        $row = get_transient($key);

        return is_array($row) && isset($row['n'], $row['until']) && (int) $row['until'] > time() ? (int) $row['n'] : 0;
    }

    /**
     * One more in the key's window (the window starts with its first tick).
     *
     * @param string $key
     */
    private function hit($key) {
        $row = get_transient($key);
        $now = time();
        if (!is_array($row) || !isset($row['until']) || (int) $row['until'] <= $now) {
            $row = array('n' => 0, 'until' => $now + self::WINDOW);
        }
        $row['n'] = (int) $row['n'] + 1;
        set_transient($key, $row, max(1, (int) $row['until'] - $now));
    }
}
