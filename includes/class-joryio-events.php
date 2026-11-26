<?php
/**
 * Joryio Events Class
 *
 * Handles sending events to the Joryio API.
 *
 * @package Joryio
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Events Dispatcher Class
 */
class Joryio_Events {

    /**
     * API endpoint
     *
     * @var string
     */
    private $api_endpoint;

    /**
     * Products saved in this request, sent once at shutdown.
     * product_id => 'created' | 'updated'
     *
     * @var array
     */
    private $pending_products = array();

    /**
     * Constructor
     */
    public function __construct() {
        $this->api_endpoint = joryio()->get_api_endpoint();

        // Only hook into events if connected
        if (!joryio()->is_connected()) {
            return;
        }

        // Everything below is a store hook. On a site without WooCommerce this
        // class is only the background sender (send_identity_event and the
        // joryio_send_event job below, which website forms use too).
        if (!joryio()->has_woocommerce()) {
            return;
        }

        // Order hooks
        add_action('woocommerce_checkout_order_processed', array($this, 'on_order_created'), 10, 3);
        // The block checkout (Store API) does not fire the classic hook above.
        add_action('woocommerce_store_api_checkout_order_processed', array($this, 'on_store_api_order_created'), 10, 1);
        add_action('woocommerce_order_status_changed', array($this, 'on_order_status_changed'), 10, 4);

        // Product hooks (for real-time sync backup)
        add_action('woocommerce_new_product', array($this, 'on_product_created'), 10, 1);
        add_action('woocommerce_update_product', array($this, 'on_product_updated'), 10, 1);
        add_action('woocommerce_delete_product', array($this, 'on_product_deleted'), 10, 1);
        // A variation edit, and a stock change from an order or a restock
        // (wc_update_product_stock does not fire woocommerce_update_product),
        // re-send the parent product - this is what back-in-stock alerts read.
        add_action('woocommerce_update_product_variation', array($this, 'on_variation_updated'), 10, 1);
        add_action('woocommerce_product_set_stock', array($this, 'on_stock_set'), 10, 1);
        add_action('woocommerce_variation_set_stock', array($this, 'on_stock_set'), 10, 1);
        add_action('shutdown', array($this, 'flush_pending_products'), 5);

        // Customer hooks
        add_action('woocommerce_created_customer', array($this, 'on_customer_created'), 10, 1);
        add_action('profile_update', array($this, 'on_customer_updated'), 10, 1);
        // 1.6.21: a customer created anywhere else - wp-admin Users > Add New,
        // the WooCommerce REST API, an import - fires user_register only
        // (woocommerce_created_customer is the storefront / checkout
        // registration), and a user given the customer role later fires
        // set_user_role. Sent once at shutdown, after the role and the name
        // are saved, unless this request already sent that customer.
        add_action('user_register', array($this, 'on_user_registered'), 20, 1);
        add_action('set_user_role', array($this, 'on_user_role_set'), 10, 2);
        add_action('shutdown', array($this, 'flush_pending_customers'), 5);
    }

    /**
     * user_ids => true: users created or given a role in this request, sent
     * at shutdown when they are customers.
     *
     * @var array
     */
    private $pending_customers = array();

    /**
     * user_ids => true: customers already sent in this request.
     *
     * @var array
     */
    private $sent_customers = array();

    /**
     * 1.6.28 (D310): this request's cart updates, by session id (the last
     * state of each cart wins), sent at shutdown (flush_pending_carts).
     *
     * @var array
     */
    private $pending_carts = array();

    /** Whether flush_pending_carts is hooked to shutdown in this request. */
    private $carts_hooked = false;

    /**
     * 1.6.28 (D310): the shutdown priority of the in-request sends - after
     * every other shutdown callback (the WooCommerce session is saved at 20),
     * because the response may be finished first (finish_response).
     */
    const SHUTDOWN_PRIORITY = 1000;

    /** Seconds a cart update may take when the shopper still waits for the page. */
    const CART_SEND_TIMEOUT_WAITING = 3;

    /** Seconds a cart update may take once the response was sent. */
    const CART_SEND_TIMEOUT = 10;

    /** At most this many queued events are delivered by one abandoned-cart check (run_due_queued). */
    const DUE_QUEUE_BATCH = 50;

    /** Whether finish_response already ended this response. */
    private static $response_finished = false;

    /** User meta: the connection the customer was last delivered to (customer_sync_mark()). */
    const CUSTOMER_SYNCED_META = '_joryio_customer_synced';

    /**
     * user_register (any way a user is created).
     *
     * @param int $user_id
     */
    public function on_user_registered($user_id) {
        $this->pending_customers[(int) $user_id] = true;
    }

    /**
     * set_user_role: a user who now has the customer role.
     *
     * @param int    $user_id
     * @param string $role
     */
    public function on_user_role_set($user_id, $role = '') {
        if ($role === 'customer') {
            $this->pending_customers[(int) $user_id] = true;
        }
    }

    /**
     * shutdown: send the customers created (or made customers) in this
     * request that no other hook sent. Idempotent on Joryio's side (the
     * customer is found by its id or its account email, then refreshed).
     */
    public function flush_pending_customers() {
        $pending = $this->pending_customers;
        $this->pending_customers = array();
        foreach (array_keys($pending) as $user_id) {
            if (isset($this->sent_customers[$user_id])) {
                continue;
            }
            $user = get_user_by('id', $user_id);
            if (!$user || !in_array('customer', (array) $user->roles, true)) {
                continue;
            }
            $this->sent_customers[$user_id] = true;
            $customer_data = $this->format_customer_data(new WC_Customer($user_id));
            if (!empty($customer_data['email'])) {
                $this->schedule_event('customer', $customer_data);
            }
        }
    }

    /**
     * The connection a customer delivery is for: a customer sent to another
     * workspace (a reconnect) is sent again. Not the key itself.
     *
     * @return string
     */
    public static function customer_sync_mark() {
        return substr(hash('sha256', 'joryio-customer-sync|' . joryio()->get_api_endpoint() . '|' . joryio()->get_workspace_id() . '|' . joryio()->get_api_key()), 0, 16);
    }

    /**
     * Joryio answered 2xx to a customer delivery: the customer (and its
     * customer id) is there.
     *
     * @param mixed $external_id
     */
    public static function mark_customer_synced($external_id) {
        $id = absint($external_id);
        if ($id > 0 && function_exists('update_user_meta')) {
            update_user_meta($id, self::CUSTOMER_SYNCED_META, self::customer_sync_mark());
        }
    }

    /**
     * True when Joryio holds this signed-in user's customer id, sending the
     * customer now (blocking, once) when this plugin never delivered it. For
     * the signed customer proof (Joryio_Identity::ajax_customer_proof):
     * Joryio joins the visitor only to the contact holding the customer id.
     *
     * Users without the customer role (an admin browsing the store), and a
     * site without WooCommerce, are not store customers: true, as before.
     * A failed send is not retried for a minute per user.
     *
     * @param int $user_id
     * @return bool
     */
    public function ensure_customer_synced($user_id) {
        $user_id = (int) $user_id;
        if ($user_id <= 0 || !joryio()->has_woocommerce() || !class_exists('WC_Customer')) {
            return true;
        }
        $user = get_user_by('id', $user_id);
        if (!$user || !in_array('customer', (array) $user->roles, true)) {
            return true;
        }
        if (get_user_meta($user_id, self::CUSTOMER_SYNCED_META, true) === self::customer_sync_mark()) {
            return true;
        }
        $customer_data = $this->format_customer_data(new WC_Customer($user_id));
        if (empty($customer_data['email'])) {
            return true; // nothing Joryio could key the customer on
        }
        $throttle = 'joryio_customer_sync_' . $user_id;
        if (get_transient($throttle)) {
            return false;
        }
        $result = $this->send_request('/api/woocommerce/plugin/customer', $customer_data, 'POST', 8);
        if (is_wp_error($result)) {
            set_transient($throttle, 1, MINUTE_IN_SECONDS);
            return false;
        }
        self::mark_customer_synced($user_id);
        return true;
    }

    /**
     * Send HTTP request to Joryio API
     *
     * @param string $endpoint API endpoint
     * @param array $data Data to send
     * @param string $method HTTP method
     * @return array|WP_Error
     */
    private function send_request($endpoint, $data, $method = 'POST', $timeout = 15) {
        $url = $this->api_endpoint . $endpoint;
        $api_key = joryio()->get_api_key();

        $args = array(
            'method' => $method,
            'timeout' => $timeout,
            'headers' => joryio()->api_headers($api_key, array('Content-Type' => 'application/json')),
        );

        if ($method === 'POST' || $method === 'PUT') {
            $args['body'] = wp_json_encode($data);
        }

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            joryio()->log('API request failed: ' . $response->get_error_message(), 'error');
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($status_code >= 400) {
            $message = $body['message'] ?? 'API request failed';
            joryio()->log("API error ($status_code): $message", 'error');
            return new WP_Error('api_error', $message);
        }

        return $body;
    }

    /**
     * Send cart event
     *
     * @param string $session_id Session ID
     * @param array $cart_data Cart data
     * @param string|null $email Customer email
     */
    public function send_cart_event($session_id, $cart_data, $email = null) {
        // FLAT /cart contract: sessionId + email + the cart fields at the top level
        // (items, itemCount, subtotal, total, currency, couponCodes) — no envelope.
        $data = array_merge(array(
            'sessionId' => $session_id,
            'email' => $email,
            'checkoutUrl' => wc_get_checkout_url(),
            'updatedAt' => current_time('c'),
        ), $cart_data);
        // 1.6.19: a guest's cart that names an email also names the browser's
        // visitor (Joryio_Identity::guest_visitor_id): whichever event first
        // makes the guest a contact joins their storefront events.
        // 1.6.30 (owner QA 2026-11-03): every guest cart event names it, also
        // before the email is known, so Joryio keeps the cart on the
        // browser's own profile - one guest browser, one contact - instead of
        // a separate contact for the session that a typed email at checkout
        // then left behind with the cart. Read from the shopper's own cookie
        // on their own request (never in cron); a signed-in customer's cart
        // names none.
        if (class_exists('Joryio_Identity')) {
            $visitor_id = Joryio_Identity::guest_visitor_id();
            if ($visitor_id !== '') {
                $data['anonymousId'] = $visitor_id;
            }
        }

        // 1.6.28 (D310, owner QA 2026-11-02): sent from the shopper's own
        // request, at its end - not queued for another WP-Cron run. WP-Cron
        // runs only on a later visit (or, with the loopback blocked or
        // DISABLE_WP_CRON, only when the server's cron calls it), and running
        // the abandoned-cart check by hand ("Run now" in WP Crontrol) runs
        // that one event and nothing else: a customer who added a product to
        // a cart Joryio had marked abandoned was never reported. A failed
        // send is queued for a retry like every other event.
        $this->pending_carts[(string) $session_id] = $data;
        if (!$this->carts_hooked) {
            $this->carts_hooked = true;
            add_action('shutdown', array($this, 'flush_pending_carts'), self::SHUTDOWN_PRIORITY);
        }
    }

    /**
     * 1.6.28 (D310), shutdown: send this request's cart updates. The response
     * is finished first where the server allows it (PHP-FPM, LiteSpeed), so
     * the shopper never waits for Joryio; otherwise the send is held to
     * CART_SEND_TIMEOUT_WAITING seconds. A failure is retried through
     * WP-Cron (joryio_send_event, attempt 2 of 3).
     */
    public function flush_pending_carts() {
        $carts = $this->pending_carts;
        $this->pending_carts = array();
        if (!$carts) {
            return;
        }
        $timeout = self::finish_response() ? self::CART_SEND_TIMEOUT : self::CART_SEND_TIMEOUT_WAITING;
        foreach ($carts as $data) {
            do_action('joryio_send_event', 'cart', $data, 0, $timeout);
        }
    }

    /**
     * 1.6.28 (D310): send the response to the browser now and keep running
     * (PHP-FPM / LiteSpeed). Only from a shutdown callback that runs after
     * every other one (SHUTDOWN_PRIORITY). Returns whether the response is
     * finished; false on a server that cannot (the caller keeps its work
     * short) and under WP-CLI or WP-Cron, where nobody waits.
     *
     * @return bool
     */
    public static function finish_response() {
        if (self::$response_finished) {
            return true;
        }
        if ((defined('WP_CLI') && WP_CLI) || (function_exists('wp_doing_cron') && wp_doing_cron())) {
            return false;
        }
        if (function_exists('fastcgi_finish_request')) {
            self::$response_finished = (bool) fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            self::$response_finished = (bool) litespeed_finish_request();
        }
        if (self::$response_finished) {
            ignore_user_abort(true);
        }

        return self::$response_finished;
    }

    /**
     * Whether this request can finish its response early (finish_response).
     *
     * @return bool
     */
    public static function can_finish_response() {
        if (self::$response_finished) {
            return true;
        }
        if ((defined('WP_CLI') && WP_CLI) || (function_exists('wp_doing_cron') && wp_doing_cron())) {
            return false;
        }

        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    /**
     * 1.6.28 (D310): deliver the plugin's queued events that are due (a cart
     * update that failed and waits for its retry, an order, a product...),
     * oldest first - run by the abandoned-cart check before it looks at the
     * carts, so a check run on its own (WP Crontrol's "Run now", the
     * end-of-visit check) never reports a cart whose last change Joryio has
     * not been sent. Not from an ordinary WP-Cron run, which runs every due
     * event itself. The same as the
     * PrestaShop module's runner (scan + queue flush) and the Magento
     * extension's minute queue flush.
     *
     * @param int $limit
     * @return int Events delivered.
     */
    public static function run_due_queued($limit = self::DUE_QUEUE_BATCH) {
        if (!function_exists('wp_get_ready_cron_jobs')) {
            return 0;
        }
        // The events due now, by time (WordPress 5.1+).
        $crons = wp_get_ready_cron_jobs();
        if (!is_array($crons)) {
            return 0;
        }
        ksort($crons);
        $done = 0;
        foreach ($crons as $timestamp => $hooks) {
            if ($done >= $limit) {
                break;
            }
            if (empty($hooks['joryio_send_event']) || !is_array($hooks['joryio_send_event'])) {
                continue;
            }
            foreach ($hooks['joryio_send_event'] as $event) {
                if ($done >= $limit) {
                    break;
                }
                $args = isset($event['args']) && is_array($event['args']) ? $event['args'] : array();
                // Taken off the schedule first, as WP-Cron does: a run that
                // overlaps this one does not send it again.
                if (wp_unschedule_event((int) $timestamp, 'joryio_send_event', $args) !== true) {
                    continue;
                }
                do_action_ref_array('joryio_send_event', $args);
                $done++;
            }
        }

        return $done;
    }

    /**
     * Send cart abandoned event
     *
     * @param string $session_id Session ID
     * @param string $email Customer email
     * @param array $cart_data Cart data
     * @param string $recovery_url Recovery URL
     * @param bool $now 1.6.24: send in this request (the abandoned-cart
     *                  cron) instead of queueing it for the next WP-Cron run.
     */
    public function send_cart_abandoned_event($session_id, $email, $cart_data, $recovery_url, $now = false) {
        // FLAT /cart/abandon contract: same as /cart PLUS recoveryUrl, no envelope.
        $data = array_merge(array(
            'sessionId' => $session_id,
            'email' => $email,
            'recoveryUrl' => $recovery_url,
            'checkoutUrl' => wc_get_checkout_url(),
            'updatedAt' => current_time('c'),
        ), $cart_data);
        // 1.6.17: a restored guest copy re-abandoned without an email is sent
        // with no email key at all (never null or ''); Joryio finds the
        // contact through originalSessionId.
        if ($email === null || trim((string) $email) === '') {
            unset($data['email']);
        }

        // 1.6.13: the checkout consent box as the shopper left it in this
        // session (record consent immediately) - Joryio applies it before the
        // abandonment, so the reminder's consent check sees it.
        if (isset(joryio()->consent) && joryio()->consent) {
            $consent = joryio()->consent->abandon_consent($session_id);
            if ($consent) {
                $data['marketingConsent'] = $consent;
            }
        }

        // Runs from the abandoned-cart cron. 1.6.24: sent in this run through
        // the shared sender (a failure is logged and retried like every other
        // event) - queued, it waited for one more visit to the site.
        if ($now) {
            do_action('joryio_send_event', 'cart_abandoned', $data);
            return;
        }
        $this->schedule_event('cart_abandoned', $data);
    }

    /**
     * Send a checkout consent change (1.6.13, record consent immediately).
     *
     * @param array $payload Joryio_Checkout_Consent_State::change_payload()
     */
    public function send_checkout_consent_event($payload) {
        $this->schedule_event('consent', $payload);
    }

    /**
     * Send cart recovered event
     *
     * @param string $session_id Session ID
     * @param int|string|null $order_id Order ID, if a recovered cart produced one
     */
    public function send_cart_recovered_event($session_id, $order_id = null) {
        // FLAT /cart/recovered contract: sessionId (required) + optional orderId.
        $data = array(
            'sessionId' => $session_id,
        );
        if (!empty($order_id)) {
            $data['orderId'] = (string) $order_id;
        }

        $this->schedule_event('cart_recovered', $data);
    }

    /**
     * Send identity event
     *
     * @param string $session_id Session ID
     * @param string $email Email address
     * @param array $extra_data Additional data
     */
    public function send_identity_event($session_id, $email, $extra_data = array()) {
        // FLAT /identity contract: sessionId + email (both required) plus optional
        // firstName/lastName/phone/source carried in $extra_data — no envelope.
        $data = array_merge(array(
            'sessionId' => $session_id,
            'email' => $email,
        ), $extra_data);

        $this->schedule_event('identity', $data);
    }

    /**
     * Order created handler
     *
     * @param int $order_id Order ID
     * @param array $posted_data Posted checkout data
     * @param WC_Order $order Order object
     */
    public function on_order_created($order_id, $posted_data = null, $order = null) {
        if (!$order) {
            $order = wc_get_order($order_id);
        }

        if (!$order) {
            return;
        }

        // Build the FLAT order payload NOW (during the checkout request) so that the
        // attribution cookies the storefront snippet set are still readable — the
        // WP-Cron worker that actually POSTs runs later without the shopper's cookies.
        // Route through schedule_event() so a Joryio outage never stalls checkout.
        $data = $this->format_order_data($order);

        // The checkout's marketing-consent checkbox rides on the order-created
        // event only (status updates do not repeat it).
        $consent = Joryio_Consent::get_order_evidence($order);
        if ($consent) {
            // 1.6.31 (D311): the order's customer IP and the checkout page, as consent evidence.
            $data['marketingConsent'] = Joryio_Consent_Evidence::with_request_facts(
                $consent,
                $order->get_customer_ip_address(),
                function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : ''
            );
        }

        // 1.6.10: placed from a cart a recovery link restored - the order
        // names the abandoned cart it recovers (the Magento 1.4.8 contract).
        if (isset(joryio()->cart) && joryio()->cart && method_exists(joryio()->cart, 'take_recovered_cart_claim')) {
            $claim = joryio()->cart->take_recovered_cart_claim();
            if ($claim) {
                $data['recoveredCart'] = $claim;
            }
        }

        // 1.6.14 (D228): the cart the order was placed from - only here, in
        // the shopper's checkout request (a status update runs elsewhere and
        // must not name whoever's session it runs in).
        if (isset(joryio()->cart) && joryio()->cart && method_exists(joryio()->cart, 'current_cart_ref')) {
            $cart_ref = joryio()->cart->current_cart_ref();
            if ($cart_ref) {
                $data['cartRef'] = $cart_ref;
            }
        }

        $this->schedule_event('order', $data);
    }

    /**
     * Order created through the block checkout (Store API).
     *
     * @param WC_Order $order Order object
     */
    public function on_store_api_order_created($order) {
        if (!$order) {
            return;
        }
        $this->on_order_created($order->get_id(), null, $order);
    }

    /**
     * Order status changed handler
     *
     * @param int $order_id Order ID
     * @param string $old_status Old status
     * @param string $new_status New status
     * @param WC_Order $order Order object
     */
    public function on_order_status_changed($order_id, $old_status, $new_status, $order) {
        // format_order_data() already carries the raw new status; send it flat.
        $this->schedule_event('order_updated', $this->format_order_data($order));
    }

    /**
     * When the order was last saved, ISO-8601 UTC. Both callers of
     * format_order_data() run right after a save. With the posts order
     * storage, WooCommerce writes post_modified on save but does not refresh
     * the object's date_modified, so the object still holds the PREVIOUS
     * save's time and two events of one order could carry the same time.
     * The later of that and "now" is this save's time on either storage.
     *
     * @param WC_Order $order Order object
     * @return string
     */
    private function order_saved_at($order) {
        $modified = $order->get_date_modified();
        $ts = max($modified ? $modified->getTimestamp() : 0, time());
        return gmdate('c', $ts);
    }

    /**
     * The facts Joryio reads to tell whether an order was paid (1.6.20).
     *
     * `datePaid` alone is not proof: WooCommerce stamps date_paid on every move
     * to processing (WC_Order::maybe_set_date_paid), Cash on delivery included,
     * so a COD order showed "Paid" in Joryio while unpaid in the store. Joryio
     * reads it together with the payment method (a cod order is paid when it is
     * completed) and the gateway's transaction id.
     *
     * @param WC_Order $order Order object
     * @return array{datePaid: string|null, paymentMethod: string, transactionId: string}
     */
    public static function order_payment_facts($order) {
        $paid = method_exists($order, 'get_date_paid') ? $order->get_date_paid() : null;
        return array(
            'datePaid' => $paid ? gmdate('c', $paid->getTimestamp()) : null,
            'paymentMethod' => method_exists($order, 'get_payment_method') ? (string) $order->get_payment_method() : '',
            'transactionId' => method_exists($order, 'get_transaction_id') ? (string) $order->get_transaction_id() : '',
        );
    }

    /**
     * Format order data for API
     *
     * @param WC_Order $order Order object
     * @return array
     */
    private function format_order_data($order) {
        $items = array();

        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            $product_id = $item->get_product_id();

            $items[] = array(
                'productId' => (string) $product_id,
                'variationId' => $item->get_variation_id() ? (string) $item->get_variation_id() : null,
                'sku' => $product ? $product->get_sku() : '',
                'name' => $item->get_name(),
                'quantity' => $item->get_quantity(),
                'price' => (float) $item->get_total() / max(1, $item->get_quantity()),
                'lineTotal' => (float) $item->get_total(),
                'image' => ($product && $product->get_image_id()) ? (wp_get_attachment_url($product->get_image_id()) ?: null) : null,
                'url' => $product_id ? (get_permalink($product_id) ?: null) : null,
            );
        }

        $data = array(
            'orderId' => (string) $order->get_id(),
            'orderNumber' => $order->get_order_number(),
            // 0 = guest checkout. Joryio treats a marketing tick by a logged-in
            // customer (id > 0) differently from a guest's (store re-subscribe rule).
            'customerId' => (int) $order->get_customer_id(),
            'status' => $order->get_status(),
            'email' => $order->get_billing_email(),
            'currency' => $order->get_currency(),
            'subtotal' => (float) $order->get_subtotal(),
            'total' => (float) $order->get_total(),
            'discount' => (float) $order->get_discount_total(),
            'shipping' => (float) $order->get_shipping_total(),
            'tax' => (float) $order->get_total_tax(),
            'items' => $items,
            'billingAddress' => array(
                'firstName' => $order->get_billing_first_name(),
                'lastName' => $order->get_billing_last_name(),
                'company' => $order->get_billing_company(),
                'address1' => $order->get_billing_address_1(),
                'address2' => $order->get_billing_address_2(),
                'city' => $order->get_billing_city(),
                'state' => $order->get_billing_state(),
                'postcode' => $order->get_billing_postcode(),
                'country' => $order->get_billing_country(),
                'phone' => $order->get_billing_phone(),
                'email' => $order->get_billing_email(),
            ),
            'shippingAddress' => array(
                'firstName' => $order->get_shipping_first_name(),
                'lastName' => $order->get_shipping_last_name(),
                'company' => $order->get_shipping_company(),
                'address1' => $order->get_shipping_address_1(),
                'address2' => $order->get_shipping_address_2(),
                'city' => $order->get_shipping_city(),
                'state' => $order->get_shipping_state(),
                'postcode' => $order->get_shipping_postcode(),
                'country' => $order->get_shipping_country(),
                'phone' => method_exists($order, 'get_shipping_phone') ? $order->get_shipping_phone() : '',
                'email' => '',
            ),
            'couponCodes' => $order->get_coupon_codes(),
            'coupons' => $this->format_order_coupons($order),
            'createdAt' => $order->get_date_created() ? $order->get_date_created()->format('c') : null,
            // Orders the events in Joryio (an older one than the stored order is ignored).
            'updatedAt' => $this->order_saved_at($order),
            // 1.6.18: where the order was made (checkout, store-api, admin,
            // rest-api, a POS plugin's id) - Joryio maps it to the order's
            // sales channel (online / phone / pos / other). On every order
            // event, so a status update carries it too.
            'createdVia' => method_exists($order, 'get_created_via') ? (string) $order->get_created_via() : '',
        );
        // 1.6.20: whether the order was paid (datePaid, paymentMethod,
        // transactionId) - see order_payment_facts.
        $data = array_merge($data, self::order_payment_facts($order));

        $attribution = $this->get_order_attribution($order);
        if (!empty($attribution)) {
            $data['attribution'] = $attribution;
        }

        return $data;
    }

    /**
     * Every coupon line on the order with the discount it gave.
     *
     * `discount` excludes tax, the same basis as the order's `discount` total;
     * `discountTax` is the tax part. (couponCodes above stays for servers that
     * predate this field.)
     *
     * @param WC_Order $order Order object
     * @return array
     */
    private function format_order_coupons($order) {
        $coupons = array();
        foreach ($order->get_items('coupon') as $coupon_item) {
            $code = $coupon_item->get_code();
            if ($code === '' || $code === null) {
                continue;
            }
            $coupons[] = array(
                'code' => (string) $code,
                'discount' => (float) $coupon_item->get_discount(),
                'discountTax' => (float) $coupon_item->get_discount_tax(),
            );
        }
        return $coupons;
    }

    /**
     * Read a request cookie, sanitized.
     *
     * @param string $name Cookie name
     * @return string|null
     */
    private function read_cookie($name) {
        if (!isset($_COOKIE[$name]) || $_COOKIE[$name] === '') {
            return null;
        }
        return sanitize_text_field(wp_unslash($_COOKIE[$name]));
    }

    /**
     * Build the order attribution object for the flat contract.
     *
     * Joryio click/journey ids come only from the storefront cookies the tracking
     * snippet sets (joryio_jr_cid / joryio_jr_jid). UTM + landing prefer the native
     * WooCommerce Order Attribution meta (_wc_order_attribution_*, persisted on the
     * order and therefore reliable) and fall back to the joryio_* cookies.
     *
     * MUST be called during the shopper's request (not from cron) — cookies aren't
     * available in the WP-Cron worker.
     *
     * @param WC_Order $order Order object
     * @return array
     */
    private function get_order_attribution($order) {
        $attribution = array();

        $jr_cid = $this->read_cookie('joryio_jr_cid');
        $jr_jid = $this->read_cookie('joryio_jr_jid');
        if ($jr_cid) {
            $attribution['jrCid'] = $jr_cid;
        }
        if ($jr_jid) {
            $attribution['jrJid'] = $jr_jid;
        }

        $map = array(
            'utmSource'   => array('_wc_order_attribution_utm_source', 'joryio_utm_source'),
            'utmMedium'   => array('_wc_order_attribution_utm_medium', 'joryio_utm_medium'),
            'utmCampaign' => array('_wc_order_attribution_utm_campaign', 'joryio_utm_campaign'),
            'utmContent'  => array('_wc_order_attribution_utm_content', 'joryio_utm_content'),
            'utmTerm'     => array('_wc_order_attribution_utm_term', 'joryio_utm_term'),
            'landingSite' => array('_wc_order_attribution_session_entry', 'joryio_landing'),
        );

        foreach ($map as $out_key => $sources) {
            list($meta_key, $cookie_name) = $sources;
            $value = $order->get_meta($meta_key);
            if (empty($value)) {
                $value = $this->read_cookie($cookie_name);
            }
            // 1.6.44: never the click-link token (jr_t). WooCommerce's own
            // order attribution records the session's entry URL as its
            // script read it, which can be before the storefront script
            // took jr_t out of the address bar.
            if (!empty($value) && $out_key === 'landingSite' && is_string($value) && class_exists('Joryio_Attribution_Params')) {
                $value = Joryio_Attribution_Params::without_click_token($value);
            }
            if (!empty($value)) {
                $attribution[$out_key] = $value;
            }
        }

        return $attribution;
    }

    /**
     * Product created handler
     *
     * @param int $product_id Product ID
     */
    public function on_product_created($product_id) {
        $this->on_product_saved($product_id, 'created');
    }

    /**
     * Product updated handler
     *
     * @param int $product_id Product ID
     */
    public function on_product_updated($product_id) {
        $this->on_product_saved($product_id, 'updated');
    }

    /**
     * Variation updated handler: queue its parent product.
     *
     * @param int $variation_id Variation ID
     */
    public function on_variation_updated($variation_id) {
        $parent_id = wp_get_post_parent_id($variation_id);
        if ($parent_id) {
            $this->on_product_saved($parent_id, 'updated');
        }
    }

    /**
     * Stock set on a product or a variation: queue the product (the parent for a variation).
     *
     * @param WC_Product $product Product or variation.
     */
    public function on_stock_set($product) {
        if (!is_object($product) || !method_exists($product, 'get_id')) {
            return;
        }
        $id = $product->is_type('variation') ? $product->get_parent_id() : $product->get_id();
        if ($id) {
            $this->on_product_saved($id, 'updated');
        }
    }

    /**
     * Product saved handler. Queues the product; the payload is built once at
     * shutdown, after the parent and every variation in this request are saved,
     * so a product edit with ten variations sends one up-to-date event.
     *
     * @param int $product_id Product ID
     * @param string $action created|updated
     */
    public function on_product_saved($product_id, $action = 'updated') {
        $product_id = (int) $product_id;
        if ($product_id <= 0) {
            return;
        }
        if (!isset($this->pending_products[$product_id]) || $action === 'created') {
            $this->pending_products[$product_id] = $action;
        }
    }

    /**
     * Build and schedule the queued product events (runs on shutdown).
     */
    public function flush_pending_products() {
        $pending = $this->pending_products;
        $this->pending_products = array();
        foreach ($pending as $product_id => $action) {
            $product = wc_get_product($product_id);
            if (!$product || $product->is_type('variation')) {
                continue;
            }

            // FLAT /product contract: { productId, action, product: <WC product shape> }
            $data = array(
                'productId' => (string) $product_id,
                'action' => $action,
                'product' => $this->format_product_data($product),
            );

            $this->schedule_event('product', $data);
        }
    }

    /**
     * Product deleted handler
     *
     * @param int $product_id Product ID
     */
    public function on_product_deleted($product_id) {
        // FLAT /product contract for deletes: { productId, action: "deleted" }
        $data = array(
            'productId' => (string) $product_id,
            'action' => 'deleted',
        );

        $this->schedule_event('product', $data);
    }

    /**
     * Format product data for API
     *
     * @param WC_Product $product Product object
     * @return array
     */
    private function format_product_data($product) {
        $images = array();
        $image_id = $product->get_image_id();
        if ($image_id) {
            $images[] = wp_get_attachment_url($image_id);
        }
        $gallery_ids = $product->get_gallery_image_ids();
        foreach ($gallery_ids as $gallery_id) {
            $images[] = wp_get_attachment_url($gallery_id);
        }

        $categories = array();
        $terms = get_the_terms($product->get_id(), 'product_cat');
        if ($terms && !is_wp_error($terms)) {
            foreach ($terms as $term) {
                $categories[] = $term->name;
            }
        }

        $tags = array();
        $tag_terms = get_the_terms($product->get_id(), 'product_tag');
        if ($tag_terms && !is_wp_error($tag_terms)) {
            foreach ($tag_terms as $term) {
                $tags[] = $term->name;
            }
        }

        $product_attributes = $this->product_attributes($product);

        $data = array(
            'externalId' => (string) $product->get_id(),
            'name' => $product->get_name(),
            'description' => $product->get_description(),
            'shortDescription' => $product->get_short_description(),
            // Plain text (HTML and builder shortcodes removed, bounded). The
            // server converts the raw HTML itself too, the same way.
            'plainDescription' => Joryio_Product_Data::plain_text(
                $product->get_description() !== '' ? $product->get_description() : $product->get_short_description()
            ),
            'sku' => $product->get_sku(),
            'price' => (float) $product->get_price(),
            'regularPrice' => (float) $product->get_regular_price(),
            'salePrice' => $product->get_sale_price() ? (float) $product->get_sale_price() : null,
            'currency' => get_woocommerce_currency(),
            'url' => get_permalink($product->get_id()),
            'images' => $images,
            'categories' => $categories,
            'tags' => $tags,
            'inStock' => $product->is_in_stock(),
            'stockQuantity' => $product->get_stock_quantity(),
            'stockStatus' => $product->get_stock_status(),
            'type' => $product->get_type(),
            'status' => $product->get_status(),
            'weight' => $product->get_weight(),
            'createdAt' => $product->get_date_created() ? $product->get_date_created()->format('c') : null,
            'updatedAt' => $product->get_date_modified() ? $product->get_date_modified()->format('c') : null,
            // UTC, same format as WooCommerce REST date_modified_gmt: the server
            // ignores a payload older than the copy it already holds.
            'dateModifiedGmt' => $product->get_date_modified()
                ? Joryio_Product_Data::gmt($product->get_date_modified()->getTimestamp())
                : null,
            'brands' => $this->product_brands($product->get_id()),
            'attributes' => (object) Joryio_Product_Data::attributes($product_attributes),
        );

        // GTIN / UPC / EAN / ISBN: WooCommerce 9.2+. Left out entirely on older
        // versions, so the server keeps whatever it has instead of clearing it.
        if (method_exists($product, 'get_global_unique_id')) {
            $data['gtin'] = Joryio_Product_Data::gtin($product->get_global_unique_id());
        }

        // Add variation data for variable products
        if ($product->is_type('variable')) {
            $variations = array();
            foreach ($product->get_children() as $variation_id) {
                $variation = wc_get_product($variation_id);
                if ($variation) {
                    $variant = array(
                        'id' => (string) $variation_id,
                        'sku' => $variation->get_sku(),
                        'price' => (float) $variation->get_price(),
                        'regularPrice' => (float) $variation->get_regular_price(),
                        'salePrice' => $variation->get_sale_price() ? (float) $variation->get_sale_price() : null,
                        'inStock' => $variation->is_in_stock(),
                        'stockStatus' => $variation->get_stock_status(),
                        'stockQuantity' => $variation->get_stock_quantity(),
                        'attributes' => $variation->get_attributes(),
                        // Label => option name, the same strings WooCommerce REST
                        // gives a variation's attributes (variant names match).
                        'options' => (object) $this->variation_options($variation, $product),
                        'dateModifiedGmt' => $variation->get_date_modified()
                            ? Joryio_Product_Data::gmt($variation->get_date_modified()->getTimestamp())
                            : null,
                    );
                    if (method_exists($variation, 'get_global_unique_id')) {
                        $variant['gtin'] = Joryio_Product_Data::gtin($variation->get_global_unique_id());
                    }
                    $variations[] = $variant;
                }
            }
            $data['variants'] = $variations;
        }

        return $data;
    }

    /**
     * Brand names: WooCommerce core Brands (9.6+), else Perfect Brands, else YITH.
     *
     * @param int $product_id Product ID
     * @return array
     */
    private function product_brands($product_id) {
        $by_taxonomy = array();
        foreach (Joryio_Product_Data::BRAND_TAXONOMIES as $taxonomy) {
            if (!taxonomy_exists($taxonomy)) {
                continue;
            }
            $terms = get_the_terms($product_id, $taxonomy);
            if ($terms && !is_wp_error($terms)) {
                $by_taxonomy[$taxonomy] = wp_list_pluck($terms, 'name');
            }
        }
        return Joryio_Product_Data::brand_names($by_taxonomy);
    }

    /**
     * The display label of a product attribute, as WooCommerce REST names it.
     *
     * @param WC_Product $product Parent product.
     * @param string $slug Attribute key ("pa_color" or a custom attribute's sanitized name).
     * @return string
     */
    private function attribute_label($product, $slug) {
        $attributes = $product->get_attributes();
        $attribute = null;
        if (isset($attributes[$slug])) {
            $attribute = $attributes[$slug];
        } elseif (isset($attributes[sanitize_title($slug)])) {
            $attribute = $attributes[sanitize_title($slug)];
        }
        if (!is_object($attribute)) {
            return taxonomy_is_product_attribute($slug) ? wc_attribute_label($slug, $product) : $slug;
        }
        if ($attribute->is_taxonomy()) {
            $taxonomy = $attribute->get_taxonomy_object();
            return $taxonomy && !empty($taxonomy->attribute_label)
                ? $taxonomy->attribute_label
                : wc_attribute_label($attribute->get_name(), $product);
        }
        return $attribute->get_name();
    }

    /**
     * Product attributes as array(label, values[]) pairs.
     *
     * @param WC_Product $product Product.
     * @return array
     */
    private function product_attributes($product) {
        $pairs = array();
        foreach ($product->get_attributes() as $key => $attribute) {
            if (!is_object($attribute) || !method_exists($attribute, 'is_taxonomy')) {
                continue;
            }
            $values = $attribute->is_taxonomy()
                ? wc_get_product_terms($product->get_id(), $attribute->get_name(), array('fields' => 'names'))
                : $attribute->get_options();
            $pairs[] = array($this->attribute_label($product, $key), is_array($values) ? $values : array());
        }
        return $pairs;
    }

    /**
     * A variation's attributes as label => option name ("Any" attributes left out).
     *
     * @param WC_Product_Variation $variation Variation.
     * @param WC_Product $parent Parent product.
     * @return array
     */
    private function variation_options($variation, $parent) {
        $out = array();
        foreach ($variation->get_variation_attributes() as $key => $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            $slug = str_replace('attribute_', '', $key);
            $option = $value;
            if (taxonomy_is_product_attribute($slug)) {
                $term = get_term_by('slug', $value, $slug);
                if ($term && !is_wp_error($term)) {
                    $option = $term->name;
                }
            }
            $out[$this->attribute_label($parent, $slug)] = $option;
        }
        return $out;
    }

    /**
     * Customer created handler
     *
     * @param int $customer_id Customer ID
     */
    public function on_customer_created($customer_id) {
        $this->sent_customers[(int) $customer_id] = true;
        $customer = new WC_Customer($customer_id);
        $customer_data = $this->format_customer_data($customer);

        // Registration-form consent checkbox, recorded earlier in this request.
        if (joryio()->consent) {
            $consent = joryio()->consent->take_customer_evidence($customer_id);
            if ($consent) {
                $customer_data['marketingConsent'] = $consent;
            }
        }

        // email is required by the /customer contract — skip if we have none.
        if (empty($customer_data['email'])) {
            return;
        }

        $this->schedule_event('customer', $customer_data);
    }

    /**
     * Customer updated handler
     *
     * @param int $user_id User ID
     */
    public function on_customer_updated($user_id) {
        // Only track customers
        $user = get_user_by('id', $user_id);
        if (!$user || !in_array('customer', $user->roles, true)) {
            return;
        }

        $this->sent_customers[(int) $user_id] = true;
        $customer = new WC_Customer($user_id);
        $customer_data = $this->format_customer_data($customer);

        // email is required by the /customer contract — skip if we have none.
        if (empty($customer_data['email'])) {
            return;
        }

        $this->schedule_event('customer', $customer_data);
    }

    /**
     * Format customer data for API
     *
     * @param WC_Customer $customer Customer object
     * @return array
     */
    private function format_customer_data($customer) {
        // FLAT /customer contract: externalId + email + optional name/phone/totals.
        return array(
            'externalId' => (string) $customer->get_id(),
            'email' => $customer->get_email(),
            'firstName' => $customer->get_first_name(),
            'lastName' => $customer->get_last_name(),
            'phone' => $customer->get_billing_phone(),
            'ordersCount' => $customer->get_order_count(),
            'totalSpent' => (float) $customer->get_total_spent(),
        );
    }

    /**
     * Schedule an event to be sent asynchronously
     *
     * @param string $event_type Event type
     * @param array $data Event data
     */
    private function schedule_event($event_type, $data) {
        // Use WP Cron for async sending
        $hook = 'joryio_send_event';
        $args = array($event_type, $data);

        // Schedule for immediate execution
        if (!wp_next_scheduled($hook, $args)) {
            wp_schedule_single_event(time(), $hook, $args);
        }
    }
}

// Hook for processing scheduled events
// 1.6.28: $timeout - a cart update sent from the shopper's request
// (Joryio_Events::flush_pending_carts) is held shorter while they wait.
add_action('joryio_send_event', function($event_type, $data, $attempt = 0, $timeout = 15) {
    if (!joryio()->is_connected()) {
        return;
    }

    $endpoint_map = array(
        'cart' => '/api/woocommerce/plugin/cart',
        'cart_abandoned' => '/api/woocommerce/plugin/cart/abandon',
        'cart_recovered' => '/api/woocommerce/plugin/cart/recovered',
        'identity' => '/api/woocommerce/plugin/identity',
        'order' => '/api/woocommerce/plugin/order',
        'order_updated' => '/api/woocommerce/plugin/order',
        'product' => '/api/woocommerce/plugin/product',
        'customer' => '/api/woocommerce/plugin/customer',
        // Contact Form 7 / Elementor submissions (Joryio_Forms, 1.6.0). The
        // payload carries its idempotencyKey, so a retry is processed once.
        'form_submission' => '/api/woocommerce/plugin/form-submission',
        // A checkout consent box change (1.6.13, record consent immediately).
        'consent' => '/api/woocommerce/plugin/consent',
    );

    $endpoint = $endpoint_map[$event_type] ?? null;
    if (!$endpoint) {
        joryio()->log("Unknown event type: $event_type", 'warning');
        return;
    }

    // A checkout change a newer change of the same box superseded (this one
    // waited for a retry): the newer one is what counts - a tick retried
    // after its own untick must never land last.
    if ($event_type === 'consent' && class_exists('Joryio_Consent') && !Joryio_Consent::is_current_change($data)) {
        joryio()->log('Checkout consent change superseded by a newer one; not sent', 'debug');
        return;
    }

    $api_key = joryio()->get_api_key();
    $url = joryio()->get_api_endpoint() . $endpoint;

    $response = wp_remote_post($url, array(
        'timeout' => max(1, (int) $timeout),
        'headers' => joryio()->api_headers($api_key, array('Content-Type' => 'application/json')),
        'body' => wp_json_encode($data),
    ));

    // Reschedule a single retry for transient failures (network error or 5xx).
    // 4xx are logged but not retried — a rejected payload won't succeed on replay.
    $max_attempts = 3;
    $reschedule = function() use ($event_type, $data, $attempt, $max_attempts) {
        if ($attempt + 1 < $max_attempts) {
            wp_schedule_single_event(
                time() + (5 * MINUTE_IN_SECONDS),
                'joryio_send_event',
                array($event_type, $data, $attempt + 1)
            );
        }
    };

    if (is_wp_error($response)) {
        joryio()->log(
            "Failed to send $event_type event (attempt " . ($attempt + 1) . "): " . $response->get_error_message(),
            'error'
        );
        $reschedule();
        return;
    }

    $status_code = wp_remote_retrieve_response_code($response);
    // 1.6.21: a delivered customer is remembered (the signed customer proof
    // is handed out once Joryio holds the customer id).
    if ($event_type === 'customer' && $status_code >= 200 && $status_code < 300 && isset($data['externalId'])) {
        Joryio_Events::mark_customer_synced($data['externalId']);
    }
    if ($status_code >= 400) {
        $body = wp_remote_retrieve_body($response);
        joryio()->log(
            "Failed to send $event_type event (attempt " . ($attempt + 1) . "): HTTP $status_code — $body",
            'error'
        );
        if ($status_code >= 500) {
            $reschedule();
        }
    }
}, 10, 4);
