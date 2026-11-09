<?php
/**
 * 1.6.24 (owner QA 2026-11-01): the two cart settings Joryio's own
 * abandoned-cart fallback must respect, reported to Joryio.
 *
 * Joryio marks a store cart abandoned itself when the store never reported
 * it (WP-Cron runs only when someone visits the site, so a quiet store's
 * abandoned-cart check can run late). That fallback now follows this
 * store's settings:
 *
 *  - "Track guest carts" off: a guest's cart is never marked abandoned.
 *  - "Abandonment time": the fallback waits at least that long, plus a
 *    grace for this plugin's own report, before it marks a cart.
 *
 * It rides on every request the plugin makes to Joryio as one header,
 * X-Joryio-Cart-Tracking, a small JSON object with the same keys and values
 * the Magento extension and the PrestaShop module send:
 *
 *   {"pluginVersion":"1.6.24","trackGuestCarts":true,"abandonAfterMinutes":30}
 *
 * Pure: no WordPress calls, so tests/cart-tracking-report-test.php runs it
 * with plain PHP.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Cart_Tracking_Report {

    /** The request header (same name on the Magento extension and the PrestaShop module). */
    const HEADER = 'X-Joryio-Cart-Tracking';

    /** The settings it reports. */
    const OPTIONS = array('joryio_track_guests', 'joryio_abandonment_time');

    /** The abandonment time when none (or nothing usable) is saved, as the cron reads it. */
    const DEFAULT_MINUTES = 30;

    /**
     * The stored "Track guest carts" option as a boolean (default on).
     *
     * @param mixed $stored get_option('joryio_track_guests', true)
     * @return bool
     */
    public static function track_guests($stored) {
        if ($stored === null || $stored === true) {
            return true;
        }
        if ($stored === false) {
            return false;
        }
        $v = strtolower(trim((string) $stored));
        return !in_array($v, array('no', '0', '', 'off', 'false'), true);
    }

    /**
     * The abandonment time the abandoned-cart check uses, in minutes.
     *
     * @param mixed $stored get_option('joryio_abandonment_time', 30)
     * @return int
     */
    public static function minutes($stored) {
        $m = is_numeric($stored) ? (int) $stored : 0;
        return $m > 0 ? $m : self::DEFAULT_MINUTES;
    }

    /**
     * The report.
     *
     * @param string $version The plugin version.
     * @param mixed $track_guests The stored "Track guest carts" option.
     * @param mixed $minutes The stored abandonment time.
     * @return array
     */
    public static function report($version, $track_guests, $minutes) {
        return array(
            'pluginVersion' => (string) $version,
            'trackGuestCarts' => self::track_guests($track_guests),
            'abandonAfterMinutes' => self::minutes($minutes),
        );
    }

    /**
     * The header value: the report as compact JSON.
     *
     * @param array $report
     * @return string
     */
    public static function header_value(array $report) {
        return (string) json_encode($report); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure helper that also runs without WordPress (tests/); an ASCII header value
    }
}
