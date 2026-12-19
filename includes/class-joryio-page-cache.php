<?php
/**
 * The page caches of a WordPress site (1.6.48, BACKLOG D468): which are
 * there, and clearing them - by URL where the cache offers it, otherwise all.
 *
 * ONE list for the whole plugin: the purge Joryio asks for when what it
 * applies on the server changes (Joryio_Page_Cache_Sync), and the purge after
 * a settings save, connect or update (Joryio::purge_page_caches). Every call
 * is guarded (function_exists / class_exists / defined) and caught: a cache
 * plugin's error never reaches the page or Joryio's request.
 *
 * Cache ids are wire values (the plugin's answer to Joryio's push, shown in
 * the Joryio dashboard), the same snake case on the three store plugins.
 *
 * "Manual" caches are ones the plugin can see but cannot clear (a generic
 * advanced-cache.php drop-in, Batcache without a URL list): the settings page
 * then tells the merchant to clear it after publishing.
 *
 * Each call below is the cache's own public API, checked against its source
 * or its host's documentation (2026-12-15, BACKLOG D468 follow-up):
 *  - Kinsta: the Kinsta MU plugin's `$kinsta_muplugin->kinsta_cache_purge`
 *    (Kinsta\Cache_Purge::purge_complete_site_cache, the full-page cache - what
 *    its "Clear cache" and `wp kinsta cache purge --site` do);
 *  - WP Engine: `WpeCommon::purge_varnish_cache()` (wpengine.com/support/cache:
 *    no post id = the whole domain, a post id = that post's URL);
 *  - Nginx Helper: the `rt_nginx_helper_purge_all` action it exposes for other plugins;
 *  - Proxy Cache Purge (Varnish HTTP Purge): its documented filters
 *    `varnish_http_purge_events` + `varnish_http_purge_events_full` register
 *    our own action as a "purge everything" event (register_hooks, before `init`);
 *  - Hummingbird: the `wphb_clear_page_cache` action (no post id = everything);
 *  - Cache Enabler: Cache_Enabler::clear_page_cache_by_url / clear_complete_cache;
 *  - WP-Optimize: WP_Optimize()->get_page_cache() (WPO_Page_Cache::purge, and
 *    WPO_Page_Cache::delete_cache_by_url), only when its page cache is on.
 * Breeze needs nothing more for Varnish: its `breeze_clear_all_cache` clears
 * Varnish whenever Varnish answers (Breeze 2.6.8, Breeze_Admin::breeze_clear_varnish,
 * gated only by is_varnish_cache_started()); "Auto purge Varnish" only gates
 * Breeze's own purges on post saves.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Page_Cache {

    /** Readable names for the settings page (product names, not translated). */
    const NAMES = array(
        'wp_rocket' => 'WP Rocket',
        'litespeed' => 'LiteSpeed Cache',
        'w3tc' => 'W3 Total Cache',
        'wp_super_cache' => 'WP Super Cache',
        'wp_fastest_cache' => 'WP Fastest Cache',
        'sg_optimizer' => 'SiteGround Optimizer',
        'breeze' => 'Breeze',
        'cloudflare_apo' => 'Cloudflare (APO)',
        'batcache' => 'Batcache',
        'kinsta' => 'Kinsta',
        'wp_engine' => 'WP Engine',
        'nginx_helper' => 'Nginx Helper',
        'proxy_cache_purge' => 'Proxy Cache Purge',
        'hummingbird' => 'Hummingbird',
        'cache_enabler' => 'Cache Enabler',
        'wp_optimize' => 'WP-Optimize',
        'advanced_cache' => 'advanced-cache.php',
    );

    /** Our "purge everything" event, registered with Proxy Cache Purge (register_hooks). */
    const PROXY_PURGE_ALL_ACTION = 'joryio_proxy_cache_purge_all';

    /**
     * Hooks that must be in place before `init` (called from Joryio::init on
     * plugins_loaded): Proxy Cache Purge reads its event lists on `init`.
     */
    public static function register_hooks() {
        if (!function_exists('add_filter')) {
            return;
        }
        $add = function ($events) {
            $events = is_array($events) ? $events : array();
            if (!in_array(self::PROXY_PURGE_ALL_ACTION, $events, true)) {
                $events[] = self::PROXY_PURGE_ALL_ACTION;
            }
            return $events;
        };
        // Its own filters (both, as its source asks): our action purges the whole cache.
        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        add_filter('varnish_http_purge_events', $add);
        add_filter('varnish_http_purge_events_full', $add);
        // phpcs:enable
    }

    /** The Kinsta MU plugin's purger, or null. */
    private static function kinsta_purger() {
        global $kinsta_muplugin;
        $p = (is_object($kinsta_muplugin) && isset($kinsta_muplugin->kinsta_cache_purge)) ? $kinsta_muplugin->kinsta_cache_purge : null;
        return (is_object($p) && method_exists($p, 'purge_complete_site_cache')) ? $p : null;
    }

    /** WP-Optimize's page cache when it is on, or null. */
    private static function wp_optimize_cache() {
        if (!function_exists('WP_Optimize')) {
            return null;
        }
        $wpo = WP_Optimize();
        $cache = (is_object($wpo) && method_exists($wpo, 'get_page_cache')) ? $wpo->get_page_cache() : null;
        return (is_object($cache) && method_exists($cache, 'is_enabled') && method_exists($cache, 'purge') && $cache->is_enabled()) ? $cache : null;
    }

    /**
     * The page caches found on this site, in a fixed order.
     *
     * @return string[] cache ids
     */
    public static function detect() {
        $found = array();
        try {
            if (function_exists('rocket_clean_domain')) {
                $found[] = 'wp_rocket';
            }
            if (defined('LSCWP_V') || class_exists('\LiteSpeed\Core')) {
                $found[] = 'litespeed';
            }
            if (function_exists('w3tc_flush_all')) {
                $found[] = 'w3tc';
            }
            if (function_exists('wp_cache_clear_cache')) {
                $found[] = 'wp_super_cache';
            }
            if (class_exists('WpFastestCache') || defined('WPFC_WP_PLUGIN_DIR')) {
                $found[] = 'wp_fastest_cache';
            }
            if (function_exists('sg_cachepress_purge_cache')) {
                $found[] = 'sg_optimizer';
            }
            if (defined('BREEZE_VERSION')) {
                $found[] = 'breeze';
            }
            if (class_exists('\CF\WordPress\Hooks')) {
                $found[] = 'cloudflare_apo';
            }
            if (function_exists('batcache_clear_url')) {
                $found[] = 'batcache';
            }
            if (self::kinsta_purger()) {
                $found[] = 'kinsta';
            }
            if (class_exists('WpeCommon') && method_exists('WpeCommon', 'purge_varnish_cache')) {
                $found[] = 'wp_engine';
            }
            if (class_exists('Nginx_Helper')) {
                $found[] = 'nginx_helper';
            }
            if (class_exists('VarnishPurger')) {
                $found[] = 'proxy_cache_purge';
            }
            if (class_exists('\Hummingbird\Core\Modules\Page_Cache')) {
                $found[] = 'hummingbird';
            }
            if (class_exists('Cache_Enabler') && method_exists('Cache_Enabler', 'clear_complete_cache')) {
                $found[] = 'cache_enabler';
            }
            if (self::wp_optimize_cache()) {
                $found[] = 'wp_optimize';
            }
            // A page-cache drop-in none of the plugins above owns: seen, not clearable.
            if (!$found && defined('WP_CACHE') && WP_CACHE && defined('WP_CONTENT_DIR') && file_exists(WP_CONTENT_DIR . '/advanced-cache.php')) {
                $found[] = 'advanced_cache';
            }
        } catch (\Throwable $e) {
            return $found;
        }
        return $found;
    }

    /**
     * The detected caches the plugin cannot clear for this kind of purge.
     *
     * @param string[] $caches detect()
     * @param string   $mode 'all' | 'urls'
     * @return string[]
     */
    public static function manual($caches, $mode = 'all') {
        $out = array();
        foreach ($caches as $id) {
            if ($id === 'advanced_cache' || ($id === 'batcache' && $mode !== 'urls')) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * Clear the page caches. 'urls': each cache that can clear one URL does so
     * for every URL; a cache that cannot is cleared whole. 'all': everything.
     * 'none': nothing is cleared.
     *
     * @param string   $mode 'all' | 'urls' | 'none'
     * @param string[] $urls absolute URLs (for 'urls')
     * @return array {caches: string[], manual: string[], autoClear: bool, errors: int}
     */
    public static function purge($mode, $urls = array()) {
        $caches = self::detect();
        $errors = 0;
        $urls = $mode === 'urls' ? array_values(array_filter((array) $urls, 'is_string')) : array();
        if ($mode === 'urls' && !$urls) {
            $mode = 'none';
        }
        if ($mode !== 'none') {
            foreach ($caches as $id) {
                try {
                    self::purge_one($id, $mode, $urls);
                } catch (\Throwable $e) {
                    $errors++;
                }
            }
            try {
                // For a site's own code (or a cache not listed here): an empty list = everything.
                do_action('joryio_purge_page_caches', $urls);
            } catch (\Throwable $e) {
                $errors++;
            }
        }
        $manual = self::manual($caches, $mode === 'none' ? 'all' : $mode);
        return array('caches' => $caches, 'manual' => $manual, 'autoClear' => !$manual && $errors === 0, 'errors' => $errors);
    }

    /**
     * One cache.
     *
     * @param string   $id
     * @param string   $mode
     * @param string[] $urls
     */
    private static function purge_one($id, $mode, $urls) {
        $by_url = $mode === 'urls';
        // These are the cache plugins' own hooks, so they carry their prefixes.
        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        switch ($id) {
            case 'wp_rocket':
                if ($by_url && function_exists('rocket_clean_files')) {
                    rocket_clean_files($urls);
                } else {
                    rocket_clean_domain();
                }
                break;
            case 'litespeed':
                if ($by_url) {
                    foreach ($urls as $u) {
                        do_action('litespeed_purge_url', $u);
                    }
                } else {
                    do_action('litespeed_purge_all');
                }
                break;
            case 'w3tc':
                if ($by_url && function_exists('w3tc_flush_url')) {
                    foreach ($urls as $u) {
                        w3tc_flush_url($u);
                    }
                } else {
                    w3tc_flush_all();
                }
                break;
            case 'wp_super_cache':
                if ($by_url && function_exists('wpsc_delete_url_cache')) {
                    foreach ($urls as $u) {
                        wpsc_delete_url_cache($u);
                    }
                } else {
                    wp_cache_clear_cache();
                }
                break;
            case 'wp_fastest_cache':
                do_action('wpfc_clear_all_cache'); // no URL purge in its public API
                break;
            case 'sg_optimizer':
                if ($by_url) {
                    foreach ($urls as $u) {
                        sg_cachepress_purge_cache($u);
                    }
                } else {
                    sg_cachepress_purge_cache();
                }
                break;
            case 'breeze':
                do_action('breeze_clear_all_cache');
                break;
            case 'cloudflare_apo':
                // The Cloudflare plugin purges by post, not by URL: everything.
                $hooks = new \CF\WordPress\Hooks();
                if (method_exists($hooks, 'purgeCacheEverything')) {
                    $hooks->purgeCacheEverything();
                }
                break;
            case 'batcache':
                if ($by_url) {
                    foreach ($urls as $u) {
                        batcache_clear_url($u);
                    }
                }
                break;
            case 'kinsta':
                // Its full-page cache; it purges by post, not by URL: everything.
                $k = self::kinsta_purger();
                if ($k) {
                    $k->purge_complete_site_cache();
                }
                break;
            case 'wp_engine':
                $ids = array();
                if ($by_url && function_exists('url_to_postid')) {
                    foreach ($urls as $u) {
                        $id = (int) url_to_postid($u);
                        if ($id <= 0) {
                            $ids = array(); // a URL that is not a post (the home page, an archive): the whole domain
                            break;
                        }
                        $ids[] = $id;
                    }
                }
                if ($ids) {
                    foreach (array_unique($ids) as $id) {
                        \WpeCommon::purge_varnish_cache($id);
                    }
                } else {
                    \WpeCommon::purge_varnish_cache();
                }
                break;
            case 'nginx_helper':
                do_action('rt_nginx_helper_purge_all');
                break;
            case 'proxy_cache_purge':
                // Registered as a full purge event (register_hooks); it sends the purge on shutdown.
                do_action('joryio_proxy_cache_purge_all', 0); // = self::PROXY_PURGE_ALL_ACTION; a literal so Plugin Check sees the prefix
                break;
            case 'hummingbird':
                do_action('wphb_clear_page_cache');
                break;
            case 'cache_enabler':
                if ($by_url && method_exists('Cache_Enabler', 'clear_page_cache_by_url')) {
                    foreach ($urls as $u) {
                        \Cache_Enabler::clear_page_cache_by_url($u);
                    }
                } else {
                    \Cache_Enabler::clear_complete_cache();
                }
                break;
            case 'wp_optimize':
                $cache = self::wp_optimize_cache();
                if ($by_url && class_exists('WPO_Page_Cache') && method_exists('WPO_Page_Cache', 'delete_cache_by_url')) {
                    foreach ($urls as $u) {
                        \WPO_Page_Cache::delete_cache_by_url($u);
                    }
                } elseif ($cache) {
                    $cache->purge();
                }
                break;
        }
        // phpcs:enable
    }
}
