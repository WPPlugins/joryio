<?php
/**
 * Joryio coupon codes in the store (plugin 1.4.0; personal codes for guests 1.6.29).
 *
 * Joryio creates each person's coupon through the WooCommerce REST API (the
 * read/write key made on Connect), so issuing works with any plugin version.
 * This class adds the store-side pieces the REST API cannot:
 *
 *  1. The apply link `?jry_coupon=CODE` (the `{{ coupons.<slug>.apply_url }}`
 *     a message links to): the code is applied to the visitor's cart and the
 *     visitor lands on the same page without the parameter. With an empty
 *     cart the code waits in the WooCommerce session and is applied when the
 *     first product is added.
 *  2. Personal codes (a program that locks codes to the person = the coupon's
 *     own "Allowed emails"), 1.6.29: WooCommerce refuses such a code while it
 *     does not know the shopper's email - a guest before checkout - and never
 *     tries it again. The plugin keeps the code waiting in the session instead
 *     and applies it as soon as the shopper's email is known and is the one
 *     the code was sent to: at once for a signed-in customer, when the email
 *     is entered at checkout for a guest (block checkout through the Store
 *     API, classic checkout through its order review update), and at the
 *     latest when the order is placed. Another email gets "This code belongs
 *     to another customer" (never whose) and no discount; the code keeps
 *     waiting, so correcting the email applies it. WooCommerce's own checks
 *     stay the source of truth: the plugin only decides WHEN to ask WooCommerce
 *     to apply the code, and WooCommerce validates the email again on apply and
 *     on the order.
 *  3. "Created by Joryio" in the Marketing > Coupons list, read from the meta
 *     Joryio writes on its coupons (_joryio_program_name, _joryio_test).
 *
 * The pure helpers at the top have no WordPress calls (tests/coupons-test.php).
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Coupons {

    const QUERY_PARAM = 'jry_coupon';
    const SESSION_KEY = 'joryio_pending_coupon';
    /** What the shopper was last told about the waiting code: array(code, status, email). */
    const STATE_KEY = 'joryio_coupon_state';
    /** A notice to print on the page the apply link lands on when that page has no WooCommerce notices area. */
    const LANDING_KEY = 'joryio_coupon_landing';
    const MAX_CODE_LENGTH = 64;

    /** Decisions for a waiting code (see decide()). */
    const APPLY = 'apply';
    const NEEDS_EMAIL = 'needs_email';
    const NOT_YOURS = 'not_yours';
    /** WooCommerce refused the code on apply (its reason is kept for the block notice). */
    const REFUSED = 'refused';

    /** @var bool guards against the totals calculation an apply can cause */
    private $busy = false;

    /**
     * The code from the link, or '' when it is not a code Joryio could have made
     * (letters, digits, "-" and "_"; Joryio codes are upper case).
     *
     * @param mixed $raw
     * @return string
     */
    public static function sanitize_code($raw) {
        if (!is_string($raw)) {
            return '';
        }
        $code = trim($raw);
        if ($code === '' || strlen($code) > self::MAX_CODE_LENGTH) {
            return '';
        }
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $code)) {
            return '';
        }
        return $code;
    }

    /**
     * The label for the coupon list column.
     *
     * @param string $program_name
     * @param bool   $is_test
     * @return string
     */
    public static function created_by_label($program_name, $is_test) {
        $program_name = trim((string)$program_name);
        $label = $program_name !== '' ? 'Joryio (' . $program_name . ')' : 'Joryio';
        return $is_test ? $label . ' - test' : $label;
    }

    /**
     * WooCommerce's own "Allowed emails" match (DiscountsUtil::is_coupon_emails_allowed,
     * WooCommerce 9.0; WC_Cart::is_coupon_emails_allowed before): exact, or a
     * restriction with "*" as a wildcard. Both sides lower case.
     *
     * @param string[] $check_emails
     * @param string[] $restrictions
     * @return bool
     */
    public static function emails_allowed($check_emails, $restrictions) {
        foreach ($check_emails as $check_email) {
            if (in_array($check_email, $restrictions, true)) {
                return true;
            }
            foreach ($restrictions as $restriction) {
                $regex = '/^' . str_replace('*', '(.+)?', $restriction) . '$/';
                if (@preg_match($regex, $check_email) === 1) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- same pattern WooCommerce builds; a malformed restriction simply does not match
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * When to ask WooCommerce to apply a waiting code.
     *
     * @param mixed $restrictions The coupon's "Allowed emails" (empty = anyone).
     * @param array $known_emails The shopper's emails known now (account, billing).
     * @return string APPLY (no lock, or a known email matches - WooCommerce still
     *                validates), NEEDS_EMAIL (locked, no email yet: keep waiting),
     *                NOT_YOURS (locked, and no known email matches: keep waiting).
     */
    public static function decide($restrictions, $known_emails) {
        $restrictions = is_array($restrictions) ? array_values(array_filter(array_map(function ($r) {
            return strtolower(trim((string)$r));
        }, $restrictions), 'strlen')) : array();
        if (empty($restrictions)) {
            return self::APPLY;
        }
        $emails = self::clean_emails($known_emails);
        if (empty($emails)) {
            return self::NEEDS_EMAIL;
        }
        return self::emails_allowed($emails, $restrictions) ? self::APPLY : self::NOT_YOURS;
    }

    /**
     * Lower case, trimmed, de-duplicated, only things that look like an email.
     *
     * @param mixed $emails
     * @return string[]
     */
    public static function clean_emails($emails) {
        $out = array();
        foreach ((array)$emails as $email) {
            $email = strtolower(trim((string)$email));
            if ($email !== '' && strpos($email, '@') !== false && !in_array($email, $out, true)) {
                $out[] = $email;
            }
        }
        return $out;
    }

    /**
     * The shopper-facing text for a decision ('' = nothing to say).
     * The code is shown as it was sent (WooCommerce's own notices lower-case it).
     *
     * @param string $decision
     * @param string $code
     * @return string
     */
    public static function message($decision, $code) {
        if ($decision === self::NEEDS_EMAIL) {
            return sprintf(
                /* translators: %s: coupon code */
                __('Your code %s is personal: it will be applied at checkout when you enter the email address it was sent to.', 'joryio'),
                $code
            );
        }
        if ($decision === self::NOT_YOURS) {
            return sprintf(
                /* translators: %s: coupon code */
                __('The code %s belongs to another customer, so it was not applied. If it was sent to you, check out with the email address it was sent to.', 'joryio'),
                $code
            );
        }
        if ($decision === self::APPLY) {
            return sprintf(
                /* translators: %s: coupon code */
                __('Your code %s was applied.', 'joryio'),
                $code
            );
        }
        return '';
    }

    /**
     * Replace WooCommerce's lower-cased copy of the code with the code as sent.
     *
     * @param string $text
     * @param string $code
     * @return string
     */
    public static function restore_case($text, $code) {
        if (!is_string($text) || $code === '') {
            return $text;
        }
        return str_ireplace($code, $code, $text);
    }

    /**
     * Wire the hooks (not in pure tests).
     */
    public function __construct() {
        if (defined('JORYIO_PURE_TEST')) {
            return;
        }
        add_action('wp_loaded', array($this, 'handle_apply_link'), 20);
        add_action('woocommerce_add_to_cart', array($this, 'apply_pending'), 20);
        // Every totals calculation: after a product is added (classic and Store API),
        // after the block checkout sends the customer's email (Store API
        // update-customer), on the classic checkout's order review update and on
        // the order itself (both checkouts set the email first).
        add_action('woocommerce_before_calculate_totals', array($this, 'apply_pending'), 5);
        // The classic checkout's order review update does not put the typed email
        // on the customer; WooCommerce's coupon check reads it from there.
        add_action('woocommerce_checkout_update_order_review', array($this, 'take_review_email'));
        add_action('woocommerce_checkout_order_processed', array($this, 'forget_pending'));
        add_action('woocommerce_store_api_checkout_order_processed', array($this, 'forget_pending'));
        // The page the link lands on (often the home page) may have no notices area.
        add_action('wp_body_open', array($this, 'print_landing_notice'), 5);
        add_action('wp_footer', array($this, 'print_landing_notice'), 5);
        // Block cart / checkout: the waiting code's state in the Store API cart, shown as a notice.
        add_action('woocommerce_blocks_loaded', array($this, 'register_store_api_data'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_block_notice'));
        add_filter('manage_edit-shop_coupon_columns', array($this, 'add_column'));
        add_action('manage_shop_coupon_posts_custom_column', array($this, 'render_column'), 10, 2);
    }

    /**
     * `?jry_coupon=CODE`: apply (or keep for later) and redirect without the parameter.
     */
    public function handle_apply_link() {
        // A link in a Joryio message, opened by the shopper: no form, so no nonce.
        // It only applies a coupon code to the shopper's own cart. Public by
        // design, so no capability check either: the shopper is a visitor.
        if (is_admin() || wp_doing_ajax() || !isset($_GET[self::QUERY_PARAM])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            return;
        }
        if (!function_exists('WC') || !WC()->session || !WC()->cart) {
            return;
        }
        $code = self::sanitize_code(wp_unslash($_GET[self::QUERY_PARAM])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Recommended -- sanitize_code() keeps [A-Za-z0-9_-] only; a message link has no nonce
        if ($code !== '') {
            // Keep the session for a guest who has no cart cookie yet.
            if (!WC()->session->has_session()) {
                WC()->session->set_customer_session_cookie(true);
            }
            WC()->session->set(self::SESSION_KEY, $code);
            // A new link click is told again, whatever it was told before.
            WC()->session->set(self::STATE_KEY, null);
            if (WC()->cart->is_empty()) {
                // Say now what will happen: a personal code tells a guest it needs
                // the email it was sent to, and a signed-in customer whose emails
                // do not match that it belongs to someone else (it keeps waiting:
                // the billing email at checkout may still match).
                $decision = self::APPLY;
                $emails = array();
                $coupon = new WC_Coupon($code);
                if ($coupon->get_id()) {
                    $emails = $this->known_emails();
                    $decision = self::decide($coupon->get_email_restrictions(), $emails);
                }
                if ($decision === self::APPLY) {
                    $this->notice(
                        sprintf(
                            /* translators: %s: coupon code */
                            __('Your code %s will be applied when you add a product to your cart.', 'joryio'),
                            $code
                        ),
                        'notice'
                    );
                } else {
                    WC()->session->set(self::STATE_KEY, array($code, $decision, implode(',', $emails)));
                    $this->notice(self::message($decision, $code), $decision === self::NOT_YOURS ? 'error' : 'notice');
                }
            } else {
                $this->apply_pending();
            }
            WC()->session->set(self::LANDING_KEY, 1);
        }
        // Same page, same host, without the parameter (wp_safe_redirect refuses other hosts).
        $target = remove_query_arg(self::QUERY_PARAM);
        wp_safe_redirect($target ? $target : home_url('/'));
        exit;
    }

    /**
     * Apply the waiting code when WooCommerce can accept it: the cart has
     * products and, for a personal code, the shopper's email is known and is
     * the one it was sent to. Otherwise it keeps waiting and the shopper is
     * told why (once per state).
     */
    public function apply_pending() {
        if ($this->busy || !function_exists('WC') || !WC()->session || !WC()->cart) {
            return;
        }
        $code = self::sanitize_code(WC()->session->get(self::SESSION_KEY));
        if ($code === '' || WC()->cart->is_empty()) {
            return;
        }
        $this->busy = true;
        try {
            $applied = array_map('wc_strtolower', WC()->cart->get_applied_coupons());
            if (in_array(wc_strtolower($code), $applied, true)) {
                $this->forget_pending();
                return;
            }
            $coupon = new WC_Coupon($code);
            if (!$coupon->get_id()) {
                // Deleted or never created: WooCommerce says so.
                $this->forget_pending();
                $this->apply($code);
                return;
            }
            $emails = $this->known_emails();
            $decision = self::decide($coupon->get_email_restrictions(), $emails);
            if ($decision === self::APPLY) {
                $this->forget_pending();
                $this->apply($code);
                return;
            }
            // Keep waiting; say so once for this code, decision and email.
            $state = array($code, $decision, implode(',', $emails));
            if (WC()->session->get(self::STATE_KEY) !== $state) {
                WC()->session->set(self::STATE_KEY, $state);
                $this->notice(self::message($decision, $code), $decision === self::NOT_YOURS ? 'error' : 'notice');
            }
        } catch (\Throwable $e) {
            // Never break the cart over a coupon.
            if (function_exists('joryio')) {
                joryio()->log('Coupon apply failed: ' . $e->getMessage(), 'warning');
            }
        } finally {
            $this->busy = false;
        }
    }

    /**
     * The classic checkout's order review update: put the typed billing email
     * on the customer, as the order itself will, so a waiting personal code
     * can be checked against it.
     *
     * @param string $post_data The checkout form, URL-encoded.
     */
    public function take_review_email($post_data) {
        if (!function_exists('WC') || !WC()->customer || !WC()->session) {
            return;
        }
        if (self::sanitize_code(WC()->session->get(self::SESSION_KEY)) === '') {
            return;
        }
        $fields = array();
        parse_str(is_string($post_data) ? $post_data : '', $fields);
        $email = isset($fields['billing_email']) ? sanitize_email(wp_unslash($fields['billing_email'])) : '';
        if ($email !== '' && is_email($email)) {
            WC()->customer->set_billing_email($email);
        }
    }

    /**
     * Drop the waiting code (applied, gone, or the order was placed).
     */
    public function forget_pending() {
        if (function_exists('WC') && WC()->session) {
            WC()->session->set(self::SESSION_KEY, null);
            WC()->session->set(self::STATE_KEY, null);
        }
    }

    /**
     * Ask WooCommerce to apply the code; it validates (expiry, uses, allowed
     * emails, ...) and adds its own success or error notice, with the code
     * shown as it was sent.
     *
     * @param string $code
     */
    private function apply($code) {
        $restore = function ($text) use ($code) {
            return self::restore_case($text, $code);
        };
        add_filter('woocommerce_coupon_error', $restore, 99);
        add_filter('woocommerce_coupon_message', $restore, 99);
        $before = $this->is_store_api() ? wc_get_notices() : null;
        $errors_before = count(wc_get_notices('error'));
        try {
            $ok = WC()->cart->apply_coupon($code);
        } finally {
            remove_filter('woocommerce_coupon_error', $restore, 99);
            remove_filter('woocommerce_coupon_message', $restore, 99);
        }
        // WooCommerce's reason when it refused (expired, used, ...).
        $errors = wc_get_notices('error');
        $reason = '';
        if (!$ok && count($errors) > $errors_before) {
            $last = end($errors);
            $reason = wp_strip_all_tags(is_array($last) ? (string)$last['notice'] : (string)$last);
        }
        if ($before !== null) {
            // A Store API request has no page to show WooCommerce's notice on (it
            // would surface on some later page); the block notice says it instead.
            wc_set_notices($before);
        }
        if (WC()->session) {
            // Only a Store API apply needs the block notice; on a page or a classic
            // checkout update WooCommerce's own notice has said it.
            WC()->session->set(self::STATE_KEY, $before === null ? null : ($ok ? array($code, self::APPLY, '') : array($code, self::REFUSED, '', $reason)));
        }
    }

    /**
     * The emails WooCommerce checks "Allowed emails" against: the signed-in
     * account's and the cart customer's billing email.
     *
     * @return string[]
     */
    private function known_emails() {
        $emails = array();
        $user = wp_get_current_user();
        if ($user && $user->exists()) {
            $emails[] = $user->user_email;
        }
        if (WC()->customer) {
            $emails[] = WC()->customer->get_billing_email();
        }
        return self::clean_emails(array_map('sanitize_email', $emails));
    }

    /**
     * @return bool
     */
    private function is_store_api() {
        return defined('REST_REQUEST') && REST_REQUEST;
    }

    /**
     * A notice where the shopper will see it: WooCommerce's notices on a page
     * or a classic checkout update; nothing during a Store API request (the
     * block notice reads the state from the cart instead).
     *
     * @param string $text
     * @param string $type
     */
    private function notice($text, $type) {
        if ($text === '' || $this->is_store_api()) {
            return;
        }
        wc_add_notice(esc_html($text), $type);
    }

    /**
     * The page the apply link lands on: print WooCommerce's notices when that
     * page does not (a home page or any page outside the shop, cart, checkout
     * and account). Block themes and most classic themes print no notices there.
     */
    public function print_landing_notice() {
        if (!function_exists('WC') || !WC()->session || !WC()->session->get(self::LANDING_KEY)) {
            return;
        }
        if (function_exists('is_woocommerce') && (is_woocommerce() || is_cart() || is_checkout() || is_account_page())) {
            WC()->session->set(self::LANDING_KEY, null);
            return;
        }
        WC()->session->set(self::LANDING_KEY, null);
        if (!function_exists('wc_print_notices') || wc_notice_count() === 0) {
            return;
        }
        echo '<div class="woocommerce joryio-coupon-notice" style="max-width:1200px;margin:16px auto;padding:0 16px">';
        wc_print_notices();
        echo '</div>';
    }

    /**
     * The waiting code's state in the Store API cart (`extensions.joryio`), for
     * the block cart and checkout.
     */
    public function register_store_api_data() {
        if (!function_exists('woocommerce_store_api_register_endpoint_data')) {
            return;
        }
        woocommerce_store_api_register_endpoint_data(
            array(
                'endpoint' => 'cart',
                'namespace' => 'joryio',
                'data_callback' => array($this, 'store_api_data'),
                'schema_callback' => function () {
                    return array(
                        'coupon_notice' => array(
                            'description' => 'The Joryio apply-link code waiting for the shopper\'s email, or just applied.',
                            'type' => array('object', 'null'),
                            'context' => array('view', 'edit'),
                            'readonly' => true,
                        ),
                    );
                },
                'schema_type' => ARRAY_A,
            )
        );
    }

    /**
     * @return array
     */
    public function store_api_data() {
        $state = (function_exists('WC') && WC()->session) ? WC()->session->get(self::STATE_KEY) : null;
        if (!is_array($state) || count($state) < 2) {
            return array('coupon_notice' => null);
        }
        $code = self::sanitize_code($state[0]);
        $status = (string)$state[1];
        $message = $status === self::REFUSED
            ? (isset($state[3]) ? (string)$state[3] : '')
            : self::message($status, $code);
        if ($code === '' || $message === '') {
            return array('coupon_notice' => null);
        }
        if ($status === self::APPLY && WC()->cart
            && !in_array(wc_strtolower($code), array_map('wc_strtolower', WC()->cart->get_applied_coupons()), true)) {
            // Removed since (by the shopper, or by WooCommerce's own check on the order).
            return array('coupon_notice' => null);
        }
        return array(
            'coupon_notice' => array(
                'code' => $code,
                'status' => $status,
                'message' => $message,
                'key' => md5(implode('|', $state)),
            ),
        );
    }

    /**
     * The small script that shows `extensions.joryio.coupon_notice` in the
     * block cart and checkout (classic pages get WooCommerce's notices).
     */
    public function enqueue_block_notice() {
        if (!function_exists('is_cart') || !(is_cart() || is_checkout())) {
            return;
        }
        $deps = array('wp-data');
        if (wp_script_is('wc-blocks-data-store', 'registered')) {
            $deps[] = 'wc-blocks-data-store';
        }
        wp_enqueue_script(
            'joryio-coupon-notice',
            JORYIO_PLUGIN_URL . 'assets/js/coupon-notice.js',
            $deps,
            JORYIO_VERSION,
            true
        );
    }

    /**
     * @param array $columns
     * @return array
     */
    public function add_column($columns) {
        $columns['joryio'] = __('Created by', 'joryio');
        return $columns;
    }

    /**
     * @param string $column
     * @param int    $post_id
     */
    public function render_column($column, $post_id) {
        if ($column !== 'joryio') {
            return;
        }
        $program_id = get_post_meta($post_id, '_joryio_program', true);
        if (!$program_id) {
            echo '-';
            return;
        }
        $label = self::created_by_label(
            get_post_meta($post_id, '_joryio_program_name', true),
            get_post_meta($post_id, '_joryio_test', true) === '1'
        );
        echo esc_html($label);
    }
}
