<?php
/**
 * Page-cache purge (1.6.48, BACKLOG D468): the pure part.
 *
 * The plugin writes Web personalization edits and server-filled placement
 * slots into the page's HTML, and a page cache keeps that HTML. When what
 * Joryio applies on the server changes (a campaign launched, paused, edited
 * or ended, a schedule boundary, a placement or a switch), the cached pages
 * must be cleared, or they keep the old content until the cache expires.
 *
 * Joryio keeps a "server content version" per workspace and the page rules
 * each version changed (backend common/web-experience/server-content-version.ts).
 * It reaches the store two ways, with the SAME document:
 *
 *  - Push: Joryio POSTs it to the plugin's purge endpoint about a minute
 *    after a change settles, signed with the plugin key (HMAC-SHA256 of
 *    "<timestamp>.<body>" under a key derived from the plugin key, never the
 *    key itself). The plugin checks the signature and the clock, and acts only
 *    on a version NEWER than the one it last acted on - an old push replayed
 *    does nothing.
 *  - Poll: every 15 minutes the plugin asks GET /v1/in-app/server-content-version
 *    (ETag, so an unchanged answer is a bodiless 304) and purges what a lost
 *    push missed.
 *
 * What to purge (decide()): the pages of the changed rules when every rule
 * names one page (`equals`, or `matches` without a wildcard), turned into this
 * site's URLs; everything otherwise - a campaign on every page, a pattern, a
 * switch, a gap in the history Joryio keeps, or more than MAX_URLS pages.
 *
 * The SAME CODE runs in the Magento extension (Model/PageEdits/CachePurge.php)
 * and the PrestaShop module (classes/JoryioCachePurge.php): everything between
 * the "purge core" markers is byte-identical in the three copies, pinned by the
 * backend's store-cache-purge-parity.spec.ts. Change one, change all three.
 * Which cache is there and how it is cleared is each platform's own
 * (Joryio_Page_Cache here).
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Cache_Purge {

    // ---- joryio-purge-core:begin ----

    /** GET {api}/api + VERSION_ROUTE?sdkKey= - the poll; the SDK key in the query string only. */
    const VERSION_ROUTE = '/v1/in-app/server-content-version';
    const SIGNATURE_CONTEXT = 'joryio-cache-purge-v1';
    const SIGNATURE_HEADER = 'X-Joryio-Signature';
    const TIMESTAMP_HEADER = 'X-Joryio-Timestamp';
    /** A push signed further than this from the store's clock is refused. */
    const MAX_SKEW_SECONDS = 300;
    /** The poll: at most once per this many seconds. */
    const POLL_INTERVAL_SECONDS = 900;
    /** Seconds the poll waits for Joryio (it runs in cron, never in a visitor's page). */
    const POLL_TIMEOUT_SECONDS = 5.0;
    /** More pages than this = purge everything. */
    const MAX_URLS = 50;
    /** Largest push / poll body read. */
    const MAX_BODY_BYTES = 65536;
    const DOCUMENT_VERSION = 1;
    /** What the settings page says when a cache was found that the plugin cannot clear (each platform translates it). */
    const NOTICE = "Your page cache can't be cleared automatically - clear it after publishing";

    /**
     * The derived signing key (raw bytes).
     *
     * @param string $plugin_key
     * @return string
     */
    public static function signing_key($plugin_key) {
        return hash_hmac('sha256', self::SIGNATURE_CONTEXT, (string) $plugin_key, true);
    }

    /**
     * The signature header value for a body: "v1=<hex>".
     *
     * @param string $plugin_key
     * @param int    $timestamp unix seconds
     * @param string $body the raw request body
     * @return string
     */
    public static function sign($plugin_key, $timestamp, $body) {
        return 'v1=' . hash_hmac('sha256', (int) $timestamp . '.' . (string) $body, self::signing_key($plugin_key));
    }

    /**
     * Check a push. Never throws.
     *
     * @param string $plugin_key
     * @param mixed  $timestamp the TIMESTAMP_HEADER value
     * @param mixed  $signature the SIGNATURE_HEADER value
     * @param string $body the raw request body
     * @param int    $now unix seconds
     * @return string ok | malformed | stale | bad_signature | no_key
     */
    public static function verify($plugin_key, $timestamp, $signature, $body, $now) {
        if (!is_string($plugin_key) || $plugin_key === '') {
            return 'no_key';
        }
        if (!is_string($timestamp) || !preg_match('/^[0-9]{9,11}$/', $timestamp) || !is_string($signature) || !preg_match('/^v1=[a-f0-9]{64}$/', $signature)) {
            return 'malformed';
        }
        if (!is_string($body) || strlen($body) > self::MAX_BODY_BYTES) {
            return 'malformed';
        }
        if (abs((int) $now - (int) $timestamp) > self::MAX_SKEW_SECONDS) {
            return 'stale';
        }
        return hash_equals(self::sign($plugin_key, (int) $timestamp, $body), $signature) ? 'ok' : 'bad_signature';
    }

    /**
     * The poll address, or null without a key.
     *
     * @param string $api_base e.g. https://api-eu1.joryio.com (with or without /api)
     * @param string $sdk_key
     * @return string|null
     */
    public static function version_request_url($api_base, $sdk_key) {
        $base = rtrim(trim((string) $api_base), '/');
        if (substr($base, -4) === '/api') {
            $base = substr($base, 0, -4);
        }
        if ($base === '' || !preg_match('#^https?://#i', $base) || (string) $sdk_key === '') {
            return null;
        }
        return $base . '/api' . self::VERSION_ROUTE . '?sdkKey=' . rawurlencode((string) $sdk_key);
    }

    /**
     * Is a poll due? Only while the server-side step runs on this store.
     *
     * @param bool     $server_side_on runs_on_server() and connected
     * @param int|null $last_check unix seconds of the last poll (null = never)
     * @param int      $now
     * @return bool
     */
    public static function poll_due($server_side_on, $last_check, $now) {
        if (!$server_side_on) {
            return false;
        }
        return $last_check === null || $last_check === false || $last_check === '' || (int) $now - (int) $last_check >= self::POLL_INTERVAL_SECONDS || (int) $last_check > (int) $now;
    }

    /**
     * Joryio's document (push body or poll answer), or null when it is not one.
     *
     * @param mixed $body
     * @return array|null {version: int, oldest: int, changes: array<{v: int, all: bool, rules: array<{op, value}>}>}
     */
    public static function parse_document($body) {
        if (!is_string($body) || $body === '' || strlen($body) > self::MAX_BODY_BYTES) {
            return null;
        }
        $data = json_decode($body, true);
        if (!is_array($data) || empty($data['success']) || !isset($data['version']) || !is_int($data['version']) || $data['version'] < 0) {
            return null;
        }
        if (isset($data['dv']) && $data['dv'] !== self::DOCUMENT_VERSION) {
            return null;
        }
        $version = $data['version'];
        $oldest = isset($data['oldest']) && is_int($data['oldest']) ? $data['oldest'] : $version + 1;
        $changes = array();
        if (isset($data['changes']) && is_array($data['changes'])) {
            foreach (array_slice($data['changes'], 0, 100) as $c) {
                if (!is_array($c) || !isset($c['v']) || !is_int($c['v']) || $c['v'] > $version) {
                    continue;
                }
                $rules = array();
                $all = !empty($c['all']) || !isset($c['rules']) || !is_array($c['rules']);
                if (!$all) {
                    foreach ($c['rules'] as $r) {
                        if (!is_array($r) || !isset($r['op'], $r['value']) || !is_string($r['op']) || !is_string($r['value'])) {
                            $all = true;
                            break;
                        }
                        $rules[] = array('op' => $r['op'], 'value' => $r['value']);
                    }
                }
                $changes[] = array('v' => $c['v'], 'all' => $all, 'rules' => $all ? array() : $rules);
            }
        }
        return array('version' => $version, 'oldest' => $oldest, 'changes' => $changes);
    }

    /**
     * The site's URLs for one changed rule: an array (empty = the rule names no
     * page of this site), or null when it cannot be turned into pages (purge all).
     *
     * @param array  $rule {op, value}
     * @param string $site_url the site's home URL (its origin is used)
     * @return array|null
     */
    public static function rule_urls($rule, $site_url) {
        if (!preg_match('#^(https?://[^/?\#\s]+)#i', trim((string) $site_url), $site)) {
            return null;
        }
        $origin = $site[1];
        $op = isset($rule['op']) ? $rule['op'] : '';
        $value = isset($rule['value']) ? trim((string) $rule['value']) : '';
        if ($value === '' || ($op !== 'equals' && $op !== 'matches') || strpos($value, '*') !== false) {
            return null; // `contains`, a wildcard, an unknown operator: no page list
        }
        if (preg_match('#^(https?://[^/?\#\s]+)([^?\#]*)#i', $value, $m)) {
            if (strtolower($m[1]) !== strtolower($origin)) {
                return array(); // another site's page
            }
            $path = $m[2] === '' ? '/' : $m[2];
        } else {
            $path = preg_replace('/[?\#].*$/s', '', $value);
        }
        if ($path === '' || $path[0] !== '/' || preg_match('/[\s<>"\'\\\\]/', $path)) {
            return array(); // Joryio matches it to no page
        }
        if ($path === '/') {
            return array($origin . '/');
        }
        $path = rtrim($path, '/');
        // "/sale" and "/sale/" are one page to Joryio, two keys to a cache.
        return array($origin . $path, $origin . $path . '/');
    }

    /**
     * What to do with a document. Pure.
     *
     * @param array|null $doc parse_document()
     * @param int|null   $stored the version this store last acted on (null = never)
     * @param string     $site_url
     * @param bool       $is_push a signed push (true) or the poll (false)
     * @return array {record: bool, version: int|null, purge: 'none'|'all'|'urls', urls: string[], reason: string}
     */
    public static function decide($doc, $stored, $site_url, $is_push) {
        $none = array('record' => false, 'version' => $stored, 'purge' => 'none', 'urls' => array(), 'reason' => 'invalid');
        if (!is_array($doc)) {
            return $none;
        }
        $version = $doc['version'];
        $stored = ($stored === null || $stored === false || $stored === '') ? null : (int) $stored;
        if ($stored !== null && $version === $stored) {
            return array('record' => false, 'version' => $stored, 'purge' => 'none', 'urls' => array(), 'reason' => 'unchanged');
        }
        if ($stored !== null && $version < $stored) {
            if ($is_push) {
                return array('record' => false, 'version' => $stored, 'purge' => 'none', 'urls' => array(), 'reason' => 'stale'); // an old push replayed
            }
            return array('record' => true, 'version' => $version, 'purge' => 'all', 'urls' => array(), 'reason' => 'reset');
        }
        if ($stored === null && !$is_push) {
            // First check: nothing is known about what the cache holds - keep the number, purge nothing.
            return array('record' => true, 'version' => $version, 'purge' => 'none', 'urls' => array(), 'reason' => 'first');
        }
        $since = $stored === null ? $version - 1 : $stored;
        $all = $since < $doc['oldest'] - 1; // Joryio no longer lists every change since
        $urls = array();
        foreach ($doc['changes'] as $c) {
            if ($all || $c['v'] <= $since) {
                continue;
            }
            if ($c['all']) {
                $all = true;
                break;
            }
            foreach ($c['rules'] as $r) {
                $u = self::rule_urls($r, $site_url);
                if ($u === null) {
                    $all = true;
                    break 2;
                }
                foreach ($u as $one) {
                    $urls[$one] = true;
                }
            }
        }
        if (!$all && count($urls) > self::MAX_URLS) {
            $all = true;
        }
        if ($all) {
            return array('record' => true, 'version' => $version, 'purge' => 'all', 'urls' => array(), 'reason' => 'changes');
        }
        return array('record' => true, 'version' => $version, 'purge' => $urls ? 'urls' : 'none', 'urls' => array_keys($urls), 'reason' => 'changes');
    }

    /**
     * The plugin's answer to a push, and what it keeps for its settings page.
     *
     * @param array    $decision decide()
     * @param string[] $caches the detected page caches (ids)
     * @param bool     $auto_clear every detected cache was cleared by the plugin
     * @return array
     */
    public static function report($decision, $caches, $auto_clear) {
        $purged = $decision['reason'] === 'stale' ? 'stale' : $decision['purge'];
        return array(
            'ok' => true,
            'version' => $decision['version'] === null ? 0 : (int) $decision['version'],
            'purged' => $purged,
            'caches' => array_values(array_map('strval', (array) $caches)),
            'autoClear' => (bool) $auto_clear,
        );
    }

    /**
     * The notice for the settings page, or null: a cache was found and it cannot be cleared automatically.
     *
     * @param string[] $caches detected
     * @param string[] $manual the detected ones the plugin cannot clear
     * @return string|null
     */
    public static function notice($caches, $manual) {
        return ($caches && $manual) ? self::NOTICE : null;
    }

    /**
     * The part of a server-page-edits answer's cache key that ties it to the
     * content version: after a purge the store asks Joryio again instead of
     * re-rendering the purged pages from an answer kept from before.
     *
     * @param int|null $version
     * @return string
     */
    public static function answer_key_suffix($version) {
        return ($version === null || $version === false || $version === '') ? '' : '|cv' . (int) $version;
    }

    // ---- joryio-purge-core:end ----
}
