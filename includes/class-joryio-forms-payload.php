<?php
/**
 * Website forms (Contact Form 7, Elementor Pro): the pure part.
 *
 * Turns one form submission plus the merchant's mapping into the payload for
 * POST /api/woocommerce/plugin/form-submission. Only MAPPED fields leave the
 * site; everything else the visitor typed stays in WordPress.
 *
 * The consent rule, in one place (consent_given):
 *   - "signup" mode: the form is a signup form, so a submission is consent.
 *   - "consent" mode: only when the form's consent field (a CF7 acceptance tag
 *     or an Elementor Acceptance field) is ticked.
 * In both modes the contact is created or updated and the Form Submitted event
 * is recorded; only the list subscription depends on consent.
 *
 * The consent WORDING (1.6.31, consentText): in "consent" mode, the visible
 * text of the ticked consent field - a CF7 acceptance tag's content, an
 * Elementor Acceptance field's text - as plain text, at most 500 characters.
 * Never sent for a box left unticked, and not in "signup" mode (there is no
 * box). Joryio records it on the consent row as the exact wording agreed to.
 * With consent, the submitter's IP (shopperIp - the visitor's request, read
 * when the form is submitted; the queued send comes from the site) rides
 * along for the consent row too; never without consent. A list that
 * needs double opt-in is never subscribed directly - Joryio sends the
 * confirmation email (the backend decides that, per list).
 *
 * A SIGNED-IN customer's submission (1.6.34, customerProof - BACKLOG D337):
 * the plugin signs the store customer proof (Joryio_Customer_Proof) for the
 * logged-in user of the submitting request, bound to this submission's
 * idempotencyKey, and only when the request came from this site itself
 * (same_site_request - a form posted from another site in the customer's
 * browser gets no proof). Joryio checks it and, when it names the contact
 * the form's email matched, lets the form's phone replace that contact's
 * phone. Without it (a visitor, a guest) the form only fills an empty email
 * or phone, as before.
 *
 * No WordPress calls in here (tests/forms-payload-test.php).
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Forms_Payload {

    const MODE_SIGNUP = 'signup';
    const MODE_CONSENT = 'consent';

    /** What a form field can be mapped to. */
    const TARGETS = array('ignore', 'email', 'phone', 'first_name', 'last_name', 'attribute');

    /**
     * The channels a form with NO list may subscribe on consent (1.6.38;
     * FORM_CONSENT_CHANNELS in the backend's plugin-form-submission.dto.ts).
     * Web push is not one: a browser subscribes through its own prompt.
     */
    const CHANNELS = array('email', 'sms', 'whatsapp', 'viber');

    /** The channels that need a phone (1.6.41: the signup-rule migration). */
    const PHONE_CHANNELS = array('sms', 'whatsapp', 'viber');

    /** The backend's caps (FORM_SUBMISSION_LIMITS in plugin-form-submission.dto.ts). */
    const MAX_ATTRIBUTES = 50;
    const MAX_ATTRIBUTE_KEY_LENGTH = 64;
    const MAX_VALUE_LENGTH = 1000;
    const MAX_NAME_LENGTH = 100;
    const MAX_FORM_NAME_LENGTH = 200;
    const MAX_FORM_ID_LENGTH = 100;
    const MAX_URL_LENGTH = 2048;
    const MAX_CONSENT_TEXT_LENGTH = 500;

    /** Same phone shape the backend accepts. */
    const PHONE_PATTERN = '/^\+?[0-9\s().-]{6,31}$/';

    /** A v1 store customer proof (Joryio_Customer_Proof; the backend's parseCustomerProof shape). */
    const PROOF_PATTERN = '/^v1\.[A-Za-z0-9_-]{1,64}\.[0-9]{9,11}\.[a-f0-9]{16,64}\.[a-f0-9]{64}$/';

    /**
     * Did the submitting request come from this site itself? The browser's
     * Origin header, else its Referer, must name the site's own host (and
     * port). Neither, or "null", is a no: a form posted to this site from
     * another site in a signed-in customer's browser must not carry their
     * proof (it would let that site change their phone).
     *
     * @param mixed $origin   $_SERVER['HTTP_ORIGIN']
     * @param mixed $referer  $_SERVER['HTTP_REFERER']
     * @param mixed $site_url home_url()
     * @return bool
     */
    public static function same_site_request($origin, $referer, $site_url) {
        $site = self::url_host((string) $site_url);
        if ($site === '') {
            return false;
        }
        $origin = trim((string) $origin);
        if ($origin !== '') {
            return $origin !== 'null' && self::url_host($origin) === $site;
        }
        $referer = trim((string) $referer);
        return $referer !== '' && self::url_host($referer) === $site;
    }

    /**
     * host[:port] of a URL, lower case ('' when it has none).
     *
     * @param string $url
     * @return string
     */
    private static function url_host($url) {
        $parts = function_exists('wp_parse_url') ? wp_parse_url($url) : parse_url($url); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure-PHP test fallback only
        if (!is_array($parts) || empty($parts['host'])) {
            return '';
        }
        $host = strtolower($parts['host']);
        return isset($parts['port']) ? $host . ':' . (int) $parts['port'] : $host;
    }

    /**
     * A Joryio attribute name as Data -> Attributes shows it: letters, digits
     * and underscores, starting with a letter, at most 64 characters. Case
     * matters - vipTier and viptier are two attributes.
     */
    const ATTRIBUTE_KEY_PATTERN = '/^[A-Za-z][A-Za-z0-9_]{0,63}$/';

    /**
     * Standard contact fields a custom attribute line may name (1.6.36): the
     * key folded to lower case without underscores => the mapping target.
     * `firstName = name`, `first_name = name` and `email = your-email` map the
     * field to the contact's first name / email - the same as choosing it
     * under "Send as" - never to a second attribute beside it. Email and phone
     * then follow the identity rules of the email / phone mapping (a form
     * only fills an empty one; see docs/user-guide wordpress-site.md).
     */
    const STANDARD_KEY_TARGETS = array(
        'email' => 'email',
        'phone' => 'phone',
        'firstname' => 'first_name',
        'lastname' => 'last_name',
    );

    /**
     * Attributes Joryio manages itself, which a form must never write (1.6.36),
     * compared in lower case. Mirrors the platform-managed names in the
     * backend's plugin-form-submission.service.ts (FORM_READ_ONLY_ATTRIBUTES),
     * which drops them too. Any `ml_` key (a prediction) is refused as well.
     */
    const READ_ONLY_KEYS = array(
        'id', 'externalid', 'whatsappname', 'createdat', 'isbot', 'tracking_opted_out',
        'devicetype', 'os', 'browser', 'osseen', 'devicetypesseen', 'browsersseen',
        'devicetypelastseen', 'oslastseen', 'lasteventtime', 'lasteventname',
        'total_purchases', 'avg_days_between_purchases', 'days_since_last_purchase',
        'is_purchase_overdue', 'predicted_next_order_days',
        'predictive_event_score', 'predictive_event_likelihood',
        'constructor', 'prototype',
    );

    /**
     * An attribute key made safe (1.6.36 rule). A key that already is a valid
     * Joryio attribute name (ATTRIBUTE_KEY_PATTERN) is kept EXACTLY, case and
     * all: `vipTier` stays `vipTier`. Anything else is free text and is turned
     * into a key as before: lower case letters, digits and underscores,
     * starting with a letter, at most 64 characters ("Company name" ->
     * company_name). '' when nothing usable is left.
     *
     * Before 1.6.36 every key was lower-cased, so `vipTier` wrote `viptier`.
     * A key saved that way is stored lower case and keeps writing `viptier`.
     *
     * @param mixed $raw
     * @return string
     */
    public static function sanitize_attribute_key($raw) {
        $trimmed = trim((string) $raw);
        if (preg_match(self::ATTRIBUTE_KEY_PATTERN, $trimmed)) {
            return $trimmed;
        }
        $key = strtolower($trimmed);
        $key = preg_replace('/[^a-z0-9_]+/', '_', $key);
        $key = trim((string) $key, '_');
        $key = preg_replace('/^[^a-z]+/', '', $key);
        $key = substr((string) $key, 0, self::MAX_ATTRIBUTE_KEY_LENGTH);
        return rtrim($key, '_');
    }

    /**
     * What a NEWLY TYPED custom attribute key means (1.6.36):
     *   - array('target' => 'attribute', 'key' => ...) - a custom attribute;
     *   - array('target' => 'email' | 'phone' | 'first_name' | 'last_name') -
     *     a standard contact field named in a custom line (STANDARD_KEY_TARGETS);
     *   - array('refused' => key) - a key Joryio manages (`$...`, `ml_...`,
     *     READ_ONLY_KEYS): never written by a form;
     *   - null - nothing usable typed.
     *
     * @param mixed $raw
     * @return array|null
     */
    public static function classify_attribute_key($raw) {
        $trimmed = trim((string) $raw);
        if ($trimmed === '') {
            return null;
        }
        if ($trimmed[0] === '$') {
            return array('refused' => $trimmed);
        }
        $key = self::sanitize_attribute_key($trimmed);
        if ($key === '') {
            return null;
        }
        $folded = strtolower($key);
        $standard = str_replace('_', '', $folded);
        $targets = self::STANDARD_KEY_TARGETS;
        if (array_key_exists($standard, $targets)) {
            return array('target' => $targets[$standard]);
        }
        if (strpos($folded, 'ml_') === 0 || in_array($folded, self::READ_ONLY_KEYS, true)) {
            return array('refused' => $key);
        }
        return array('target' => 'attribute', 'key' => $key);
    }

    /**
     * What the mapping picker suggests for a form field (1.6.37): its type
     * first (an email field is the email, a tel field the phone), then its
     * label / name, in English and Hebrew. A SUGGESTION only - the settings
     * page and the Elementor panel fill it in when the merchant asks, and
     * nothing is saved until they save. JavaScript-compatible sources: the
     * Elementor editor script gets these exact patterns (Joryio_Forms).
     */
    const SUGGEST_LABEL_PATTERNS = array(
        'email' => 'e-?mail|אימייל|מייל|דוא"?ל',
        'phone' => 'phone|mobile|cell|whats\s*app|טלפון|נייד|סלולרי',
        'first_name' => 'first[\s_-]*name|given[\s_-]*name|fname|forename|שם[\s_-]*פרטי',
        'last_name' => 'last[\s_-]*name|surname|family[\s_-]*name|lname|שם[\s_-]*משפחה',
    );

    /**
     * The suggested target for one form field, or '' (see SUGGEST_LABEL_PATTERNS).
     *
     * @param string $type the field type (CF7 basetype, Elementor field_type)
     * @param string $label the field's label, placeholder or name
     * @return string email | phone | first_name | last_name | ''
     */
    public static function suggest_target($type, $label) {
        $type = strtolower((string) $type);
        if ($type === 'email') {
            return 'email';
        }
        if ($type === 'tel') {
            return 'phone';
        }
        if (!in_array($type, array('', 'text'), true)) {
            return '';
        }
        $label = (string) $label;
        foreach (self::SUGGEST_LABEL_PATTERNS as $target => $pattern) {
            if (preg_match('/(?:' . self::js_to_pcre($pattern) . ')/iu', $label)) {
                return $target;
            }
        }
        return '';
    }

    /**
     * A SUGGEST_LABEL_PATTERNS source as PCRE: \uXXXX -> \x{XXXX}.
     *
     * @param string $pattern
     * @return string
     */
    private static function js_to_pcre($pattern) {
        return (string) preg_replace('/\\\\u([0-9a-fA-F]{4})/', '\\x{$1}', $pattern);
    }

    /**
     * Joryio's answer to GET /api/woocommerce/plugin/attributes as the
     * picker's list (1.6.37): each a name + type, only names the key rule
     * keeps exactly and a form may write (classify_attribute_key), at most
     * 500, in the order Joryio sent them.
     *
     * @param mixed $body the decoded JSON
     * @return array list of array('name' => ..., 'type' => ...)
     */
    public static function parse_attribute_list($body) {
        $out = array();
        $seen = array();
        $list = is_array($body) && isset($body['attributes']) && is_array($body['attributes']) ? $body['attributes'] : array();
        foreach ($list as $a) {
            $name = is_array($a) && isset($a['name']) && is_string($a['name']) ? $a['name'] : '';
            if (!preg_match(self::ATTRIBUTE_KEY_PATTERN, $name) || isset($seen[$name])) {
                continue;
            }
            $meaning = self::classify_attribute_key($name);
            if ($meaning === null || !isset($meaning['key']) || $meaning['key'] !== $name) {
                continue;
            }
            $type = isset($a['type']) && is_string($a['type']) && in_array($a['type'], array('string', 'number', 'boolean', 'date'), true) ? $a['type'] : 'string';
            $seen[$name] = true;
            $out[] = array('name' => $name, 'type' => $type);
            if (count($out) >= 500) {
                break;
            }
        }
        return $out;
    }

    /**
     * A submitted value as one string: a checkbox group or multi-select is
     * joined with ", "; trimmed and capped at the backend's length.
     *
     * @param mixed $value
     * @return string
     */
    public static function value_to_string($value) {
        if (is_array($value)) {
            $parts = array();
            foreach ($value as $v) {
                if (is_scalar($v) && trim((string) $v) !== '') {
                    $parts[] = trim((string) $v);
                }
            }
            $value = implode(', ', $parts);
        } elseif (is_bool($value)) {
            $value = $value ? '1' : '';
        } elseif (!is_scalar($value)) {
            return '';
        }
        $value = trim((string) $value);
        return function_exists('mb_substr') ? mb_substr($value, 0, self::MAX_VALUE_LENGTH) : substr($value, 0, self::MAX_VALUE_LENGTH);
    }

    /**
     * Is a consent / acceptance field ticked? CF7 posts "1", Elementor "on";
     * an unticked box is missing or empty.
     *
     * @param mixed $value
     * @return bool
     */
    public static function is_ticked($value) {
        if (is_array($value)) {
            foreach ($value as $v) {
                if (self::is_ticked($v)) {
                    return true;
                }
            }
            return false;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (!is_scalar($value)) {
            return false;
        }
        $v = strtolower(trim((string) $value));
        return $v !== '' && !in_array($v, array('0', 'false', 'off', 'no'), true);
    }

    /**
     * THE consent rule (see the file comment).
     *
     * @param string $mode MODE_SIGNUP | MODE_CONSENT
     * @param string $consent_field the consent field's name / id
     * @param array $values field => submitted value
     * @return bool
     */
    public static function consent_given($mode, $consent_field, array $values) {
        if ($mode === self::MODE_SIGNUP) {
            return true;
        }
        $consent_field = (string) $consent_field;
        if ($consent_field === '' || !array_key_exists($consent_field, $values)) {
            return false;
        }
        return self::is_ticked($values[$consent_field]);
    }

    /**
     * A consent label as plain text: markup (a link to the privacy policy)
     * and entities removed, whitespace collapsed, at most 500 characters.
     * '' when nothing is left.
     *
     * @param mixed $raw
     * @return string
     */
    public static function clean_consent_text($raw) {
        if (!is_scalar($raw)) {
            return '';
        }
        $text = (string) $raw;
        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $text);
        $text = preg_replace('#<br\s*/?>|</p>|</div>|</li>#i', ' ', (string) $text);
        $text = wp_strip_all_tags((string) $text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text);
        $text = trim((string) $text);
        return self::cut($text, self::MAX_CONSENT_TEXT_LENGTH);
    }

    /**
     * The visible text of a Contact Form 7 consent tag: an acceptance tag's
     * enclosed content ([acceptance accept-this] I agree ... [/acceptance]),
     * else its label option, else - for a checkbox tag - its first option.
     * '' when the tag carries no text (the label sits outside the tag in the
     * form template, where the plugin cannot tell it from other text).
     *
     * @param array|object $tag a scanned form tag
     * @return string
     */
    public static function cf7_consent_text($tag) {
        $get = function ($key) use ($tag) {
            if (is_array($tag)) {
                return isset($tag[$key]) ? $tag[$key] : null;
            }
            return is_object($tag) && isset($tag->$key) ? $tag->$key : null;
        };
        $text = self::clean_consent_text($get('content'));
        if ($text !== '') {
            return $text;
        }
        foreach (array('labels', 'values') as $key) {
            $list = $get($key);
            if (is_array($list)) {
                foreach ($list as $label) {
                    $text = self::clean_consent_text($label);
                    if ($text !== '') {
                        return $text;
                    }
                }
            }
        }
        return '';
    }

    /**
     * The scanned tag of a Contact Form 7 form named $name (the chosen
     * consent field), or null.
     *
     * @param array $tags
     * @param string $name
     * @return array|object|null
     */
    public static function cf7_find_tag(array $tags, $name) {
        $name = (string) $name;
        if ($name === '') {
            return null;
        }
        foreach ($tags as $tag) {
            $tag_name = is_array($tag) ? (isset($tag['name']) ? $tag['name'] : '') : (isset($tag->name) ? $tag->name : '');
            if ((string) $tag_name === $name) {
                return $tag;
            }
        }
        return null;
    }

    /**
     * The visible text of an Elementor Pro consent field.
     *
     * The field is the one the form's "Consent field ID" names - any custom
     * ID the merchant gave it (QA 2026-11-03: `message`) - and it must be an
     * Acceptance field by TYPE (`acceptance` in the record). Its wording is
     * the field's "Acceptance Text" from the form widget's settings (the
     * repeater item with that custom_id), else its label.
     *
     * @param array $record_fields $record->get('fields'): id => array(id, type, title, value, raw_value)
     * @param array $form_fields the form widget's `form_fields` setting (repeater items)
     * @param string $field_id the consent field's ID
     * @return string '' when the field is missing, not an acceptance field, or has no text
     */
    public static function elementor_consent_text(array $record_fields, array $form_fields, $field_id) {
        $field_id = (string) $field_id;
        if ($field_id === '') {
            return '';
        }
        $record = null;
        foreach ($record_fields as $id => $field) {
            if (!is_array($field)) {
                continue;
            }
            $key = isset($field['id']) ? (string) $field['id'] : (string) $id;
            if ($key === $field_id) {
                $record = $field;
                break;
            }
        }
        $item = null;
        foreach ($form_fields as $f) {
            if (is_array($f) && isset($f['custom_id']) && (string) $f['custom_id'] === $field_id) {
                $item = $f;
                break;
            }
        }
        $type = $record !== null && isset($record['type']) ? (string) $record['type']
            : ($item !== null && isset($item['field_type']) ? (string) $item['field_type'] : '');
        if ($type !== 'acceptance') {
            return '';
        }
        foreach (array(
            $item !== null && isset($item['acceptance_text']) ? $item['acceptance_text'] : '',
            $item !== null && isset($item['field_label']) ? $item['field_label'] : '',
            $record !== null && isset($record['title']) ? $record['title'] : '',
        ) as $candidate) {
            $text = self::clean_consent_text($candidate);
            if ($text !== '') {
                return $text;
            }
        }
        return '';
    }

    /**
     * A field mapping: field => array('target' => one of TARGETS,
     * 'key' => attribute key). Unknown targets become "ignore", an attribute
     * without a usable key is dropped, and only the first MAX_ATTRIBUTES
     * attribute mappings are kept.
     *
     * $typed (1.6.36): true for keys the merchant has just typed (saving the
     * Contact Form 7 table; an Elementor form's lines, read on every
     * submission) - classify_attribute_key applies: a standard field becomes
     * its target and a Joryio-managed key is dropped and reported in
     * $refused. False for a mapping saved earlier: its keys are used exactly
     * as stored (an earlier version's lower-case `viptier` keeps writing
     * `viptier`), only made safe.
     *
     * @param mixed $raw field => array('target' => ..., 'key' => ...)
     * @param array|null $known_fields when given, only these field names are kept
     * @param bool $typed
     * @param array $refused filled with the refused keys (when $typed)
     * @return array
     */
    public static function normalize_mapping($raw, $known_fields = null, $typed = false, &$refused = array()) {
        $out = array();
        if (!is_array($raw)) {
            return $out;
        }
        $attributes = 0;
        foreach ($raw as $field => $map) {
            $field = (string) $field;
            if ($field === '' || ($known_fields !== null && !in_array($field, $known_fields, true))) {
                continue;
            }
            $target = is_array($map) && isset($map['target']) ? (string) $map['target'] : (is_string($map) ? $map : 'ignore');
            if (!in_array($target, self::TARGETS, true) || $target === 'ignore') {
                continue;
            }
            $entry = array('target' => $target);
            if ($target === 'attribute') {
                $raw_key = is_array($map) && isset($map['key']) ? $map['key'] : '';
                if ($typed) {
                    $meaning = self::classify_attribute_key($raw_key);
                    if ($meaning === null) {
                        continue;
                    }
                    if (isset($meaning['refused'])) {
                        $refused[] = $meaning['refused'];
                        continue;
                    }
                    if ($meaning['target'] !== 'attribute') {
                        $out[$field] = array('target' => $meaning['target']);
                        continue;
                    }
                    $key = $meaning['key'];
                } else {
                    $key = self::sanitize_attribute_key($raw_key);
                }
                if ($key === '' || $attributes >= self::MAX_ATTRIBUTES) {
                    continue;
                }
                $attributes++;
                $entry['key'] = $key;
            }
            $out[$field] = $entry;
        }
        return $out;
    }

    /**
     * One form's settings as saved.
     *
     * @param mixed $raw enabled, list_id, mode, consent_field, mapping
     * @param array|null $known_fields the form's field names (null: trust the mapping)
     * @param array|null $consent_fields the form's acceptance fields (null: any)
     * @param bool $typed the mapping's keys were just typed (normalize_mapping)
     * @param array $refused filled with the refused attribute keys (when $typed)
     * @return array
     */
    public static function normalize_config($raw, $known_fields = null, $consent_fields = null, $typed = false, &$refused = array()) {
        $raw = is_array($raw) ? $raw : array();
        $mode = isset($raw['mode']) && $raw['mode'] === self::MODE_SIGNUP ? self::MODE_SIGNUP : self::MODE_CONSENT;
        $consent_field = isset($raw['consent_field']) ? trim((string) $raw['consent_field']) : '';
        if ($consent_fields !== null && !in_array($consent_field, $consent_fields, true)) {
            $consent_field = '';
        }
        $list_id = isset($raw['list_id']) ? strtolower(trim((string) $raw['list_id'])) : '';
        if (!self::is_uuid($list_id)) {
            $list_id = '';
        }
        return array(
            'enabled' => !empty($raw['enabled']),
            'list_id' => $list_id,
            'mode' => $mode,
            'consent_field' => $mode === self::MODE_CONSENT ? $consent_field : '',
            'mapping' => self::normalize_mapping(isset($raw['mapping']) ? $raw['mapping'] : array(), $known_fields, $typed, $refused),
            // 1.6.38: the channels the consent subscribes when the form has no list.
            'channels' => self::normalize_channels(isset($raw['channels']) ? $raw['channels'] : array()),
            // 1.6.38: re-subscribing someone who unsubscribed waits for an email
            // confirmation. 1.6.43: ON for a form with no saved value (a new
            // form); a saved form keeps what it saved - the update wrote an
            // explicit off into every form saved before the option existed
            // (Joryio_Forms::migrate_resubscribe_default).
            'confirm_resubscribe' => array_key_exists('confirm_resubscribe', $raw) ? !empty($raw['confirm_resubscribe']) : true,
            // 1.6.41: a signup form (no box) subscribes only when this switch
            // ("Subscribe visitors when they submit this form") is on - off by
            // default - and only with its consent text (build()).
            'signup_subscribe' => !empty($raw['signup_subscribe']),
            // 1.6.39: a signup form's fixed consent text (no box).
            'fixed_consent_text' => isset($raw['fixed_consent_text']) && is_scalar($raw['fixed_consent_text']) && trim((string) $raw['fixed_consent_text']) !== ''
                ? self::clean_consent_text($raw['fixed_consent_text'])
                : '',
        );
    }

    /**
     * The chosen consent channels: known ones only (CHANNELS), each once, in
     * CHANNELS order.
     *
     * @param mixed $raw
     * @return array
     */
    public static function normalize_channels($raw) {
        $raw = is_array($raw) ? array_map('strval', array_filter($raw, 'is_scalar')) : array();
        return array_values(array_intersect(self::CHANNELS, $raw));
    }

    /**
     * Build the wire payload, or null when the submission has neither a valid
     * email nor a phone (nothing to attach it to) or the form is not enabled.
     *
     * @param array $a source ('cf7' | 'elementor'), form_id, form_name, page_url,
     *                 values (field => raw value), config (normalize_config),
     *                 idempotency_key, submitted_at (ISO 8601),
     *                 consent_text (the consent field's visible text, optional),
     *                 shopper_ip (the submitter's IP, optional - sent only with consent),
     *                 customer_proof (1.6.34: the signed-in customer's proof, optional -
     *                 sent only with an email, the field Joryio matches it against)
     * @return array|null
     */
    public static function build(array $a) {
        $config = isset($a['config']) && is_array($a['config']) ? $a['config'] : array();
        if (empty($config['enabled'])) {
            return null;
        }
        $values = isset($a['values']) && is_array($a['values']) ? $a['values'] : array();
        $mapping = isset($config['mapping']) && is_array($config['mapping']) ? $config['mapping'] : array();

        $email = null;
        $phone = null;
        $first = null;
        $last = null;
        $attributes = array();
        foreach ($mapping as $field => $map) {
            if (!array_key_exists($field, $values)) {
                continue;
            }
            $value = self::value_to_string($values[$field]);
            if ($value === '') {
                continue;
            }
            switch ($map['target']) {
                case 'email':
                    if ($email === null && filter_var($value, FILTER_VALIDATE_EMAIL) && strlen($value) <= 254) {
                        $email = strtolower($value);
                    }
                    break;
                case 'phone':
                    if ($phone === null && preg_match(self::PHONE_PATTERN, $value)) {
                        $phone = $value;
                    }
                    break;
                case 'first_name':
                    if ($first === null) {
                        $first = self::cut($value, self::MAX_NAME_LENGTH);
                    }
                    break;
                case 'last_name':
                    if ($last === null) {
                        $last = self::cut($value, self::MAX_NAME_LENGTH);
                    }
                    break;
                case 'attribute':
                    if (!empty($map['key']) && !array_key_exists($map['key'], $attributes) && count($attributes) < self::MAX_ATTRIBUTES) {
                        $attributes[$map['key']] = $value;
                    }
                    break;
            }
        }
        if ($email === null && $phone === null) {
            return null;
        }

        $consent = self::consent_given(
            isset($config['mode']) ? $config['mode'] : self::MODE_CONSENT,
            isset($config['consent_field']) ? $config['consent_field'] : '',
            $values
        );
        $list_id = isset($config['list_id']) ? (string) $config['list_id'] : '';
        // 1.6.41 (owner decision): ONE rule for a signup form (no box), every
        // channel and list alike, Email included - it subscribes only with
        // its "Subscribe visitors when they submit this form" switch on AND
        // the consent text it shows. Otherwise nobody is subscribed on
        // anything (the contact is still created or updated, and the Form
        // Submitted event recorded) - consentGiven false, so neither lists
        // nor channels nor the IP ride along.
        $mode = isset($config['mode']) ? $config['mode'] : self::MODE_CONSENT;
        $fixed = $mode === self::MODE_SIGNUP ? self::clean_consent_text(isset($config['fixed_consent_text']) ? $config['fixed_consent_text'] : '') : '';
        if ($mode === self::MODE_SIGNUP && ($fixed === '' || empty($config['signup_subscribe']))) {
            $consent = false;
        }

        $payload = array(
            'source' => (isset($a['source']) && $a['source'] === 'elementor') ? 'elementor' : 'cf7',
            'formId' => self::cut((string) (isset($a['form_id']) ? $a['form_id'] : ''), self::MAX_FORM_ID_LENGTH),
            'formName' => self::cut((string) (isset($a['form_name']) ? $a['form_name'] : ''), self::MAX_FORM_NAME_LENGTH),
            'consentGiven' => $consent,
            // Lists ride along only with consent; the backend applies the same rule.
            'listIds' => ($consent && $list_id !== '') ? array($list_id) : array(),
            'idempotencyKey' => (string) $a['idempotency_key'],
        );
        // 1.6.38: with consent and NO list, the channels the consent subscribes
        // (a list covers its own channels as set up in Joryio - never both).
        $channels = isset($config['channels']) ? self::normalize_channels($config['channels']) : array();
        if ($consent && $list_id === '' && $channels) {
            $payload['channels'] = $channels;
        }
        // Sent only when on (an older Joryio refuses fields it does not know).
        if ($consent && !empty($config['confirm_resubscribe']) && ($list_id !== '' || $channels)) {
            $payload['confirmResubscribe'] = true;
        }
        if ($payload['formId'] === '') {
            $payload['formId'] = 'unknown';
        }
        if ($payload['formName'] === '') {
            $payload['formName'] = $payload['formId'];
        }
        if (!empty($a['page_url'])) {
            $payload['pageUrl'] = substr((string) $a['page_url'], 0, self::MAX_URL_LENGTH);
        }
        if (!empty($a['submitted_at'])) {
            $payload['submittedAt'] = (string) $a['submitted_at'];
        }
        // The submitter's IP: consent evidence, so only with consent (any mode).
        $ip = isset($a['shopper_ip']) ? trim((string) $a['shopper_ip']) : '';
        if ($consent && $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
            $payload['shopperIp'] = $ip;
        }
        // The wording the person agreed to: only for a TICKED consent field
        // (consent mode) - never the label of a box left unticked.
        if ($consent && $mode === self::MODE_CONSENT) {
            $text = self::clean_consent_text(isset($a['consent_text']) ? $a['consent_text'] : '');
            if ($text !== '') {
                $payload['consentText'] = $text;
            }
        }
        // 1.6.39: a signup form (no box) with its fixed consent text - the
        // text the form shows, recorded as the wording and marked form_text
        // (weaker than a ticked box: it never re-subscribes anyone). 1.6.41:
        // the same text covers every selected channel, SMS / WhatsApp / Viber
        // included (textConsentForPhone - they still need a phone).
        if ($consent && $mode === self::MODE_SIGNUP) {
            $payload['consentText'] = $fixed;
            $payload['consentMethod'] = 'form_text';
            $payload['textConsentForPhone'] = true;
        }
        if ($email !== null) {
            $payload['email'] = $email;
            $proof = isset($a['customer_proof']) && is_string($a['customer_proof']) ? $a['customer_proof'] : '';
            if ($proof !== '' && preg_match(self::PROOF_PATTERN, $proof)) {
                $payload['customerProof'] = $proof;
            }
        }
        if ($phone !== null) {
            $payload['phone'] = $phone;
        }
        if ($first !== null) {
            $payload['firstName'] = $first;
        }
        if ($last !== null) {
            $payload['lastName'] = $last;
        }
        if ($attributes) {
            $payload['attributes'] = $attributes;
        }
        return $payload;
    }

    /**
     * A Contact Form 7 form's fields from its scanned tags: every named field,
     * and the acceptance tags separately (the consent field choices).
     *
     * @param array $tags each array('name' => ..., 'basetype' => ...) or an object with those properties
     * @return array array('fields' => name => basetype, 'acceptance' => list of names,
     *               'hints' => name => placeholder text (1.6.37))
     */
    public static function cf7_fields(array $tags) {
        $fields = array();
        $acceptance = array();
        $hints = array();
        foreach ($tags as $tag) {
            $name = is_array($tag) ? (isset($tag['name']) ? $tag['name'] : '') : (isset($tag->name) ? $tag->name : '');
            $type = is_array($tag) ? (isset($tag['basetype']) ? $tag['basetype'] : '') : (isset($tag->basetype) ? $tag->basetype : '');
            $name = (string) $name;
            if ($name === '' || in_array($type, array('submit', 'captchac', 'captchar', 'quiz', 'honeypot'), true)) {
                continue;
            }
            $fields[$name] = (string) $type;
            if ($type === 'acceptance') {
                $acceptance[] = $name;
            }
            // 1.6.37: the field's placeholder, shown next to its name in the mapping table.
            $options = is_array($tag) ? (isset($tag['options']) ? $tag['options'] : array()) : (isset($tag->options) ? $tag->options : array());
            $values = is_array($tag) ? (isset($tag['values']) ? $tag['values'] : array()) : (isset($tag->values) ? $tag->values : array());
            if (is_array($options) && is_array($values) && isset($values[0]) && is_scalar($values[0])
                && (in_array('placeholder', $options, true) || in_array('watermark', $options, true))) {
                $hints[$name] = self::cut(trim((string) $values[0]), 100);
            }
        }
        return array('fields' => $fields, 'acceptance' => $acceptance, 'hints' => $hints);
    }

    /**
     * Elementor Pro record fields (id => array('value' => ..., 'raw_value' => ...))
     * as field id => value.
     *
     * @param mixed $fields
     * @return array
     */
    public static function elementor_values($fields) {
        $out = array();
        if (!is_array($fields)) {
            return $out;
        }
        foreach ($fields as $id => $field) {
            if (!is_array($field)) {
                continue;
            }
            $key = isset($field['id']) ? (string) $field['id'] : (string) $id;
            if ($key === '') {
                continue;
            }
            $out[$key] = array_key_exists('raw_value', $field) && is_array($field['raw_value'])
                ? $field['raw_value']
                : (isset($field['value']) ? $field['value'] : '');
        }
        return $out;
    }

    /**
     * The Elementor action's controls as a field mapping: one field id each
     * for email, phone, first and last name, plus the "Custom attributes"
     * rows (1.6.37) and the "attribute_key = field_id" lines saved before.
     *
     * The lines are read as typed on every submission (Elementor stores the
     * text), so the 1.6.36 key rule applies to them: `vipTier = field_1`
     * writes vipTier, `email = field_2` maps that field as the email, and a
     * Joryio-managed key is dropped and reported in $refused. A field the
     * email / phone / name controls already map keeps that mapping.
     *
     * @param array $settings the form widget's settings (joryio_* controls)
     * @param array $refused filled with the refused attribute keys
     * @return array field id => array('target' => ..., 'key' => ...)
     */
    public static function elementor_mapping(array $settings, &$refused = array()) {
        $raw = array();
        foreach (array('email' => 'joryio_email_field', 'phone' => 'joryio_phone_field', 'first_name' => 'joryio_first_name_field', 'last_name' => 'joryio_last_name_field') as $target => $control) {
            $field = isset($settings[$control]) ? trim((string) $settings[$control]) : '';
            if ($field !== '' && !isset($raw[$field])) {
                $raw[$field] = array('target' => $target);
            }
        }
        // 1.6.37: the "Custom attributes" rows (attribute picked or typed, form field picked or typed).
        $rows = isset($settings['joryio_attribute_map']) && is_array($settings['joryio_attribute_map']) ? $settings['joryio_attribute_map'] : array();
        foreach ($rows as $row) {
            $key = is_array($row) && isset($row['joryio_attribute']) ? trim((string) $row['joryio_attribute']) : '';
            $field = is_array($row) && isset($row['joryio_field']) ? trim((string) $row['joryio_field']) : '';
            if ($key !== '' && $field !== '' && !isset($raw[$field])) {
                $raw[$field] = array('target' => 'attribute', 'key' => $key);
            }
        }
        // The lines a form saved before 1.6.37 (the panel shows that box only while it has text).
        $lines = isset($settings['joryio_attributes']) ? preg_split('/\r\n|\r|\n/', (string) $settings['joryio_attributes']) : array();
        foreach ($lines as $line) {
            if (strpos($line, '=') === false) {
                continue;
            }
            list($key, $field) = array_map('trim', explode('=', $line, 2));
            if ($field !== '' && !isset($raw[$field])) {
                $raw[$field] = array('target' => 'attribute', 'key' => $key);
            }
        }
        return self::normalize_mapping($raw, null, true, $refused);
    }

    /** The Joryio action's field-ID controls (sanitize_elementor_settings). */
    const ELEMENTOR_FIELD_CONTROLS = array('joryio_consent_field', 'joryio_email_field', 'joryio_phone_field', 'joryio_first_name_field', 'joryio_last_name_field');

    /**
     * A form field ID as stored: Elementor's custom IDs are letters, digits,
     * underscores and hyphens (case kept - IDs are case-sensitive), at most
     * MAX_FORM_ID_LENGTH characters. Anything else is dropped.
     *
     * @param mixed $raw
     * @return string
     */
    public static function sanitize_field_id($raw) {
        if (!is_scalar($raw)) {
            return '';
        }
        $id = (string) preg_replace('/[^A-Za-z0-9_-]+/', '', trim((string) $raw));
        return substr($id, 0, self::MAX_FORM_ID_LENGTH);
    }

    /**
     * The Joryio action's settings of one form widget, made safe to store
     * (1.6.37, run on Elementor's save): the field-ID boxes and each custom
     * attribute row's Form field through sanitize_field_id, each row's Joryio
     * attribute through sanitize_attribute_key (a valid attribute name is kept
     * exactly). Other settings are untouched; the saved lines box is still
     * read through the key rule at submission.
     *
     * @param array $settings
     * @return array
     */
    public static function sanitize_elementor_settings(array $settings) {
        foreach (self::ELEMENTOR_FIELD_CONTROLS as $control) {
            if (array_key_exists($control, $settings)) {
                $settings[$control] = self::sanitize_field_id($settings[$control]);
            }
        }
        if (isset($settings['joryio_attribute_map'])) {
            $rows = array();
            foreach (is_array($settings['joryio_attribute_map']) ? $settings['joryio_attribute_map'] : array() as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $row['joryio_attribute'] = self::sanitize_attribute_key(isset($row['joryio_attribute']) && is_scalar($row['joryio_attribute']) ? $row['joryio_attribute'] : '');
                $row['joryio_field'] = self::sanitize_field_id(isset($row['joryio_field']) ? $row['joryio_field'] : '');
                if (isset($row['_id'])) {
                    $row['_id'] = self::sanitize_field_id($row['_id']);
                }
                $rows[] = $row;
            }
            $settings['joryio_attribute_map'] = $rows;
        }
        return $settings;
    }

    /**
     * sanitize_elementor_settings on every form widget of a document's
     * element tree (Elementor's `elementor/document/save/data` filter).
     *
     * @param array $elements
     * @return array
     */
    public static function sanitize_elementor_elements(array $elements) {
        foreach ($elements as $i => $element) {
            if (!is_array($element)) {
                continue;
            }
            if (isset($element['settings']) && is_array($element['settings']) && isset($element['widgetType']) && $element['widgetType'] === 'form') {
                $elements[$i]['settings'] = self::sanitize_elementor_settings($element['settings']);
            }
            if (isset($element['elements']) && is_array($element['elements'])) {
                $elements[$i]['elements'] = self::sanitize_elementor_elements($element['elements']);
            }
        }
        return $elements;
    }

    /**
     * 1.6.41: a signup form (no box) with its subscribe switch on but no
     * consent text - it subscribes nobody on any channel (build()). Named
     * so the plugin can say so. (Switch off is a choice, not a gap.)
     *
     * @param array $config normalize_config output (or the same keys)
     * @return bool
     */
    public static function signup_text_missing($config) {
        if (!is_array($config) || !isset($config['mode']) || $config['mode'] !== self::MODE_SIGNUP || empty($config['signup_subscribe'])) {
            return false;
        }
        return self::clean_consent_text(isset($config['fixed_consent_text']) ? $config['fixed_consent_text'] : '') === '';
    }

    /**
     * 1.6.41: the form widgets of an Elementor element tree that run the
     * Joryio action as a signup form with no consent text - each as
     * array('id' => widget id, 'name' => form name). Read on Elementor's save.
     *
     * @param array $elements
     * @return array
     */
    public static function elementor_signup_text_gaps(array $elements) {
        $gaps = array();
        foreach ($elements as $element) {
            if (!is_array($element)) {
                continue;
            }
            $settings = isset($element['settings']) && is_array($element['settings']) ? $element['settings'] : null;
            if ($settings !== null && isset($element['widgetType']) && $element['widgetType'] === 'form') {
                $actions = isset($settings['submit_actions']) ? (array) $settings['submit_actions'] : array();
                $config = self::elementor_signup_config($settings);
                if (in_array('joryio', $actions, true) && self::signup_text_missing($config)) {
                    $id = isset($element['id']) ? self::sanitize_field_id($element['id']) : '';
                    $name = isset($settings['form_name']) && is_scalar($settings['form_name']) ? self::cut(trim((string) $settings['form_name']), self::MAX_FORM_NAME_LENGTH) : '';
                    $gaps[] = array('id' => $id, 'name' => $name !== '' ? $name : $id);
                }
            }
            if (isset($element['elements']) && is_array($element['elements'])) {
                $gaps = array_merge($gaps, self::elementor_signup_text_gaps($element['elements']));
            }
        }
        return $gaps;
    }

    /**
     * The signup keys of an Elementor form widget's settings, as a config.
     *
     * @param array $settings
     * @return array
     */
    public static function elementor_signup_config(array $settings) {
        return array(
            'mode' => isset($settings['joryio_mode']) ? $settings['joryio_mode'] : self::MODE_CONSENT,
            'signup_subscribe' => isset($settings['joryio_signup_subscribe']) && $settings['joryio_signup_subscribe'] === 'yes',
            'fixed_consent_text' => isset($settings['joryio_fixed_consent_text']) ? $settings['joryio_fixed_consent_text'] : '',
        );
    }

    /**
     * 1.6.41: the Joryio signup-form widgets of an Elementor tree with the
     * subscribe switch OFF - array('id', 'name') each.
     *
     * @param array $elements
     * @return array
     */
    public static function elementor_signup_off_forms(array $elements) {
        $out = array();
        foreach ($elements as $element) {
            if (!is_array($element)) {
                continue;
            }
            $settings = isset($element['settings']) && is_array($element['settings']) ? $element['settings'] : null;
            if ($settings !== null && isset($element['widgetType']) && $element['widgetType'] === 'form') {
                $actions = isset($settings['submit_actions']) ? (array) $settings['submit_actions'] : array();
                $config = self::elementor_signup_config($settings);
                if (in_array('joryio', $actions, true) && $config['mode'] === self::MODE_SIGNUP && !$config['signup_subscribe']) {
                    $id = isset($element['id']) ? self::sanitize_field_id($element['id']) : '';
                    $name = isset($settings['form_name']) && is_scalar($settings['form_name']) ? self::cut(trim((string) $settings['form_name']), self::MAX_FORM_NAME_LENGTH) : '';
                    $out[] = array('id' => $id, 'name' => $name !== '' ? $name : $id);
                }
            }
            if (isset($element['elements']) && is_array($element['elements'])) {
                $out = array_merge($out, self::elementor_signup_off_forms($element['elements']));
            }
        }
        return $out;
    }

    /**
     * 1.6.41, run once on the update: a saved signup form moves to the
     * subscribe switch and the one rule. The 1.6.39 "Also subscribe SMS /
     * WhatsApp / Viber without a consent checkbox" option is gone.
     *  - A consent text, or the old option on: the switch is ON, the text
     *    and the channels are kept - except that with the old option OFF,
     *    SMS / WhatsApp / Viber (which that form never subscribed) are taken
     *    out of a form with no list, so nobody starts getting phone
     *    marketing on a text-only proof the merchant never turned on.
     *  - No text and the old option off: the switch is OFF (the form used to
     *    subscribe Email on every submission without any proof; it now
     *    subscribes nobody - the plugin lists it in a notice until the
     *    merchant turns it on with its text).
     * A form with a list keeps the list.
     *
     * @param array $raw a stored config (Contact Form 7)
     * @return array the same config with signup_subscribe, without text_consent_phone
     */
    public static function migrate_signup_config(array $raw) {
        $signup = isset($raw['mode']) && $raw['mode'] === self::MODE_SIGNUP;
        $list = isset($raw['list_id']) ? trim((string) $raw['list_id']) : '';
        $toggle = !empty($raw['text_consent_phone']);
        $text = self::clean_consent_text(isset($raw['fixed_consent_text']) ? $raw['fixed_consent_text'] : '');
        if ($signup) {
            $raw['signup_subscribe'] = $toggle || $text !== '';
            if (!$toggle && $list === '' && isset($raw['channels']) && is_array($raw['channels'])) {
                $raw['channels'] = array_values(array_diff($raw['channels'], self::PHONE_CHANNELS));
            }
        }
        unset($raw['text_consent_phone']);
        return $raw;
    }

    /**
     * 1.6.43: a saved Contact Form 7 config with no confirm_resubscribe (saved
     * before 1.6.38, when the option did not exist, so it behaved as off)
     * gets an explicit off, so the new default (on) only reaches new forms.
     *
     * @param array $raw a saved config
     * @return array
     */
    public static function migrate_resubscribe_config(array $raw) {
        if (!array_key_exists('confirm_resubscribe', $raw)) {
            $raw['confirm_resubscribe'] = false;
        }
        return $raw;
    }

    /**
     * 1.6.43, for every Elementor form widget with the Joryio action: an
     * action with no joryio_confirm_resubscribe stored (Elementor stores
     * nothing for a control left at its default, which was off) gets an
     * explicit off (''), so the control's new default (on) only reaches new
     * actions. A stored value ('yes' or '') is never touched.
     *
     * @param array $elements
     * @param bool $changed set to true when a widget was changed
     * @return array
     */
    public static function migrate_elementor_resubscribe(array $elements, &$changed = false) {
        foreach ($elements as $i => $element) {
            if (!is_array($element)) {
                continue;
            }
            if (isset($element['settings']) && is_array($element['settings']) && isset($element['widgetType']) && $element['widgetType'] === 'form') {
                $st = $element['settings'];
                $actions = isset($st['submit_actions']) ? (array) $st['submit_actions'] : array();
                if (in_array('joryio', $actions, true) && !array_key_exists('joryio_confirm_resubscribe', $st)) {
                    $st['joryio_confirm_resubscribe'] = '';
                    $elements[$i]['settings'] = $st;
                    $changed = true;
                }
            }
            if (isset($element['elements']) && is_array($element['elements'])) {
                $elements[$i]['elements'] = self::migrate_elementor_resubscribe($element['elements'], $changed);
            }
        }
        return $elements;
    }

    /**
     * migrate_signup_config for every Joryio form widget of an Elementor
     * element tree (joryio_mode, joryio_list, joryio_channels,
     * joryio_fixed_consent_text, joryio_text_consent_phone ->
     * joryio_signup_subscribe).
     *
     * @param array $elements
     * @param bool $changed set to true when a widget was changed
     * @return array
     */
    public static function migrate_elementor_elements(array $elements, &$changed = false) {
        foreach ($elements as $i => $element) {
            if (!is_array($element)) {
                continue;
            }
            if (isset($element['settings']) && is_array($element['settings']) && isset($element['widgetType']) && $element['widgetType'] === 'form') {
                $st = $element['settings'];
                $had = array_key_exists('joryio_text_consent_phone', $st);
                $actions = isset($st['submit_actions']) ? (array) $st['submit_actions'] : array();
                if (in_array('joryio', $actions, true) || $had) {
                    $m = self::migrate_signup_config(array(
                        'mode' => isset($st['joryio_mode']) ? $st['joryio_mode'] : self::MODE_CONSENT,
                        'list_id' => isset($st['joryio_list']) ? $st['joryio_list'] : '',
                        'channels' => isset($st['joryio_channels']) ? $st['joryio_channels'] : array(),
                        'fixed_consent_text' => isset($st['joryio_fixed_consent_text']) ? $st['joryio_fixed_consent_text'] : '',
                        'text_consent_phone' => isset($st['joryio_text_consent_phone']) && $st['joryio_text_consent_phone'] === 'yes',
                    ));
                    $before = isset($st['joryio_channels']) ? $st['joryio_channels'] : null;
                    if ($before !== null && is_array($before) && $m['channels'] !== array_values($before)) {
                        $st['joryio_channels'] = $m['channels'];
                        $changed = true;
                    }
                    if (!empty($m['signup_subscribe']) && (!isset($st['joryio_signup_subscribe']) || $st['joryio_signup_subscribe'] !== 'yes')) {
                        $st['joryio_signup_subscribe'] = 'yes';
                        $changed = true;
                    }
                    if ($had) {
                        unset($st['joryio_text_consent_phone']);
                        $changed = true;
                    }
                    $elements[$i]['settings'] = $st;
                }
            }
            if (isset($element['elements']) && is_array($element['elements'])) {
                $elements[$i]['elements'] = self::migrate_elementor_elements($element['elements'], $changed);
            }
        }
        return $elements;
    }

    /**
     * An email for a log line: never the whole address (d***@example.com).
     *
     * @param mixed $email
     * @return string
     */
    public static function mask_email($email) {
        $email = (string) $email;
        $at = strpos($email, '@');
        if ($at === false || $at === 0) {
            return '***';
        }
        return substr($email, 0, 1) . '***' . substr($email, $at);
    }

    /**
     * @param mixed $value
     * @return bool
     */
    public static function is_uuid($value) {
        return is_string($value) && (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value);
    }

    /**
     * @param string $value
     * @param int $max
     * @return string
     */
    private static function cut($value, $max) {
        return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
    }
}
