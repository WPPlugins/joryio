<?php
/**
 * 1.6.22 (owner 2026-11-01): "Recognise visitors by the email they type", as
 * this plugin has it, reported to Joryio. Joryio decides per store from the
 * reported value whether an email typed at checkout or in a form identifies
 * the shopper's browser (on, the default) or never does (off - strict
 * identity: only a signed-in customer is recognised). Joryio shows the value
 * read-only on the store's page; the setting stays here, in the plugin.
 *
 * It rides on every request the plugin makes to Joryio (events, connect, the
 * validate probe) as one header, X-Joryio-Visitor-Identity, a small JSON
 * object with the same keys and values the Magento extension and the
 * PrestaShop module send:
 *
 *   {"pluginVersion":"1.6.22","identifyByTypedEmail":true}
 *
 * Saving the setting reports it at once (a validate probe at shutdown).
 *
 * Pure: no WordPress calls, so tests/visitor-identity-report-test.php runs it
 * with plain PHP.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Visitor_Identity_Report {

    /** The request header (same name on the Magento extension and the PrestaShop module). */
    const HEADER = 'X-Joryio-Visitor-Identity';

    /** The WordPress option: 'yes' (default) or 'no'. */
    const OPTION = 'joryio_identify_typed_email';

    /** The default: on. */
    const DEFAULT_VALUE = 'yes';

    /**
     * The stored option as on / off. Never saved (or anything unexpected)
     * reads as on, the default; only an explicit "no" (or the empty value of
     * an unticked checkbox) is off.
     *
     * @param mixed $stored get_option(OPTION, DEFAULT_VALUE)
     * @return bool
     */
    public static function enabled($stored) {
        if ($stored === null) {
            return true;
        }
        if (is_bool($stored)) {
            return $stored;
        }
        $v = strtolower(trim((string) $stored));
        return !in_array($v, array('no', '0', '', 'off', 'false'), true);
    }

    /**
     * The settings form's sanitize callback: a ticked checkbox posts "1", an
     * unticked one posts nothing (null). Stored as 'yes' / 'no'.
     *
     * @param mixed $value
     * @return string
     */
    public static function sanitize($value) {
        if ($value === null) {
            return 'no';
        }
        return self::enabled($value) ? 'yes' : 'no';
    }

    /**
     * The report.
     *
     * @param string $version The plugin version.
     * @param mixed $stored The stored option.
     * @return array
     */
    public static function report($version, $stored) {
        return array(
            'pluginVersion' => (string) $version,
            'identifyByTypedEmail' => self::enabled($stored),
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
