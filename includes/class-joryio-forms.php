<?php
/**
 * Website forms: Contact Form 7 and Elementor Pro (1.6.0).
 *
 * A mapped form's submission is QUEUED and sent in the background, never
 * during the visitor's request: the hook only builds the payload and
 * schedules the plugin's existing joryio_send_event WP-Cron job (retried on a
 * network error or a 5xx, three attempts five minutes apart). The
 * idempotencyKey is generated here, once per submission, so a retry is never
 * processed twice by Joryio.
 *
 * Works on WordPress sites without WooCommerce. The mapping rules live in
 * Joryio_Forms_Payload (pure, tested).
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Forms {

    /** Contact Form 7 settings: form post id => normalized config. */
    const OPTION_CF7 = 'joryio_cf7_forms';

    /** The workspace's lists, cached briefly for the dropdowns. */
    const LISTS_TRANSIENT = 'joryio_subscription_lists';
    const LISTS_TTL = 300;

    /**
     * The workspace's attribute names for the mapping picker (1.6.37), cached
     * briefly; the "Refresh from Joryio" link / button reads them again.
     */
    const ATTRIBUTES_TRANSIENT = 'joryio_form_attributes';
    const ATTRIBUTES_TTL = 600;

    /** The plugin's background sender (class-joryio-events.php). */
    const SEND_HOOK = 'joryio_send_event';
    const EVENT_TYPE = 'form_submission';

    /** Set once the Elementor action is registered, so the legacy path never adds it twice. */
    private static $elementor_registered = false;

    public function __construct() {
        if (self::cf7_active()) {
            // Fires only after Contact Form 7 accepted the submission and sent its mail.
            add_action('wpcf7_mail_sent', array($this, 'on_cf7_mail_sent'), 10, 1);
        }
        add_action('admin_post_joryio_save_forms', array($this, 'save_cf7_settings'));
        add_action('admin_post_joryio_refresh_forms_data', array($this, 'refresh_forms_data'));
        // 1.6.37: the Elementor panel's attribute picker and field suggestions.
        add_action('wp_ajax_joryio_form_attributes', array($this, 'ajax_form_attributes'));
        add_action('elementor/editor/after_enqueue_scripts', array($this, 'enqueue_elementor_editor'));
        // The Joryio action's field IDs and attribute rows are stored sanitized.
        add_filter('elementor/document/save/data', array($this, 'sanitize_elementor_save'), 10, 1);

        // Elementor Pro 3.5+ registers form actions through this hook...
        add_action('elementor_pro/forms/actions/register', array($this, 'register_elementor_action'));
        // ...older versions through the forms module.
        add_action('elementor_pro/init', array($this, 'register_elementor_action_legacy'));
    }

    /**
     * @return bool
     */
    public static function cf7_active() {
        return class_exists('WPCF7_ContactForm');
    }

    /**
     * @return bool
     */
    public static function elementor_pro_active() {
        return defined('ELEMENTOR_PRO_VERSION');
    }

    // ---- sending ------------------------------------------------------------

    /**
     * Queue one submission for the background sender. Never blocks: no remote
     * call happens in the visitor's request.
     *
     * @param array $payload Joryio_Forms_Payload::build output
     * @return bool queued
     */
    public static function enqueue(array $payload) {
        if (!joryio()->is_connected()) {
            return false;
        }
        wp_schedule_single_event(time(), self::SEND_HOOK, array(self::EVENT_TYPE, $payload));
        joryio()->log(sprintf(
            'Queued %s form %s submission (%s)',
            $payload['source'],
            $payload['formId'],
            isset($payload['email']) ? Joryio_Forms_Payload::mask_email($payload['email']) : 'phone only'
        ), 'info');
        return true;
    }

    /**
     * A fresh idempotency key: one per submission, kept by every retry.
     *
     * @return string
     */
    public static function new_idempotency_key() {
        return 'wpf-' . wp_generate_uuid4();
    }

    /**
     * The signed-in customer's proof for one submission (1.6.34, D337), or
     * null: no logged-in user, a request that did not come from this site
     * (Joryio_Forms_Payload::same_site_request), or nothing to sign with.
     * Signed here, in the submitting request, for get_current_user_id() as
     * WordPress resolved it (a Contact Form 7 REST submission without the
     * REST nonce is a logged-out request - then no proof). Bound to the
     * submission's idempotency key, so it is good for this submission and
     * its retries only. Joryio lets the form's phone replace the contact's
     * phone only when the proof names the contact the form's email matched.
     *
     * @param string $idempotency_key
     * @return string|null
     */
    public static function submitter_proof($idempotency_key) {
        if (!function_exists('is_user_logged_in') || !is_user_logged_in()) {
            return null;
        }
        $origin = isset($_SERVER['HTTP_ORIGIN']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_ORIGIN'])) : '';
        $referer = isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])) : '';
        if (!Joryio_Forms_Payload::same_site_request($origin, $referer, home_url('/'))) {
            return null;
        }
        return Joryio_Customer_Proof::issue(joryio()->get_api_key(), 'woocommerce', get_current_user_id(), $idempotency_key, time());
    }

    // ---- lists ----------------------------------------------------------------

    /**
     * The workspace's subscription lists (id, name, requiresDoubleOptIn,
     * channel), cached for five minutes. Admin screens only.
     *
     * @param bool $refresh skip the cache
     * @return array|WP_Error
     */
    public static function get_lists($refresh = false) {
        if (!joryio()->is_connected()) {
            return array();
        }
        if (!$refresh) {
            $cached = get_transient(self::LISTS_TRANSIENT);
            if (is_array($cached)) {
                return $cached;
            }
        }
        $response = wp_remote_get(joryio()->get_api_endpoint() . '/api/woocommerce/plugin/lists', array(
            'timeout' => 5,
            'headers' => array('X-Joryio-Api-Key' => joryio()->get_api_key()),
        ));
        if (is_wp_error($response)) {
            return $response;
        }
        if (wp_remote_retrieve_response_code($response) !== 200) {
            return new WP_Error('joryio_lists', __('Joryio did not return your lists.', 'joryio'));
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        $lists = array();
        foreach ((isset($body['lists']) && is_array($body['lists'])) ? $body['lists'] : array() as $l) {
            if (!is_array($l) || !Joryio_Forms_Payload::is_uuid(isset($l['id']) ? $l['id'] : null)) {
                continue;
            }
            $lists[] = array(
                'id' => strtolower($l['id']),
                'name' => sanitize_text_field(isset($l['name']) ? $l['name'] : ''),
                'requiresDoubleOptIn' => !empty($l['requiresDoubleOptIn']),
                'channel' => sanitize_key(isset($l['channel']) ? $l['channel'] : 'email'),
                // 1.6.38: every channel the list covers (an older Joryio sends only `channel`).
                'channels' => self::list_channels($l),
            );
        }
        set_transient(self::LISTS_TRANSIENT, $lists, self::LISTS_TTL);
        return $lists;
    }

    /**
     * A list's channels from Joryio's answer (`channels`, else `channel`).
     *
     * @param array $l
     * @return array
     */
    private static function list_channels(array $l) {
        $raw = isset($l['channels']) && is_array($l['channels']) ? $l['channels'] : array(isset($l['channel']) ? $l['channel'] : 'email');
        $out = array();
        foreach ($raw as $c) {
            $c = is_scalar($c) ? sanitize_key((string) $c) : '';
            if ($c !== '' && !in_array($c, $out, true)) {
                $out[] = $c;
            }
        }
        return $out ? $out : array('email');
    }

    /**
     * Channel labels for the form settings.
     *
     * @return array
     */
    public static function channel_labels() {
        return array(
            'email' => __('Email', 'joryio'),
            'sms' => __('SMS', 'joryio'),
            'whatsapp' => __('WhatsApp', 'joryio'),
            'viber' => __('Viber', 'joryio'),
            'push' => __('Web push', 'joryio'),
        );
    }

    /**
     * "This list covers: Email, SMS" for each list (id => text), from the
     * same cached lists as the dropdown, so the two never disagree.
     *
     * @return array
     */
    public static function list_covers() {
        $lists = self::get_lists();
        $labels = self::channel_labels();
        $out = array();
        if (is_wp_error($lists)) {
            return $out;
        }
        foreach ($lists as $l) {
            $names = array();
            foreach (isset($l['channels']) ? $l['channels'] : array($l['channel']) as $c) {
                $names[] = isset($labels[$c]) ? $labels[$c] : $c;
            }
            /* translators: %s: the list's channels, comma separated (Email, SMS) */
            $out[$l['id']] = sprintf(__('This list covers: %s. A ticked consent (or a signup form) subscribes the contact on these channels, as the list is set up in Joryio.', 'joryio'), implode(', ', $names));
        }
        return $out;
    }

    /**
     * Dropdown options: '' => "No list", id => "Name (double opt-in)".
     *
     * @return array
     */
    public static function list_options() {
        $options = array('' => __('No list - only save the contact', 'joryio'));
        $lists = self::get_lists();
        if (is_wp_error($lists)) {
            return $options;
        }
        foreach ($lists as $l) {
            $options[$l['id']] = $l['requiresDoubleOptIn']
                /* translators: %s: list name */
                ? sprintf(__('%s (double opt-in)', 'joryio'), $l['name'])
                : $l['name'];
        }
        return $options;
    }

    // ---- attributes (the mapping picker, 1.6.37) -------------------------------

    /**
     * The workspace's attribute names a form may write (name, type), cached
     * for ten minutes. Admin screens and the Elementor editor only; never in
     * a visitor's request. A WP_Error when Joryio cannot be reached - the
     * picker then is a plain text box.
     *
     * @param bool $refresh skip the cache
     * @return array|WP_Error
     */
    public static function get_attributes($refresh = false) {
        if (!joryio()->is_connected()) {
            return array();
        }
        if (!$refresh) {
            $cached = get_transient(self::ATTRIBUTES_TRANSIENT);
            if (is_array($cached)) {
                return $cached;
            }
        }
        $response = wp_remote_get(joryio()->get_api_endpoint() . '/api/woocommerce/plugin/attributes', array(
            'timeout' => 5,
            'headers' => array('X-Joryio-Api-Key' => joryio()->get_api_key()),
        ));
        if (is_wp_error($response)) {
            return $response;
        }
        if (wp_remote_retrieve_response_code($response) !== 200) {
            return new WP_Error('joryio_attributes', __('Joryio did not return your attributes.', 'joryio'));
        }
        $attributes = Joryio_Forms_Payload::parse_attribute_list(json_decode(wp_remote_retrieve_body($response), true));
        set_transient(self::ATTRIBUTES_TRANSIENT, $attributes, self::ATTRIBUTES_TTL);
        return $attributes;
    }

    /**
     * The picker's options: attribute name => "name (type)".
     *
     * @return array
     */
    public static function attribute_options() {
        $attributes = self::get_attributes();
        $out = array();
        if (is_wp_error($attributes)) {
            return $out;
        }
        foreach ($attributes as $a) {
            $out[$a['name']] = $a['name'] . ' (' . $a['type'] . ')';
        }
        return $out;
    }

    /**
     * admin-post: read the lists and attributes from Joryio again (manage_options + nonce).
     */
    public function refresh_forms_data() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to change these settings.', 'joryio'), '', array('response' => 403));
        }
        check_admin_referer('joryio_refresh_forms_data');
        delete_transient(self::LISTS_TRANSIENT);
        delete_transient(self::ATTRIBUTES_TRANSIENT);
        wp_safe_redirect(add_query_arg('joryio_forms_refreshed', '1', joryio()->settings_url('forms')));
        exit;
    }

    /**
     * admin-ajax (Elementor panel "Refresh from Joryio"): the attribute list,
     * read again. For anyone who can edit with Elementor; names and types only.
     */
    public function ajax_form_attributes() {
        check_ajax_referer('joryio_elementor_forms', 'nonce');
        if (!current_user_can('edit_posts')) {
            wp_send_json_error(array('message' => __('You do not have permission to do this.', 'joryio')), 403);
        }
        $attributes = self::get_attributes(true);
        if (is_wp_error($attributes)) {
            wp_send_json_error(array('message' => __('Your Joryio attributes could not be loaded. Type the attribute name instead.', 'joryio')));
        }
        wp_send_json_success(array('attributes' => $attributes));
    }

    /**
     * elementor/document/save/data: the Joryio action's settings of every
     * form widget, sanitized before Elementor stores them.
     *
     * @param mixed $data
     * @return mixed
     */
    public function sanitize_elementor_save($data) {
        if (is_array($data) && isset($data['elements']) && is_array($data['elements'])) {
            $data['elements'] = Joryio_Forms_Payload::sanitize_elementor_elements($data['elements']);
        }
        return $data;
    }

    /**
     * The Elementor editor: the script that lists the form's own fields and
     * Joryio's attributes beside the Joryio action's text boxes.
     */
    public function enqueue_elementor_editor() {
        if (!self::elementor_pro_active()) {
            return;
        }
        wp_enqueue_script(
            'joryio-elementor-forms',
            JORYIO_PLUGIN_URL . 'assets/js/elementor-forms.js',
            array('jquery'),
            JORYIO_VERSION,
            true
        );
        $attributes = self::get_attributes();
        wp_localize_script('joryio-elementor-forms', 'joryioElementorForms', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('joryio_elementor_forms'),
            'attributes' => is_wp_error($attributes) ? array() : $attributes,
            'attributesError' => is_wp_error($attributes),
            'patterns' => Joryio_Forms_Payload::SUGGEST_LABEL_PATTERNS,
            'strings' => array(
                'suggested' => __('Suggested fields filled in. Check them, then click Update to save.', 'joryio'),
                'nothingToSuggest' => __('No empty field to suggest for.', 'joryio'),
                'refreshed' => __('Attributes refreshed from Joryio.', 'joryio'),
                'refreshFailed' => __('Your Joryio attributes could not be loaded. Type the attribute name instead.', 'joryio'),
            ),
        ));
    }

    // ---- Contact Form 7 ---------------------------------------------------------

    /**
     * Every Contact Form 7 form (id => title).
     *
     * @return array
     */
    public static function cf7_forms() {
        $posts = get_posts(array(
            'post_type' => 'wpcf7_contact_form',
            'post_status' => 'publish',
            'numberposts' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts -- admin settings page only: the site's Contact Form 7 forms
            'orderby' => 'title',
            'order' => 'ASC',
        ));
        $forms = array();
        foreach ($posts as $post) {
            $forms[(int) $post->ID] = $post->post_title;
        }
        return $forms;
    }

    /**
     * One Contact Form 7 form's fields and acceptance tags.
     *
     * @param int $form_id
     * @return array array('fields' => name => type, 'acceptance' => names)
     */
    public static function cf7_form_fields($form_id) {
        if (!self::cf7_active()) {
            return array('fields' => array(), 'acceptance' => array());
        }
        $form = WPCF7_ContactForm::get_instance($form_id);
        if (!$form) {
            return array('fields' => array(), 'acceptance' => array());
        }
        return Joryio_Forms_Payload::cf7_fields($form->scan_form_tags());
    }

    /**
     * The saved config of one Contact Form 7 form.
     *
     * @param int $form_id
     * @return array
     */
    public static function cf7_config($form_id) {
        $all = get_option(self::OPTION_CF7, array());
        return Joryio_Forms_Payload::normalize_config(is_array($all) && isset($all[$form_id]) ? $all[$form_id] : array());
    }

    /**
     * wpcf7_mail_sent: queue the submission of a mapped, enabled form.
     *
     * @param WPCF7_ContactForm $contact_form
     */
    public function on_cf7_mail_sent($contact_form) {
        try {
            if (!is_object($contact_form) || !method_exists($contact_form, 'id') || !class_exists('WPCF7_Submission')) {
                return;
            }
            $form_id = (int) $contact_form->id();
            $config = self::cf7_config($form_id);
            if (!$config['enabled']) {
                return;
            }
            $submission = WPCF7_Submission::get_instance();
            if (!$submission) {
                return;
            }
            // The consent field's visible text (its acceptance tag's content), read from the form itself.
            $consent_text = '';
            if ($config['consent_field'] !== '' && method_exists($contact_form, 'scan_form_tags')) {
                $tag = Joryio_Forms_Payload::cf7_find_tag((array) $contact_form->scan_form_tags(), $config['consent_field']);
                $consent_text = $tag !== null ? Joryio_Forms_Payload::cf7_consent_text($tag) : '';
            }
            $idempotency_key = self::new_idempotency_key();
            $payload = Joryio_Forms_Payload::build(array(
                'source' => 'cf7',
                'form_id' => (string) $form_id,
                'form_name' => $contact_form->title(),
                'page_url' => esc_url_raw((string) $submission->get_meta('url')),
                'values' => (array) $submission->get_posted_data(),
                'config' => $config,
                'idempotency_key' => $idempotency_key,
                'submitted_at' => gmdate('c'),
                'consent_text' => $consent_text,
                'shopper_ip' => Joryio_Consent_Limiter::shopper_ip(),
                // 1.6.34: a signed-in customer may update their phone (D337).
                'customer_proof' => self::submitter_proof($idempotency_key),
            ));
            if ($payload === null) {
                joryio()->log("Contact Form 7 form $form_id: no mapped email or phone in the submission, nothing sent", 'warning');
                return;
            }
            self::enqueue($payload);
        } catch (\Throwable $e) {
            // The visitor's submission already succeeded; never break it.
            joryio()->log('Contact Form 7 hand-off failed: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * admin-post: save the Contact Form 7 mappings (manage_options + nonce).
     */
    public function save_cf7_settings() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to change these settings.', 'joryio'), '', array('response' => 403));
        }
        check_admin_referer('joryio_save_forms', 'joryio_forms_nonce');

        $posted = isset($_POST['joryio_forms']) && is_array($_POST['joryio_forms']) ? wp_unslash($_POST['joryio_forms']) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every field is sanitized one by one below
        $known = self::cf7_forms();
        $saved = array();
        $refused = array();
        foreach ($posted as $form_id => $raw) {
            $form_id = absint($form_id);
            if (!$form_id || !isset($known[$form_id]) || !is_array($raw)) {
                continue;
            }
            $fields = self::cf7_form_fields($form_id);
            $clean = array(
                'enabled' => !empty($raw['enabled']),
                'list_id' => sanitize_text_field(isset($raw['list_id']) ? $raw['list_id'] : ''),
                'mode' => sanitize_key(isset($raw['mode']) ? $raw['mode'] : ''),
                'consent_field' => sanitize_text_field(isset($raw['consent_field']) ? $raw['consent_field'] : ''),
                'channels' => isset($raw['channels']) && is_array($raw['channels']) ? array_map('sanitize_key', $raw['channels']) : array(),
                'confirm_resubscribe' => !empty($raw['confirm_resubscribe']),
                'fixed_consent_text' => sanitize_textarea_field(isset($raw['fixed_consent_text']) ? $raw['fixed_consent_text'] : ''),
                'text_consent_phone' => !empty($raw['text_consent_phone']),
                'mapping' => array(),
            );
            if (isset($raw['map']) && is_array($raw['map'])) {
                foreach ($raw['map'] as $field => $map) {
                    if (!is_array($map)) {
                        continue;
                    }
                    $clean['mapping'][sanitize_text_field($field)] = array(
                        'target' => sanitize_key(isset($map['target']) ? $map['target'] : 'ignore'),
                        'key' => sanitize_text_field(isset($map['key']) ? $map['key'] : ''),
                    );
                }
            }
            // The keys were just typed: the 1.6.36 key rule applies (case kept,
            // a standard field routed to its target, a Joryio-managed key refused).
            $saved[$form_id] = Joryio_Forms_Payload::normalize_config($clean, array_keys($fields['fields']), $fields['acceptance'], true, $refused);
        }
        update_option(self::OPTION_CF7, $saved, false);
        delete_transient(self::LISTS_TRANSIENT);

        $args = array('joryio_forms_saved' => '1');
        if ($refused) {
            // Shown once on the redirect; every key already matched ATTRIBUTE_KEY_PATTERN or starts with $.
            $args['joryio_forms_refused'] = rawurlencode(implode(',', array_slice(array_unique($refused), 0, 10)));
        }
        wp_safe_redirect(add_query_arg($args, joryio()->settings_url('forms')));
        exit;
    }

    /**
     * The "Forms" card on the settings page.
     */
    public function render_settings_section() {
        $cf7 = self::cf7_active();
        $elementor = self::elementor_pro_active();
        ?>
        <div class="joryio-card" id="joryio-forms">
            <h2><?php esc_html_e('Forms', 'joryio'); ?></h2>
            <p class="description">
                <?php esc_html_e('Send your Contact Form 7 and Elementor forms to Joryio: each submission creates or updates the contact and records a "Form Submitted" event. You choose per form whether it also subscribes the contact to a list. Works with or without WooCommerce.', 'joryio'); ?>
            </p>
            <?php if (!$cf7 && !$elementor): ?>
                <p><?php esc_html_e('Install Contact Form 7 or Elementor Pro to connect your forms.', 'joryio'); ?></p>
            <?php endif; ?>

            <?php if ($elementor): ?>
                <h3><?php esc_html_e('Elementor', 'joryio'); ?></h3>
                <p><?php esc_html_e('Edit a form in Elementor, add "Joryio" under Actions After Submit, and set the list, the subscription mode and the field IDs in the Joryio section.', 'joryio'); ?></p>
            <?php endif; ?>

            <?php if ($cf7):
                $this->render_cf7_settings();
            endif; ?>
        </div>
        <?php
    }

    /**
     * The Contact Form 7 table: one block per form.
     */
    private function render_cf7_settings() {
        $forms = self::cf7_forms();
        $can_edit = current_user_can('manage_options');
        $lists = self::get_lists();
        $list_options = self::list_options();
        $list_covers = self::list_covers();
        $channel_labels = self::channel_labels();
        $targets = array(
            'ignore' => __('Do not send', 'joryio'),
            'email' => __('Email', 'joryio'),
            'phone' => __('Phone', 'joryio'),
            'first_name' => __('First name', 'joryio'),
            'last_name' => __('Last name', 'joryio'),
            'attribute' => __('Custom attribute', 'joryio'),
        );
        ?>
        <h3><?php esc_html_e('Contact Form 7', 'joryio'); ?></h3>
        <?php if (isset($_GET['joryio_forms_saved'])): // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the "saved" notice after our own redirect ?>
            <div class="notice notice-success inline"><p><?php esc_html_e('Form settings saved.', 'joryio'); ?></p></div>
        <?php endif; ?>
        <?php if (!empty($_GET['joryio_forms_refused'])): // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only names the keys our own save refused, escaped below ?>
            <div class="notice notice-warning inline"><p>
                <?php
                /* translators: %s: the attribute keys that were not saved, comma separated */
                echo esc_html(sprintf(__('Not saved: %s. Joryio manages these attributes itself (predictions, activity and device fields, keys starting with $), so a form cannot write them. Choose another attribute name for those fields.', 'joryio'), sanitize_text_field(wp_unslash($_GET['joryio_forms_refused'])))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                ?>
            </p></div>
        <?php endif; ?>
        <?php if (is_wp_error($lists)): ?>
            <p class="description joryio-warning"><?php esc_html_e('Your Joryio lists could not be loaded. Forms still create contacts; reload the page to try again.', 'joryio'); ?></p>
        <?php endif; ?>
        <?php if (isset($_GET['joryio_forms_refreshed'])): // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the notice after our own redirect ?>
            <div class="notice notice-success inline"><p><?php esc_html_e('Lists and attributes read again from Joryio.', 'joryio'); ?></p></div>
        <?php endif; ?>
        <?php
        // 1.6.37: the attribute picker - Joryio's attribute names in a list
        // the attribute box offers; any other name can still be typed.
        $attributes = self::get_attributes();
        ?>
        <datalist id="joryio-attributes">
            <?php foreach (self::attribute_options() as $name => $label): ?>
                <option value="<?php echo esc_attr($name); ?>" label="<?php echo esc_attr($label); ?>"></option>
            <?php endforeach; ?>
        </datalist>
        <p class="description">
            <?php if (is_wp_error($attributes)): ?>
                <span class="joryio-warning"><?php esc_html_e('Your Joryio attributes could not be loaded. Type the attribute name instead.', 'joryio'); ?></span>
            <?php else: ?>
                <?php esc_html_e('The attribute box lists your Joryio attributes; you can also type a new name.', 'joryio'); ?>
            <?php endif; ?>
            <?php if ($can_edit): ?>
                <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=joryio_refresh_forms_data'), 'joryio_refresh_forms_data')); ?>"><?php esc_html_e('Refresh lists and attributes from Joryio', 'joryio'); ?></a>
            <?php endif; ?>
        </p>
        <?php if (!$forms): ?>
            <p><?php esc_html_e('No Contact Form 7 forms yet.', 'joryio'); ?></p>
            <?php return; ?>
        <?php endif; ?>
        <?php if (!$can_edit): ?>
            <p class="description"><?php esc_html_e('Only an administrator can change the form settings.', 'joryio'); ?></p>
        <?php endif; ?>
        <p class="description"><?php esc_html_e('Lists marked "double opt-in" send a confirmation email first: the contact is subscribed when they confirm.', 'joryio'); ?></p>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="joryio_save_forms">
            <?php wp_nonce_field('joryio_save_forms', 'joryio_forms_nonce'); ?>
            <?php foreach ($forms as $form_id => $title):
                $config = self::cf7_config($form_id);
                $fields = self::cf7_form_fields($form_id);
                $base = 'joryio_forms[' . $form_id . ']';
                ?>
                <fieldset class="joryio-form-block" <?php disabled(!$can_edit); ?>>
                    <h4><?php echo esc_html($title); ?> <span class="joryio-muted">#<?php echo esc_html($form_id); ?></span></h4>
                    <p>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr($base); ?>[enabled]" value="1" <?php checked($config['enabled']); ?>>
                            <?php esc_html_e('Send this form to Joryio', 'joryio'); ?>
                        </label>
                    </p>
                    <table class="form-table">
                        <tr>
                            <th scope="row"><?php esc_html_e('List', 'joryio'); ?></th>
                            <td>
                                <select name="<?php echo esc_attr($base); ?>[list_id]" class="joryio-list-select">
                                    <?php foreach ($list_options as $id => $label): ?>
                                        <option value="<?php echo esc_attr($id); ?>" <?php selected($config['list_id'], $id); ?>><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Consent subscribes to channels', 'joryio'); ?></th>
                            <td>
                                <?php // 1.6.38: with a list, the list's own channels (read-only); with no list, the merchant's choice. ?>
                                <?php foreach ($list_covers as $id => $text): ?>
                                    <p class="description joryio-list-covers" data-list="<?php echo esc_attr($id); ?>"<?php echo $config['list_id'] === $id ? '' : ' hidden'; ?>><?php echo esc_html($text); ?></p>
                                <?php endforeach; ?>
                                <div class="joryio-channel-choice"<?php echo $config['list_id'] === '' ? '' : ' hidden'; ?>>
                                    <?php foreach (Joryio_Forms_Payload::CHANNELS as $channel): ?>
                                        <label style="margin-right:12px">
                                            <input type="checkbox" name="<?php echo esc_attr($base); ?>[channels][]" value="<?php echo esc_attr($channel); ?>" <?php checked(in_array($channel, $config['channels'], true)); ?>>
                                            <?php echo esc_html($channel_labels[$channel]); ?>
                                        </label>
                                    <?php endforeach; ?>
                                    <p class="description"><?php esc_html_e('For a form with no list. A ticked consent field (or, for a signup form, the submission) subscribes the contact on these channels. SMS, WhatsApp and Viber need a phone field and a consent field with its wording, so a signup form subscribes Email only. Someone who unsubscribed: see the option below. Web push is not offered: browsers ask for it themselves.', 'joryio'); ?></p>
                                </div>
                                <p>
                                    <label>
                                        <input type="checkbox" name="<?php echo esc_attr($base); ?>[confirm_resubscribe]" value="1" <?php checked(!empty($config['confirm_resubscribe'])); ?>>
                                        <?php esc_html_e('Send a confirmation email before re-subscribing someone who unsubscribed', 'joryio'); ?>
                                    </label>
                                </p>
                                <p class="description"><?php esc_html_e('Off (the default): someone who unsubscribed themselves and now ticks the consent field is subscribed again at once (an opt-out made by another contact with the same email or phone always needs the confirmation), with the wording, page, time and IP address recorded - a proof of the submission, not of who typed the address. On: Email waits for a click on a confirmation email (at most one a day); SMS, WhatsApp and Viber are not re-subscribed. A STOP text, a spam complaint, a hard bounce or a block set by Joryio staff is never lifted, and a signup form never re-subscribes anyone.', 'joryio'); ?></p>
                                
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('List subscription', 'joryio'); ?></th>
                            <td>
                                <label>
                                    <input type="radio" name="<?php echo esc_attr($base); ?>[mode]" value="signup" <?php checked($config['mode'], 'signup'); ?>>
                                    <?php esc_html_e('This is a signup form - always subscribe', 'joryio'); ?>
                                </label><br>
                                <label>
                                    <input type="radio" name="<?php echo esc_attr($base); ?>[mode]" value="consent" <?php checked($config['mode'], 'consent'); ?>>
                                    <?php esc_html_e('Only when a consent field is ticked', 'joryio'); ?>
                                </label>
                                <select name="<?php echo esc_attr($base); ?>[consent_field]">
                                    <option value=""><?php esc_html_e('Choose the consent field', 'joryio'); ?></option>
                                    <?php foreach ($fields['acceptance'] as $name): ?>
                                        <option value="<?php echo esc_attr($name); ?>" <?php selected($config['consent_field'], $name); ?>><?php echo esc_html($name); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <?php if (!$fields['acceptance']): ?>
                                    <p class="description"><?php esc_html_e('This form has no acceptance field. Add one in Contact Form 7, or the contact is never subscribed in this mode.', 'joryio'); ?></p>
                                <?php endif; ?>
                                <p>
                                    <label for="<?php echo esc_attr('joryio-fixed-' . $form_id); ?>"><strong><?php esc_html_e('Consent text shown on this form', 'joryio'); ?></strong></label><br>
                                    <textarea id="<?php echo esc_attr('joryio-fixed-' . $form_id); ?>" class="large-text" rows="2" maxlength="500" name="<?php echo esc_attr($base); ?>[fixed_consent_text]"><?php echo esc_textarea($config['fixed_consent_text']); ?></textarea>
                                </p>
                                <p class="description"><?php esc_html_e('For a signup form (no consent box): the exact consent line visitors see on the form, for example "By submitting you agree to receive news by email and SMS". Recorded with each subscription as the consent wording, marked as form text (not a ticked box). At most 500 characters.', 'joryio'); ?></p>
                                <p>
                                    <label>
                                        <input type="checkbox" name="<?php echo esc_attr($base); ?>[text_consent_phone]" value="1" <?php checked(!empty($config['text_consent_phone'])); ?>>
                                        <?php esc_html_e('Also subscribe SMS / WhatsApp / Viber without a consent checkbox, using the text above as proof', 'joryio'); ?>
                                    </label>
                                </p>
                                <p class="description"><?php esc_html_e('A ticked consent box is the strong, explicit proof that SMS and WhatsApp marketing require. Text-only consent is weaker: Joryio records the text, the page, the time and the IP address, but cannot prove the visitor saw or read it. Check the wording with your lawyer (in Israel, section 30A of the Communications Law for SMS; Meta\'s WhatsApp opt-in policy). Never used to re-subscribe someone who unsubscribed.', 'joryio'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Fields', 'joryio'); ?></th>
                            <td>
                                <table class="widefat striped joryio-map">
                                    <thead><tr>
                                        <th><?php esc_html_e('Form field', 'joryio'); ?></th>
                                        <th><?php esc_html_e('Send as', 'joryio'); ?></th>
                                        <th><?php esc_html_e('Attribute key', 'joryio'); ?></th>
                                    </tr></thead>
                                    <tbody>
                                    <?php foreach ($fields['fields'] as $name => $type):
                                        if ($type === 'acceptance') {
                                            continue;
                                        }
                                        $map = isset($config['mapping'][$name]) ? $config['mapping'][$name] : array('target' => 'ignore');
                                        $hint = isset($fields['hints'][$name]) ? $fields['hints'][$name] : '';
                                        // A suggestion only for a field not mapped yet; the merchant applies it and saves.
                                        $suggest = $map['target'] === 'ignore' ? Joryio_Forms_Payload::suggest_target($type, $hint !== '' ? $hint . ' ' . $name : $name) : '';
                                        ?>
                                        <tr>
                                            <td>
                                                <code><?php echo esc_html($name); ?></code>
                                                <span class="joryio-muted"><?php echo esc_html($type); ?><?php echo $hint !== '' ? esc_html(' - ' . $hint) : ''; ?></span>
                                            </td>
                                            <td>
                                                <select name="<?php echo esc_attr($base . '[map][' . $name . '][target]'); ?>" class="joryio-map-target"<?php echo $suggest !== '' ? ' data-suggest="' . esc_attr($suggest) . '"' : ''; ?>>
                                                    <?php foreach ($targets as $value => $label): ?>
                                                        <option value="<?php echo esc_attr($value); ?>" <?php selected($map['target'], $value); ?>><?php echo esc_html($label); ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </td>
                                            <td>
                                                <input type="text" class="regular-text" list="joryio-attributes" autocomplete="off" name="<?php echo esc_attr($base . '[map][' . $name . '][key]'); ?>"
                                                       value="<?php echo esc_attr(isset($map['key']) ? $map['key'] : ''); ?>"
                                                       placeholder="<?php echo esc_attr(Joryio_Forms_Payload::sanitize_attribute_key($name)); ?>">
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                                <?php if ($can_edit): ?>
                                    <p><button type="button" class="button joryio-suggest-mapping"><?php esc_html_e('Suggest from the field types and names', 'joryio'); ?></button>
                                    <span class="description joryio-suggest-result" aria-live="polite"></span></p>
                                <?php endif; ?>
                                <p class="description"><?php esc_html_e('Map at least an email or a phone field. Fields set to "Do not send" never leave your site. Type the attribute name exactly as Joryio shows it under Data > Attributes - it is case-sensitive (vipTier and viptier are two attributes). Other text becomes a lower case key (Company name becomes company_name). Email, phone, firstName and lastName map the field to the contact\'s own field.', 'joryio'); ?></p>
                            </td>
                        </tr>
                    </table>
                </fieldset>
            <?php endforeach; ?>
            <?php if ($can_edit) {
                submit_button(__('Save form settings', 'joryio'));
            } ?>
        </form>
        <?php
    }

    // ---- Elementor Pro ------------------------------------------------------------

    /**
     * Elementor Pro 3.5+: elementor_pro/forms/actions/register.
     *
     * @param object $registrar \ElementorPro\Modules\Forms\Registrars\Form_Actions_Registrar
     */
    public function register_elementor_action($registrar) {
        if (self::$elementor_registered || !is_object($registrar) || !method_exists($registrar, 'register')) {
            return;
        }
        $action = self::make_elementor_action();
        if ($action) {
            $registrar->register($action);
            self::$elementor_registered = true;
        }
    }

    /**
     * Elementor Pro before 3.5: add the action to the forms module directly.
     */
    public function register_elementor_action_legacy() {
        if (self::$elementor_registered || !defined('ELEMENTOR_PRO_VERSION') || version_compare(ELEMENTOR_PRO_VERSION, '3.5.0', '>=')) {
            return;
        }
        if (!class_exists('\ElementorPro\Plugin')) {
            return;
        }
        $module = \ElementorPro\Plugin::instance()->modules_manager->get_modules('forms');
        $action = self::make_elementor_action();
        if ($module && $action && method_exists($module, 'add_form_action')) {
            $module->add_form_action($action->get_name(), $action);
            self::$elementor_registered = true;
        }
    }

    /**
     * The action instance, or null when Elementor Pro's base class is missing.
     *
     * @return object|null
     */
    private static function make_elementor_action() {
        if (!class_exists('\ElementorPro\Modules\Forms\Classes\Action_Base')) {
            return null;
        }
        require_once JORYIO_PLUGIN_DIR . 'includes/class-joryio-elementor-action.php';
        return new Joryio_Elementor_Action();
    }
}
