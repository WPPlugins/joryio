<?php
/**
 * Joryio Cart Tracking Class
 *
 * Handles cart tracking, abandoned cart detection, and cart recovery.
 *
 * @package Joryio
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// The plugin keeps abandoned carts and recovery-link restores in its own
// tables ({$wpdb->prefix}joryio_carts, {$wpdb->prefix}joryio_restore_links),
// which have no WordPress API or object cache to go through. Table and column
// names come from $wpdb->prefix and constants in this file, never from a
// request; every value goes through $wpdb->prepare().
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Cart Tracking Class
 */
class Joryio_Cart {

    /**
     * Table name
     *
     * @var string
     */
    private $table_name;

    /**
     * 1.6.17: the statuses of a restored copy a recovery link can hand on
     * (not converted, not emptied).
     */
    const REUSABLE_COPY_STATUSES = array('active', 'abandoned');

    /**
     * Constructor
     */
    /**
     * The recovery link's allow-listed attribution parameters (1.6.11).
     *
     * @var array<string, string>
     */
    private $recovery_attribution = array();

    /**
     * The checkout's cart reference, read before WooCommerce may sign a new
     * account in (which moves the session to the user id) - 1.6.14.
     *
     * @var string|null
     */
    private $checkout_cart_ref = null;

    /**
     * Tests replace setcookie; null = setcookie.
     *
     * @var callable|null
     */
    public $attribution_cookie_setter = null;

    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'joryio_carts';

        // Only initialize if connected
        if (!joryio()->is_connected()) {
            return;
        }

        // Cart tracking is a store feature. Without WooCommerce this object
        // only supplies the visitor's session id (get_session_id).
        if (!joryio()->has_woocommerce()) {
            return;
        }

        // Cart change hooks
        add_action('woocommerce_add_to_cart', array($this, 'on_cart_updated'), 10, 0);
        add_action('woocommerce_cart_item_removed', array($this, 'on_cart_updated'), 10, 0);
        add_action('woocommerce_cart_item_restored', array($this, 'on_cart_updated'), 10, 0);
        add_action('woocommerce_after_cart_item_quantity_update', array($this, 'on_cart_updated'), 10, 0);
        add_action('woocommerce_cart_emptied', array($this, 'on_cart_emptied'), 10, 0);

        // Cart recovery
        add_action('init', array($this, 'handle_cart_recovery'));

        // 1.6.14 (D228): the cart reference the order event names, taken
        // before the checkout creates and signs in an account.
        add_action('woocommerce_checkout_process', array($this, 'remember_checkout_cart_ref'), 1, 0);
        add_action('woocommerce_store_api_checkout_update_order_from_request', array($this, 'remember_checkout_cart_ref'), 1, 0);

        // Order completion (mark cart as converted)
        add_action('woocommerce_checkout_order_processed', array($this, 'on_order_created'), 10, 1);
        // Block checkout (Store API) does not fire the classic hook above; without
        // this its carts were never marked converted.
        add_action('woocommerce_store_api_checkout_order_processed', array($this, 'on_order_created'), 10, 1);

        // Cron hooks for abandoned cart detection
        add_action('joryio_check_abandoned_carts', array($this, 'check_abandoned_carts'));
        add_action('joryio_cleanup_old_carts', array($this, 'cleanup_old_carts'));
        // 1.6.28 (D310): the check also runs at the end of a visit when it is
        // due, after the response is sent - WP-Cron alone left carts
        // unreported for as long as it did not run.
        add_action('shutdown', array($this, 'maybe_check_on_shutdown'), Joryio_Events::SHUTDOWN_PRIORITY + 1);
    }

    /**
     * 1.6.28 (D310): how often a visit runs the abandoned-cart check
     * (maybe_check_on_shutdown) - the PrestaShop module's pseudo-cron rate.
     */
    const SHUTDOWN_CHECK_EVERY = 60;

    /** Option: when the abandoned-cart check last ran (UTC timestamp). */
    const CHECK_AT_OPTION = 'joryio_abandon_check_at';

    /**
     * 1.6.28 (D310, owner QA 2026-11-02): run the abandoned-cart check at the
     * end of any request when it last ran SHUTDOWN_CHECK_EVERY seconds ago or
     * more, once the response is sent (PHP-FPM / LiteSpeed only - elsewhere
     * a visitor would wait for it, and WP-Cron stays the only runner). The
     * check ran only on WP-Cron's 15-minute schedule, and only when WP-Cron
     * itself ran: on the QA store a cart left at 11:40 with a 5-minute
     * abandonment time was reported at 12:10, and one changed at 12:45 not
     * at all within the next 40 minutes. One read of an autoloaded option per
     * request; the run itself is serialised by a database lock.
     */
    public function maybe_check_on_shutdown() {
        if (!joryio()->is_connected()) {
            return;
        }
        if (time() - (int) get_option(self::CHECK_AT_OPTION, 0) < self::SHUTDOWN_CHECK_EVERY) {
            return;
        }
        if (!Joryio_Events::can_finish_response() || !Joryio_Events::finish_response()) {
            return;
        }
        $this->check_abandoned_carts(self::SHUTDOWN_CHECK_EVERY);
    }

    /**
     * Get or create session ID
     *
     * @return string
     */
    public function get_session_id() {
        // Use WooCommerce session if available
        if (function_exists('WC') && WC()->session) {
            $session_id = WC()->session->get_customer_id();
            if ($session_id) {
                return $session_id;
            }
        }

        // Fallback to cookie-based session
        $cookie_name = 'joryio_session';
        if (isset($_COOKIE[$cookie_name])) {
            return sanitize_text_field(wp_unslash($_COOKIE[$cookie_name]));
        }

        // Generate new session ID
        $session_id = wp_generate_uuid4();
        setcookie($cookie_name, $session_id, time() + (86400 * 30), COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);

        return $session_id;
    }

    /**
     * The session id this visitor's cart events are sent under
     * (get_session_id), read without starting a session or setting a cookie.
     *
     * @return string|null
     */
    private function session_cart_ref() {
        if (function_exists('WC') && WC()->session) {
            $session_id = WC()->session->get_customer_id();
            if ($session_id) {
                return (string) $session_id;
            }
        }
        if (isset($_COOKIE['joryio_session'])) {
            $session_id = sanitize_text_field(wp_unslash($_COOKIE['joryio_session']));
            if ($session_id !== '') {
                return $session_id;
            }
        }
        return null;
    }

    /**
     * Checkout hook: remember the cart reference before an account created at
     * checkout signs in (WooCommerce then moves the session to the user id).
     */
    public function remember_checkout_cart_ref() {
        if ($this->checkout_cart_ref === null) {
            $this->checkout_cart_ref = $this->session_cart_ref();
        }
    }

    /**
     * 1.6.14 (D228): the cart this checkout's order was placed from, as the
     * order event's `cartRef` - the session id its cart events were sent
     * under. Joryio counts the order as the recovery of an abandoned cart
     * only when it is that cart, or a recovery link restored it
     * (`recoveredCart`); a new cart of the same shopper is not a recovery.
     * Only meaningful in the shopper's own checkout request.
     *
     * @return string|null
     */
    public function current_cart_ref() {
        return $this->checkout_cart_ref !== null ? $this->checkout_cart_ref : $this->session_cart_ref();
    }

    /**
     * Cart updated handler
     */
    public function on_cart_updated() {
        // Delay to ensure cart is fully updated
        add_action('woocommerce_after_calculate_totals', array($this, 'track_cart'), 20);
    }

    /**
     * Track cart contents
     */
    public function track_cart() {
        // Don't track if not connected
        if (!joryio()->is_connected()) {
            return;
        }

        // Don't track empty carts
        if (WC()->cart->is_empty()) {
            return;
        }

        // Don't track if guest tracking is disabled and user is not logged in
        if (!get_option('joryio_track_guests', true) && !is_user_logged_in()) {
            return;
        }

        $session_id = $this->get_session_id();
        $user_id = get_current_user_id() ?: null;
        $email = $this->get_customer_email();

        // Get cart data
        $cart_data = $this->get_cart_data();

        // Hot-path guard: woocommerce_after_calculate_totals fires several times per
        // cart/checkout render. Hash the cart contents (+ the email we'd store) and
        // skip the SELECT+UPSERT and the network send when nothing has changed since
        // the last write, so redundant recalculations don't hammer MySQL or the API.
        // The hash lives in the WC session, so browsing an abandoned cart no longer
        // resurrects it (see save_cart) and can't re-trigger the abandonment scan.
        $cart_hash = md5(wp_json_encode(array('cart' => $cart_data, 'email' => $email)));
        if (WC()->session) {
            if (WC()->session->get('joryio_cart_hash') === $cart_hash) {
                return;
            }
            WC()->session->set('joryio_cart_hash', $cart_hash);
        }

        // Save to database
        $recovery_token = $this->save_cart($session_id, $user_id, $email, $cart_data);

        // Send to Joryio. 1.6.23: a recovery-link copy names the cart it was
        // restored from, so Joryio shows a contactless copy as that cart's
        // restored copy, not a lost "No contact" cart.
        // 1.6.24: every cart event carries this cart's recovery link and
        // whether it is a guest's (self::event_fields): when WP-Cron runs
        // late on a quiet store and Joryio marks the cart abandoned itself,
        // its reminder still rebuilds the cart, and with "Track guest carts"
        // off Joryio never marks a guest's cart.
        joryio()->events->send_cart_event(
            $session_id,
            array_merge(
                $cart_data,
                self::event_fields($user_id, $this->get_recovery_url($recovery_token)),
                Joryio_Reabandon_Rule::copy_marker($this->restored_from_session_id($session_id))
            ),
            $email
        );
    }

    /**
     * 1.6.24: the fields every cart event and cart/abandon carries beside the
     * cart: `guest` (no customer account - byte-identical with the Magento
     * extension and the PrestaShop module) and, when given, `recoveryUrl`.
     *
     * @param int|null $user_id The cart's WordPress user id (0 / null = guest).
     * @param string|null $recovery_url
     * @return array
     */
    public static function event_fields($user_id, $recovery_url = null) {
        $fields = array('guest' => (int) $user_id <= 0);
        if (is_string($recovery_url) && $recovery_url !== '') {
            $fields['recoveryUrl'] = $recovery_url;
        }
        return $fields;
    }

    /**
     * 1.6.24: a time N seconds ago in the site's own time zone, in the format
     * the carts table stores (current_time('mysql')). The abandoned-cart
     * check compared the site-time updated_at with a UTC cutoff, so a store
     * east of UTC reported its carts hours late (Joryio's fallback marked
     * them first, without the recovery link) and a store west of UTC
     * reported a cart while the shopper was still on it.
     *
     * @param int $seconds_ago
     * @return string
     */
    public static function site_time_ago($seconds_ago) {
        // current_time('timestamp') is already shifted to the site's time zone;
        // gmdate() formats it as is (WordPress runs PHP in UTC, so date() did the same).
        return gmdate('Y-m-d H:i:s', (int) current_time('timestamp') - (int) $seconds_ago); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- on purpose: compared with updated_at, which is stored in site time (D296)
    }

    /**
     * Get cart data for tracking
     *
     * @return array
     */
    public function get_cart_data() {
        $cart = WC()->cart;
        $items = array();

        foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
            $product = $cart_item['data'];
            $product_id = $cart_item['product_id'];
            $variation_id = $cart_item['variation_id'] ?? 0;

            $item = array(
                'key' => $cart_item_key,
                'productId' => $product_id,
                'variationId' => $variation_id,
                'name' => $product->get_name(),
                'quantity' => $cart_item['quantity'],
                'price' => (float) $product->get_price(),
                'lineTotal' => (float) $cart_item['line_total'],
                'sku' => $product->get_sku(),
                'image' => wp_get_attachment_url($product->get_image_id()) ?: '',
                'url' => get_permalink($product_id),
            );

            // Add variation attributes
            if ($variation_id && !empty($cart_item['variation'])) {
                $item['variation'] = $cart_item['variation'];
            }

            $items[] = $item;
        }

        return array(
            'items' => $items,
            'itemCount' => $cart->get_cart_contents_count(),
            'subtotal' => (float) $cart->get_subtotal(),
            'total' => (float) $cart->get_total('edit'),
            'currency' => get_woocommerce_currency(),
            'couponCodes' => $cart->get_applied_coupons(),
        );
    }

    /**
     * Save cart to database
     *
     * @param string $session_id Session ID
     * @param int|null $user_id User ID
     * @param string|null $email Customer email
     * @param array $cart_data Cart data
     * @return string The cart's recovery token.
     */
    private function save_cart($session_id, $user_id, $email, $cart_data) {
        global $wpdb;

        // Check if cart exists
        $existing = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT id, recovery_token, status FROM {$this->table_name} WHERE session_id = %s",
                $session_id
            )
        );

        // 1.6.26 (D301, owner QA 2026-11-01): a signed-in customer's cart is
        // always tracked under their user id, so after their first order the
        // row stayed 'converted' and every later cart of theirs was written
        // into it unreported: the abandoned-cart check only reads 'active'
        // rows, and Joryio's backup check sent the reminders instead, late
        // and only every half hour. A cart after an order is a new cart: the
        // finished one is set aside under "<session id>~<row id>" (its
        // recovery link still answers "You already completed this order.")
        // and the new cart gets its own row and link.
        if ($existing && in_array($existing->status, array('recovered', 'converted'), true)) {
            $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$this->table_name} SET session_id = %s WHERE id = %d",
                    self::archived_session_id($session_id, (int) $existing->id),
                    (int) $existing->id
                )
            );
            $existing = null;
        }

        $recovery_token = $existing ? $existing->recovery_token : $this->generate_recovery_token();

        $data = array(
            'session_id' => $session_id,
            'user_id' => $user_id,
            'email' => $email,
            'cart_contents' => wp_json_encode($cart_data),
            'cart_total' => $cart_data['total'],
            'currency' => $cart_data['currency'],
            'recovery_token' => $recovery_token,
            'ip_address' => $this->get_client_ip(),
            'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '',
            'utm_source' => $this->get_utm_param('utm_source'),
            'utm_medium' => $this->get_utm_param('utm_medium'),
            'utm_campaign' => $this->get_utm_param('utm_campaign'),
            'updated_at' => current_time('mysql'),
        );

        // 1.6.12: this session's cart holds products a recovery link restored
        // - keep the lineage for the abandoned-cart cron (Joryio_Reabandon_Rule).
        $lineage = $this->restore_lineage();
        if ($lineage) {
            $data['restored_from'] = $lineage['original'];
            $data['restore_merged'] = $lineage['merged'] ? 1 : 0;
        }

        if ($existing) {
            // Any prior state (including 'abandoned' and 'emptied'; a finished
            // 'recovered' / 'converted' cart was set aside above): this write
            // is a genuine cart change, so reactivate it and clear
            // abandoned_at - the next idle period counts as a fresh
            // abandonment episode that fires exactly once.
            $data['status'] = 'active';
            $data['abandoned_at'] = null;

            $wpdb->update(
                $this->table_name,
                $data,
                array('id' => $existing->id)
            );
        } else {
            $data['status'] = 'active';
            $data['created_at'] = current_time('mysql');
            $wpdb->insert($this->table_name, $data);
        }

        return $recovery_token;
    }

    /**
     * 1.6.26 (D301): the session id a finished (ordered) cart is set aside
     * under when the same session starts a new cart.
     *
     * @param string $session_id
     * @param int    $row_id
     * @return string
     */
    public static function archived_session_id($session_id, $row_id) {
        return substr((string) $session_id, 0, 200) . '~' . (int) $row_id;
    }

    /**
     * The session id Joryio knows a cart by: a set-aside cart's own one,
     * without the "~<row id>" suffix (archived_session_id).
     *
     * @param string $session_id
     * @return string
     */
    public static function wire_session_id($session_id) {
        return (string) preg_replace('/~\d+$/', '', (string) $session_id);
    }

    /**
     * Cart emptied handler
     */
    public function on_cart_emptied() {
        // 1.6.26 (D301): the same products added again after emptying are a
        // change too - the "nothing changed" guard in track_cart must not
        // skip them (the row stayed 'emptied', never checked again).
        if (function_exists('WC') && WC()->session) {
            WC()->session->set('joryio_cart_hash', null);
        }
        $session_id = $this->get_session_id();
        // WooCommerce empties the cart AFTER the order is placed: never
        // overwrite 'converted' (1.6.10 - a recovery link reads it to say
        // "You already completed this order.").
        global $wpdb;
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$this->table_name} SET status = 'emptied', updated_at = %s WHERE session_id = %s AND status <> 'converted'",
                current_time('mysql'),
                $session_id
            )
        );
    }

    /**
     * Order created handler
     *
     * @param int $order_id Order ID
     */
    public function on_order_created($order_id) {
        $session_id = $this->get_session_id();
        $this->update_cart_status($session_id, 'converted');
    }

    /**
     * Update cart status
     *
     * @param string $session_id Session ID
     * @param string $status New status
     */
    private function update_cart_status($session_id, $status) {
        global $wpdb;

        $data = array(
            'status' => $status,
            'updated_at' => current_time('mysql'),
        );

        if ($status === 'converted') {
            $data['recovered_at'] = current_time('mysql');
        }

        $wpdb->update(
            $this->table_name,
            $data,
            array('session_id' => $session_id)
        );
    }

    /**
     * Handle cart recovery URL (1.6.10: Joryio_Cart_Restore::plan decides -
     * the Magento 1.4.8 behaviour, see that class).
     *
     * 1.6.17 (owner QA 2026-10-27: one Magento link made five copies, four of
     * them from a phone's link previews): opening the link - GET or HEAD -
     * changes nothing. Where it would restore without asking it shows a small
     * page whose script (or "Restore my cart" button) POSTs back with a
     * nonce; only that POST restores. A preview or an email scanner that runs
     * no script restores nothing. The POST is capped per link
     * (Joryio_Restore_Link_Rule::rate) and the copy a link restored is
     * remembered by the browser's session (restore_link_copy).
     *
     * Security review 2026-10-27: the remembered copy is never handed to
     * another browser. WooCommerce keeps a cart in the browser's session;
     * 1.6.17 as first built re-keyed the copy's tracked row to the new
     * browser after checking it carried no email - a race with the first
     * browser typing its email or address between that check and the
     * take-over. Now another browser always restores the SAVED cart's own
     * products (lines and coupon only) into a cart of its own, with the same
     * lineage (joryio_restored_from / joryio_restore_original = the saved
     * cart), so one recovery and one re-abandon reminder per original still
     * hold, and "You already completed this order." still answers once the
     * link's copy was ordered.
     */
    public function handle_cart_recovery() {
        if (!isset($_GET['joryio_recover'])) {
            return;
        }

        $token = sanitize_text_field(wp_unslash($_GET['joryio_recover']));

        if (empty($token)) {
            return;
        }

        global $wpdb;

        $cart = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$this->table_name} WHERE recovery_token = %s",
                $token
            )
        );
        $cart_data = $cart ? json_decode($cart->cart_contents, true) : null;
        $items = is_array($cart_data) && !empty($cart_data['items']) ? $cart_data['items'] : array();

        $post = isset($_SERVER['REQUEST_METHOD']) && strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) === 'POST'
            && !empty($_POST['joryio_restore_confirm']);
        // The restore POST (security review 2026-10-28): the nonce, AND this
        // browser's form key for this link (Joryio_Restore_Link_Rule::
        // form_key_valid, constant-time) - a WordPress nonce alone is the
        // same for every signed-out visitor, so anyone could read it off their
        // own restore page - AND never a POST another site made. A missing or
        // wrong key restores nothing and copies nothing (EXPIRED_FORM).
        $nonce_ok = $post && $cart && isset($_POST['_wpnonce'])
            && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'joryio_restore_' . (int) $cart->id)
            && !Joryio_Restore_Link_Rule::is_cross_site_post(isset($_SERVER['HTTP_SEC_FETCH_SITE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_SEC_FETCH_SITE'])) : '')
            && Joryio_Restore_Link_Rule::form_key_valid(
                $this->restore_secret(false),
                $token,
                isset($_POST['joryio_restore_key']) ? sanitize_text_field(wp_unslash($_POST['joryio_restore_key'])) : ''
            );

        $lines = array();
        foreach (WC()->cart->get_cart() as $line) {
            $lines[] = array((int) $line['product_id'], (int) ($line['variation_id'] ?? 0), (float) $line['quantity']);
        }

        list($action, $invite) = Joryio_Cart_Restore::plan(array(
            'fetch_mode' => isset($_SERVER['HTTP_SEC_FETCH_MODE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_SEC_FETCH_MODE'])) : '',
            'fetch_dest' => isset($_SERVER['HTTP_SEC_FETCH_DEST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_SEC_FETCH_DEST'])) : '',
            'post' => $post,
            'nonce_ok' => (bool) $nonce_ok,
            'row' => $cart ? array(
                'id' => (int) $cart->id,
                'status' => (string) $cart->status,
                'user_id' => (int) $cart->user_id,
                'items' => $items,
            ) : null,
            'visitor' => (int) get_current_user_id(),
            'restored_from' => WC()->session ? (int) WC()->session->get('joryio_restored_from') : 0,
            'cart_count' => (int) WC()->cart->get_cart_contents_count(),
            'cart_has_saved' => Joryio_Cart_Restore::cart_has_saved($items, $lines),
        ));

        if ($action === Joryio_Cart_Restore::IGNORE) {
            // Loaded by another page: change nothing, say nothing - not even
            // the attribution cookies.
            return;
        }

        // 1.6.11 (D219): the link's jr_cid / jr_jid / utm_* (and nothing else,
        // Joryio_Attribution_Params) go onto every page this sends the shopper
        // to and into the joryio_* cookies the order event reads. The
        // restore and confirmation forms post back to a URL that carries them;
        // 1.6.17: the pages themselves set nothing - the POST does.
        $this->recovery_attribution = Joryio_Attribution_Params::pick($_GET);

        if ($action === Joryio_Cart_Restore::CONFIRM) {
            $this->confirmation_page($token, (int) $cart->id, $items);
            return;
        }

        if ($action === Joryio_Cart_Restore::RESTORE && !$post) {
            // 1.6.17: GET / HEAD never restores - the restore page POSTs.
            $this->restore_page($token, (int) $cart->id);
            return;
        }

        Joryio_Attribution_Params::set_cookies($this->recovery_attribution, $this->attribution_cookie_setter);

        if ($action === Joryio_Cart_Restore::RESTORE && !$this->restore_link_allowed($token, (int) $cart->id)) {
            $action = Joryio_Cart_Restore::RATE_LIMITED;
        }

        if ($action !== Joryio_Cart_Restore::RESTORE) {
            list($type, $text) = Joryio_Cart_Restore::message($action);
            wc_add_notice($text, $type);
            $this->finish($action === Joryio_Cart_Restore::ALREADY ? wc_get_checkout_url() : wc_get_cart_url());
            return;
        }

        // 1.6.12: the visitor's cart already had products = a MERGE (an
        // ordinary cart for abandonment, Joryio_Reabandon_Rule).
        $merged = (int) WC()->cart->get_cart_contents_count() > 0;
        $visitor = (int) get_current_user_id();

        // 1.6.17: what the copy this link already restored allows. Only
        // COMPLETED changes the outcome; REUSE means this same browser holds
        // the copy (its session's cart was emptied since) and the saved
        // products go back into it. Another browser is always FRESH.
        $verdict = Joryio_Restore_Link_Rule::FRESH;
        if (!$merged && $visitor === 0) {
            $verdict = $this->restore_link_copy($token);
            if ($verdict === Joryio_Restore_Link_Rule::COMPLETED) {
                list($type, $text) = Joryio_Cart_Restore::message(Joryio_Cart_Restore::ORDERED);
                wc_add_notice($text, $type);
                $this->finish(wc_get_cart_url());
                return;
            }
        }

        // Add the saved products to the visitor's cart - never empty it.
        // add_to_cart() adds its own error notice per failed item; those are
        // replaced by one notice naming what could not be added (1.6.9).
        $notices_before = function_exists('wc_get_notices') ? wc_get_notices() : null;
        $outcome = Joryio_Cart_Restore::restore(
            $cart_data,
            function ($product_id, $quantity, $variation_id, $variation) {
                try {
                    return (bool) WC()->cart->add_to_cart($product_id, $quantity, $variation_id, $variation);
                } catch (Exception $e) {
                    joryio()->log('Failed to restore cart item: ' . $e->getMessage(), 'error');
                    return false;
                }
            },
            function ($code) {
                return WC()->cart->apply_coupon($code);
            }
        );
        if (is_array($notices_before) && function_exists('wc_set_notices')) {
            $after = wc_get_notices();
            // Keep success / notice messages added meanwhile (a coupon applied
            // or refused), drop the per-item add_to_cart errors.
            $kept = $notices_before;
            foreach (array('success', 'notice') as $type) {
                $old = isset($notices_before[$type]) ? count($notices_before[$type]) : 0;
                if (!empty($after[$type])) {
                    $kept[$type] = array_merge($kept[$type] ?? array(), array_slice($after[$type], $old));
                }
            }
            wc_set_notices($kept);
        }
        foreach ($outcome['notices'] as $notice) {
            wc_add_notice($notice[1], $notice[0]);
        }

        if ($outcome['restored'] === 0) {
            // Nothing could be re-added: not a recovery. The shopper lands on
            // the cart page with the reason - never on an empty checkout.
            $this->finish(wc_get_cart_url());
            return;
        }

        // The ORDER records the recovery (Joryio_Events::on_order_created
        // reads this and sends `recoveredCart`); the link itself no longer
        // marks the saved cart recovered or sends cart/recovered (1.6.9 and
        // older did, with no order). Remembered for a second open too.
        if (WC()->session) {
            WC()->session->set('joryio_restored_from', (int) $cart->id);
            // 1.6.12: the lineage - the cart first abandoned (a copy of a
            // copy keeps its original) and whether this was a merge. Written
            // onto this session's cart row by save_cart.
            WC()->session->set('joryio_restore_original', self::original_of($cart));
            WC()->session->set('joryio_restore_merged', $merged ? 1 : 0);
        }
        // 1.6.17: the copy this link restored - a new copy into an empty cart
        // of a visitor nobody is signed in as (never a merge, never a
        // customer's own cart). Remembered with this browser's session: a
        // new browser's fresh copy becomes the link's copy; the same browser
        // restoring again keeps its copied_at.
        if (!$merged && $visitor === 0) {
            $fields = array('copy_session' => $this->get_session_id());
            if ($verdict !== Joryio_Restore_Link_Rule::REUSE) {
                $fields['copied_at'] = gmdate('Y-m-d H:i:s', $this->now());
            }
            $this->restore_link_write($token, $fields);
        }
        if ($invite) {
            wc_add_notice(__('Sign in to use your saved details at checkout.', 'joryio'), 'notice');
        }

        $this->finish(wc_get_checkout_url());
    }

    /**
     * The current time (UTC timestamp); a method so tests can move it.
     *
     * @return int
     */
    protected function now() {
        return time();
    }

    /**
     * The restore links table (1.6.17).
     *
     * @return string
     */
    private function links_table() {
        global $wpdb;
        return $wpdb->prefix . 'joryio_restore_links';
    }

    /**
     * The link's row, or null.
     *
     * @param string $token
     * @return object|null
     */
    private function restore_link_row($token) {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->links_table()} WHERE token_hash = %s",
            Joryio_Restore_Link_Rule::token_hash($token)
        ));

        return $row ?: null;
    }

    /**
     * Write fields of the link's row (created when missing).
     *
     * @param string $token
     * @param array  $fields
     * @param int    $cart_id the saved cart the link names (on create)
     */
    private function restore_link_write($token, array $fields, $cart_id = 0) {
        global $wpdb;
        $hash = Joryio_Restore_Link_Rule::token_hash($token);
        $fields['updated_at'] = gmdate('Y-m-d H:i:s', $this->now());
        if ($this->restore_link_row($token)) {
            $wpdb->update($this->links_table(), $fields, array('token_hash' => $hash));
            return;
        }
        $wpdb->insert($this->links_table(), array_merge(array(
            'token_hash' => $hash,
            'cart_id' => (int) $cart_id,
            'copy_session' => null,
            'copied_at' => null,
            'window_started_at' => null,
            'attempts' => 0,
        ), $fields));
    }

    /**
     * Count this restore against the link's hourly cap. False when over it.
     *
     * @param string $token
     * @param int    $cart_id
     * @return bool
     */
    private function restore_link_allowed($token, $cart_id) {
        $row = $this->restore_link_row($token);
        $rate = Joryio_Restore_Link_Rule::rate($row ? array(
            'window_started_at' => !empty($row->window_started_at) ? (int) strtotime($row->window_started_at . ' UTC') : null,
            'attempts' => (int) $row->attempts,
        ) : null, $this->now());
        if (!$rate['allowed']) {
            joryio()->log(sprintf('Cart restore refused: cart %d\'s recovery link was used %d times this hour.', (int) $cart_id, (int) $rate['attempts']), 'info');
            return false;
        }
        $this->restore_link_write($token, array(
            'window_started_at' => gmdate('Y-m-d H:i:s', $rate['window_started_at']),
            'attempts' => $rate['attempts'],
        ), $cart_id);

        return true;
    }

    /**
     * What the copy this link already restored allows (Joryio_Restore_Link_Rule::reuse).
     * The browser that holds it is the session it was restored in
     * (copy_session); any other session is another browser.
     *
     * @param string $token
     * @return string REUSE|COMPLETED|FRESH
     */
    private function restore_link_copy($token) {
        global $wpdb;
        $link = $this->restore_link_row($token);
        if (!$link || empty($link->copy_session) || empty($link->copied_at)) {
            return Joryio_Restore_Link_Rule::FRESH;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->table_name} WHERE session_id = %s",
            (string) $link->copy_session
        ));
        $data = $row ? json_decode((string) $row->cart_contents, true) : null;
        $copy = $row ? array(
            'exists' => true,
            'active' => in_array((string) $row->status, self::REUSABLE_COPY_STATUSES, true),
            'ordered' => (string) $row->status === 'converted',
            'items' => is_array($data) && !empty($data['items']) ? count($data['items']) : 0,
            // An email typed at checkout is on the row.
            'personal' => trim((string) $row->email) !== '',
            'owner' => (int) $row->user_id,
            'same_browser' => (string) $link->copy_session === (string) $this->get_session_id(),
        ) : array('exists' => false, 'active' => false, 'ordered' => false, 'items' => 0, 'personal' => false, 'owner' => 0, 'same_browser' => false);

        return Joryio_Restore_Link_Rule::reuse(
            array('copy_copied_at' => (int) strtotime($link->copied_at . ' UTC')),
            $copy,
            $this->now(),
            Joryio_Restore_Link_Rule::reuse_days(get_option('joryio_restore_reuse_days', Joryio_Restore_Link_Rule::REUSE_DAYS_DEFAULT))
        );
    }

    /**
     * The saved cart this session restored, as the order's `recoveredCart`
     * (session id + the email it was reported under), and mark it converted:
     * its products were bought. Called once per order from
     * Joryio_Events::on_order_created; null when the session restored none.
     *
     * @return array|null
     */
    public function take_recovered_cart_claim() {
        if (!function_exists('WC') || !WC()->session) {
            return null;
        }
        $id = (int) WC()->session->get('joryio_restored_from');
        if ($id <= 0) {
            return null;
        }
        // 1.6.12: the claim names the ORIGINAL cart (a copy of a re-abandoned
        // copy recovers the cart first abandoned, once).
        $original = (int) WC()->session->get('joryio_restore_original');
        WC()->session->set('joryio_restored_from', null);
        WC()->session->set('joryio_restore_original', null);
        WC()->session->set('joryio_restore_merged', null);

        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table_name} WHERE id = %d", $id));
        if (!$row || $row->status === 'converted') {
            return null;
        }
        $wpdb->update(
            $this->table_name,
            array('status' => 'converted', 'recovered_at' => current_time('mysql')),
            array('id' => $id)
        );
        if ($original > 0 && $original !== $id) {
            $root = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table_name} WHERE id = %d", $original));
            if ($root && $root->status !== 'converted') {
                $wpdb->update(
                    $this->table_name,
                    array('status' => 'converted', 'recovered_at' => current_time('mysql')),
                    array('id' => $original)
                );
                $row = $root;
            } elseif ($root) {
                // The original was already bought: nothing more to recover.
                return null;
            }
        }
        if (empty($row->email)) {
            return null;
        }

        return array('sessionId' => self::wire_session_id($row->session_id), 'email' => (string) $row->email);
    }

    /**
     * The cart first abandoned in a restored cart's chain: a restored copy
     * points at its original; an ordinary (or merged) cart is its own.
     *
     * @param object $cart a joryio_carts row
     * @return int
     */
    public static function original_of($cart) {
        $from = (int) ($cart->restored_from ?? 0);
        if ($from > 0 && $from !== (int) $cart->id && empty($cart->restore_merged)) {
            return $from;
        }

        return (int) $cart->id;
    }

    /**
     * This session's restore lineage (1.6.12), or null when it restored none.
     *
     * @return array{original:int, merged:bool}|null
     */
    /**
     * 1.6.23: the session id of the cart this session's cart was restored
     * from - an unmerged recovery-link copy only (a merged cart is the
     * visitor's own cart, Joryio_Reabandon_Rule::NORMAL) - or null.
     *
     * @param string $own_session_id this cart's session id
     * @return string|null
     */
    public function restored_from_session_id($own_session_id) {
        $lineage = $this->restore_lineage();
        if (!$lineage || $lineage['merged']) {
            return null;
        }
        global $wpdb;
        $original = $wpdb->get_var($wpdb->prepare(
            "SELECT session_id FROM {$this->table_name} WHERE id = %d",
            (int) $lineage['original']
        ));
        $original = $original === null ? null : self::wire_session_id($original);
        if ($original === null || $original === '' || $original === (string) $own_session_id) {
            return null;
        }

        return $original;
    }

    private function restore_lineage() {
        if (!function_exists('WC') || !WC()->session) {
            return null;
        }
        $original = (int) WC()->session->get('joryio_restore_original');
        if ($original <= 0) {
            return null;
        }

        return array('original' => $original, 'merged' => (bool) WC()->session->get('joryio_restore_merged'));
    }

    /**
     * "Add these products to your cart?" - a page whose button POSTs back to
     * the link with a nonce. Nothing has changed yet.
     */
    private function confirmation_page($token, $cart_id, array $items) {
        $url = Joryio_Attribution_Params::append(
            add_query_arg('joryio_recover', rawurlencode($token), wc_get_checkout_url()),
            $this->recovery_attribution
        );
        $html = Joryio_Cart_Restore::confirmation_html(
            $url,
            $items,
            wp_nonce_field('joryio_restore_' . (int) $cart_id, '_wpnonce', false, false) . $this->restore_key_field($token),
            'esc_html',
            'esc_url',
            Joryio_Attribution_Params::append(wc_get_cart_url(), $this->recovery_attribution)
        );
        wp_die(wp_kses($html, Joryio_Cart_Restore::allowed_html()), esc_html__('Your saved cart', 'joryio'), array('response' => 200));
    }

    /**
     * 1.6.17: the page a recovery link opens when it would restore without
     * asking. Nothing has changed; its script (or button) POSTs back with a
     * nonce. Never cached, never indexed (wp_die() also prints the noindex
     * robots tag on WordPress 5.7+).
     */
    private function restore_page($token, $cart_id) {
        $url = Joryio_Attribution_Params::append(
            add_query_arg('joryio_recover', rawurlencode($token), wc_get_checkout_url()),
            $this->recovery_attribution
        );
        if (function_exists('nocache_headers')) {
            nocache_headers();
        }
        $this->send_header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        $this->send_header('X-Robots-Tag: noindex, nofollow');
        $script = (defined('JORYIO_PLUGIN_URL') ? JORYIO_PLUGIN_URL : '') . 'assets/js/cart-restore.js'
            . (defined('JORYIO_VERSION') ? '?ver=' . rawurlencode(JORYIO_VERSION) : '');
        $html = Joryio_Cart_Restore::restore_page_html(
            $url,
            wp_nonce_field('joryio_restore_' . (int) $cart_id, '_wpnonce', false, false) . $this->restore_key_field($token),
            'esc_html',
            'esc_url',
            // wp_die() prints no enqueued scripts, so the page carries the tag itself.
            wp_get_script_tag(array('src' => $script, 'defer' => true))
        );
        wp_die(wp_kses($html, Joryio_Cart_Restore::allowed_html()), esc_html__('Your saved cart', 'joryio'), array('response' => 200));
    }

    /**
     * The restore form's key field: this browser's form key for the link
     * (Joryio_Restore_Link_Rule::form_key), made with the session's secret -
     * created here, by the page, when the browser has none.
     */
    private function restore_key_field($token) {
        $key = Joryio_Restore_Link_Rule::form_key($this->restore_secret(true), $token);

        return '<input type="hidden" name="joryio_restore_key" value="' . esc_attr($key) . '" />';
    }

    /**
     * This browser's restore secret (security review 2026-10-28): random, in
     * its WooCommerce session (server side; the browser holds only the signed
     * session cookie, which another site can neither read nor forge).
     * $create: the restore page makes one - starting the session cookie for a
     * visitor who has none yet - while the POST only reads it ('' never
     * validates).
     *
     * @param bool $create
     * @return string
     */
    private function restore_secret($create) {
        $session = WC()->session;
        if (!$session) {
            return '';
        }
        $secret = (string) $session->get('joryio_restore_csrf');
        if (preg_match('/^[0-9a-f]{64}$/', $secret) === 1) {
            return $secret;
        }
        if (!$create) {
            return '';
        }
        if (method_exists($session, 'has_session') && method_exists($session, 'set_customer_session_cookie') && !$session->has_session()) {
            $session->set_customer_session_cookie(true);
        }
        $secret = bin2hex(random_bytes(32));
        $session->set('joryio_restore_csrf', $secret);

        return $secret;
    }

    /**
     * Send a response header (a method so tests can read them).
     */
    protected function send_header($header) {
        if (!headers_sent()) {
            header($header, true);
        }
    }

    /**
     * Redirect with the link's attribution parameters (1.6.11) and stop.
     */
    protected function finish($url) {
        $this->redirect_and_exit(Joryio_Attribution_Params::append($url, $this->recovery_attribution));
    }

    /**
     * Redirect and stop (a method so tests can stop without exit).
     */
    protected function redirect_and_exit($url) {
        wp_safe_redirect($url);
        exit;
    }

    /**
     * Check for abandoned carts: WP-Cron (joryio_check_abandoned_carts, every
     * 15 minutes), a manual run of that event, and 1.6.28 the end of a visit
     * (maybe_check_on_shutdown, $min_interval = SHUTDOWN_CHECK_EVERY).
     *
     * @param int $min_interval Skip when the check ran this many seconds ago.
     */
    public function check_abandoned_carts($min_interval = 0) {
        if (!joryio()->is_connected()) {
            return;
        }

        global $wpdb;

        // 1.6.28 (D310): one check at a time (WP-Cron, a manual run and the
        // end-of-visit run may overlap); a run that finds the lock taken
        // leaves the carts to the one holding it. A database without
        // GET_LOCK (null) runs unlocked, as before.
        $lock = 'joryio_abandon_' . md5($wpdb->prefix . (defined('DB_NAME') ? DB_NAME : ''));
        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock));
        if ($locked !== null && (int) $locked !== 1) {
            return;
        }
        try {
            // The end-of-visit run (maybe_check_on_shutdown): skip when
            // another request ran the check since this one read the time.
            if ($min_interval > 0) {
                $last = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
                    self::CHECK_AT_OPTION
                ));
                if (time() - $last < (int) $min_interval) {
                    return;
                }
            }
            update_option(self::CHECK_AT_OPTION, time(), true);
            // Queued events first (a cart update waiting for its retry):
            // Joryio gets a cart's last change before its abandonment. Not
            // inside an ordinary WP-Cron run, which runs every due event
            // itself (and would send one taken here a second time) - only
            // in WP Crontrol's "Run now", which runs this one event alone.
            if (!(function_exists('wp_doing_cron') && wp_doing_cron()) || isset($_GET['crontrol-single-event'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads whether WP Crontrol's single-event run is on, changes nothing
                Joryio_Events::run_due_queued();
            }
            $this->report_abandoned_carts();
        } finally {
            if ($locked !== null) {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
    }

    /**
     * The abandoned-cart check itself (check_abandoned_carts holds the lock).
     */
    private function report_abandoned_carts() {
        global $wpdb;

        $abandonment_time = (int) get_option('joryio_abandonment_time', 30);
        // 1.6.24: in the site's time zone, as updated_at is written.
        $cutoff_time = self::site_time_ago(max(1, $abandonment_time) * 60);

        // Find carts that should be marked as abandoned. 1.6.17: an unmerged
        // restored copy is looked at without an email too - a guest's restored
        // copy has none, and its one re-abandon reminder must still fire
        // (Joryio finds the contact through originalSessionId).
        //
        // "Track guest carts" off (security review 2026-10-28): signed-in
        // customers' carts only - no guest cart is reported, an email-less
        // restored copy included, even one tracked before the setting was
        // turned off. The same gate as the Magento and PrestaShop crons.
        if (get_option('joryio_track_guests', true)) {
            $carts = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$this->table_name}
                    WHERE status = 'active'
                    AND updated_at < %s
                    AND ((email IS NOT NULL AND email != '')
                        OR (restored_from > 0 AND restore_merged = 0))",
                    $cutoff_time
                )
            );
        } else {
            $carts = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$this->table_name}
                    WHERE status = 'active'
                    AND updated_at < %s
                    AND ((email IS NOT NULL AND email != '')
                        OR (restored_from > 0 AND restore_merged = 0)) AND user_id > 0",
                    $cutoff_time
                )
            );
        }

        $reported = array();
        foreach ($carts as $cart) {
            // 1.6.12: a cart a recovery link restored (Joryio_Reabandon_Rule).
            $original = null;
            $decision = Joryio_Reabandon_Rule::decide($cart, false);
            if ($decision !== Joryio_Reabandon_Rule::NORMAL) {
                $original = $wpdb->get_row($wpdb->prepare(
                    "SELECT id, session_id FROM {$this->table_name} WHERE id = %d",
                    (int) $cart->restored_from
                ));
                // The original is gone (the 90-day cleanup): an ordinary cart.
                $decision = $original
                    ? Joryio_Reabandon_Rule::decide($cart, $this->reabandon_sent_for((int) $cart->restored_from))
                    : Joryio_Reabandon_Rule::NORMAL;
            }

            // Mark as abandoned
            $wpdb->update(
                $this->table_name,
                array(
                    'status' => 'abandoned',
                    'abandoned_at' => current_time('mysql'),
                ),
                array('id' => $cart->id)
            );

            if ($decision === Joryio_Reabandon_Rule::SUPPRESS) {
                joryio()->log(sprintf(
                    'Cart abandon not sent: cart %d is a restored copy of cart %d, whose one re-abandon reminder was already sent.',
                    (int) $cart->id,
                    (int) $cart->restored_from
                ), 'info');
                continue;
            }

            $has_email = trim((string) $cart->email) !== '';
            if (!$has_email && $decision !== Joryio_Reabandon_Rule::REABANDON) {
                // No email and not the one re-abandon of a restored copy: an
                // unreachable cart - marked, nothing sent.
                continue;
            }

            // Send abandoned cart event to Joryio. Never the original's
            // email: a copy is sent under its own (or none).
            $cart_data = json_decode($cart->cart_contents, true);
            if ($decision === Joryio_Reabandon_Rule::REABANDON) {
                $cart_data = array_merge(
                    is_array($cart_data) ? $cart_data : array(),
                    Joryio_Reabandon_Rule::markers(self::wire_session_id($original->session_id)),
                    Joryio_Reabandon_Rule::copy_marker(self::wire_session_id($original->session_id))
                );
                $wpdb->update(
                    $this->table_name,
                    array('reabandoned_at' => current_time('mysql')),
                    array('id' => $cart->id)
                );
            }
            $reported[] = (string) $cart->id;
            // 1.6.24: sent from this cron run, not queued for the next one -
            // a queued event waited for yet another visit to the site.
            joryio()->events->send_cart_abandoned_event(
                $cart->session_id,
                $has_email ? $cart->email : null,
                array_merge(is_array($cart_data) ? $cart_data : array(), self::event_fields($cart->user_id)),
                $this->get_recovery_url($cart->recovery_token),
                true
            );
        }
        // 1.6.28 (D310): one line per run that reported carts (row ids only,
        // no personal data), in WooCommerce > Status > Logs.
        if ($reported) {
            joryio()->log(sprintf('Abandoned-cart check: reported %d cart(s) to Joryio (cart rows %s).', count($reported), implode(', ', $reported)), 'notice');
        }
    }

    /**
     * Whether the one re-abandon reminder for this original was sent within
     * Joryio_Reabandon_Rule::WINDOW_DAYS (by any copy of it).
     *
     * @param int $original_id
     * @return bool
     */
    private function reabandon_sent_for($original_id) {
        global $wpdb;
        $since = gmdate('Y-m-d H:i:s', (int) current_time('timestamp') - Joryio_Reabandon_Rule::WINDOW_DAYS * 86400); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- site time, as the stored column

        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$this->table_name} WHERE restored_from = %d AND reabandoned_at IS NOT NULL AND reabandoned_at >= %s LIMIT 1",
            (int) $original_id,
            $since
        ));
    }

    /**
     * Cleanup old carts (cron job)
     */
    public function cleanup_old_carts() {
        global $wpdb;

        // Delete carts older than 90 days
        $cutoff_date = self::site_time_ago(90 * 86400);

        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$this->table_name} WHERE created_at < %s",
                $cutoff_date
            )
        );

        // 1.6.17: restore links unused for 30 days.
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$this->links_table()} WHERE updated_at < %s",
                gmdate('Y-m-d H:i:s', $this->now() - 30 * 86400)
            )
        );
    }

    /**
     * Get recovery URL for a cart
     *
     * @param string $token Recovery token
     * @return string
     */
    public function get_recovery_url($token) {
        return add_query_arg('joryio_recover', $token, wc_get_checkout_url());
    }

    /**
     * Generate unique recovery token
     *
     * @return string
     */
    private function generate_recovery_token() {
        return bin2hex(random_bytes(32));
    }

    /**
     * Get customer email
     *
     * @return string|null
     */
    private function get_customer_email() {
        // From logged in user
        if (is_user_logged_in()) {
            $user = wp_get_current_user();
            return $user->user_email;
        }

        // From WooCommerce session
        if (WC()->session) {
            $customer = WC()->session->get('customer');
            if (!empty($customer['email'])) {
                return $customer['email'];
            }
        }

        // From identity tracking
        if (isset($_COOKIE['joryio_email'])) {
            return sanitize_email(wp_unslash($_COOKIE['joryio_email']));
        }

        return null;
    }

    /**
     * Get client IP address
     *
     * @return string
     */
    private function get_client_ip() {
        $ip_headers = array(
            'HTTP_CF_CONNECTING_IP',
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_REAL_IP',
            'REMOTE_ADDR',
        );

        foreach ($ip_headers as $header) {
            if (!empty($_SERVER[$header])) {
                $ip = sanitize_text_field(wp_unslash($_SERVER[$header]));
                // Handle comma-separated IPs (X-Forwarded-For)
                if (strpos($ip, ',') !== false) {
                    $ip = trim(explode(',', $ip)[0]);
                }
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }
        }

        return '';
    }

    /**
     * Get UTM parameter from session or cookie
     *
     * @param string $param UTM parameter name
     * @return string|null
     */
    private function get_utm_param($param) {
        // From session
        if (WC()->session) {
            $utm = WC()->session->get('joryio_' . $param);
            if ($utm) {
                return $utm;
            }
        }

        // From cookie
        $cookie_name = 'joryio_' . $param;
        if (isset($_COOKIE[$cookie_name])) {
            return sanitize_text_field(wp_unslash($_COOKIE[$cookie_name]));
        }

        return null;
    }

    /**
     * Update email for a cart session
     *
     * @param string $session_id Session ID
     * @param string $email Email address
     */
    public function update_cart_email($session_id, $email) {
        global $wpdb;

        $wpdb->update(
            $this->table_name,
            array(
                'email' => sanitize_email($email),
                'updated_at' => current_time('mysql'),
            ),
            array('session_id' => $session_id)
        );
    }

    /**
     * Get cart by session ID
     *
     * @param string $session_id Session ID
     * @return object|null
     */
    public function get_cart_by_session($session_id) {
        global $wpdb;

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$this->table_name} WHERE session_id = %s",
                $session_id
            )
        );
    }
}
