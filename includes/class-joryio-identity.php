<?php
/**
 * Joryio Identity Tracking Class
 *
 * Handles customer identity capture and tracking script injection.
 *
 * @package Joryio
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Identity Tracking Class
 */
class Joryio_Identity {

    /** WC session key holding events the browser has not sent yet. */
    const PENDING_KEY = 'joryio_pending_events';

    /**
     * Cookie that tells the snippet "there is something to collect", so it
     * only calls admin-ajax after an add, never on every page view. Not
     * HttpOnly on purpose (the snippet reads it); it carries no data.
     */
    const PENDING_COOKIE = 'joryio_pending';

    /**
     * 1.6.19: the browser's own anonymous visitor id (the snippet's
     * joryio_client_id), mirrored into a first-party cookie by the snippet so
     * the server-side identity paths (checkout email capture, the identify
     * AJAX call) can name the visitor whose storefront events Joryio already
     * has. Without it Joryio got the guest's email under the WooCommerce
     * session id only and made a contact with no history (owner QA
     * 2026-10-31, block checkout). Random, unguessable, no PII.
     */
    const VISITOR_COOKIE = 'joryio_vid';

    /**
     * 1.6.21: a random value set on every log in (set_logged_in_cookie) and
     * removed on log out, so the snippet knows the sign-in state changed and
     * asks who is signed in again. WordPress's own sign-in cookie is HttpOnly
     * and the page is cacheable, so the snippet cannot tell otherwise.
     * Not HttpOnly on purpose; it carries no user id and no PII.
     */
    const LOGIN_COOKIE = 'joryio_li';

    /**
     * 1.6.35 (WordPress.org review): the nonce action of the storefront
     * admin-ajax calls that change something or hand out something
     * (joryio_identify, joryio_customer_proof, joryio_pending_events). Never
     * printed into the page - a full-page cache would serve a stale one - but
     * fetched by the snippet with the uncached joryio_storefront_nonce call.
     */
    const STOREFRONT_NONCE = 'joryio_storefront';

    /**
     * Constructor
     */
    public function __construct() {
        // Only initialize if connected
        if (!joryio()->is_connected()) {
            return;
        }

        // Inject tracking script
        if (get_option('joryio_inject_tracking', true)) {
            add_action('wp_footer', array($this, 'inject_tracking_script'), 99);
        }

        // Storefront admin-ajax calls. Public by design (shoppers are guests
        // or customers, never users with a plugin capability): each one checks
        // the X-Joryio header (a cross-site call becomes a refused preflight)
        // and, where it changes or hands out anything, a nonce
        // (STOREFRONT_NONCE). No capability check applies to a shopper.
        add_action('wp_ajax_joryio_storefront_nonce', array($this, 'ajax_storefront_nonce'));
        add_action('wp_ajax_nopriv_joryio_storefront_nonce', array($this, 'ajax_storefront_nonce'));
        // AJAX endpoints for identity capture
        add_action('wp_ajax_joryio_identify', array($this, 'ajax_identify'));
        add_action('wp_ajax_nopriv_joryio_identify', array($this, 'ajax_identify'));
        // Signed proof of the logged-in customer (1.6.6+): logged-in users
        // only - there is deliberately no nopriv handler.
        add_action('wp_ajax_joryio_customer_proof', array($this, 'ajax_customer_proof'));
        // 1.6.19: who is signed in, asked by the snippet (never printed into
        // the page, which a page cache may serve to anyone).
        add_action('wp_ajax_joryio_visitor', array($this, 'ajax_visitor'));
        add_action('wp_ajax_nopriv_joryio_visitor', array($this, 'ajax_visitor'));

        if (joryio()->has_woocommerce()) {
            // add_to_cart for every way a product reaches the cart (AJAX button,
            // single-product form POST, WooCommerce Blocks / Store API): queued
            // here, collected and sent by the snippet - see Joryio_Storefront_Queue.
            add_action('woocommerce_add_to_cart', array($this, 'queue_add_to_cart'), 20, 4);
            add_action('wp_ajax_joryio_pending_events', array($this, 'ajax_pending_events'));
            add_action('wp_ajax_nopriv_joryio_pending_events', array($this, 'ajax_pending_events'));

            // Capture email from checkout
            add_action('woocommerce_checkout_update_order_review', array($this, 'capture_checkout_email'));
            // 1.6.19: the block checkout (Store API) - the classic hook above
            // never fires there, so a block checkout guest's email and name
            // reached Joryio only from the browser, without the name.
            add_action('woocommerce_store_api_cart_update_customer_from_request', array($this, 'capture_block_checkout_customer'), 20, 1);
        }

        // Capture email from user registration
        add_action('user_register', array($this, 'on_user_register'));

        // Capture email from login
        add_action('wp_login', array($this, 'on_user_login'), 10, 2);

        // 1.6.21: the sign-in marker the snippet keys its visitor check by.
        add_action('set_logged_in_cookie', array($this, 'set_login_marker'), 10, 6);
        add_action('clear_auth_cookie', array($this, 'clear_login_marker'));
    }

    /**
     * set_logged_in_cookie (every log in, a WooCommerce registration's
     * automatic one included): a fresh LOGIN_COOKIE value.
     *
     * @param string $logged_in_cookie
     * @param int    $expire 0 for a session cookie
     */
    public function set_login_marker($logged_in_cookie = '', $expire = 0) {
        if (headers_sent()) {
            return;
        }
        try {
            $value = bin2hex(random_bytes(8));
        } catch (\Throwable $e) {
            $value = (string) wp_rand();
        }
        $_COOKIE[self::LOGIN_COOKIE] = $value;
        setcookie(self::LOGIN_COOKIE, $value, (int) $expire, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), false);
    }

    /**
     * clear_auth_cookie (log out): the marker goes too.
     */
    public function clear_login_marker() {
        unset($_COOKIE[self::LOGIN_COOKIE]);
        if (!headers_sent()) {
            setcookie(self::LOGIN_COOKIE, '', time() - YEAR_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), false);
        }
    }

    /**
     * Inject tracking script
     */
    public function inject_tracking_script() {
        // Don't inject in admin
        if (is_admin()) {
            return;
        }

        // The storefront events endpoint authenticates with the store's SDK
        // key — without one there is nothing valid to send, so don't inject.
        // (get_sdk_key() self-heals older installs by fetching the key from
        // GET /api/woocommerce/plugin/validate and persisting it.)
        $sdk_key = joryio()->get_sdk_key();
        if (empty($sdk_key)) {
            return;
        }

        // The page, product, category, checkout and cart parts below are store
        // data; a site without WooCommerce sends page views, identify and the
        // web SDK only.
        $has_store = joryio()->has_woocommerce() && function_exists('WC');

        // 1.6.19: the config is the same for every visitor of a page, so a
        // full-page cache (Breeze, WP Rocket, LiteSpeed, Cloudflare APO) can
        // serve it to anyone. Nothing about THIS visitor goes into the HTML:
        // no email (a cached page served one guest's email to the next), no
        // session id, no user id, no nonce (a cached nonce goes stale). The
        // snippet asks who is signed in with an uncached AJAX call
        // (ajax_visitor) and keeps a guest's typed email in its own cookie.
        // tests/tracking-snippet-test.php renders it with a signed-in customer.
        $config = array(
            'workspaceId' => joryio()->get_workspace_id(),
            'apiEndpoint' => joryio()->get_api_endpoint(),
            // Storefront tracking ingest (same wire shape as the Magento snippet):
            // POST {server}/api/woocommerce/events, sdkKey-authenticated.
            'eventsEndpoint' => joryio()->get_api_endpoint() . '/api/woocommerce/events',
            // 1.6.42 (D383): where a signed-in customer's browser exchanges a
            // fresh customer proof for its storefront identity token. The
            // address only; the token itself never appears in the page.
            'identityTokenEndpoint' => joryio()->get_api_endpoint() . '/api/storefront/identity-token',
            // 1.6.44: where a guest's browser sends the click-link token (jr_t).
            'identifyLinkEndpoint' => joryio()->get_api_endpoint() . '/api/v1/identify-link',
            'sdkKey' => $sdk_key,
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'currency' => $has_store ? get_woocommerce_currency() : null,
            'pendingCookie' => self::PENDING_COOKIE,
            'visitorCookie' => self::VISITOR_COOKIE,
            'loginCookie' => self::LOGIN_COOKIE,
            // Hosted web SDK for in-app messages and web push (1.5.0), or
            // null when both are off. Identity and dedupe rules: Joryio_Web_Sdk.
            'webSdk' => Joryio_Web_Sdk::storefront_config($sdk_key),
        );

        // Add product data if on product page
        if ($has_store && is_product()) {
            global $product;
            if ($product) {
                // Category names: read the product_cat terms directly. (The old code
                // fed wc_get_product_category_list()'s HTML string into wp_list_pluck,
                // which expects an array of objects → PHP warning + categories=[null].)
                $category_names = array();
                $product_terms = get_the_terms($product->get_id(), 'product_cat');
                if ($product_terms && !is_wp_error($product_terms)) {
                    $category_names = wp_list_pluck($product_terms, 'name');
                }

                // 1.6.50: the names Joryio stores and the SDKs send
                // (product_id, in_stock, stock_status); Joryio still renames
                // the camelCase names older versions sent. Stock: for a
                // variable product the parent is in stock when any variation is.
                $config['product'] = array(
                    'product_id' => (string) $product->get_id(),
                    'name' => $product->get_name(),
                    'price' => (float) $product->get_price(),
                    'currency' => get_woocommerce_currency(),
                    'sku' => $product->get_sku(),
                    'url' => get_permalink($product->get_id()),
                    'image' => wp_get_attachment_url($product->get_image_id()),
                    'categories' => $category_names,
                    'in_stock' => (bool) $product->is_in_stock(),
                    'stock_status' => Joryio_Storefront_Queue::stock_status($product->get_stock_status()),
                );
            }
        }

        // Category page (Products -> Categories archive): collection_viewed,
        // stored as Product List Viewed. Page-scoped, so safe to cache.
        if ($has_store && function_exists('is_product_category') && is_product_category()) {
            $term = get_queried_object();
            if ($term && !is_wp_error($term) && isset($term->term_id)) {
                $link = get_term_link($term);
                $config['category'] = Joryio_Storefront_Queue::category_payload(
                    $term->term_id,
                    $term->name,
                    is_wp_error($link) ? '' : $link
                );
            }
        }

        // Checkout page, classic shortcode or Checkout block alike (the
        // thank-you and pay-for-order endpoints share the page and are
        // excluded). checkout_started then fires once per cart contents per
        // tab: cartKey is WooCommerce's cart hash.
        // The cart is this visitor's: only on the checkout page, which
        // WooCommerce never lets a page cache store (DONOTCACHEPAGE, set here
        // too for a cache that checks only the constant).
        $checkout = $has_store ? $this->checkout_kind() : null;
        if ($checkout !== null && WC()->cart && !WC()->cart->is_empty()) {
            if (!defined('DONOTCACHEPAGE')) {
                // The page-cache plugins' shared constant, not ours to prefix.
                define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
            }
            $config['checkout'] = array(
                'checkoutType' => $checkout,
                'cartKey' => WC()->cart->get_cart_hash(),
                'cartTotal' => (float) WC()->cart->get_total('edit'),
                'itemCount' => WC()->cart->get_cart_contents_count(),
            );
            // 1.6.50: the cart's lines, so Checkout Started names the
            // products (Joryio stores the same lines for every sender).
            $lines = self::checkout_cart_lines();
            if ($lines !== null) {
                $config['checkout']['items'] = $lines['items'];
                $config['checkout']['product_ids'] = $lines['product_ids'];
                if (!empty($lines['items_truncated'])) {
                    $config['checkout']['items_truncated'] = true;
                }
            }
        }

        // 1.6.7: printed through wp_print_inline_script_tag() (WordPress 5.7+),
        // so a Content Security Policy plugin can add its nonce with the
        // wp_inline_script_attributes filter instead of needing
        // 'unsafe-inline'. Older WordPress prints a plain tag, as before.
        ob_start();
        ?>
        (function() {
            'use strict';

            var config = <?php echo wp_json_encode($config); ?>;

            // ---- joryio page mirror (docs/ECOMMERCE_PARITY.md row 106; the same block in every store snippet) ----
            // Each storefront event this snippet records is shown to the page's web
            // SDK as a RECORDED event: the stored canonical name and event id, so
            // in-app / on-site event triggers and progress bars react at once, and it
            // is never sent a second time (track(name, props, { recorded: true })).
            // An SDK without recorded events gets nothing: it would send the copy.
            var JORYIO_PAGE_EVENT_NAMES = {
                page_view: 'Page Viewed',
                product_viewed: 'Product Viewed',
                collection_viewed: 'Product List Viewed',
                search_submitted: 'Products Searched',
                add_to_cart: 'Product Added',
                remove_from_cart: 'Product Removed',
                cart_viewed: 'Cart Viewed',
                cart_updated: 'Cart Updated',
                checkout_started: 'Checkout Started'
            };
            var JORYIO_CART_EVENTS = { add_to_cart: 1, remove_from_cart: 1, cart_viewed: 1, cart_updated: 1, checkout_started: 1 };
            function joryioPageMirror(getSdk) {
                var held = [];
                var cart = null;
                var ready = function () {
                    var sdk = null;
                    try { sdk = getSdk(); } catch (e) { sdk = null; }
                    return sdk && sdk.recordedEvents === true && typeof sdk.track === 'function' ? sdk : null;
                };
                var show = function (sdk, ev) {
                    try { sdk.track(ev[0], ev[1], { recorded: true }); } catch (e) { /* never break the store */ }
                };
                var mirror = {
                    // The cart as the store's server last stated it (value = items subtotal).
                    cart: function (value, currency) {
                        var n = typeof value === 'string' ? parseFloat(value) : value;
                        if (typeof n !== 'number' || !isFinite(n) || n < 0) { return false; }
                        var changed = !cart || cart.value !== n || cart.currency !== (currency || null);
                        cart = { value: n, currency: currency ? String(currency) : null };
                        return changed;
                    },
                    event: function (eventType, data, eventId) {
                        try {
                            var name = JORYIO_PAGE_EVENT_NAMES[eventType];
                            if (!name) { return; }
                            var props = {};
                            var src = data || {};
                            for (var k in src) { if (Object.prototype.hasOwnProperty.call(src, k)) { props[k] = src[k]; } }
                            if (eventId) { props.event_id = String(eventId); }
                            if (cart && JORYIO_CART_EVENTS[eventType] && props.cart_value == null) {
                                props.cart_value = cart.value;
                                if (cart.currency && !props.currency) { props.currency = cart.currency; }
                            }
                            var sdk = ready();
                            if (sdk) { show(sdk, [name, props]); } else if (held.length < 20) { held.push([name, props]); }
                        } catch (e) { /* never break the store */ }
                    },
                    // Call once the web SDK exists: shows what came before it.
                    flush: function () {
                        var sdk = ready();
                        if (!sdk) { return; }
                        var h = held;
                        held = [];
                        for (var i = 0; i < h.length; i++) { show(sdk, h[i]); }
                    }
                };
                return mirror;
            }
            // ---- end joryio page mirror ----

            // Joryio tracking object
            window.joryio = window.joryio || {
                config: config,

                // Get or create the anonymous client id (localStorage)
                getClientId: function() {
                    try {
                        var key = 'joryio_client_id';
                        var id = localStorage.getItem(key);
                        if (!id) {
                            id = this._newId();
                            localStorage.setItem(key, id);
                        }
                        // Mirrored for the server-side identity paths (VISITOR_COOKIE).
                        if (this._getCookie(config.visitorCookie) !== id) this._setCookie(config.visitorCookie, id, 365);
                        return id;
                    } catch (e) {
                        return 'jry_anon';
                    }
                },

                // A new random visitor id.
                _newId: function() {
                    if (window.crypto && crypto.randomUUID) {
                        return 'jry_' + crypto.randomUUID();
                    }
                    if (window.crypto && crypto.getRandomValues) {
                        var arr = new Uint8Array(16);
                        crypto.getRandomValues(arr);
                        return 'jry_' + Array.prototype.map.call(arr, function(b) {
                            return ('0' + b.toString(16)).slice(-2);
                        }).join('');
                    }
                    return 'jry_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 11);
                },

                // 1.6.26 (D299): the store customer this browser's visitor id
                // was proven for (the joryio_identified_customer marker,
                // "<customer>:<visitor id>"), or null: a guest's id, or one
                // never proven.
                _vidOwner: function() {
                    try {
                        var marker = localStorage.getItem('joryio_identified_customer') || '';
                        var at = marker.lastIndexOf(':');
                        if (at > 0 && marker.slice(at + 1) === this.getClientId()) return marker.slice(0, at);
                    } catch (e) { /* storage blocked */ }
                    return null;
                },

                // 1.6.26 (D299): a new person on this browser starts as a new
                // anonymous visitor. Called on log out, when a different
                // customer signs in, and when Joryio answers that the visitor
                // id belongs to another identified person (a shared browser:
                // the store admin, then a customer - owner QA 2026-11-01).
                // The old id stays with its owner's profile (nothing moves);
                // what this browser remembered about them is forgotten: the
                // proof marker, a typed guest email, the tab's visitor answer
                // (kept with samePerson: the person is the same, only the id
                // was someone else's).
                _resetIdentity: function(samePerson) {
                    try {
                        var id = this._newId();
                        localStorage.setItem('joryio_client_id', id);
                        localStorage.removeItem('joryio_identified_customer');
                        this._setCookie(config.visitorCookie, id, 365);
                    } catch (e) { /* storage blocked: the shared 'jry_anon' is never proven */ }
                    this._setCookie('joryio_email', '', -1);
                    try {
                        sessionStorage.removeItem('joryio_identified');
                        if (!samePerson) sessionStorage.removeItem('joryio_visitor');
                        sessionStorage.removeItem('joryio_proof_tries');
                        // 1.6.42 (D383): the storefront identity token is the
                        // previous visitor id's (and person's): never the next one's.
                        sessionStorage.removeItem('joryio_sf_token');
                    } catch (e) { /* noop */ }
                    // The web SDK normally starts after the identity has
                    // settled (with the new id). 1.6.41: one already running
                    // is reset, stopped and started again with the tracker's
                    // NEW id, so the two stay one visitor. Storage blocked:
                    // not started again (see _startSdk).
                    this._restartSdk();
                },

                // 1.6.41: the running web SDK follows the tracker's new
                // visitor id. reset() FIRST - the SDK's logout: it drops the
                // previous person (user id, attributes, in-app state, the
                // SDK auth token, session; the push binding moves off them),
                // and it is what clears the SDK's STORED identity - destroy()
                // alone leaves it, and a new instance would read the previous
                // user id back. reset() picks a random anonymous id of its
                // own, so the SDK is then destroyed and started again with
                // the tracker's id (the next page would pass that id anyway).
                _restartSdk: function() {
                    var old = this.sdk;
                    if (!old) return;
                    var self = this;
                    this.sdk = null;
                    var again = function() {
                        try { if (typeof self._startSdk === 'function') self._startSdk(); } catch (e) { /* noop */ }
                    };
                    var stop = function() {
                        var stopped = null;
                        try {
                            if (typeof old.destroy === 'function') stopped = old.destroy();
                        } catch (e) { /* the SDK must never break the store */ }
                        if (stopped && typeof stopped.then === 'function') stopped.then(again, again); else again();
                    };
                    var cleared = null;
                    try {
                        if (typeof old.reset === 'function') cleared = old.reset();
                    } catch (e) { /* the SDK must never break the store */ }
                    if (cleared && typeof cleared.then === 'function') cleared.then(stop, stop); else stop();
                },

                // 1.6.26 (D299): while who-is-this-browser is being settled (a
                // sign-in state change, or a visitor id bound to a customer),
                // page events wait, so the first page after a log in is not
                // sent under the previous person's visitor id. Released when
                // settled, after HOLD_MS at the latest, and on leaving the page.
                HOLD_MS: 4000,
                _holding: false,
                _held: [],
                _settled: false,
                _settledWaiters: [],
                _hold: function() {
                    var self = this;
                    if (self._holding || self._settled) return;
                    self._holding = true;
                    self._holdTimer = setTimeout(function() { self._settle(); }, self.HOLD_MS);
                    try {
                        window.addEventListener('pagehide', function() { self._settle(); });
                    } catch (e) { /* noop */ }
                },
                _settle: function() {
                    if (this._settled) return;
                    this._settled = true;
                    this._holding = false;
                    if (this._holdTimer) clearTimeout(this._holdTimer);
                    var held = this._held;
                    this._held = [];
                    for (var i = 0; i < held.length; i++) this._send(held[i]);
                    var waiters = this._settledWaiters;
                    this._settledWaiters = [];
                    for (var j = 0; j < waiters.length; j++) {
                        try { waiters[j](); } catch (e) { /* noop */ }
                    }
                },
                _whenSettled: function(cb) {
                    if (this._settled) { cb(); } else { this._settledWaiters.push(cb); }
                },

                // Track an event — same wire shape as the Magento snippet:
                // POST {eventType, timestamp, clientId, storeDomain, sdkKey, data}
                // to config.eventsEndpoint via sendBeacon (string body → text/plain,
                // no CORS preflight) with an XHR fallback.
                track: function(event, data) {
                    try {
                        if (this._mirror) this._mirror.event(event, data, data && data.event_id);
                        var payload = {
                            eventType: event,
                            timestamp: new Date().toISOString(),
                            storeDomain: window.location.hostname,
                            sdkKey: config.sdkKey,
                            data: Object.assign({
                                // jr_t is already out of the address bar
                                // (1.6.44); this covers a browser where
                                // replaceState failed.
                                url: this._withoutClickToken(window.location.href),
                                referrer: this._withoutClickToken(document.referrer),
                                title: document.title,
                                utm: this._getUtm()
                            }, data || {})
                        };
                        // Held while the identity settles: sent then, under
                        // the visitor id that is current at that point.
                        if (this._holding) {
                            this._held.push(payload);
                            return;
                        }
                        this._send(payload);
                    } catch (e) { /* tracking must never break the store */ }
                },

                _send: function(payload) {
                    try {
                        payload.clientId = this.getClientId();
                        var body = JSON.stringify(payload);
                        if (navigator.sendBeacon) {
                            navigator.sendBeacon(config.eventsEndpoint, body);
                        } else {
                            var xhr = new XMLHttpRequest();
                            xhr.open('POST', config.eventsEndpoint, true);
                            xhr.setRequestHeader('Content-Type', 'application/json');
                            xhr.send(body);
                        }
                    } catch (e) { /* tracking must never break the store */ }
                },

                // Identify a user by email (traits: firstName / lastName when known).
                // source (1.6.33, D332): 'checkout' for the checkout's own email
                // field, 'form' for any other email field; none for the
                // remembered email re-sent on a page view. Only a checkout
                // email is provisional in Joryio (a typo there is corrected);
                // a form email never withdraws another.
                identify: function(email, traits, source) {
                    var self = this;
                    if (!email || !this._isValidEmail(email)) return;
                    // 1.6.21: a GUEST's email only. A signed-in customer is
                    // identified by the signed proof alone: an email identify
                    // from their browser made a second contact holding their
                    // visit (owner QA 2026-11-01). Until the visitor check
                    // has answered, the email waits for it.
                    if (!this._visitor) {
                        this._whenVisitorKnown(function() { self.identify(email, traits, source); });
                        return;
                    }
                    if (this._visitor.loggedIn) return;
                    email = email.trim();
                    var data = { email: email };
                    traits = traits || {};
                    if (traits.firstName) data.firstName = String(traits.firstName).slice(0, 100);
                    if (traits.lastName) data.lastName = String(traits.lastName).slice(0, 100);
                    if (source === 'checkout' || source === 'form') data.source = source;
                    // The same email again in this tab (every page view reads the
                    // cookie) is sent once, unless it now has a name.
                    var mark = email.toLowerCase() + '|' + (data.firstName || '') + '|' + (data.lastName || '');
                    try {
                        if (sessionStorage.getItem('joryio_identified') === mark) return;
                        sessionStorage.setItem('joryio_identified', mark);
                    } catch (e) { /* storage blocked: send */ }

                    // Store in cookie for persistence
                    this._setCookie('joryio_email', email, 30);

                    // Link the anonymous clientId in the tracking pipeline...
                    this.track('identify', data);

                    // ...and link the server-side cart session via admin-ajax.
                    this._sendIdentity(email, data);
                },

                // Set UTM parameters
                setUTM: function(utms) {
                    var params = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];
                    for (var i = 0; i < params.length; i++) {
                        if (utms[params[i]]) {
                            this._setCookie('joryio_' + params[i], utms[params[i]], 30);
                        }
                    }
                },

                // Internal: Read stored UTM cookies
                _getUtm: function() {
                    return {
                        source: this._getCookie('joryio_utm_source'),
                        medium: this._getCookie('joryio_utm_medium'),
                        campaign: this._getCookie('joryio_utm_campaign'),
                        term: this._getCookie('joryio_utm_term'),
                        content: this._getCookie('joryio_utm_content')
                    };
                },

                // Internal (1.6.35, WordPress.org review): a storefront
                // admin-ajax call with the X-Joryio header (a cross-site call
                // becomes a refused preflight) and the storefront nonce. The
                // nonce is never in the (cacheable) page: it is asked for with
                // an uncached call the first time this page needs one, and
                // asked for again once when WordPress refuses it (403: a
                // guest's nonce changes when WooCommerce starts their session).
                // onload(xhr) with the answer, onerror() when there is none.
                _nonce: null,
                _ajax: function(fields, onload, onerror, retried) {
                    var self = this;
                    var fail = function() { if (onerror) onerror(); };
                    var post = function(body, done) {
                        var xhr = new XMLHttpRequest();
                        xhr.open('POST', config.ajaxUrl, true);
                        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
                        xhr.setRequestHeader('X-Joryio', '1');
                        xhr.onload = function() { done(xhr); };
                        xhr.onerror = fail;
                        xhr.send(body);
                    };
                    var send = function(token) {
                        var parts = [];
                        for (var k in fields) {
                            if (Object.prototype.hasOwnProperty.call(fields, k) && fields[k] !== null && fields[k] !== undefined && fields[k] !== '') {
                                parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(String(fields[k])));
                            }
                        }
                        parts.push('nonce=' + encodeURIComponent(token));
                        post(parts.join('&'), function(xhr) {
                            if (xhr.status === 403 && !retried) {
                                self._nonce = null;
                                self._ajax(fields, onload, onerror, true);
                                return;
                            }
                            if (onload) onload(xhr);
                        });
                    };
                    try {
                        if (self._nonce) return send(self._nonce);
                        post('action=joryio_storefront_nonce', function(xhr) {
                            var token = '';
                            try {
                                var res = JSON.parse(xhr.responseText);
                                token = (res && res.success && res.data && res.data.nonce) || '';
                            } catch (e) { /* noop */ }
                            if (!token) return fail();
                            self._nonce = String(token);
                            send(self._nonce);
                        });
                    } catch (e) { fail(); }
                },

                // Internal: Send identity (joryio_identify, with the nonce).
                _sendIdentity: function(email, data) {
                    try {
                        this._ajax({
                            action: 'joryio_identify',
                            email: email,
                            vid: this.getClientId(),
                            first_name: data && data.firstName,
                            last_name: data && data.lastName,
                            source: data && data.source
                        });
                    } catch (e) { /* tracking must never break the store */ }
                },

                // Who is signed in, once the visitor check has answered:
                // null until then, else { loggedIn, customerRef }.
                _visitor: null,
                _visitorWaiters: [],
                _whenVisitorKnown: function(cb) {
                    if (this._visitor) { cb(this._visitor); } else { this._visitorWaiters.push(cb); }
                },
                _setVisitor: function(v) {
                    if (this._visitor) return;
                    this._visitor = v;
                    var waiters = this._visitorWaiters;
                    this._visitorWaiters = [];
                    for (var i = 0; i < waiters.length; i++) {
                        try { waiters[i](v); } catch (e) { /* noop */ }
                    }
                },

                // Internal (1.6.19): who is signed in - asked with an
                // uncached AJAX call, never printed into the (cacheable) page.
                // 1.6.21: a remembered answer is keyed by the plugin's
                // sign-in cookie (config.loginCookie: a new random value on
                // every log in, removed on log out), so a guest who logs in
                // in the same tab is asked again (1.6.19 asked once per tab
                // and never sent that customer's proof). Remembered: a guest,
                // and a customer whose proof this visitor id already sent.
                _checkVisitor: function() {
                    var self = this;
                    var signIn = self._getCookie(config.loginCookie) || '';
                    var vid = self.getClientId();
                    try {
                        var known = JSON.parse(sessionStorage.getItem('joryio_visitor') || 'null');
                        if (known && known.signIn === signIn) {
                            if (known.loggedIn === false) {
                                self._setVisitor({ loggedIn: false });
                                self._settle();
                                return;
                            }
                            if (known.customerRef && localStorage.getItem('joryio_identified_customer') === known.customerRef + ':' + vid) {
                                self._setVisitor({ loggedIn: true, customerRef: known.customerRef });
                                self._settle();
                                return;
                            }
                        }
                    } catch (e) { /* storage blocked: ask */ }
                    var remember = function(v) {
                        try {
                            sessionStorage.setItem('joryio_visitor', JSON.stringify({ signIn: signIn, loggedIn: v.loggedIn, customerRef: v.customerRef || null }));
                        } catch (e) { /* noop */ }
                    };
                    try {
                        var xhr = new XMLHttpRequest();
                        xhr.open('POST', config.ajaxUrl, true);
                        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
                        xhr.setRequestHeader('X-Joryio', '1');
                        xhr.onload = function() {
                            var v = null;
                            try {
                                var res = JSON.parse(xhr.responseText);
                                v = res && res.success && res.data;
                            } catch (e) { /* noop */ }
                            if (v && v.loggedIn && v.customerRef) {
                                var ref = String(v.customerRef);
                                // 1.6.26 (D299): this visitor id was proven for
                                // ANOTHER customer: that person's id is not
                                // this one's - start a new visitor.
                                var owner = self._vidOwner();
                                if (owner !== null && owner !== ref) self._resetIdentity();
                                remember({ loggedIn: true, customerRef: ref });
                                self._setVisitor({ loggedIn: true, customerRef: ref });
                                self._signedInIdentify(ref, v.email || null, function() { self._settle(); });
                            } else if (v && v.loggedIn === false) {
                                // 1.6.26 (D299): signed out (or the sign-in
                                // expired) on a browser whose visitor id was a
                                // customer's: the next person starts anonymous.
                                if (self._vidOwner() !== null) self._resetIdentity();
                                remember({ loggedIn: false });
                                self._setVisitor({ loggedIn: false });
                                self._settle();
                            } else {
                                // No answer: not remembered (asked again on the
                                // next page); a typed email is a guest's, as before.
                                self._setVisitor({ loggedIn: false, unknown: true });
                                self._settle();
                            }
                        };
                        xhr.onerror = function() { self._setVisitor({ loggedIn: false, unknown: true }); self._settle(); };
                        xhr.send('action=joryio_visitor');
                    } catch (e) {
                        self._setVisitor({ loggedIn: false, unknown: true });
                        self._settle();
                    }
                },

                // Internal (1.6.6+): fetch the plugin's signed proof of the
                // logged-in customer (admin-ajax, logged-in only, no-store)
                // and send it with the identify, once per customer per
                // visitor id. 1.6.21: without a proof (no API key saved, the
                // customer not in Joryio yet, an error) NOTHING is sent and
                // the next page asks again, up to PROOF_TRIES times per tab.
                // The old fallback, a plain email identify, made a second
                // contact holding the customer's visit (owner QA 2026-11-01).
                //
                // 1.6.26 (D299): the identify goes by XHR, not a beacon, and
                // its answer is read: `visitor: 'rotate'` means this visitor id
                // belongs to another identified person (a shared browser).
                // Nothing was recorded for them; the snippet starts a new
                // visitor id and asks for a proof bound to it, once per page.
                // `done` runs when this is settled, whatever the outcome.
                PROOF_TRIES: 3,
                _rotated: false,
                _signedInIdentify: function(customerRef, email, done) {
                    var self = this;
                    var finish = function() { if (done) { var d = done; done = null; d(); } };
                    var vid = self.getClientId();
                    // Storage blocked: the shared 'jry_anon' cannot be proven.
                    if (vid === 'jry_anon') return finish();
                    var marker = customerRef + ':' + vid;
                    var tries = 0;
                    try {
                        if (localStorage.getItem('joryio_identified_customer') === marker) return finish();
                        tries = parseInt(sessionStorage.getItem('joryio_proof_tries') || '0', 10) || 0;
                        if (tries >= self.PROOF_TRIES) return finish();
                        sessionStorage.setItem('joryio_proof_tries', String(tries + 1));
                    } catch (e) { /* storage blocked: ask anyway */ }
                    try {
                        self._ajax({ action: 'joryio_customer_proof', vid: vid }, function(xhr) {
                            var proof = null;
                            try {
                                var res = JSON.parse(xhr.responseText);
                                proof = res && res.success && res.data && res.data.proof;
                            } catch (e) { /* noop */ }
                            if (typeof proof !== 'string' || proof.split('.').length !== 5) return finish();
                            try {
                                localStorage.setItem('joryio_identified_customer', marker);
                                sessionStorage.removeItem('joryio_proof_tries');
                            } catch (e) { /* noop */ }
                            var data = { source: 'login', customerProof: proof };
                            if (email && self._isValidEmail(email)) data.email = String(email).trim();
                            self._sendProofIdentify(data, vid, function(rotate) {
                                if (rotate && !self._rotated) {
                                    self._rotated = true;
                                    self._resetIdentity(true);
                                    self._signedInIdentify(customerRef, email, finish);
                                    return;
                                }
                                finish();
                            });
                        }, finish);
                    } catch (e) { finish(); /* asked again on the next page */ }
                },

                // Internal (1.6.26, D299): the signed-in identify, by XHR so
                // the answer can be read (a string body is text/plain, as a
                // beacon's: no CORS preflight). cb(true) when Joryio answers
                // that the visitor id belongs to another identified person.
                _sendProofIdentify: function(data, vid, cb) {
                    var payload = {
                        eventType: 'identify',
                        timestamp: new Date().toISOString(),
                        clientId: vid,
                        storeDomain: window.location.hostname,
                        sdkKey: config.sdkKey,
                        data: Object.assign({
                            url: this._withoutClickToken(window.location.href),
                            referrer: this._withoutClickToken(document.referrer),
                            title: document.title,
                            utm: this._getUtm()
                        }, data)
                    };
                    try {
                        var xhr = new XMLHttpRequest();
                        xhr.open('POST', config.eventsEndpoint, true);
                        var self = this;
                        xhr.onload = function() {
                            var rotate = false;
                            try {
                                var res = JSON.parse(xhr.responseText);
                                rotate = !!(res && res.visitor === 'rotate');
                                // 1.6.42 (D383): a verified sign-in answers with
                                // this visitor's storefront identity token.
                                if (!rotate && res && typeof res.identityToken === 'string') self._keepSfToken(vid, res.identityToken);
                            } catch (e) { /* noop */ }
                            cb(rotate);
                        };
                        xhr.onerror = function() { cb(false); };
                        xhr.send(JSON.stringify(payload));
                    } catch (e) {
                        cb(false);
                    }
                },

                // 1.6.42 (D383): the storefront identity token - a short-lived
                // token JORYIO signs for a signed-in customer's visitor id, so
                // the web SDK's requests say "the store vouched for this
                // visitor". Never in the page HTML (a page cache would serve it
                // to anyone): it arrives in the answer to the signed-in
                // identify or to a fresh proof exchange (both no-store), and is
                // kept in this tab's sessionStorage, bound to its visitor id.
                // Dropped on log out / another customer (_resetIdentity).
                _keepSfToken: function(vid, token) {
                    var exp = 0;
                    try {
                        var part = String(token).split('.')[1].replace(/-/g, '+').replace(/_/g, '/');
                        exp = (JSON.parse(atob(part)).exp || 0) * 1000;
                    } catch (e) { return; }
                    if (!exp) return;
                    try { sessionStorage.setItem('joryio_sf_token', JSON.stringify({ vid: vid, token: token, exp: exp })); } catch (e) { /* noop */ }
                    this._sfToken = { vid: vid, token: token, exp: exp };
                    if (this.sdk && typeof this.sdk.setStorefrontIdentityToken === 'function') {
                        try { this.sdk.setStorefrontIdentityToken(token); } catch (e) { /* the SDK must never break the store */ }
                    }
                },
                // The kept token for THIS visitor id, unless it expires within a minute.
                _sfTokenFor: function(vid) {
                    var t = this._sfToken;
                    if (!t) {
                        try { t = JSON.parse(sessionStorage.getItem('joryio_sf_token') || 'null'); } catch (e) { t = null; }
                    }
                    if (!t || t.vid !== vid || !t.token || !(t.exp > Date.now() + 60000)) return null;
                    return t.token;
                },
                // A fresh token: a new single-use customer proof (the logged-in
                // only, no-store admin-ajax call) exchanged at Joryio. Only for
                // a visitor id this browser proved for the signed-in customer.
                // cb(token or null). At most once a minute when it fails.
                _sfTokenFailedAt: 0,
                _fetchSfToken: function(cb) {
                    var self = this;
                    var done = function(t) { if (cb) { var c = cb; cb = null; c(t); } };
                    var vid = self.getClientId();
                    if (vid === 'jry_anon' || self._vidOwner() === null || !config.identityTokenEndpoint) return done(null);
                    if (Date.now() - self._sfTokenFailedAt < 60000) return done(null);
                    var failed = function() { self._sfTokenFailedAt = Date.now(); done(null); };
                    try {
                        self._ajax({ action: 'joryio_customer_proof', vid: vid }, function(xhr) {
                            var proof = null;
                            try {
                                var res = JSON.parse(xhr.responseText);
                                proof = res && res.success && res.data && res.data.proof;
                            } catch (e) { /* noop */ }
                            if (typeof proof !== 'string') return failed();
                            var x = new XMLHttpRequest();
                            x.open('POST', config.identityTokenEndpoint, true);
                            x.setRequestHeader('Content-Type', 'application/json');
                            x.setRequestHeader('X-SDK-Key', config.sdkKey);
                            x.onload = function() {
                                var token = null;
                                try {
                                    var r = JSON.parse(x.responseText);
                                    token = r && r.success && typeof r.identityToken === 'string' ? r.identityToken : null;
                                } catch (e) { /* noop */ }
                                // The visitor changed meanwhile (log out): not theirs.
                                if (!token || self.getClientId() !== vid) return failed();
                                self._keepSfToken(vid, token);
                                done(token);
                            };
                            x.onerror = failed;
                            x.send(JSON.stringify({ proof: proof, vid: vid, platform: 'woocommerce' }));
                        }, failed);
                    } catch (e) { failed(); }
                },

                // Internal: collect the events the server queued for this
                // visitor (add_to_cart) and send each one once. Only calls the
                // server when it set the pending cookie.
                _pulling: false,
                _pullPending: function() {
                    var self = this;
                    if (self._pulling || self._getCookie(config.pendingCookie) !== '1') return;
                    self._pulling = true;
                    try {
                        self._ajax({ action: 'joryio_pending_events' }, function(xhr) {
                            self._pulling = false;
                            try {
                                var res = JSON.parse(xhr.responseText);
                                self._fromServerEvents(res && res.data, false);
                            } catch (e) { /* noop */ }
                        }, function() { self._pulling = false; });
                    } catch (e) {
                        self._pulling = false;
                    }
                },

                // Internal: the server's answer to joryio_pending_events - the
                // cart as it stands (the page mirror's cart value) and the
                // queued events, each sent once with its event id (the server
                // drops a second copy with the same id). `cartChange`: a cart
                // removal / quantity change, mirrored as cart_updated.
                _fromServerEvents: function(data, cartChange) {
                    var self = this;
                    var cart = data && data.cart;
                    var changed = !!(cart && self._mirror && self._mirror.cart(cart.value, cart.currency));
                    var events = (data && data.events) || [];
                    var sent = 0;
                    for (var i = 0; i < events.length; i++) {
                        if (events[i] && events[i].eventId && self._once('joryio_ev_' + events[i].eventId)) {
                            self.track(events[i].eventType, Object.assign({}, events[i].data, { event_id: events[i].eventId }));
                            sent++;
                        }
                    }
                    if (cartChange && changed && !sent && self._mirror) self._mirror.event('cart_updated', {});
                },

                // Internal: the cart after a removal or quantity change (no
                // server event for those): the page mirror's cart_updated.
                _pullCart: function() {
                    var self = this;
                    try {
                        self._ajax({ action: 'joryio_pending_events' }, function(xhr) {
                            try { self._fromServerEvents((JSON.parse(xhr.responseText) || {}).data, true); } catch (e) { /* noop */ }
                        }, function() {});
                    } catch (e) { /* noop */ }
                },

                // Internal: true the first time a key is seen in this tab
                // session (the browser half of the dedupe rule).
                _once: function(key) {
                    try {
                        if (sessionStorage.getItem(key)) return false;
                        sessionStorage.setItem(key, '1');
                    } catch (e) { /* storage blocked: send rather than lose */ }
                    return true;
                },

                // Internal: the name typed on this checkout, classic
                // (billing_first_name) or block (billing-first_name /
                // shipping-first_name), if any.
                _checkoutName: function() {
                    var pick = function(ids) {
                        for (var i = 0; i < ids.length; i++) {
                            var el = document.getElementById(ids[i]);
                            if (el && el.value && String(el.value).trim()) return String(el.value).trim();
                        }
                        return '';
                    };
                    return {
                        firstName: pick(['billing_first_name', 'billing-first_name', 'shipping-first_name', 'shipping_first_name']),
                        lastName: pick(['billing_last_name', 'billing-last_name', 'shipping-last_name', 'shipping_last_name'])
                    };
                },

                // Internal (1.6.33, D332): whether an email field is the
                // checkout's own email field - the classic checkout's
                // #billing_email or the email field of the Checkout block
                // (#email inside the block) - on a checkout page with a cart.
                _isCheckoutEmailField: function(el) {
                    if (!config.checkout || !el) return false;
                    if (el.id === 'billing_email' || el.name === 'billing_email') return true;
                    try {
                        return !!(el.closest && el.closest('.wc-block-checkout, .wp-block-woocommerce-checkout'));
                    } catch (e) { return false; }
                },

                // Internal (1.6.33): the source an email field's identify carries.
                _emailSource: function(el) {
                    return this._isCheckoutEmailField(el) ? 'checkout' : 'form';
                },

                // Internal (1.6.44): click-link identity. Joryio's click
                // redirect adds `jr_t` to a message link: an opaque token
                // (base64url, valid 7 days) that attributes this browser's
                // visits (events only) to the contact the message was sent to. It is
                // a credential, so it is read ONCE, on the landing page,
                // before anything records the URL: taken out of the address
                // bar (history.replaceState - jr_cid / utm_* stay), kept in
                // this script's memory only (never in storage, a cookie or
                // an event) and sent to POST /api/v1/identify-link with the
                // visitor id - only for a GUEST: a signed-in customer is
                // identified by the signed proof, which always wins. The web
                // SDK, started later by this script, finds no jr_t: this
                // tracker is the one sender (Magento extension 1.4.32,
                // PrestaShop module 1.2.26 parity).
                // `url` without its jr_t parameter(s); every other byte unchanged.
                _withoutClickToken: function(url) {
                    try {
                        var s = String(url == null ? '' : url);
                        var hash = s.indexOf('#');
                        var frag = hash === -1 ? '' : s.slice(hash);
                        var base = hash === -1 ? s : s.slice(0, hash);
                        var q = base.indexOf('?');
                        if (q === -1) return s;
                        var pairs = base.slice(q + 1).split('&');
                        var kept = pairs.filter(function(pair) {
                            var name = pair.split('=')[0];
                            try { name = decodeURIComponent(name.replace(/\+/g, ' ')); } catch (e) { /* keep raw */ }
                            return name !== 'jr_t';
                        });
                        if (kept.length === pairs.length) return s;
                        return base.slice(0, q) + (kept.length ? '?' + kept.join('&') : '') + frag;
                    } catch (e) { return url; }
                },
                // The token, taken from the URL (null: none, or malformed).
                _takeClickToken: function() {
                    var token = null;
                    try {
                        var value = new URLSearchParams(window.location.search).get('jr_t');
                        if (value === null) return null;
                        token = /^[A-Za-z0-9_-]{16,512}$/.test(value) ? value : null;
                        var clean = this._withoutClickToken(window.location.href);
                        if (clean !== window.location.href && window.history && typeof window.history.replaceState === 'function') {
                            window.history.replaceState(window.history.state, '', clean);
                        }
                    } catch (e) { /* never break the store */ }
                    return token;
                },
                // A guest's token: sent once, with the visitor id current now.
                _sendClickToken: function(token) {
                    var vid = this.getClientId();
                    if (!token || !config.identifyLinkEndpoint || !vid || vid === 'jry_anon') return;
                    var body = JSON.stringify({ token: token, anonymousId: vid });
                    try {
                        if (window.fetch) {
                            window.fetch(config.identifyLinkEndpoint, {
                                method: 'POST',
                                body: body,
                                keepalive: true,
                                credentials: 'omit',
                                headers: { 'Content-Type': 'application/json', 'X-SDK-Key': config.sdkKey }
                            })['catch'](function() { /* noop */ });
                            return;
                        }
                        var xhr = new XMLHttpRequest();
                        xhr.open('POST', config.identifyLinkEndpoint, true);
                        xhr.setRequestHeader('Content-Type', 'application/json');
                        xhr.setRequestHeader('X-SDK-Key', config.sdkKey);
                        xhr.send(body);
                    } catch (e) { /* never break the store */ }
                },

                // Internal: Validate email
                _isValidEmail: function(email) {
                    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
                },

                // Internal: Set cookie
                _setCookie: function(name, value, days) {
                    var expires = '';
                    if (days) {
                        var date = new Date();
                        date.setTime(date.getTime() + (days * 24 * 60 * 60 * 1000));
                        expires = '; expires=' + date.toUTCString();
                    }
                    document.cookie = name + '=' + encodeURIComponent(value) + expires + '; path=/; SameSite=Lax';
                },

                // Internal: Get cookie
                _getCookie: function(name) {
                    var nameEQ = name + '=';
                    var ca = document.cookie.split(';');
                    for (var i = 0; i < ca.length; i++) {
                        var c = ca[i];
                        while (c.charAt(0) === ' ') c = c.substring(1, c.length);
                        if (c.indexOf(nameEQ) === 0) return decodeURIComponent(c.substring(nameEQ.length, c.length));
                    }
                    return null;
                }
            };
            window.joryio._mirror = window.joryio._mirror || joryioPageMirror(function() { return window.joryio.sdk; });

            // Initialize
            (function init() {
                // 1.6.26 (D299): the sign-in state this browser saw last
                // (config.loginCookie: a new random value on every log in,
                // removed on log out). Gone since: signed out - the visitor
                // id was the signed-in person's, so the next person on this
                // device starts anonymous. Changed, or this visitor id belongs
                // to a customer: page events wait until the visitor check
                // says who this is.
                // 1.6.44: first, before anything reads the URL - jr_t out of
                // the address bar, held in this closure only.
                var clickToken = joryio._takeClickToken();
                var signIn = joryio._getCookie(config.loginCookie) || '';
                var seen = null;
                try { seen = localStorage.getItem('joryio_li_seen'); } catch (e) { /* noop */ }
                if (seen && !signIn) joryio._resetIdentity();
                if (signIn !== (seen || '') || joryio._vidOwner() !== null) joryio._hold();
                try { localStorage.setItem('joryio_li_seen', signIn); } catch (e) { /* noop */ }

                // Track page view
                joryio.track('page_view', {
                    url: joryio._withoutClickToken(window.location.href),
                    title: document.title,
                    referrer: joryio._withoutClickToken(document.referrer)
                });

                // Capture UTM parameters
                var urlParams = new URLSearchParams(window.location.search);
                var utms = {};
                var utmParams = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];
                for (var i = 0; i < utmParams.length; i++) {
                    var value = urlParams.get(utmParams[i]);
                    if (value) utms[utmParams[i]] = value;
                }
                if (Object.keys(utms).length > 0) {
                    joryio.setUTM(utms);
                }
                // 1.6.11 (D219): Joryio's own click ids, read by the order
                // event (joryio_jr_cid / joryio_jr_jid). Any page, the cart
                // page a recovery link lands on included.
                var jrIds = { jr_cid: 'joryio_jr_cid', jr_jid: 'joryio_jr_jid' };
                for (var jrKey in jrIds) {
                    var jrVal = urlParams.get(jrKey);
                    if (jrVal && /^[A-Za-z0-9:+\/=_.\-]{1,512}$/.test(jrVal)) joryio._setCookie(jrIds[jrKey], jrVal, 30);
                }

                // Track product view
                if (config.product) {
                    joryio.track('product_viewed', config.product);
                }

                // Auto-capture email from forms. On a checkout (classic or
                // block) the name typed so far goes with it, and a name typed
                // after the email sends it again (once).
                // 1.6.33 (D332): each identify says where the email was typed -
                // 'checkout' (the checkout's email field) or 'form' (any other:
                // Contact Form 7, Elementor, a newsletter box) - as the
                // Magento and PrestaShop trackers do.
                document.addEventListener('change', function(e) {
                    var t = e.target || {};
                    if (t.type === 'email' && t.value) {
                        joryio.identify(t.value, config.checkout ? joryio._checkoutName() : null, joryio._emailSource(t));
                    } else if (config.checkout && /(^|[-_])(first|last)_?name$/i.test(t.id || t.name || '')) {
                        var typed = joryio._getCookie('joryio_email');
                        // A checkout entry only when the checkout's email field
                        // holds that email; else no source (not provisional).
                        var field = document.getElementById('billing_email') || document.getElementById('email');
                        var fromCheckout = !!(typed && field && joryio._isCheckoutEmailField(field)
                            && String(field.value || '').trim().toLowerCase() === typed.trim().toLowerCase());
                        if (typed) joryio.identify(typed, joryio._checkoutName(), fromCheckout ? 'checkout' : undefined);
                    }
                }, true);

                // Capture email from checkout billing field
                var billingEmail = document.getElementById('billing_email');
                if (billingEmail) {
                    billingEmail.addEventListener('blur', function() {
                        if (this.value) {
                            joryio.identify(this.value, joryio._checkoutName(), joryio._emailSource(this));
                        }
                    });
                }

                // Category page
                if (config.category) {
                    joryio.track('collection_viewed', config.category);
                }

                // Checkout (classic or block): once per cart contents per tab,
                // so a reload or a validation round trip is not a second start.
                if (config.checkout && joryio._once('joryio_cs_' + config.checkout.cartKey)) {
                    joryio.track('checkout_started', {
                        cartTotal: config.checkout.cartTotal,
                        itemCount: config.checkout.itemCount,
                        items: config.checkout.items,
                        product_ids: config.checkout.product_ids,
                        items_truncated: config.checkout.items_truncated,
                        currency: config.currency,
                        checkoutType: config.checkout.checkoutType
                    });
                }

                // add_to_cart is recorded on the server for every add (AJAX
                // button, form POST, Blocks / Store API) and collected here.
                // Collect now (covers the page reload after a form POST)...
                joryio._pullPending();
                // ...after the classic AJAX button...
                if (typeof jQuery !== 'undefined') {
                    jQuery(document.body).on('added_to_cart', function() { joryio._pullPending(); });
                    // Removals and quantity changes: the page mirror's cart value.
                    jQuery(document.body).on('removed_from_cart updated_wc_div updated_cart_totals', function() { joryio._pullCart(); });
                }
                // ...after a Blocks button / mini-cart...
                document.body.addEventListener('wc-blocks_added_to_cart', function() { joryio._pullPending(); });
                // ...and after any Store API add (Blocks product buttons use fetch).
                if (window.fetch) {
                    var originalFetch = window.fetch;
                    window.fetch = function(input) {
                        var result = originalFetch.apply(this, arguments);
                        try {
                            var url = typeof input === 'string' ? input : (input && input.url) || '';
                            try { url = decodeURIComponent(url); } catch (e) { /* keep raw */ }
                            if (url.indexOf('wc/store') !== -1 && (url.indexOf('add-item') !== -1 || url.indexOf('batch') !== -1)) {
                                result.then(function() { joryio._pullPending(); }, function() {});
                            } else if (url.indexOf('wc/store') !== -1 && (url.indexOf('remove-item') !== -1 || url.indexOf('update-item') !== -1)) {
                                result.then(function() { joryio._pullCart(); }, function() {});
                            }
                        } catch (e) { /* tracking must never break the store */ }
                        return result;
                    };
                }

                // Make sure the visitor id (and its cookie) exist before any
                // server-side identity path needs them.
                joryio.getClientId();
                // A signed-in customer goes through the signed proof (Joryio
                // joins the visitor to the contact holding the customer id,
                // never by email), asked for without the page saying who is
                // signed in. A guest's typed email lives in their own cookie.
                joryio._checkVisitor();
                // 1.6.44: the click-link token is sent for a guest only, once
                // the visitor check has answered (after a log out the visitor
                // id is already the new one). Signed in, or no answer: not sent.
                if (clickToken) {
                    joryio._whenVisitorKnown(function(v) {
                        if (v && v.loggedIn === false && !v.unknown) joryio._sendClickToken(clickToken);
                        clickToken = null;
                    });
                }
                var storedEmail = joryio._getCookie('joryio_email');
                if (storedEmail) {
                    joryio.identify(storedEmail);
                }
            })();

            // Joryio web SDK: in-app messages and web push. This tracker stays
            // the only sender of storefront events; the SDK shares its
            // anonymous id and sends no page views or Session Start (see
            // includes/class-joryio-web-sdk.php). window.joryio is this
            // tracker, so the SDK instance lives on window.joryio.sdk.
            // On a page with RequireJS (rare on WordPress, but a theme or
            // plugin can add it) the SDK file goes THROUGH RequireJS (1.6.8):
            // the SDK's UMD wrapper (1.3.2 and older) calls an anonymous
            // define() when the page has an AMD loader, and from a plain
            // script tag RequireJS binds it to whichever module loads next or
            // throws "Mismatched anonymous define() module" - it broke
            // Magento's checkout (owner QA 2026-10-26). Elsewhere a plain
            // script. Only from the hosted SDK host.
            var JORYIO_SDK_SRC = /^https:\/\/sdk\.joryio\.com\/[A-Za-z0-9._\/-]+\.js$/;
            var JORYIO_SDK_AMD_ID = 'joryio-web-sdk';
            joryio.loadSdkScript = function(src, onLoad) {
                var req = window.require;
                var def = window.define;
                if (typeof req === 'function' && typeof req.config === 'function' && typeof def === 'function' && def.amd) {
                    var paths = {};
                    paths[JORYIO_SDK_AMD_ID] = src.replace(/\.js$/, '');
                    req.config({ paths: paths });
                    req([JORYIO_SDK_AMD_ID], function() { onLoad(); }, function() {
                        try { if (typeof req.undef === 'function') req.undef(JORYIO_SDK_AMD_ID); } catch (e) { /* noop */ }
                    });
                    return 'requirejs';
                }
                var s = document.createElement('script');
                s.src = src;
                s.async = true;
                s.onload = onLoad;
                (document.head || document.documentElement).appendChild(s);
                return 'script';
            };
            (function loadWebSdk() {
                var web = config.webSdk;
                if (!web || typeof web.src !== 'string' || !JORYIO_SDK_SRC.test(web.src) || !web.init || joryio.sdk) return;
                // 1.6.26 (D299): started once the identity has settled, so it
                // starts with the visitor id that is this person's.
                // Started with the tracker's visitor id as its anonymousId (one
                // visitor, not two). 1.6.41: never with storage blocked - the
                // tracker's id is then the shared 'jry_anon', and an SDK given
                // no id makes up a new one on every page (one empty profile,
                // and a push permission report, per page view).
                joryio._startSdk = function() {
                    if (joryio.sdk || typeof window.Joryio !== 'function') return;
                    var id = joryio.getClientId();
                    if (!id || id === 'jry_anon') return;
                    var init = Object.assign({}, web.init);
                    init.anonymousId = id;
                    // 1.6.42 (D383): a signed-in customer's visitor id carries
                    // its storefront identity token, refreshed through a new
                    // proof when it runs out. A guest gets neither.
                    if (joryio._vidOwner() !== null) {
                        var sfToken = joryio._sfTokenFor(id);
                        if (sfToken) init.storefrontIdentityToken = sfToken;
                        init.storefrontIdentityTokenProvider = function() {
                            return new Promise(function(resolve) { joryio._fetchSfToken(resolve); });
                        };
                    }
                    joryio.sdk = new window.Joryio(init);
                    if (joryio._mirror) joryio._mirror.flush();
                };
                joryio._whenSettled(function() { try {
                    // Storage blocked: the script is not even loaded.
                    if (joryio.getClientId() === 'jry_anon') return;
                    joryio.loadSdkScript(web.src, function() {
                        try { joryio._startSdk(); } catch (e) { /* the SDK must never break the store */ }
                    });
                } catch (e) { /* noop */ } });
            })();
        })();
        <?php
        $joryio_script = (string) ob_get_clean();
        wp_print_inline_script_tag($joryio_script, array('id' => 'joryio-tracking-js'));
    }

    /**
     * The current cart's lines for checkout_started (1.6.50), in the shape
     * Joryio stores (Joryio_Storefront_Queue::cart_lines), or null when the
     * cart cannot be read. The product is the parent, the variation the
     * variant - the same ids Product Viewed and the order carry.
     *
     * @return array|null
     */
    private static function checkout_cart_lines() {
        $cart = WC()->cart;
        if (!$cart || !method_exists($cart, 'get_cart')) {
            return null;
        }
        $lines = array();
        foreach ((array) $cart->get_cart() as $item) {
            if (!is_array($item)) {
                continue;
            }
            $product = isset($item['data']) && is_object($item['data']) ? $item['data'] : null;
            $lines[] = array(
                'product_id' => isset($item['product_id']) ? $item['product_id'] : 0,
                'variation_id' => isset($item['variation_id']) ? $item['variation_id'] : 0,
                'quantity' => isset($item['quantity']) ? $item['quantity'] : 0,
                'name' => $product && method_exists($product, 'get_name') ? $product->get_name() : null,
                'price' => $product && method_exists($product, 'get_price') ? $product->get_price() : null,
                'sku' => $product && method_exists($product, 'get_sku') ? $product->get_sku() : null,
            );
        }
        return Joryio_Storefront_Queue::cart_lines($lines);
    }

    /**
     * 'block' or 'classic' on the checkout page, null elsewhere (including the
     * order-received and order-pay endpoints, which share the page).
     *
     * @return string|null
     */
    private function checkout_kind() {
        if (!function_exists('is_checkout')) {
            return null;
        }
        $has_block = function_exists('has_block') && has_block('woocommerce/checkout');
        if (!is_checkout() && !$has_block) {
            return null;
        }
        if (function_exists('is_wc_endpoint_url') && (is_wc_endpoint_url('order-received') || is_wc_endpoint_url('order-pay'))) {
            return null;
        }
        return $has_block ? 'block' : 'classic';
    }

    /**
     * woocommerce_add_to_cart: queue add_to_cart for the snippet to send.
     *
     * Fires once per add whatever the route (AJAX, form POST, Store API).
     * Re-adding a past order ("Order again") is not the shopper choosing a
     * product, so it is skipped.
     *
     * @param string $cart_item_key
     * @param int    $product_id
     * @param int    $quantity
     * @param int    $variation_id
     */
    public function queue_add_to_cart($cart_item_key, $product_id, $quantity, $variation_id = 0) {
        try {
            if (!get_option('joryio_inject_tracking', true) || !function_exists('WC') || !WC()->session) {
                return;
            }
            if (isset($_GET['order_again'])) { // phpcs:ignore WordPress.Security.NonceVerification
                return;
            }
            $product = wc_get_product($variation_id ? $variation_id : $product_id);
            if (!$product) {
                return;
            }

            $event = Joryio_Storefront_Queue::add_to_cart_event(array(
                'event_id' => wp_generate_uuid4(),
                'product_id' => $product_id,
                'variation_id' => $variation_id,
                'quantity' => $quantity,
                'price' => $product->get_price(),
                'currency' => get_woocommerce_currency(),
                'name' => $product->get_name(),
                'sku' => $product->get_sku(),
                'in_stock' => $product->is_in_stock(),
                'stock_status' => $product->get_stock_status(),
            ));

            WC()->session->set(
                self::PENDING_KEY,
                Joryio_Storefront_Queue::enqueue(WC()->session->get(self::PENDING_KEY), $event)
            );
            if (!headers_sent()) {
                wc_setcookie(self::PENDING_COOKIE, '1', 0, is_ssl(), false);
            }
        } catch (\Throwable $e) {
            // Tracking must never break adding to the cart.
        }
    }

    /**
     * Is this a storefront call from the snippet: the X-Joryio header, which
     * a cross-site request cannot send without a preflight WordPress refuses.
     *
     * @return bool
     */
    private static function is_snippet_call() {
        return isset($_SERVER['HTTP_X_JORYIO']) && sanitize_text_field(wp_unslash($_SERVER['HTTP_X_JORYIO'])) === '1';
    }

    /**
     * The storefront nonce (STOREFRONT_NONCE) the snippet sent, checked.
     * Refuses with 403, which makes the snippet fetch a fresh nonce once
     * (a guest's nonce changes when WooCommerce starts their session).
     */
    private static function require_storefront_nonce() {
        if (!check_ajax_referer(self::STOREFRONT_NONCE, 'nonce', false)) {
            wp_send_json_error(array('reason' => 'nonce'), 403);
        }
    }

    /**
     * AJAX (1.6.35): a fresh storefront nonce for the snippet. Public by
     * design - the page is cacheable, so the nonce cannot be printed into it;
     * this uncached answer is readable only by the store's own pages (the
     * X-Joryio header makes a cross-site call a refused preflight, and there
     * are no CORS headers). Reads nothing, changes nothing.
     */
    public function ajax_storefront_nonce() {
        nocache_headers();
        if (!self::is_snippet_call()) {
            wp_send_json_error(null, 400);
        }
        wp_send_json_success(array('nonce' => wp_create_nonce(self::STOREFRONT_NONCE)));
    }

    /**
     * AJAX: hand the caller's own queued events to the snippet, once.
     *
     * Public by design (no capability: the caller is a shopper). It only
     * reads and empties the caller's OWN WooCommerce session; 1.6.35: with
     * the X-Joryio header and the storefront nonce.
     */
    public function ajax_pending_events() {
        nocache_headers();
        if (!self::is_snippet_call()) {
            wp_send_json_error(null, 400);
        }
        self::require_storefront_nonce();
        $events = array();
        if (function_exists('WC') && WC()->session) {
            $events = Joryio_Storefront_Queue::clean(WC()->session->get(self::PENDING_KEY));
            if (!empty($events)) {
                WC()->session->set(self::PENDING_KEY, null);
            }
        }
        if (!headers_sent()) {
            wc_setcookie(self::PENDING_COOKIE, '', time() - HOUR_IN_SECONDS, is_ssl(), false);
        }
        wp_send_json_success(array('events' => $events, 'cart' => self::page_cart()));
    }

    /**
     * The cart as it stands, for the storefront page mirror (the web SDK's
     * cart value: progress bars, event trigger conditions on cart_value).
     * value = the items subtotal, the figure the store's cart sync sends.
     *
     * @return array|null
     */
    public static function page_cart() {
        if (!function_exists('WC') || !WC()->cart) {
            return null;
        }
        return array(
            'value' => (float) WC()->cart->get_subtotal(),
            'currency' => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : null,
        );
    }

    /**
     * AJAX (logged-in users only): a single-use signed proof of the current
     * user's customer id for the storefront identify (Joryio_Customer_Proof).
     * The custom header makes a cross-site call a preflighted one (refused:
     * no CORS headers), and the answer is never cached. 1.6.35: and the
     * storefront nonce. No capability beyond being signed in: the proof only
     * names the caller themself, for their own visitor id.
     */
    public function ajax_customer_proof() {
        nocache_headers();
        if (!self::is_snippet_call() || !is_user_logged_in()) {
            wp_send_json_error(null, 400);
        }
        self::require_storefront_nonce();
        // 1.6.21: each refusal says why (the browser console showed only
        // "404", owner QA 2026-11-01). None of them is a secret.
        //
        // No API key saved (a Save Changes in plugin 1.6.18 or older erased
        // it while the page still said Connected): the proof is signed with
        // the key, so there is none until the store reconnects.
        $api_key = (string) joryio()->get_api_key();
        if ($api_key === '') {
            wp_send_json_error(array('reason' => 'no_api_key'), 503);
        }
        // Bound to the visitor id the storefront script sends (its own
        // joryio_client_id): a proof is useless with any other visitor id.
        $vid = isset($_POST['vid']) ? sanitize_text_field(wp_unslash($_POST['vid'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in require_storefront_nonce() above
        if (!Joryio_Customer_Proof::is_visitor_id($vid)) {
            wp_send_json_error(array('reason' => 'visitor_id'), 400);
        }
        $user_id = get_current_user_id();
        // Joryio joins the visitor to the contact holding this customer id,
        // so the customer must be there first: a customer Joryio was never
        // told about (created in wp-admin before 1.6.21, or its event lost)
        // is sent now, once. Not there yet: no proof, the snippet asks again.
        if (!joryio()->events->ensure_customer_synced($user_id)) {
            wp_send_json_error(array('reason' => 'customer_not_synced'), 503);
        }
        $proof = Joryio_Customer_Proof::issue($api_key, 'woocommerce', $user_id, $vid, time());
        if ($proof === null) {
            wp_send_json_error(array('reason' => 'unavailable'), 503);
        }
        wp_send_json_success(array('proof' => $proof));
    }

    /**
     * AJAX (1.6.19): who is signed in, for the snippet - the answer the page
     * used to carry inline (and a page cache could hand to anyone). Never
     * cached; a guest gets loggedIn false and nothing else. Read-only and
     * only about the caller themself, so no nonce or capability: the X-Joryio
     * header keeps another site from reading it.
     */
    public function ajax_visitor() {
        nocache_headers();
        if (!self::is_snippet_call()) {
            wp_send_json_error(null, 400);
        }
        if (!is_user_logged_in()) {
            wp_send_json_success(array('loggedIn' => false));
        }
        $user = wp_get_current_user();
        wp_send_json_success(array(
            'loggedIn' => true,
            'customerRef' => (string) get_current_user_id(),
            'email' => $user && !empty($user->user_email) ? $user->user_email : null,
        ));
    }

    /**
     * AJAX: Identify customer
     */
    public function ajax_identify() {
        nocache_headers();
        // Public by design: a guest typing their email has no capability to
        // check. 1.6.19: the X-Joryio header - a custom header makes a
        // cross-site request a preflighted one, which is refused, so another
        // site cannot set an email on this visitor. 1.6.35 (WordPress.org
        // review): and the storefront nonce, fetched uncached by the snippet
        // (a nonce printed into a cached page would go stale).
        if (!self::is_snippet_call()) {
            wp_send_json_error(null, 400);
        }
        self::require_storefront_nonce();

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in require_storefront_nonce() above
        $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));

        if (empty($email) || !is_email($email)) {
            wp_send_json_error(array('message' => 'Invalid email'));
        }

        // Derive the session from the caller's OWN WooCommerce/cookie session,
        // never from client input. The nonce is shared across all logged-out
        // visitors, so trusting $_POST['session_id'] would let an attacker write
        // an email onto any other visitor's cart (IDOR / cross-session spoofing).
        $session_id = joryio()->cart->get_session_id();

        if (empty($session_id)) {
            wp_send_json_error(array('message' => 'Invalid session'));
        }

        // Update cart with email
        joryio()->cart->update_cart_email($session_id, $email);

        // Store in WooCommerce session
        if (function_exists('WC') && WC()->session) {
            $customer = WC()->session->get('customer', array());
            $customer['email'] = $email;
            WC()->session->set('customer', $customer);
        }

        // Send identity event to Joryio, with the visitor whose storefront
        // events Joryio already has, and the checkout name when typed.
        // 1.6.33 (D332): the tracker says where the email was typed; only
        // the checkout's own email field is 'checkout', anything else 'form'.
        $source = isset($_POST['source']) && sanitize_key(wp_unslash($_POST['source'])) === 'checkout' ? 'checkout' : 'form';
        joryio()->events->send_identity_event($session_id, $email, self::identity_extra(array(
            'source' => $source,
            'page' => wp_get_referer(),
            'firstName' => isset($_POST['first_name']) ? sanitize_text_field(wp_unslash($_POST['first_name'])) : '',
            'lastName' => isset($_POST['last_name']) ? sanitize_text_field(wp_unslash($_POST['last_name'])) : '',
        ), self::guest_visitor_id()));
        // phpcs:enable

        wp_send_json_success(array('message' => 'Identity captured'));
    }

    /**
     * Capture email from checkout form
     *
     * @param string $post_data Checkout post data
     */
    public function capture_checkout_email($post_data) {
        parse_str($post_data, $data);

        if (!empty($data['billing_email'])) {
            $email = sanitize_email($data['billing_email']);
            $session_id = joryio()->cart->get_session_id();

            // Update cart with email
            joryio()->cart->update_cart_email($session_id, $email);

            // Send identity event
            joryio()->events->send_identity_event($session_id, $email, self::identity_extra(array(
                'source' => 'checkout',
                'firstName' => sanitize_text_field($data['billing_first_name'] ?? ''),
                'lastName' => sanitize_text_field($data['billing_last_name'] ?? ''),
                'phone' => sanitize_text_field($data['billing_phone'] ?? ''),
            ), self::guest_visitor_id()));
        }
    }

    /**
     * 1.6.19: the block checkout's customer update (Store API
     * cart/update-customer, sent as the shopper fills the form): the same
     * identity event as the classic checkout's update_order_review - email,
     * name, phone and the visitor id - once per change of those values.
     *
     * @param WC_Customer $customer
     */
    public function capture_block_checkout_customer($customer) {
        try {
            if (!is_object($customer) || !method_exists($customer, 'get_billing_email')) {
                return;
            }
            $email = sanitize_email((string) $customer->get_billing_email());
            if ($email === '' || !is_email($email)) {
                return;
            }
            $extra = self::identity_extra(array(
                'source' => 'checkout',
                'firstName' => sanitize_text_field((string) $customer->get_billing_first_name()),
                'lastName' => sanitize_text_field((string) $customer->get_billing_last_name()),
                'phone' => sanitize_text_field((string) $customer->get_billing_phone()),
            ), self::guest_visitor_id());
            // The Store API sends the customer on every field change: report
            // only a change of what Joryio is told.
            $fingerprint = md5(wp_json_encode(array($email, $extra)));
            if (function_exists('WC') && WC()->session) {
                if (WC()->session->get('joryio_identity_sent') === $fingerprint) {
                    return;
                }
                WC()->session->set('joryio_identity_sent', $fingerprint);
            }
            $session_id = joryio()->cart->get_session_id();
            joryio()->cart->update_cart_email($session_id, $email);
            joryio()->events->send_identity_event($session_id, $email, $extra);
        } catch (\Throwable $e) {
            // Tracking must never break the checkout.
        }
    }

    /**
     * The browser's anonymous visitor id from its own cookie (VISITOR_COOKIE),
     * or '' when absent or not one the snippet makes.
     *
     * @param array|null $cookies Defaults to $_COOKIE.
     * @return string
     */
    public static function visitor_id($cookies = null) {
        $cookies = $cookies === null ? $_COOKIE : $cookies;
        $vid = isset($cookies[self::VISITOR_COOKIE]) ? (string) $cookies[self::VISITOR_COOKIE] : '';
        return preg_match('/^jry_[A-Za-z0-9_-]{8,64}$/', $vid) ? $vid : '';
    }

    /**
     * The visitor id for a GUEST's identity event only. A signed-in customer
     * is joined by the signed proof, never by an email on the visitor
     * (owner 2026-10-25), so their events carry none.
     *
     * @return string
     */
    public static function guest_visitor_id() {
        return function_exists('is_user_logged_in') && is_user_logged_in() ? '' : self::visitor_id();
    }

    /**
     * An identity event's optional fields: the empty ones dropped (an empty
     * name never blanks a saved one), the visitor id as anonymousId.
     *
     * @param array $extra
     * @param string $visitor_id
     * @return array
     */
    public static function identity_extra(array $extra, $visitor_id) {
        $out = array();
        foreach ($extra as $key => $value) {
            if (is_string($value) ? trim($value) !== '' : $value !== null) {
                $out[$key] = is_string($value) ? trim($value) : $value;
            }
        }
        if ($visitor_id !== '') {
            $out['anonymousId'] = $visitor_id;
        }
        return $out;
    }

    /**
     * On user registration
     *
     * @param int $user_id User ID
     */
    public function on_user_register($user_id) {
        $user = get_user_by('id', $user_id);
        if (!$user || empty($user->user_email)) {
            return;
        }
        // 1.6.21: a user created by someone else (an admin in wp-admin, a
        // shop manager) is not this browser's shopper: their email must not
        // go onto the admin's own store session. The customer itself reaches
        // Joryio through the customer sync (Joryio_Events::on_user_registered).
        $current = (int) get_current_user_id();
        if ($current !== 0 && $current !== (int) $user_id) {
            return;
        }

        $session_id = joryio()->cart->get_session_id();

        // Update cart with email
        joryio()->cart->update_cart_email($session_id, $user->user_email);

        // Send identity event
        joryio()->events->send_identity_event($session_id, $user->user_email, array(
            'source' => 'registration',
            'userId' => $user_id,
            'firstName' => $user->first_name,
            'lastName' => $user->last_name,
        ));
    }

    /**
     * On user login
     *
     * @param string $user_login Username
     * @param WP_User $user User object
     */
    public function on_user_login($user_login, $user) {
        if (empty($user->user_email)) {
            return;
        }

        $session_id = joryio()->cart->get_session_id();

        // Update cart with email
        joryio()->cart->update_cart_email($session_id, $user->user_email);

        // Send identity event
        joryio()->events->send_identity_event($session_id, $user->user_email, array(
            'source' => 'login',
            'userId' => $user->ID,
            'firstName' => $user->first_name,
            'lastName' => $user->last_name,
        ));
    }
}
