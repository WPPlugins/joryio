<?php
/**
 * Joryio web SDK on the storefront: in-app messages and web push (1.5.0).
 *
 * The plugin's own inline tracker (Joryio_Identity::inject_tracking_script)
 * stays the ONE sender of storefront events (page_view, product_viewed,
 * add_to_cart, checkout_started, identify) through POST /api/woocommerce/events
 * on the store's regional API host. The hosted web SDK (SDK_URL below, the
 * same file the Shopify app embed and the Magento extension load) is added
 * only for what the tracker cannot do: render in-app messages and subscribe
 * the browser to web push. Its data calls go to the same regional API host.
 *
 * Identity and double counting - the decision, kept the same on WooCommerce,
 * Magento and Shopify:
 *  - ONE anonymous id. The SDK is given the tracker's `joryio_client_id` as its
 *    `anonymousId`. The storefront ingest stores events under that same id
 *    (clientId -> anonymousId, storefront-tracking.service.ts), so the
 *    tracker's events, its email identify and the SDK's in-app sync are one
 *    profile, not two.
 *  - ONE identify path. Emails keep going through the tracker's `identify`
 *    event (and the server-side identify on login / checkout). The SDK's
 *    identify() is NOT called: it takes an external user id, and a WooCommerce
 *    shopper has none that matches what the store sync writes, so calling it
 *    would split the profile instead of joining it.
 *  - NO duplicate events. The SDK runs with `trackPageViews: false` and
 *    `trackSessionStart: false`. The second one matters: the backend turns
 *    every SDK "Session Start" into a "Page Viewed" for the landing page
 *    (event-plan.service.ts), which would count the first page of each visit
 *    twice next to the tracker's own page_view. What the SDK still sends is
 *    its own in-app traffic (sync, impressions, clicks) and push registration.
 *  - `window.joryio` stays the tracker object. The SDK's command-queue
 *    bootstrap only runs when `window.joryio` is an array, so the snippet
 *    creates the SDK itself (`new Joryio(...)`) and keeps the instance on
 *    `window.joryio.sdk`.
 *
 * Web push needs a service worker on the STORE's origin (a browser will not
 * register one from another host). The SDK's push opt-in registers
 * `/joryio-sw.js` with scope `/` (its fixed default, sdk-web
 * src/core/push.ts), so that is where the store must answer. 1.6.35
 * (WordPress.org review 2026-11-07): the plugin writes NO file. WordPress
 * answers `/joryio-sw.js` itself (maybe_serve_service_worker, on `init`),
 * generated from the stored setting, with `Service-Worker-Allowed: /`. The
 * URL is the one earlier versions used, so browsers that subscribed keep
 * their registration and push subscription. Versions 1.5.0 - 1.6.34 wrote a
 * static copy into the site root; remove_legacy_static_worker() deletes that
 * copy once, and only when it is byte for byte one this plugin wrote.
 * A host that answers `*.js` from disk without passing a missing file to
 * WordPress (some nginx setups) returns 404 for it; the settings page checks
 * the address and says so (worker_check()).
 * The body only importScripts() the hosted worker, so worker fixes ship with
 * the SDK, not with the plugin. With web push off it is a worker that
 * unregisters itself, so turning the setting off also cleans up browsers that
 * subscribed before. WordPress installed in a sub-folder (home URL not at the
 * domain root) cannot serve `/joryio-sw.js`; the settings page says so.
 *
 * The static helpers are pure (tests/web-sdk-test.php); the instance wires
 * them into WordPress.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Web_Sdk {

    /**
     * The hosted web SDK, major-version channel (one global host for every
     * region). Same URL on Magento and Shopify.
     */
    const SDK_URL = 'https://sdk.joryio.com/web/1/joryio.min.js';

    /** The hosted service worker the store-origin stub imports. */
    const SW_IMPORT_URL = 'https://sdk.joryio.com/web/1/joryio-sw.js';

    /**
     * Test switch (1.6.46): wp-config.php may define JORYIO_SDK_URL to load
     * another build of the hosted SDK - an SDK beta, e.g.
     * define('JORYIO_SDK_URL', 'https://sdk.joryio.com/web/1.4.0-beta.4/joryio.min.js');
     * It is honoured ONLY when it matches this pattern (the SDK host, one
     * versioned folder, joryio.min.js), so it can never point anywhere else;
     * any other value is ignored and SDK_URL is used. The service worker
     * import comes from the same folder. Same rule on Magento and PrestaShop.
     */
    const SDK_URL_OVERRIDE_PATTERN = '#^https://sdk\.joryio\.com/web/[A-Za-z0-9._-]+/joryio\.min\.js$#D'; // D: $ is the very end (no trailing newline)

    /** Where the SDK registers the service worker (its fixed default). */
    const SW_PATH = '/joryio-sw.js';

    /** Options. Same names and defaults as the Magento and Shopify settings. */
    const OPTION_IN_APP = 'joryio_in_app_messages';
    const OPTION_ALLOW_HTML = 'joryio_allow_html_in_app_messages';
    const OPTION_WEB_PUSH = 'joryio_web_push';

    /** Defaults (owner decision 2026-10-05). Upgrades get them too: an option never saved reads as its default. */
    const DEFAULTS = array(
        self::OPTION_IN_APP => true,
        self::OPTION_ALLOW_HTML => true,
        self::OPTION_WEB_PUSH => false,
    );

    /**
     * Status of the static worker file 1.5.0 - 1.6.34 wrote. Only deleted
     * now (remove_legacy_static_worker); nothing writes it any more.
     */
    const OPTION_SW_FILE = 'joryio_sw_file_status';

    /** Set once the one-time removal of the old static worker file has run. */
    const OPTION_LEGACY_SW_CHECKED = 'joryio_legacy_sw_checked';

    /** Transient: the result of the settings page's check of the worker URL ('ok' | 'missing'). */
    const TRANSIENT_SW_CHECK = 'joryio_sw_check';

    /** Marker every worker body this plugin serves (or ever wrote) starts with. */
    const SW_MARKER = '// Joryio web push';

    /**
     * Normalise stored values: null (never saved) -> the default.
     *
     * @param array $stored option name => stored value or null
     * @return array{in_app: bool, allow_html: bool, web_push: bool}
     */
    public static function settings(array $stored) {
        $read = function ($key) use ($stored) {
            $value = array_key_exists($key, $stored) ? $stored[$key] : null;
            if ($value === null) {
                return self::DEFAULTS[$key];
            }
            return in_array($value, array(true, 1, '1', 'yes', 'on', 'true'), true);
        };
        return array(
            'in_app' => $read(self::OPTION_IN_APP),
            'allow_html' => $read(self::OPTION_ALLOW_HTML),
            'web_push' => $read(self::OPTION_WEB_PUSH),
        );
    }

    /**
     * A JORYIO_SDK_URL value, when it is an allowed SDK address; else null.
     *
     * @param mixed $value
     * @return string|null
     */
    public static function sdk_url_override($value) {
        if (!is_string($value) || !preg_match(self::SDK_URL_OVERRIDE_PATTERN, $value)) {
            return null;
        }
        // "." and ".." are not versions (and would leave the folder).
        $folder = basename(dirname($value));
        return ($folder === '.' || $folder === '..') ? null : $value;
    }

    /**
     * The SDK address the storefront loads: an allowed override, else SDK_URL.
     *
     * @param mixed $override the JORYIO_SDK_URL value, or null
     * @return string
     */
    public static function sdk_url($override = null) {
        $allowed = self::sdk_url_override($override);
        return $allowed !== null ? $allowed : self::SDK_URL;
    }

    /**
     * The hosted service worker next to an SDK address (the same folder).
     *
     * @param string $sdk_url from sdk_url()
     * @return string
     */
    public static function sw_import_url($sdk_url) {
        return $sdk_url === self::SDK_URL ? self::SW_IMPORT_URL : substr($sdk_url, 0, strrpos($sdk_url, '/') + 1) . 'joryio-sw.js';
    }

    /**
     * The JORYIO_SDK_URL constant as defined in wp-config.php, or null.
     *
     * @return mixed
     */
    public static function configured_override() {
        return defined('JORYIO_SDK_URL') ? constant('JORYIO_SDK_URL') : null;
    }

    /**
     * The SDK address in use on this site (JORYIO_SDK_URL when allowed).
     *
     * @return string
     */
    public static function active_sdk_url() {
        return self::sdk_url(self::configured_override());
    }

    /**
     * The regional Joryio API origin, without a trailing slash or "/api".
     *
     * @param string $api_endpoint e.g. https://api-eu1.joryio.com or .../api/
     * @return string
     */
    public static function api_base($api_endpoint) {
        $base = rtrim(trim((string) $api_endpoint), '/');
        if (substr($base, -4) === '/api') {
            $base = substr($base, 0, -4);
        }
        return rtrim($base, '/');
    }

    /**
     * What the snippet needs to load and start the SDK, or null when there is
     * nothing for it to do (no key, or both in-app and web push off).
     *
     * @param string $api_endpoint the store's regional API host
     * @param string $sdk_key
     * @param array  $settings from settings()
     * @param string|null $sdk_url from sdk_url(); null = SDK_URL
     * @return array|null {src, init}
     */
    public static function snippet_config($api_endpoint, $sdk_key, array $settings, $sdk_url = null) {
        $base = self::api_base($api_endpoint);
        if ($base === '' || empty($sdk_key)) {
            return null;
        }
        if (!$settings['in_app'] && !$settings['web_push']) {
            return null;
        }

        return array(
            'src' => $sdk_url === null ? self::SDK_URL : self::sdk_url($sdk_url),
            'init' => array(
                'sdkKey' => (string) $sdk_key,
                'apiEndpoint' => $base . '/api',
                // The tracker sends page and commerce events; see the class comment.
                'trackPageViews' => false,
                'trackSessionStart' => false,
                // Web push on or off for this site: the SDK reports the visitor's
                // push_permission only when it is on (sdk-web InitConfig.webPush).
                'webPush' => (bool) $settings['web_push'],
                // NESTED under inApp on purpose: a top-level allowHtmlJsInAppMessages
                // is silently ignored by the SDK (NESTED_CONFIG_KEYS in config.ts).
                'inApp' => array(
                    'enabled' => (bool) $settings['in_app'],
                    'allowHtmlJsInAppMessages' => (bool) $settings['allow_html'],
                ),
            ),
        );
    }

    /**
     * The service worker body served from the store's origin.
     *
     * @param bool $web_push
     * @param string|null $import_url from sw_import_url(); null = SW_IMPORT_URL
     * @return string
     */
    public static function service_worker_script($web_push, $import_url = null) {
        if (!$web_push) {
            // Web push turned off: a browser that registered the worker earlier
            // fetches this on its next update check and removes itself.
            return "// Joryio web push is turned off for this store.\n"
                . "self.addEventListener('install', function () { self.skipWaiting(); });\n"
                . "self.addEventListener('activate', function (e) { e.waitUntil(self.registration.unregister()); });\n";
        }
        $import = self::SW_IMPORT_URL;
        // Only an address derived from an allowed SDK address (never free text).
        if (is_string($import_url) && $import_url !== '' && self::sdk_url_override(substr($import_url, 0, strrpos($import_url, '/') + 1) . 'joryio.min.js') !== null) {
            $import = $import_url;
        }
        return "// Joryio web push service worker (Joryio WordPress plugin).\n"
            . "importScripts('" . $import . "');\n";
    }

    /**
     * Every body versions 1.5.0 - 1.6.34 wrote to the site root as
     * joryio-sw.js (the header line named the plugin differently over time).
     * A root file is deleted only when it is exactly one of these.
     *
     * @return string[]
     */
    public static function legacy_worker_bodies() {
        $import = "importScripts('" . self::SW_IMPORT_URL . "');\n";
        $bodies = array(self::service_worker_script(false));
        foreach (array('Joryio for WooCommerce', 'Joryio for WordPress', 'Joryio WordPress plugin') as $name) {
            $bodies[] = "// Joryio web push service worker ({$name}).\n" . $import;
        }
        return $bodies;
    }

    /**
     * Is $contents a worker file this plugin wrote (and so safe to delete)?
     *
     * @param string|false $contents
     * @return bool
     */
    public static function is_legacy_worker_file($contents) {
        return is_string($contents) && in_array($contents, self::legacy_worker_bodies(), true);
    }

    /**
     * Is this request the service worker? Only at the domain root, where the
     * SDK registers it.
     *
     * @param string $request_uri e.g. "/joryio-sw.js?v=2"
     * @return bool
     */
    public static function is_service_worker_request($request_uri) {
        $path = wp_parse_url((string) $request_uri, PHP_URL_PATH);
        return $path === self::SW_PATH;
    }

    /**
     * True when WordPress answers at the domain root (home path "/").
     *
     * @param string|null $home_path path of home_url('/')
     * @return bool
     */
    public static function home_is_domain_root($home_path) {
        return trim((string) $home_path, '/') === '';
    }

    // ---- WordPress wiring ----

    public function __construct() {
        // Not gated on the connection: a browser that subscribed earlier must
        // still be able to fetch (and, when disconnected, drop) its worker.
        add_action('init', array($this, 'maybe_serve_service_worker'), 0);
        // The settings page checks the worker URL again after the setting changes.
        add_action('add_option_' . self::OPTION_WEB_PUSH, array(__CLASS__, 'forget_worker_check'));
        add_action('update_option_' . self::OPTION_WEB_PUSH, array(__CLASS__, 'forget_worker_check'));
    }

    /**
     * Current settings from the options table.
     *
     * @return array
     */
    public static function current_settings() {
        $stored = array();
        foreach (array_keys(self::DEFAULTS) as $key) {
            $stored[$key] = get_option($key, null);
        }
        return self::settings($stored);
    }

    /**
     * Config for the storefront snippet (Joryio_Identity adds it as `webSdk`).
     *
     * @param string $sdk_key
     * @return array|null
     */
    public static function storefront_config($sdk_key) {
        return self::snippet_config(joryio()->get_api_endpoint(), $sdk_key, self::current_settings(), self::active_sdk_url());
    }

    /**
     * Path of home_url('/'), "/" for a site at the domain root.
     *
     * @return string
     */
    public static function home_path() {
        $path = wp_parse_url(home_url('/'), PHP_URL_PATH);
        return $path ? $path : '/';
    }

    /**
     * Serve /joryio-sw.js from WordPress, generated from the stored setting
     * (1.6.35: the only way it is served - no file is written anywhere).
     * Public by design: a browser fetches its service worker without cookies
     * or a nonce, and the body is the same for every visitor. Read-only.
     */
    public function maybe_serve_service_worker() {
        $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        if ($uri === '' || !self::is_service_worker_request($uri)) {
            return;
        }
        $settings = self::current_settings();
        $on = $settings['web_push'] && joryio()->is_connected();

        status_header(200);
        header('Content-Type: application/javascript; charset=utf-8');
        // Scope "/" (the whole site), where the SDK registers it. The worker is
        // at the root already; the header keeps that true behind a proxy that
        // rewrites the path.
        header('Service-Worker-Allowed: /');
        // Browsers re-check the worker for updates (at most daily); revalidate
        // every time so turning web push off reaches them at the next check.
        header('Cache-Control: no-cache, max-age=0');
        header('X-Content-Type-Options: nosniff');
        echo self::service_worker_script($on, self::sw_import_url(self::active_sdk_url())); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed JavaScript body built from constants, not HTML
        exit;
    }

    /**
     * One-time cleanup (activation, and the first load of 1.6.35+ after an
     * update): versions 1.5.0 - 1.6.34 wrote joryio-sw.js into the site root.
     * Left there, a host that serves files from disk would keep answering
     * that copy instead of the generated one (so turning web push off would
     * never reach subscribed browsers). It is deleted ONLY when its contents
     * are exactly a body this plugin wrote (is_legacy_worker_file); any other
     * file of that name is the site owner's and is left alone. Writes
     * nothing. Never throws.
     */
    public static function remove_legacy_static_worker() {
        if (get_option(self::OPTION_LEGACY_SW_CHECKED)) {
            return;
        }
        update_option(self::OPTION_LEGACY_SW_CHECKED, '1', false);
        delete_option(self::OPTION_SW_FILE);
        try {
            if (!self::home_is_domain_root(self::home_path())) {
                return; // Older versions never wrote it for a sub-folder site.
            }
            if (!function_exists('get_home_path') && is_file(ABSPATH . 'wp-admin/includes/file.php')) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }
            if (!function_exists('get_home_path')) {
                return;
            }
            $file = trailingslashit(get_home_path()) . ltrim(self::SW_PATH, '/');
            if (!is_file($file) || filesize($file) > 1024) {
                return;
            }
            $contents = file_get_contents($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file of at most 1 KB, read to compare
            if (self::is_legacy_worker_file($contents)) {
                wp_delete_file($file);
            }
        } catch (\Throwable $e) {
            joryio()->log('Old joryio-sw.js cleanup failed: ' . $e->getMessage(), 'warning');
        }
    }

    /**
     * Does the worker URL answer with this plugin's worker? Asked by the
     * settings page (In-app & web push tab, web push on) so a host that never
     * passes /joryio-sw.js to WordPress is told; cached for an hour.
     *
     * @return bool|null true / false, null when it could not be checked
     */
    public static function worker_check() {
        $cached = get_transient(self::TRANSIENT_SW_CHECK);
        if ($cached === 'ok' || $cached === 'missing') {
            return $cached === 'ok';
        }
        $response = wp_remote_get(home_url(self::SW_PATH), array('timeout' => 5, 'redirection' => 0));
        if (is_wp_error($response)) {
            return null;
        }
        $ok = (int) wp_remote_retrieve_response_code($response) === 200
            && strpos((string) wp_remote_retrieve_body($response), self::SW_MARKER) === 0;
        set_transient(self::TRANSIENT_SW_CHECK, $ok ? 'ok' : 'missing', HOUR_IN_SECONDS);
        return $ok;
    }

    /**
     * The web push setting changed: check the worker URL again.
     */
    public static function forget_worker_check() {
        delete_transient(self::TRANSIENT_SW_CHECK);
    }
}
