<?php
/**
 * 1.6.16 (owner 2026-10-27): the checkout opt-in settings as this plugin has
 * them, reported to Joryio so the store's page in Joryio (Settings >
 * Integrations > WooCommerce) can show them READ-ONLY. The setting stays here,
 * in the plugin - nothing is synced back from Joryio.
 *
 * It rides on the requests the plugin already makes (events, connect, the
 * validate probe) as one header, X-Joryio-Checkout-Optin, a small JSON object
 * with the same keys and values the Magento extension sends:
 *
 *   {"pluginVersion":"1.6.16","checkoutBox":true,"preTicked":false,"recordMode":"order"}
 *
 * checkoutBox: the box is shown on the classic or the block checkout.
 * preTicked:   "Ticked by default".
 * recordMode:  "When a shopper ticks the checkout opt-in" - order | immediate.
 *
 * Pure: no WordPress calls, so tests/checkout-optin-report-test.php runs it
 * with plain PHP.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Checkout_Optin_Report {

    /** The request header (same name on the Magento extension). */
    const HEADER = 'X-Joryio-Checkout-Optin';

    /**
     * The report from the option values as stored.
     *
     * @param string $version The plugin version.
     * @param mixed $classic joryio_consent_checkout
     * @param mixed $block joryio_consent_block_checkout
     * @param mixed $default_checked joryio_consent_default_checked
     * @param mixed $record_mode joryio_consent_record_mode
     * @return array
     */
    public static function report($version, $classic, $block, $default_checked, $record_mode) {
        return array(
            'pluginVersion' => (string) $version,
            'checkoutBox' => (bool) $classic || (bool) $block,
            'preTicked' => (bool) $default_checked,
            // Anything but "immediate" is the default (1.6.14).
            'recordMode' => $record_mode === 'immediate' ? 'immediate' : 'order',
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

    /**
     * The option names whose change is reported at once (a validate probe on
     * the settings save, not only with the next event).
     *
     * @return string[]
     */
    public static function options() {
        return array(
            'joryio_consent_checkout',
            'joryio_consent_block_checkout',
            'joryio_consent_default_checked',
            'joryio_consent_record_mode',
        );
    }
}
