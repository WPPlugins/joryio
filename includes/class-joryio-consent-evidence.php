<?php
/**
 * Marketing-consent evidence: the pure part.
 *
 * No WordPress or WooCommerce calls in here, so it can be exercised with plain
 * PHP (see the plugin's consent test script). The hooks that render the
 * checkbox and read the posted value live in class-joryio-consent.php.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Consent_Evidence {

    /** Where a checkbox can be shown. Same strings the Joryio backend accepts. */
    const LOCATIONS = array('checkout', 'block_checkout', 'registration');

    /** Order and user meta key that holds the evidence array. */
    const META_KEY = '_joryio_marketing_consent';

    /**
     * Did the shopper tick the box? Only a real tick counts: a missing field,
     * an empty string, "0", "false" or "no" are all "not ticked".
     *
     * @param mixed $value Posted value, or the Store API field value.
     * @return bool
     */
    public static function is_ticked($value) {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (!is_string($value)) {
            return false;
        }
        $v = strtolower(trim($value));
        return in_array($v, array('1', 'yes', 'on', 'true'), true);
    }

    /**
     * Build the evidence for one checkbox submission. This is what is stored on
     * the order / customer and sent to Joryio as `marketingConsent`.
     *
     * A channel key is present only when that box was SHOWN; false means shown
     * and left unticked. Joryio treats false as "no new consent", never as an
     * unsubscribe.
     *
     * @param array $args {
     *     @type string    $location        checkout | block_checkout | registration
     *     @type bool|null $email           email box value, null when not shown
     *     @type bool|null $sms             SMS box value, null when not shown
     *     @type string    $consent_text    label shown next to the email box
     *     @type string    $sms_consent_text label shown next to the SMS box
     *     @type int       $timestamp       unix time the consent was recorded
     *     @type string    $store_url
     *     @type string    $phone           number the SMS box is for
     *     @type string    $country         ISO-3166 alpha-2 of that number
     * }
     * @return array|null Null when the location is unknown or no box was shown.
     */
    public static function build(array $args) {
        $location = isset($args['location']) ? (string) $args['location'] : '';
        if (!in_array($location, self::LOCATIONS, true)) {
            return null;
        }
        $email = array_key_exists('email', $args) && $args['email'] !== null ? (bool) $args['email'] : null;
        $sms = array_key_exists('sms', $args) && $args['sms'] !== null ? (bool) $args['sms'] : null;
        if ($email === null && $sms === null) {
            return null;
        }

        $timestamp = isset($args['timestamp']) ? (int) $args['timestamp'] : time();
        $evidence = array('location' => $location);
        if ($email !== null) {
            $evidence['email'] = $email;
            $evidence['consentText'] = self::clip(isset($args['consent_text']) ? $args['consent_text'] : '', 500);
        }
        if ($sms !== null) {
            $evidence['sms'] = $sms;
            $evidence['smsConsentText'] = self::clip(isset($args['sms_consent_text']) ? $args['sms_consent_text'] : '', 500);
            $phone = self::clip(isset($args['phone']) ? $args['phone'] : '', 64);
            if ($phone !== '') {
                $evidence['phone'] = $phone;
            }
            $country = strtoupper(self::clip(isset($args['country']) ? $args['country'] : '', 2));
            if (preg_match('/^[A-Z]{2}$/', $country)) {
                $evidence['country'] = $country;
            }
        }
        $evidence['collectedAt'] = gmdate('c', $timestamp);
        $evidence['storeUrl'] = self::clip(isset($args['store_url']) ? $args['store_url'] : '', 2048);

        return $evidence;
    }

    /**
     * Add where and from which IP the box was answered (1.6.31, BACKLOG D311):
     * `shopperIp` (the order's customer IP, the registration request's IP)
     * and `pageUrl` (the checkout / registration page). Added when the
     * evidence is SENT, never stored with it, so no IP is copied into order
     * or user meta. An invalid IP or a non-http(s) URL is left out.
     *
     * @param array|null $evidence
     * @param mixed      $ip
     * @param mixed      $page_url
     * @return array|null
     */
    public static function with_request_facts($evidence, $ip, $page_url) {
        if (!is_array($evidence)) {
            return $evidence;
        }
        $ip = trim((string) $ip);
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
            $evidence['shopperIp'] = $ip;
        }
        $page_url = trim((string) $page_url);
        if ($page_url !== '' && preg_match('#^https?://#i', $page_url)) {
            $evidence['pageUrl'] = substr($page_url, 0, 2048);
        }
        return $evidence;
    }

    /**
     * True when at least one box in the evidence was ticked.
     *
     * @param array|null $evidence
     * @return bool
     */
    public static function any_granted($evidence) {
        if (!is_array($evidence)) {
            return false;
        }
        return !empty($evidence['email']) || !empty($evidence['sms']);
    }

    /**
     * Short human summary for the order screen, e.g. "Email: yes, SMS: no".
     *
     * @param array|null $evidence
     * @return string
     */
    public static function summary($evidence) {
        if (!is_array($evidence)) {
            return '';
        }
        $parts = array();
        if (array_key_exists('email', $evidence)) {
            $parts[] = 'Email: ' . ($evidence['email'] ? 'yes' : 'no');
        }
        if (array_key_exists('sms', $evidence)) {
            $parts[] = 'SMS: ' . ($evidence['sms'] ? 'yes' : 'no');
        }
        return implode(', ', $parts);
    }

    /**
     * Trim and cap a string without splitting a multibyte character.
     *
     * @param mixed $value
     * @param int   $max
     * @return string
     */
    private static function clip($value, $max) {
        $s = trim((string) $value);
        if (function_exists('mb_substr')) {
            return mb_substr($s, 0, $max);
        }
        return substr($s, 0, $max);
    }
}
