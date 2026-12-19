<?php
/**
 * AI visits (1.6.51): the WordPress side of Joryio_Ai_Visits.
 *
 *  - Recording: at template_redirect (front-end pages only - never admin,
 *    AJAX, cron or the REST API; late, so a page that redirects is not
 *    counted), a GET or HEAD whose User-Agent matches the stored agent list
 *    and that is not a 404 adds one visit to its bucket in
 *    {$wpdb->prefix}joryio_ai_visits - with the product id on a WooCommerce
 *    product page. Any other request costs one regular-expression scan of its
 *    User-Agent against an autoloaded option: no query, no remote call.
 *  - Sending: WP-Cron every 15 minutes (Joryio::CRON_SCHEDULE) asks Joryio for
 *    the agent list when it is due (24 hours) and posts the buckets.
 *  - Only while the site is connected and "Record AI visits" (Tracking &
 *    identity tab, on by default) is on; not while Joryio refuses the API key
 *    (the event queue's notice) - the buckets wait, and expire after 7 days.
 *
 * A page served by a full-page cache that answers before WordPress runs (WP
 * Super Cache, W3 Total Cache, WP Rocket, LiteSpeed Cache, Breeze, a host's
 * server cache, Varnish, a CDN) is not counted: PHP never sees that request.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

// The buckets live in the plugin's own table, which has no WordPress API or
// object cache to go through. The table name comes from $wpdb->prefix and a
// constant; every value is quoted with $wpdb->prepare() (self::quote).
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

class Joryio_Ai_Visits_Recorder {

    const PLATFORM = 'woocommerce';
    /** "Record AI visits" (Tracking & identity tab): on unless unticked. */
    const OPTION_ENABLED = 'joryio_record_ai_visits';
    /** The agent list (Joryio_Ai_Visits::refresh_patterns()), autoloaded: read on every front-end request. */
    const OPTION_PATTERNS = 'joryio_ai_visits_patterns';
    const TABLE = 'joryio_ai_visits';
    /** WP-Cron event, on Joryio::CRON_SCHEDULE (15 minutes). */
    const CRON_HOOK = 'joryio_ai_visits_send';

    public function __construct() {
        add_action('template_redirect', array($this, 'record'), 9999);
        add_action(self::CRON_HOOK, array($this, 'run'));
        add_action('init', array(__CLASS__, 'ensure_scheduled'));
    }

    /** Schedule the send when it is missing (activation, update, or a cleared cron). */
    public static function ensure_scheduled() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 120, Joryio::CRON_SCHEDULE, self::CRON_HOOK);
        }
    }

    /** Deactivation. */
    public static function unschedule() {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    /** @return string */
    public static function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    /** CREATE TABLE IF NOT EXISTS (activation and every version update). */
    public static function create_table() {
        global $wpdb;
        $wpdb->query(Joryio_Ai_Visits::table_sql(self::table(), array(), $wpdb->get_charset_collate()));
    }

    /**
     * @param mixed $value the saved option (unsaved = on)
     * @return bool
     */
    public static function enabled($value) {
        return !in_array($value, array(false, 0, '0', '', 'no'), true);
    }

    /**
     * @param string $value
     * @return string the value as a quoted SQL string literal
     */
    public static function quote($value) {
        global $wpdb;
        return $wpdb->prepare('%s', (string) $value);
    }

    /**
     * template_redirect: count this request when it is an AI agent's.
     */
    public function record() {
        // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the User-Agent is only matched against the agent list (never stored or printed); the request URI is reduced to an ASCII path by Joryio_Ai_Visits::normalize_path() and stored through $wpdb->prepare()
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
        if (($method !== 'GET' && $method !== 'HEAD') || !isset($_SERVER['HTTP_USER_AGENT'])) {
            return;
        }
        $agent = Joryio_Ai_Visits::match_agent(
            Joryio_Ai_Visits::active_patterns(get_option(self::OPTION_PATTERNS, null)),
            (string) wp_unslash($_SERVER['HTTP_USER_AGENT'])
        );
        if ($agent === '') {
            return;
        }
        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }
        if (!joryio()->is_connected() || !self::enabled(get_option(self::OPTION_ENABLED, true))) {
            return;
        }
        $status = function_exists('http_response_code') ? http_response_code() : false;
        if (is_404() || (is_int($status) && ($status < 200 || $status >= 300))) {
            return;
        }
        $product = function_exists('is_product') && is_product() ? get_queried_object_id() : '';
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '/';
        // phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $bucket = Joryio_Ai_Visits::bucket(time(), $agent, $uri, $product);
        if ($bucket !== null) {
            self::add_visit($bucket);
        }
    }

    /**
     * One visit into its bucket (Joryio_Ai_Visits::add_visit). Never throws
     * and prints no database error into the page.
     *
     * @param array $bucket Joryio_Ai_Visits::bucket()
     */
    public static function add_visit(array $bucket) {
        global $wpdb;
        $suppress = $wpdb->suppress_errors(true);
        try {
            Joryio_Ai_Visits::add_visit(self::table(), $bucket, time(), array(__CLASS__, 'quote'), array(), array(__CLASS__, 'db_exec'), array(__CLASS__, 'db_value'));
        } catch (Throwable $e) {
            // Counting must never break a page.
        } finally {
            $wpdb->suppress_errors($suppress);
        }
    }

    /**
     * @param string $sql
     * @return int the affected rows
     */
    public static function db_exec($sql) {
        global $wpdb;
        return $sql === '' ? 0 : (int) $wpdb->query($sql);
    }

    /**
     * @param string $sql
     * @return mixed
     */
    public static function db_value($sql) {
        global $wpdb;
        return $wpdb->get_var($sql);
    }

    /**
     * @param string $sql
     * @return array
     */
    public static function db_rows($sql) {
        global $wpdb;
        $rows = $wpdb->get_results($sql, ARRAY_A);
        return is_array($rows) ? $rows : array();
    }

    /**
     * WP-Cron: refresh the agent list when due, then send the buckets.
     */
    public function run() {
        $plugin = joryio();
        if (!$plugin->is_connected() || $plugin->get_api_key() === '' || !self::enabled(get_option(self::OPTION_ENABLED, true))) {
            return;
        }
        // Joryio refused the API key (Joryio_Event_Delivery): keep everything until the site reconnects.
        if (class_exists('Joryio_Event_Queue')) {
            $queue = new Joryio_Event_Queue();
            if ($queue->get_state(Joryio_Event_Queue::STATE_AUTH_BLOCKED) !== null) {
                return;
            }
        }
        global $wpdb;
        $lock = substr('joryio_aiv_' . md5(DB_NAME . $wpdb->prefix), 0, 64);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
            return;
        }
        try {
            $now = time();
            $state = Joryio_Ai_Visits::refresh_patterns(get_option(self::OPTION_PATTERNS, null), $now, array($this, 'fetch_patterns'));
            if ($state !== null) {
                update_option(self::OPTION_PATTERNS, $state, true);
            }
            $result = Joryio_Ai_Visits::send_stored(self::table(), $now, array(__CLASS__, 'quote'), array(), array(__CLASS__, 'db_exec'), array(__CLASS__, 'db_rows'), array($this, 'post_visits'));
            foreach (Joryio_Ai_Visits::report($result) as $line) {
                $plugin->log($line, 'warning');
            }
        } catch (Throwable $e) {
            $plugin->log('AI visits: ' . $e->getMessage(), 'warning');
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /**
     * POST one batch.
     *
     * @param array $body {visits: [...]}
     * @return int the HTTP status (0 = no answer)
     */
    public function post_visits(array $body) {
        $response = wp_remote_post(joryio()->get_api_endpoint() . sprintf(Joryio_Ai_Visits::VISITS_ROUTE, self::PLATFORM), array(
            'timeout' => Joryio_Ai_Visits::SEND_TIMEOUT_SECONDS,
            'headers' => joryio()->api_headers(null, array('Content-Type' => 'application/json')),
            'body' => wp_json_encode($body),
        ));
        return is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
    }

    /**
     * GET the agent list.
     *
     * @return array{status: int, body: mixed}
     */
    public function fetch_patterns() {
        $response = wp_remote_get(joryio()->get_api_endpoint() . sprintf(Joryio_Ai_Visits::PATTERNS_ROUTE, self::PLATFORM), array(
            'timeout' => Joryio_Ai_Visits::SEND_TIMEOUT_SECONDS,
            'headers' => joryio()->api_headers(),
        ));
        if (is_wp_error($response)) {
            return array('status' => 0, 'body' => null);
        }
        return array('status' => (int) wp_remote_retrieve_response_code($response), 'body' => json_decode((string) wp_remote_retrieve_body($response), true));
    }
}
