<?php
/**
 * Server-side page edits on WordPress (1.6.45, BACKLOG D450): when and how
 * Joryio_Server_Page_Edits runs on a page.
 *
 * The flow is the same on Magento and PrestaShop (docs/ECOMMERCE_PARITY.md):
 *
 *  - Only a front-end GET page answered with HTML, when the plugin is
 *    connected, the tracking script is on and in-app messages are on - the
 *    web SDK must be on the page: it reports the exposure and undoes an edit
 *    Joryio no longer serves for that visitor. Never in the admin, AJAX, REST,
 *    feeds, previews, the customizer, embeds, or the visual editor's tab
 *    (?joryio_editor=1).
 *  - The answer for a URL is kept in a transient for its ttl (60 s at most).
 *    "Page edits off for this site" or "nothing server-side on this site" is
 *    kept once for the whole site for the same time, so a site without page
 *    edits costs one request a minute, not one per URL. A failed or slow
 *    request (1 s at most) is remembered for 30 s for the whole site, and
 *    the page goes out unedited: the web SDK applies the edits in the browser
 *    exactly as before. Nothing here can make a page fail.
 *  - The answer is fetched on template_redirect, before any output; only
 *    when there is something to apply does a late output buffer (inside any
 *    page-cache plugin's buffer, so the cache stores the edited page) apply
 *    it to the complete page at the end.
 *  - 1.6.48 (D466): the same answer carries placement slot fills - slots
 *    whose content is the same for every visitor, drawn by Joryio the way the
 *    web SDK draws them; they are written into each `data-joryio-placement`
 *    element (theme slots and inserted ones). An HTML fill only with "Allow
 *    HTML in-app messages" on, as the SDK would; none with "Don't apply web
 *    personalization on the server" ticked.
 *
 * The decision itself (answer_for) is pure, tested in
 * tests/server-page-edits-flow-test.php.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Page_Edits_Buffer {

    const TRANSIENT_PREFIX = 'joryio_spe_';

    /**
     * 1.6.48: "Don't apply web personalization on the server" (In-app & web
     * push tab, off by default). Ticked: no request to Joryio, no output
     * buffer, the HTML goes out as WordPress made it, and the web SDK applies
     * every edit in the browser (Joryio_Server_Page_Edits::runs_on_server).
     */
    const OPTION_SERVER_OFF = 'joryio_server_page_edits_off';

    /** @var array Experiences for the current page, once decided. */
    private $experiences = array();

    /** @var array Placement slot fills for the current page (1.6.48, D466), once decided. */
    private $fills = array();

    /** @var array Reserved heights of the site's placements (D807), once decided. */
    private $heights = array();

    public function __construct() {
        add_action('template_redirect', array($this, 'maybe_start'), 99999);
    }

    /**
     * Cache keys: one for the site (the SDK key), one per page.
     *
     * @param string $sdk_key
     * @param string|null $page_key from Joryio_Server_Page_Edits::page_key()
     * @param int|null $content_version 1.6.48 (D468): the server content version the site last
     *                 acted on - a purge moves it, so the purged pages are rebuilt from a fresh
     *                 answer, not one kept from before the change
     * @return string
     */
    public static function cache_key($sdk_key, $page_key = null, $content_version = null) {
        $v = class_exists('Joryio_Cache_Purge') ? Joryio_Cache_Purge::answer_key_suffix($content_version) : '';
        return self::TRANSIENT_PREFIX . ($page_key === null ? 'site_' . md5((string) $sdk_key . $v) : md5((string) $sdk_key . '|' . $page_key . $v));
    }

    /** What to write into one page: nothing. */
    const NOTHING = array('experiences' => array(), 'fills' => array(), 'heights' => array());

    /**
     * What to write into one page: the page edits and (1.6.48, D466) the
     * placement slot fills that are the same for every visitor. Pure:
     * storage and the network are passed in.
     *
     * @param string   $api_base
     * @param string   $sdk_key
     * @param string   $page_url
     * @param callable $get   function (string $key): mixed  - false when absent
     * @param callable $set   function (string $key, mixed $value, int $seconds): void
     * @param callable $fetch function (string $url, float $timeout): array{status: int, body: string}|null
     * @param int|null $content_version see cache_key()
     * @return array {experiences: array, fills: array, heights: array} (all empty = write nothing)
     */
    public static function answer_for($api_base, $sdk_key, $page_url, $get, $set, $fetch, $content_version = null) {
        $C = 'Joryio_Server_Page_Edits';
        $page_key = $C::page_key($page_url);
        $url = $C::request_url($api_base, $sdk_key, $page_url);
        if ($page_key === null || $url === null) {
            return self::NOTHING;
        }
        $site_key = self::cache_key($sdk_key, null, $content_version);
        if ($get($site_key) !== false) {
            return self::NOTHING; // off, inactive, or a recent failure - for the whole site
        }
        $page_cache_key = self::cache_key($sdk_key, $page_key, $content_version);
        $cached = $get($page_cache_key);
        if (is_array($cached) && isset($cached['experiences'], $cached['fills']) && is_array($cached['experiences']) && is_array($cached['fills'])) {
            // A plan kept by an older version has no heights: none until it expires.
            return array('experiences' => $cached['experiences'], 'fills' => $cached['fills'], 'heights' => isset($cached['heights']) && is_array($cached['heights']) ? $cached['heights'] : array());
        }
        $response = $fetch($url, $C::TIMEOUT_SECONDS);
        $answer = is_array($response) && isset($response['status'], $response['body']) && (int) $response['status'] === 200
            ? $C::parse_answer($response['body'])
            : null;
        if ($answer === null) {
            $set($site_key, 'failed', $C::FAILURE_BACKOFF_SECONDS);
            return self::NOTHING;
        }
        if (!$answer['active']) {
            $set($site_key, $answer['enabled'] ? 'inactive' : 'off', $answer['ttl']);
            return self::NOTHING;
        }
        $plan = array('experiences' => $answer['experiences'], 'fills' => $answer['fills'], 'heights' => $answer['heights']);
        $set($page_cache_key, $plan, $answer['ttl']);
        return $plan;
    }

    /**
     * What to write into one page, honouring the store's settings first: with
     * "Don't apply web personalization on the server" ticked nothing is asked
     * and nothing is written - no page edit and no slot fill - so no buffer is
     * started. An HTML slot fill only where the site lets the web SDK draw
     * HTML in-app content ("Allow HTML in-app messages"). Pure, like answer_for().
     *
     * @param mixed    $server_off the saved OPTION_SERVER_OFF value
     * @param bool     $allow_html the store's "allow HTML in-app messages" setting
     * @param string   $api_base
     * @param string   $sdk_key
     * @param string   $page_url
     * @param callable $get
     * @param callable $set
     * @param callable $fetch
     * @param int|null $content_version see cache_key()
     * @return array {experiences: array, fills: array, heights: array} (all empty = no buffer, the page goes out untouched)
     */
    public static function plan_for_page($server_off, $allow_html, $api_base, $sdk_key, $page_url, $get, $set, $fetch, $content_version = null) {
        if (!Joryio_Server_Page_Edits::runs_on_server($server_off)) {
            return self::NOTHING;
        }
        $plan = self::answer_for($api_base, $sdk_key, $page_url, $get, $set, $fetch, $content_version);
        $plan['fills'] = Joryio_Server_Page_Edits::fills_for_site($plan['fills'], (bool) $allow_html);
        return $plan;
    }

    /**
     * Is this request one whose HTML may be edited? (WordPress conditionals; template_redirect.)
     *
     * @return bool
     */
    public static function page_qualifies() {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
        if ($method !== 'GET' && $method !== 'HEAD') {
            return false;
        }
        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST) || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)) {
            return false;
        }
        if (is_feed() || is_preview() || is_customize_preview() || is_embed() || is_robots() || is_trackback() || is_favicon()) {
            return false;
        }
        // The visual editor's tab shows the page as the site draws it.
        if (isset($_GET['joryio_editor'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only its presence is read; nothing is changed
            return false;
        }
        return true;
    }

    /**
     * The page's URL: the site's own origin (never the request's Host header) and the request path.
     *
     * @return string
     */
    public static function current_page_url() {
        $home = wp_parse_url(home_url('/'));
        if (!is_array($home) || empty($home['host'])) {
            return '';
        }
        $origin = (isset($home['scheme']) ? $home['scheme'] : 'https') . '://' . $home['host'] . (isset($home['port']) ? ':' . (int) $home['port'] : '');
        $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '/';
        $path = wp_parse_url($uri, PHP_URL_PATH);
        return $origin . (is_string($path) && $path !== '' ? $path : '/');
    }

    /**
     * template_redirect: decide, and buffer the page only when there is something to apply.
     */
    public function maybe_start() {
        try {
            if (!Joryio_Server_Page_Edits::runs_on_server(get_option(self::OPTION_SERVER_OFF, false))) {
                return; // the store's setting: everything is left to the browser
            }
            if (!joryio()->is_connected() || !get_option('joryio_inject_tracking', true) || !self::page_qualifies()) {
                return;
            }
            $settings = Joryio_Web_Sdk::current_settings();
            if (!$settings['in_app']) {
                return;
            }
            $sdk_key = (string) get_option('joryio_sdk_key', '');
            if ($sdk_key === '') {
                return;
            }
            $plan = self::plan_for_page(
                get_option(self::OPTION_SERVER_OFF, false),
                !empty($settings['allow_html']),
                Joryio_Web_Sdk::api_base(joryio()->get_api_endpoint()),
                $sdk_key,
                self::current_page_url(),
                'get_transient',
                function ($key, $value, $seconds) {
                    set_transient($key, $value, $seconds);
                },
                array(__CLASS__, 'fetch'),
                get_option(Joryio_Page_Cache_Sync::OPTION_VERSION, null)
            );
            $this->experiences = $plan['experiences'];
            $this->fills = $plan['fills'];
            $this->heights = $plan['heights'];
            if ($this->heights) {
                // D807: through WordPress's style API (WordPress.org: no hand-written style
                // element), so a CSP plugin can treat it like any inline style.
                add_action('wp_enqueue_scripts', array($this, 'enqueue_reserved_heights'));
            }
            if ($this->experiences || $this->fills) {
                ob_start(array($this, 'apply_to_page'));
            }
        } catch (\Throwable $e) {
            $this->experiences = array();
            $this->fills = array();
            $this->heights = array();
        }
    }

    /** The style handle of the reserved heights (D807): WordPress prints it with the id joryio-placement-heights-inline-css. */
    const HEIGHTS_STYLE_HANDLE = 'joryio-placement-heights';

    /**
     * D807: the reserved heights of the site's placements, as one inline style in the page head.
     * Unlike the Magento and PrestaShop core path (only the placements with a slot on the page,
     * written into the HTML), WordPress gets the rules of every placement in the answer: the
     * style is enqueued before the page is rendered, when its slots are not known yet. Each
     * rule is byte for byte the same (Joryio_Server_Page_Edits::reserved_height_css); a rule
     * whose placement has no slot on the page matches nothing.
     */
    public function enqueue_reserved_heights() {
        $css = Joryio_Server_Page_Edits::reserved_heights_css($this->heights);
        if ($css === '') {
            return;
        }
        wp_register_style(self::HEIGHTS_STYLE_HANDLE, false, array(), JORYIO_VERSION);
        wp_enqueue_style(self::HEIGHTS_STYLE_HANDLE);
        wp_add_inline_style(self::HEIGHTS_STYLE_HANDLE, $css);
    }

    /**
     * GET the answer: at most $timeout seconds, no redirects, the key only in the query string.
     *
     * @param string $url
     * @param float  $timeout
     * @return array|null
     */
    public static function fetch($url, $timeout) {
        $response = wp_remote_get($url, array(
            'timeout' => $timeout,
            'redirection' => 0,
            'headers' => array('Accept' => 'application/json'),
        ));
        if (is_wp_error($response)) {
            return null;
        }
        return array('status' => (int) wp_remote_retrieve_response_code($response), 'body' => (string) wp_remote_retrieve_body($response));
    }

    /**
     * The output buffer: the complete page, in one piece, answered with HTML.
     *
     * @param string $html
     * @param int    $phase
     * @return string
     */
    public function apply_to_page($html, $phase = PHP_OUTPUT_HANDLER_FINAL) {
        // A page flushed in parts is never edited (a part is not a whole page).
        if (!($phase & PHP_OUTPUT_HANDLER_START) || !($phase & PHP_OUTPUT_HANDLER_FINAL)) {
            return $html;
        }
        try {
            if (http_response_code() !== 200 || !self::is_html_response(headers_list())) {
                return $html;
            }
            $result = Joryio_Server_Page_Edits::apply($html, $this->experiences, array(__CLASS__, 'marker_tag'), $this->fills);
            return $result['html'];
        } catch (\Throwable $e) {
            return $html;
        }
    }

    /**
     * The marker block, through WordPress's inline script API (so a CSP plugin can add its attributes).
     *
     * @param string $json
     * @param string $id
     * @return string
     */
    public static function marker_tag($json, $id) {
        return wp_get_inline_script_tag($json, array('type' => 'application/json', 'id' => $id));
    }

    /**
     * No Content-Type sent yet (WordPress's default text/html) or text/html.
     *
     * @param string[] $headers from headers_list()
     * @return bool
     */
    public static function is_html_response(array $headers) {
        foreach ($headers as $h) {
            if (stripos($h, 'content-type:') === 0) {
                return stripos($h, 'text/html') !== false;
            }
        }
        return true;
    }
}
