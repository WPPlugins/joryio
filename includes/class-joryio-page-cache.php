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
        'advanced_cache' => 'advanced-cache.php',
    );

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
        }
        // phpcs:enable
    }
}
