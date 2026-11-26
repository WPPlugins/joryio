<?php
/**
 * Clearing the page cache when Joryio's server-side content changes (1.6.48,
 * BACKLOG D468) - the WordPress side of Joryio_Cache_Purge.
 *
 *  - Push: POST /wp-json/joryio/v1/cache-purge (also /?rest_route=/joryio/v1/cache-purge),
 *    sent by Joryio about a minute after a Web personalization or placement
 *    change settles. Authenticated by its signature (the plugin key, derived;
 *    Joryio_Cache_Purge::verify), so the route itself is public. A version
 *    not newer than the one the site last acted on is refused (no replay).
 *  - Poll: every 15 minutes WP-Cron asks GET /v1/in-app/server-content-version
 *    (If-None-Match, so an unchanged answer is a bodiless 304), only while the
 *    server-side step runs here (connected, "Don't apply web personalization
 *    on the server" not ticked). It catches a push that never arrived.
 *
 * Both clear the caches Joryio_Page_Cache finds (the changed pages where they
 * can be named, otherwise everything) and remember the result for the
 * settings page. The decisions are pure (handle_push, run_poll), tested in
 * tests/cache-purge-flow-test.php.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Page_Cache_Sync {

    /** The content version the site last acted on (int). */
    const OPTION_VERSION = 'joryio_cache_purge_version';
    /** The last purge: {at, source, purged, result, caches, autoClear}. */
    const OPTION_LAST = 'joryio_cache_purge_last';
    /** The poll: {checkedAt, etag}. */
    const OPTION_POLL = 'joryio_cache_purge_poll';
    /** WP-Cron event, on Joryio::CRON_SCHEDULE (15 minutes). */
    const CRON_HOOK = 'joryio_cache_purge_poll';
    const REST_NAMESPACE = 'joryio/v1';
    const REST_ROUTE = '/cache-purge';

    public function __construct() {
        add_action('rest_api_init', array($this, 'register_route'));
        add_action(self::CRON_HOOK, array($this, 'poll'));
        add_action('init', array(__CLASS__, 'ensure_scheduled'));
    }

    /** Schedule the poll when it is missing (activation, update, or a cleared cron). */
    public static function ensure_scheduled() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 60, Joryio::CRON_SCHEDULE, self::CRON_HOOK);
        }
    }

    /** Deactivation. */
    public static function unschedule() {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    public function register_route() {
        register_rest_route(self::REST_NAMESPACE, self::REST_ROUTE, array(
            'methods' => 'POST',
            'callback' => array($this, 'rest_purge'),
            // Public on purpose: Joryio's server calls it, with no WordPress
            // user. Every request is authenticated in the callback by its
            // HMAC signature under a key derived from the plugin key
            // (Joryio_Cache_Purge::verify), and refused with 401 otherwise.
            'permission_callback' => '__return_true',
        ));
    }

    /**
     * The REST callback.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function rest_purge($request) {
        $P = 'Joryio_Cache_Purge';
        $result = self::handle_push(
            joryio()->is_connected() ? (string) joryio()->get_api_key() : '', // disconnected: every push is refused (no_key)
            $request->get_header(str_replace('-', '_', strtolower($P::TIMESTAMP_HEADER))),
            $request->get_header(str_replace('-', '_', strtolower($P::SIGNATURE_HEADER))),
            (string) $request->get_body(),
            time(),
            home_url('/'),
            array(__CLASS__, 'option_get'),
            array(__CLASS__, 'option_set'),
            array('Joryio_Page_Cache', 'purge')
        );
        $response = new WP_REST_Response($result['body'], $result['status']);
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        return $response;
    }

    /** @return mixed */
    public static function option_get($name, $default = null) {
        return get_option($name, $default);
    }

    public static function option_set($name, $value) {
        update_option($name, $value, false);
    }

    /**
     * A push. Pure: options and the purge are passed in.
     *
     * @param string   $plugin_key
     * @param mixed    $timestamp
     * @param mixed    $signature
     * @param string   $body
     * @param int      $now
     * @param string   $site_url
     * @param callable $get   function (string $option, mixed $default): mixed
     * @param callable $set   function (string $option, mixed $value): void
     * @param callable $purge function (string $mode, string[] $urls): array (Joryio_Page_Cache::purge)
     * @return array {status: int, body: array}
     */
    public static function handle_push($plugin_key, $timestamp, $signature, $body, $now, $site_url, $get, $set, $purge) {
        $P = 'Joryio_Cache_Purge';
        $check = $P::verify($plugin_key, $timestamp, $signature, $body, $now);
        if ($check !== 'ok') {
            return array('status' => 401, 'body' => array('ok' => false, 'error' => $check));
        }
        $doc = $P::parse_document($body);
        if ($doc === null) {
            return array('status' => 400, 'body' => array('ok' => false, 'error' => 'invalid_document'));
        }
        $decision = $P::decide($doc, $get(self::OPTION_VERSION, null), $site_url, true);
        return array('status' => 200, 'body' => self::apply($decision, $now, 'push', $set, $purge));
    }

    /**
     * Act on a decision: purge, then remember the version and the result.
     *
     * @return array the report for Joryio
     */
    private static function apply($decision, $now, $source, $set, $purge) {
        $P = 'Joryio_Cache_Purge';
        $result = $decision['purge'] === 'none' ? call_user_func($purge, 'none', array()) : call_user_func($purge, $decision['purge'], $decision['urls']);
        $caches = isset($result['caches']) ? (array) $result['caches'] : array();
        $auto = !empty($result['autoClear']);
        if ($decision['record']) {
            $set(self::OPTION_VERSION, (int) $decision['version']);
        }
        if ($decision['record'] || $decision['reason'] === 'stale') {
            $set(self::OPTION_LAST, array(
                'at' => (int) $now,
                'source' => $source,
                'purged' => $decision['reason'] === 'stale' ? 'stale' : $decision['purge'],
                'urls' => count($decision['urls']),
                'caches' => $caches,
                'manual' => isset($result['manual']) ? (array) $result['manual'] : array(),
                'autoClear' => $auto,
                'version' => (int) $decision['version'],
            ));
        }
        return $P::report($decision, $caches, $auto);
    }

    /**
     * The poll. Pure like handle_push.
     *
     * @param bool     $server_side_on connected and the server-side step not switched off
     * @param string   $api_base
     * @param string   $sdk_key
     * @param int      $now
     * @param string   $site_url
     * @param callable $get
     * @param callable $set
     * @param callable $fetch function (string $url, array $headers, float $timeout): array{status: int, body: string, etag: string}|null
     * @param callable $purge
     * @return string skipped | not_due | unchanged | failed | invalid | <decision reason>
     */
    public static function run_poll($server_side_on, $api_base, $sdk_key, $now, $site_url, $get, $set, $fetch, $purge) {
        $P = 'Joryio_Cache_Purge';
        $state = $get(self::OPTION_POLL, array());
        $state = is_array($state) ? $state : array();
        $last = isset($state['checkedAt']) ? (int) $state['checkedAt'] : null;
        if (!$server_side_on) {
            return 'skipped';
        }
        if (!$P::poll_due(true, $last, $now)) {
            return 'not_due';
        }
        $url = $P::version_request_url($api_base, $sdk_key);
        if ($url === null) {
            return 'skipped';
        }
        $etag = isset($state['etag']) && is_string($state['etag']) ? $state['etag'] : '';
        $stored = $get(self::OPTION_VERSION, null);
        // An ETag only counts while the version it stands for is still the one kept.
        $headers = ($etag !== '' && $stored !== null) ? array('If-None-Match' => $etag) : array();
        $response = call_user_func($fetch, $url, $headers, $P::POLL_TIMEOUT_SECONDS);
        $state['checkedAt'] = (int) $now;
        if (!is_array($response) || !isset($response['status'])) {
            $set(self::OPTION_POLL, $state);
            return 'failed';
        }
        if ((int) $response['status'] === 304) {
            $set(self::OPTION_POLL, $state);
            return 'unchanged';
        }
        $doc = (int) $response['status'] === 200 ? $P::parse_document(isset($response['body']) ? $response['body'] : '') : null;
        if ($doc === null) {
            $set(self::OPTION_POLL, $state);
            return 'invalid';
        }
        $state['etag'] = isset($response['etag']) && is_string($response['etag']) ? substr($response['etag'], 0, 100) : '';
        $set(self::OPTION_POLL, $state);
        $decision = $P::decide($doc, $stored, $site_url, false);
        self::apply($decision, $now, 'poll', $set, $purge);
        return $decision['reason'];
    }

    /** WP-Cron: the poll. */
    public function poll() {
        try {
            $on = joryio()->is_connected() && Joryio_Server_Page_Edits::runs_on_server(get_option(Joryio_Page_Edits_Buffer::OPTION_SERVER_OFF, false));
            self::run_poll(
                $on,
                Joryio_Web_Sdk::api_base(joryio()->get_api_endpoint()),
                (string) get_option('joryio_sdk_key', ''),
                time(),
                home_url('/'),
                array(__CLASS__, 'option_get'),
                array(__CLASS__, 'option_set'),
                array(__CLASS__, 'fetch'),
                array('Joryio_Page_Cache', 'purge')
            );
        } catch (\Throwable $e) {
            joryio()->log('Page cache version check failed: ' . $e->getMessage(), 'warning');
        }
    }

    /**
     * GET with no redirects.
     *
     * @return array|null {status, body, etag}
     */
    public static function fetch($url, $headers, $timeout) {
        $response = wp_remote_get($url, array(
            'timeout' => $timeout,
            'redirection' => 0,
            'headers' => array_merge(array('Accept' => 'application/json'), (array) $headers),
        ));
        if (is_wp_error($response)) {
            return null;
        }
        return array(
            'status' => (int) wp_remote_retrieve_response_code($response),
            'body' => (string) wp_remote_retrieve_body($response),
            'etag' => (string) wp_remote_retrieve_header($response, 'etag'),
        );
    }

    /**
     * What the settings page shows. Pure.
     *
     * @param string[]   $caches detected now
     * @param array|null $last OPTION_LAST
     * @return array {caches: string[] readable names, notice: string|null (untranslated), last: array|null}
     */
    public static function status($caches, $last) {
        $names = array();
        foreach ((array) $caches as $id) {
            $names[] = isset(Joryio_Page_Cache::NAMES[$id]) ? Joryio_Page_Cache::NAMES[$id] : $id;
        }
        return array(
            'caches' => $names,
            'notice' => Joryio_Cache_Purge::notice($caches, Joryio_Page_Cache::manual($caches, 'all')),
            'last' => is_array($last) && isset($last['at']) ? $last : null,
        );
    }
}
