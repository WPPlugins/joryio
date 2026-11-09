<?php
/**
 * 1.6.27 (owner 2026-11-02): "An unticked opt-in box at checkout or
 * registration unsubscribes the person" - an optional setting for stores
 * with a strict consent policy, off by default, with a second option "Also
 * for guest checkouts" (off).
 *
 * The setting stays in this plugin. It rides on every request the plugin
 * makes to Joryio as one header, X-Joryio-Untick-Optout, a small JSON object
 * with the same keys, order and values the Magento extension and the
 * PrestaShop module send:
 *
 *   {"pluginVersion":"1.6.27","enabled":false,"guests":false}
 *
 * Joryio applies it: on, a box that was shown and submitted unticked (on the
 * order, or the registration form) records an unsubscribe for that channel -
 * for signed-in customers only unless "Also for guest checkouts" is on. Off
 * (and on plugins older than 1.6.27), an unticked box changes nothing.
 *
 * Pure: no WordPress calls, so tests/untick-optout-report-test.php runs it
 * with plain PHP.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Untick_Optout_Report {

    /** The request header (same name on the Magento extension and the PrestaShop module). */
    const HEADER = 'X-Joryio-Untick-Optout';

    /** "An unticked opt-in box at checkout or registration unsubscribes the person". */
    const OPTION_ENABLED = 'joryio_consent_untick_unsubscribes';

    /** "Also for guest checkouts". */
    const OPTION_GUESTS = 'joryio_consent_untick_guests';

    /** The settings it reports. */
    const OPTIONS = array(self::OPTION_ENABLED, self::OPTION_GUESTS);

    /**
     * A stored checkbox option as a boolean. Default OFF: never saved, an
     * unticked checkbox (rest_sanitize_boolean false) or an older 'no' is off.
     *
     * @param mixed $stored get_option(..., false)
     * @return bool
     */
    public static function is_on($stored) {
        if ($stored === true) {
            return true;
        }
        if ($stored === null || $stored === false) {
            return false;
        }
        $v = strtolower(trim((string) $stored));
        return in_array($v, array('1', 'yes', 'on', 'true'), true);
    }

    /**
     * The report.
     *
     * @param string $version The plugin version.
     * @param mixed $enabled The stored main option.
     * @param mixed $guests The stored "Also for guest checkouts" option.
     * @return array
     */
    public static function report($version, $enabled, $guests) {
        return array(
            'pluginVersion' => (string) $version,
            'enabled' => self::is_on($enabled),
            'guests' => self::is_on($guests),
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
