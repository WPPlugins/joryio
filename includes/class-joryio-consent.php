<?php
/**
 * Joryio Marketing Consent Class
 *
 * The opt-in checkbox on the classic checkout, the block checkout and the
 * My Account registration form. Records what the shopper saw and chose on the
 * order (or the customer), and hands it to Joryio_Events, which sends it with
 * the order / customer event.
 *
 * Semantics (enforced again by the Joryio backend):
 *  - only a tick opts someone in;
 *  - an unticked box means "no new consent", never "unsubscribe";
 *  - a tick never re-subscribes someone who unsubscribed in Joryio (unless
 *    the store's re-subscribe setting in Joryio allows it).
 *
 * 1.6.13 - record consent immediately (setting "When a shopper ticks the
 * checkout opt-in", default immediately): a box the SHOPPER changes on the
 * classic or block checkout (a trusted change event - never a script, never
 * the box rendering) is sent to Joryio at once, and an untick in the same
 * checkout withdraws that tick; the cart/abandon carries the boxes as the
 * shopper left them. The rule is Joryio_Checkout_Consent_State (pure).
 *
 * 1.6.15 - safer immediately (security review 2026-10-27; "Only when the
 * order is placed" is the default since 1.6.14). Immediately, Joryio counts a tick
 * with no order at once only for a known buyer or subscriber; a new guest
 * counts after their order or their confirmation. A tick is sent only while
 * the visitor is under the opt-in cap (per IP and per checkout session per
 * hour, Joryio_Consent_Limiter), with the shopper's IP; over it nothing is
 * sent and the abandon carries no consent.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once JORYIO_PLUGIN_DIR . 'includes/class-joryio-consent-evidence.php';
require_once JORYIO_PLUGIN_DIR . 'includes/class-joryio-checkout-consent-state.php';
require_once JORYIO_PLUGIN_DIR . 'includes/class-joryio-consent-limiter.php';

class Joryio_Consent {

    /** Store API (block checkout) field ids. */
    const BLOCK_EMAIL_FIELD = 'joryio/marketing-consent';
    const BLOCK_SMS_FIELD = 'joryio/sms-consent';

    /** Classic form field names. */
    const POST_EMAIL_FIELD = 'joryio_marketing_consent';
    const POST_SMS_FIELD = 'joryio_sms_consent';

    /** wc-ajax action of the checkout change (1.6.13). */
    const AJAX_ACTION = 'joryio_checkout_consent';

    /** Transient prefix of a session's checkout state (1.6.13). */
    const STATE_PREFIX = 'joryio_cc_';

    /**
     * Evidence recorded for a customer created in THIS request, keyed by user
     * id. Read once by Joryio_Events when it builds the customer event.
     *
     * @var array
     */
    private $fresh_customer_evidence = array();

    /**
     * Constructor
     */
    public function __construct() {
        // Classic checkout. After the order notes, NOT above the Place order
        // button: that area is the order-review fragment WooCommerce re-renders
        // on every address change, which would silently clear a ticked box.
        add_action('woocommerce_after_order_notes', array($this, 'render_checkout_fields'));
        add_action('woocommerce_checkout_create_order', array($this, 'save_classic_checkout'), 10, 2);

        // Block checkout (Additional Checkout Fields API, WooCommerce 8.9+)
        add_action('woocommerce_init', array($this, 'register_block_fields'));
        // Priority 5: the evidence must be on the order before Joryio_Events
        // (priority 10) builds the order event from it.
        add_action('woocommerce_store_api_checkout_order_processed', array($this, 'save_block_checkout'), 5);

        // My Account registration form
        add_action('woocommerce_register_form', array($this, 'render_registration_fields'));
        // Priority 5: before Joryio_Events::on_customer_created (10).
        add_action('woocommerce_created_customer', array($this, 'save_registration'), 5, 1);

        // Show what was recorded on the order screen
        add_action('woocommerce_admin_order_data_after_billing_address', array($this, 'render_admin_order_evidence'));

        // 1.6.13: record consent immediately - the shopper's change, sent at
        // once (classic and block checkout); the state ends with the order.
        add_action('wp_footer', array($this, 'render_checkout_change_script'), 100);
        add_action('wc_ajax_' . self::AJAX_ACTION, array($this, 'ajax_checkout_change'));
        add_action('woocommerce_checkout_order_processed', array($this, 'end_checkout_state'), 20, 0);
        add_action('woocommerce_store_api_checkout_order_processed', array($this, 'end_checkout_state'), 20, 0);
    }

    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    /**
     * The default label. Owners can change it in the settings.
     *
     * @return string
     */
    public static function default_label() {
        return __("Yes, I'd like to receive news and offers by email", 'joryio');
    }

    /**
     * @return string
     */
    public static function default_sms_label() {
        return __("Yes, I'd like to receive news and offers by text message", 'joryio');
    }

    /**
     * Is the checkbox switched on for a location?
     *
     * @param string $location checkout | block_checkout | registration
     * @return bool
     */
    public function is_enabled($location) {
        return (bool) get_option('joryio_consent_' . $location, false);
    }

    /**
     * @return string
     */
    public function get_label() {
        $label = trim((string) get_option('joryio_consent_label', ''));
        return $label !== '' ? $label : self::default_label();
    }

    /**
     * @return bool
     */
    public function sms_enabled() {
        return (bool) get_option('joryio_consent_sms', false);
    }

    /**
     * @return string
     */
    public function get_sms_label() {
        $label = trim((string) get_option('joryio_consent_sms_label', ''));
        return $label !== '' ? $label : self::default_sms_label();
    }

    /**
     * Pre-tick the classic boxes? Off by default: under the GDPR a pre-ticked
     * box is not valid consent.
     *
     * @return bool
     */
    public function default_checked() {
        return (bool) get_option('joryio_consent_default_checked', false);
    }

    /**
     * "When a shopper ticks the checkout opt-in" (1.6.13): immediately or
     * only when the order is placed. 1.6.14: the default is "only when the
     * order is placed".
     *
     * @return bool
     */
    public function records_immediately() {
        return Joryio_Checkout_Consent_State::mode(get_option('joryio_consent_record_mode', Joryio_Checkout_Consent_State::MODE_ORDER))
            === Joryio_Checkout_Consent_State::MODE_IMMEDIATE;
    }

    /**
     * Can this WooCommerce show the block checkout checkbox?
     *
     * @return bool
     */
    public static function block_checkout_supported() {
        return function_exists('woocommerce_register_additional_checkout_field');
    }

    // ------------------------------------------------------------------
    // Classic checkout
    // ------------------------------------------------------------------

    /**
     * Render the boxes on the classic checkout (below the order notes).
     */
    public function render_checkout_fields() {
        if (!$this->is_enabled('checkout')) {
            return;
        }
        $this->render_box(self::POST_EMAIL_FIELD, $this->get_label());
        if ($this->sms_enabled()) {
            $this->render_box(self::POST_SMS_FIELD, $this->get_sms_label());
        }
    }

    /**
     * Record the classic checkout choice on the order (before it is saved).
     *
     * WooCommerce verified the checkout nonce (woocommerce-process_checkout)
     * before this runs. It is not verified again here on purpose: a shopper
     * who creates an account at checkout is signed in by WooCommerce before
     * the order is created, and a nonce made for the guest would then fail.
     * No capability applies: the shopper is a visitor or a customer.
     *
     * @param WC_Order $order
     * @param array    $data  Posted checkout data
     */
    public function save_classic_checkout($order, $data) {
        if (!$this->is_enabled('checkout')) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by WC_Checkout
        $email = $this->posted_shopper_tick(self::POST_EMAIL_FIELD);
        $sms = null;
        if ($this->sms_enabled()) {
            $sms = $this->posted_shopper_tick(self::POST_SMS_FIELD);
        }
        $this->store_on_order($order, 'checkout', $email, $sms, false);
    }

    // ------------------------------------------------------------------
    // Block checkout
    // ------------------------------------------------------------------

    /**
     * Register the boxes with the Additional Checkout Fields API. On a
     * WooCommerce without it (older than 8.9) the block checkout simply shows
     * no box; the settings page says so.
     */
    public function register_block_fields() {
        if (!$this->is_enabled('block_checkout') || !self::block_checkout_supported()) {
            return;
        }
        try {
            woocommerce_register_additional_checkout_field(array(
                'id' => self::BLOCK_EMAIL_FIELD,
                'label' => $this->get_label(),
                'optionalLabel' => $this->get_label(),
                'location' => 'order',
                'type' => 'checkbox',
                'required' => false,
            ));
            if ($this->sms_enabled()) {
                woocommerce_register_additional_checkout_field(array(
                    'id' => self::BLOCK_SMS_FIELD,
                    'label' => $this->get_sms_label(),
                    'optionalLabel' => $this->get_sms_label(),
                    'location' => 'order',
                    'type' => 'checkbox',
                    'required' => false,
                ));
            }
        } catch (\Throwable $e) {
            // A field API change must never take the checkout down.
            joryio()->log('Could not register the block checkout consent field: ' . $e->getMessage(), 'warning');
        }
    }

    /**
     * Copy the block checkout choice into our evidence meta.
     *
     * @param WC_Order $order
     */
    public function save_block_checkout($order) {
        if (!$this->is_enabled('block_checkout') || !self::block_checkout_supported() || !$order) {
            return;
        }
        $email = Joryio_Consent_Evidence::is_ticked($this->read_block_field($order, self::BLOCK_EMAIL_FIELD));
        $sms = $this->sms_enabled()
            ? Joryio_Consent_Evidence::is_ticked($this->read_block_field($order, self::BLOCK_SMS_FIELD))
            : null;
        $this->store_on_order($order, 'block_checkout', $email, $sms, true);
    }

    /**
     * Read an additional checkout field from an order.
     *
     * @param WC_Order $order
     * @param string   $field_id
     * @return mixed
     */
    private function read_block_field($order, $field_id) {
        try {
            if (class_exists('\Automattic\WooCommerce\Blocks\Package')
                && class_exists('\Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields')) {
                $fields = \Automattic\WooCommerce\Blocks\Package::container()->get(
                    \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class
                );
                if ($fields && method_exists($fields, 'get_field_from_object')) {
                    return $fields->get_field_from_object($field_id, $order, 'other');
                }
            }
        } catch (\Throwable $e) {
            joryio()->log('Could not read the block checkout consent field: ' . $e->getMessage(), 'warning');
        }
        // Fallback: the documented meta key for contact/order-location fields.
        return $order->get_meta('_wc_other/' . $field_id);
    }

    // ------------------------------------------------------------------
    // Record consent immediately (1.6.13)
    // ------------------------------------------------------------------

    /**
     * The checkout's change listener. Only a TRUSTED change event (the
     * shopper's own click or key press; never a script, never the box
     * rendering or a pre-ticked default) is sent. Classic boxes are matched
     * by name, block checkout boxes by their field id.
     */
    public function render_checkout_change_script() {
        if (!function_exists('is_checkout') || !is_checkout() || (function_exists('is_order_received_page') && is_order_received_page())) {
            return;
        }
        if (!joryio()->is_connected() || !$this->records_immediately()) {
            return;
        }
        if (!$this->is_enabled('checkout') && !$this->is_enabled('block_checkout')) {
            return;
        }
        $config = array(
            'url' => class_exists('WC_AJAX') ? WC_AJAX::get_endpoint(self::AJAX_ACTION) : '',
            'nonce' => wp_create_nonce(self::AJAX_ACTION),
        );
        ob_start();
        ?>
        (function () {
            var cfg = <?php echo wp_json_encode($config); ?>;
            if (!cfg.url || !window.fetch) { return; }
            function boxOf(el) {
                var key = (el.id || '') + ' ' + (el.name || '');
                if (key.indexOf('joryio') === -1) { return ''; }
                if (/sms[-_]consent/.test(key)) { return 'sms'; }
                if (/marketing[-_]consent/.test(key)) { return 'email'; }
                return '';
            }
            document.addEventListener('change', function (e) {
                var el = e.target;
                if (!el || el.type !== 'checkbox' || e.isTrusted !== true) { return; }
                var channel = boxOf(el);
                if (!channel) { return; }
                var block = el.closest && el.closest('.wc-block-checkout, .wp-block-woocommerce-checkout');
                var body = 'channel=' + channel + '&value=' + (el.checked ? '1' : '0') +
                    '&location=' + (block ? 'block_checkout' : 'checkout') + '&nonce=' + encodeURIComponent(cfg.nonce);
                fetch(cfg.url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: body
                }).catch(function () {});
            }, true);
        })();
        <?php
        wp_print_inline_script_tag((string) ob_get_clean(), array('id' => 'joryio-checkout-consent-js'));
    }

    /**
     * POST ?wc-ajax=joryio_checkout_consent - one change the shopper made.
     * A POST with the nonce only. Only the box, its new value and where it is
     * come from the browser; the session (and so the cart it changes), the
     * email, the label and the store are the server's own - no session id,
     * cart or email in the request is ever read. A change that changes
     * nothing writes and sends nothing.
     */
    public function ajax_checkout_change() {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : '';
        if ($method !== 'POST' || !check_ajax_referer(self::AJAX_ACTION, 'nonce', false)) {
            wp_send_json_error(null, 403);
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above
        $channel = isset($_POST['channel']) ? sanitize_key(wp_unslash($_POST['channel'])) : '';
        $location = isset($_POST['location']) ? sanitize_key(wp_unslash($_POST['location'])) : '';
        $value = Joryio_Consent_Evidence::is_ticked(isset($_POST['value']) ? sanitize_text_field(wp_unslash($_POST['value'])) : '');
        // phpcs:enable
        if (!joryio()->is_connected() || !$this->records_immediately()) {
            wp_send_json_success(array('queued' => false));
        }
        if (!in_array($location, Joryio_Checkout_Consent_State::LOCATIONS, true) || !$this->is_enabled($location)
            || ($channel === 'sms' && !$this->sms_enabled())
            || !function_exists('WC') || !WC()->cart || WC()->cart->is_empty()) {
            wp_send_json_error(null, 400);
        }

        $session_id = joryio()->cart->get_session_id();
        $key = self::state_key($session_id);
        $email = $this->known_email($session_id);
        $before = get_transient($key) ?: null;
        $decision = Joryio_Checkout_Consent_State::decide(
            $before,
            $channel,
            $value,
            $location,
            true,
            $email !== '',
            gmdate('c'),
            substr(md5(wp_generate_uuid4()), 0, 12)
        );
        if ($decision['state'] === null) {
            wp_send_json_success(array('queued' => false));
        }
        $customer = WC()->customer;
        $state = $decision['state'];
        $state['phone'] = $customer ? (string) $customer->get_billing_phone() : '';
        $state['country'] = $customer ? (string) $customer->get_billing_country() : '';

        // 1.6.15: the opt-in cap. A tick over it is not sent (and not marked
        // sent, so an untick has nothing to withdraw), and the session's
        // cart/abandon carries no consent. The box state still goes with the
        // order. An untick is never capped.
        $shopper_ip = Joryio_Consent_Limiter::shopper_ip();
        $limited = false;
        if ($decision['queue'] === Joryio_Checkout_Consent_State::TICK && !(new Joryio_Consent_Limiter())->allow($shopper_ip, $session_id, $email)) {
            $limited = true;
            $state[$channel]['sent'] = is_array($before) && isset($before[$channel]['sent']) ? $before[$channel]['sent'] : null;
            $state['limited'] = true;
            joryio()->log('Checkout opt-in tick not sent to Joryio: over the limit of ticks per shopper per hour (session ' . substr(md5((string) $session_id), 0, 8) . ')', 'info');
        }
        set_transient($key, $state, 2 * DAY_IN_SECONDS);

        if ($decision['queue'] && !$limited) {
            joryio()->events->send_checkout_consent_event(Joryio_Checkout_Consent_State::change_payload(array(
                'channel' => $channel,
                'action' => $decision['queue'],
                'state' => $state,
                'session_id' => $session_id,
                'email' => $email,
                'customer_id' => get_current_user_id(),
                'label' => $this->get_label(),
                'sms_label' => $this->get_sms_label(),
                'phone' => $state['phone'],
                'country' => $state['country'],
                'store_url' => get_site_url(),
                'shopper_ip' => $shopper_ip,
            )));
        }
        wp_send_json_success(array('queued' => (bool) $decision['queue'] && !$limited));
    }

    /**
     * The order ends the checkout: its consent travels with the order event.
     */
    public function end_checkout_state() {
        if (isset(joryio()->cart) && joryio()->cart) {
            delete_transient(self::state_key(joryio()->cart->get_session_id()));
        }
    }

    /**
     * The `marketingConsent` a cart/abandon of this session carries (record
     * immediately), or null. Runs from the abandoned-cart cron: everything is
     * read from the stored state, not the shopper's request.
     *
     * @param string $session_id
     * @return array|null
     */
    public function abandon_consent($session_id) {
        if (!$this->records_immediately() || (!$this->is_enabled('checkout') && !$this->is_enabled('block_checkout'))) {
            return null;
        }
        $state = get_transient(self::state_key($session_id));
        if (!is_array($state) || (new Joryio_Consent_Limiter())->is_limited($session_id)) {
            return null;
        }

        return Joryio_Checkout_Consent_State::abandon_payload($state, array(
            'session_id' => $session_id,
            'label' => $this->get_label(),
            'sms_label' => $this->get_sms_label(),
            'phone' => isset($state['phone']) ? $state['phone'] : '',
            'country' => isset($state['country']) ? $state['country'] : '',
            'store_url' => get_site_url(),
        ));
    }

    /**
     * Is this queued checkout change still its box's latest? (the sender
     * drops one a newer change superseded).
     *
     * @param array $payload
     * @return bool
     */
    public static function is_current_change($payload) {
        $session_id = isset($payload['sessionId']) ? (string) $payload['sessionId'] : '';
        $state = $session_id === '' ? null : get_transient(self::state_key($session_id));

        return Joryio_Checkout_Consent_State::is_current(is_array($state) ? $state : null, $payload);
    }

    /**
     * @param string $session_id
     * @return string
     */
    public static function state_key($session_id) {
        return self::STATE_PREFIX . md5((string) $session_id);
    }

    /**
     * The shopper's email as the session already holds it: the signed-in
     * account, else the WooCommerce customer's billing email (what the
     * checkout saved for this session), else the session's customer record.
     * Never a cookie or anything in the consent request.
     *
     * @param string $session_id
     * @return string
     */
    private function known_email($session_id) {
        if (is_user_logged_in()) {
            $user = wp_get_current_user();
            if ($user && $user->user_email) {
                return (string) $user->user_email;
            }
        }
        if (function_exists('WC') && WC()->customer) {
            $billing = (string) WC()->customer->get_billing_email();
            if ($billing !== '' && is_email($billing)) {
                return $billing;
            }
        }
        if (function_exists('WC') && WC()->session) {
            $customer = WC()->session->get('customer');
            if (is_array($customer) && !empty($customer['email']) && is_email($customer['email'])) {
                return (string) $customer['email'];
            }
        }

        return '';
    }

    // ------------------------------------------------------------------
    // Registration form
    // ------------------------------------------------------------------

    /**
     * Render the boxes on the My Account registration form.
     */
    public function render_registration_fields() {
        if (!$this->is_enabled('registration')) {
            return;
        }
        $this->render_box(self::POST_EMAIL_FIELD, $this->get_label());
    }

    /**
     * Record the registration choice on the new customer.
     *
     * `woocommerce_created_customer` also fires when a shopper creates an
     * account during checkout; that choice is recorded on the order instead, so
     * only the registration form (identified by its own nonce field) is handled
     * here. WooCommerce verified that nonce before creating the customer.
     *
     * @param int $customer_id
     */
    public function save_registration($customer_id) {
        if (!$this->is_enabled('registration')) {
            return;
        }
        // 1.6.35 (WordPress.org review): the registration form's own nonce,
        // checked here too (WooCommerce checked it before creating the
        // account; the shopper is not signed in yet when this runs). No
        // capability applies: the person registering is a visitor.
        $nonce = isset($_POST['woocommerce-register-nonce']) ? sanitize_text_field(wp_unslash($_POST['woocommerce-register-nonce'])) : '';
        if ($nonce === '' || !wp_verify_nonce($nonce, 'woocommerce-register')) {
            return;
        }
        $email = $this->posted_shopper_tick(self::POST_EMAIL_FIELD);
        $evidence = $this->build_evidence('registration', $email, null, '', '');
        if (!$evidence) {
            return;
        }
        update_user_meta($customer_id, Joryio_Consent_Evidence::META_KEY, $evidence);
        // 1.6.31 (D311): the registration request's IP (REMOTE_ADDR unless the
        // store trusts its proxy - Joryio_Consent_Limiter::shopper_ip) and the
        // My Account page, sent with the customer event only, never stored.
        $this->fresh_customer_evidence[(int) $customer_id] = Joryio_Consent_Evidence::with_request_facts(
            $evidence,
            Joryio_Consent_Limiter::shopper_ip(),
            function_exists('wc_get_page_permalink') ? wc_get_page_permalink('myaccount') : ''
        );
    }

    /**
     * Evidence recorded for a customer created in this request (one read).
     *
     * @param int $customer_id
     * @return array|null
     */
    public function take_customer_evidence($customer_id) {
        $customer_id = (int) $customer_id;
        if (!isset($this->fresh_customer_evidence[$customer_id])) {
            return null;
        }
        $evidence = $this->fresh_customer_evidence[$customer_id];
        unset($this->fresh_customer_evidence[$customer_id]);
        return $evidence;
    }

    // ------------------------------------------------------------------
    // Shared
    // ------------------------------------------------------------------

    /**
     * The evidence for an order (what the order event sends), or null.
     *
     * @param WC_Order $order
     * @return array|null
     */
    public static function get_order_evidence($order) {
        $evidence = $order ? $order->get_meta(Joryio_Consent_Evidence::META_KEY) : null;
        return is_array($evidence) ? $evidence : null;
    }

    /**
     * @param WC_Order  $order
     * @param string    $location
     * @param bool      $email
     * @param bool|null $sms
     * @param bool      $save   Persist now (the order was already saved)
     */
    private function store_on_order($order, $location, $email, $sms, $save) {
        $evidence = $this->build_evidence(
            $location,
            $email,
            $sms,
            $order->get_billing_phone(),
            $order->get_billing_country()
        );
        if (!$evidence) {
            return;
        }
        $order->update_meta_data(Joryio_Consent_Evidence::META_KEY, $evidence);
        if ($save) {
            $order->save();
        }

        // A signed-in shopper who ticked: keep the latest consent on the account too.
        $customer_id = $order->get_customer_id();
        if ($customer_id && Joryio_Consent_Evidence::any_granted($evidence)) {
            update_user_meta($customer_id, Joryio_Consent_Evidence::META_KEY, $evidence);
        }
    }

    /**
     * @return array|null
     */
    private function build_evidence($location, $email, $sms, $phone, $country) {
        return Joryio_Consent_Evidence::build(array(
            'location' => $location,
            'email' => $email,
            'sms' => $sms,
            'consent_text' => $this->get_label(),
            'sms_consent_text' => $sms === null ? '' : $this->get_sms_label(),
            'timestamp' => time(),
            'store_url' => get_site_url(),
            'phone' => $phone,
            'country' => $country,
        ));
    }

    /**
     * A classic (posted) box, counted only when the SHOPPER ticked it: a box
     * pre-ticked by "Ticked by default" counts only after the shopper
     * interacted with it (Joryio_Checkout_Consent_State::shopper_ticked).
     * The caller's form nonce was verified by WooCommerce.
     *
     * 1.6.27: null for a pre-ticked box the shopper never touched - no
     * answer, so it is sent as neither a tick nor an untick
     * (Joryio_Checkout_Consent_State::shopper_answer).
     *
     * @param string $field
     * @return bool|null
     */
    private function posted_shopper_tick($field) {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- the caller's form nonce was verified by WooCommerce
        $ticked = Joryio_Consent_Evidence::is_ticked(isset($_POST[$field]) ? sanitize_text_field(wp_unslash($_POST[$field])) : '');
        $touched = isset($_POST[$field . '_touched']) && sanitize_text_field(wp_unslash($_POST[$field . '_touched'])) === '1';
        // phpcs:enable

        return Joryio_Checkout_Consent_State::shopper_answer($ticked, $touched, $this->default_checked());
    }

    /**
     * One checkbox in WooCommerce's own form-row markup, so themes style it.
     *
     * @param string $name
     * @param string $label
     */
    private function render_box($name, $label) {
        $checked = $this->default_checked();
        ?>
        <p class="form-row form-row-wide joryio-consent">
            <label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">
                <input type="checkbox"
                       class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox"
                       name="<?php echo esc_attr($name); ?>"
                       id="<?php echo esc_attr($name); ?>"
                       value="1"
                       <?php checked($checked); ?>>
                <span><?php echo esc_html($label); ?></span>
            </label>
            <?php if ($checked): ?>
                <input type="hidden" name="<?php echo esc_attr($name . '_touched'); ?>" value="0" data-joryio-touched="<?php echo esc_attr($name); ?>">
            <?php endif; ?>
        </p>
        <?php
        if ($checked) {
            $this->print_touched_listener();
        }
    }

    /**
     * Once per page: a TRUSTED change of a pre-ticked box (the shopper's own
     * click or key press, never a script) marks it touched, so its tick
     * counts. Untouched, a pre-ticked box is posted but is not consent.
     */
    private function print_touched_listener() {
        static $printed = false;
        if ($printed) {
            return;
        }
        $printed = true;
        $js = "document.addEventListener('change',function(e){var el=e.target;if(!el||e.isTrusted!==true||!el.name)return;"
            . "var h=document.querySelector('input[data-joryio-touched=\"'+el.name+'\"]');if(h)h.value='1';},true);";
        wp_print_inline_script_tag($js, array('id' => 'joryio-consent-touched-js'));
    }

    /**
     * Order screen: what the shopper saw and chose.
     *
     * @param WC_Order $order
     */
    public function render_admin_order_evidence($order) {
        $evidence = self::get_order_evidence($order);
        if (!$evidence) {
            return;
        }
        $labels = array(
            'checkout' => __('Checkout', 'joryio'),
            'block_checkout' => __('Checkout (blocks)', 'joryio'),
            'registration' => __('Registration form', 'joryio'),
        );
        $where = isset($labels[$evidence['location']]) ? $labels[$evidence['location']] : $evidence['location'];
        ?>
        <p class="joryio-consent-evidence">
            <strong><?php esc_html_e('Marketing consent (Joryio):', 'joryio'); ?></strong><br>
            <?php echo esc_html(Joryio_Consent_Evidence::summary($evidence)); ?><br>
            <?php echo esc_html($where . ' - ' . (isset($evidence['collectedAt']) ? $evidence['collectedAt'] : '')); ?>
            <?php if (!empty($evidence['consentText'])): ?>
                <br><em><?php echo esc_html('"' . $evidence['consentText'] . '"'); ?></em>
            <?php endif; ?>
        </p>
        <?php
    }
}
