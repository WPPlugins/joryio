<?php
/**
 * The attribution parameters a Joryio message link carries, and nothing else
 * (1.6.11, D219 - the same rule as Magento 1.4.12 and PrestaShop 1.2.6).
 *
 * Joryio's click redirect appends jr_cid / jr_jid (opaque, encrypted campaign
 * and journey ids) and utm_* to every destination. The order event reads them
 * from the joryio_* cookies (Joryio_Events::get_order_attribution). The cart
 * recovery link (Joryio_Cart::handle_cart_recovery) answered with a redirect
 * that dropped the query string, and nothing in the plugin wrote the
 * joryio_jr_* cookies at all - so an order from the abandoned-cart message
 * carried no attribution.
 *
 * pick() keeps ONLY these keys, each only in its expected shape: never the
 * recovery token, a nonce or any other parameter of the request.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Attribution_Params {

    const KEYS = array('jr_cid', 'jr_jid', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term');

    /** jr_*: "v2:" + base64 of the encrypted id (older hex / base64url forms too). */
    const ID_RE = '/^[A-Za-z0-9:+\/=_.\-]{1,512}$/';

    /** utm_*: printable text in any script, no markup or quote characters. */
    const UTM_RE = '/^[^\x00-\x1F\x7F<>"\'\\\\`]{1,255}$/u';

    /** Days the joryio_* attribution cookies live (the storefront script's value). */
    const COOKIE_DAYS = 30;

    /**
     * The allow-listed attribution parameters of $params, in a fixed order.
     * $params is raw request input ($_GET), possibly slashed by WordPress.
     *
     * @param array $params
     * @return array<string, string>
     */
    public static function pick(array $params) {
        $out = array();
        foreach (self::KEYS as $key) {
            if (!isset($params[$key]) || !is_string($params[$key])) {
                continue;
            }
            $value = trim(function_exists('wp_unslash') ? wp_unslash($params[$key]) : $params[$key]);
            $re = strpos($key, 'jr_') === 0 ? self::ID_RE : self::UTM_RE;
            if ($value !== '' && preg_match($re, $value) === 1) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * $url with the picked parameters added to its query string (a key the URL
     * already has is left alone).
     *
     * @param string $url
     * @param array<string, string> $picked
     * @return string
     */
    public static function append($url, array $picked) {
        if (!$picked) {
            return $url;
        }
        $fragment = '';
        $hash = strpos($url, '#');
        if ($hash !== false) {
            $fragment = substr($url, $hash);
            $url = substr($url, 0, $hash);
        }
        $existing = array();
        $query = (string) wp_parse_url($url, PHP_URL_QUERY);
        if ($query !== '') {
            parse_str($query, $existing);
        }
        $add = array_diff_key($picked, $existing);
        if (!$add) {
            return $url . $fragment;
        }
        return $url . (strpos($url, '?') === false ? '?' : '&') . http_build_query($add, '', '&', PHP_QUERY_RFC3986) . $fragment;
    }

    /**
     * $url without its `jr_t` query parameter(s) - the click-link token
     * Joryio's click redirect adds (1.6.44), a credential that is never
     * stored or forwarded. Every other byte of the URL is kept as it was.
     *
     * @param string $url
     * @return string
     */
    public static function without_click_token($url) {
        $url = (string) $url;
        $hash = strpos($url, '#');
        $fragment = $hash === false ? '' : substr($url, $hash);
        $base = $hash === false ? $url : substr($url, 0, $hash);
        $q = strpos($base, '?');
        if ($q === false) {
            return $url;
        }
        $pairs = explode('&', substr($base, $q + 1));
        $kept = array();
        foreach ($pairs as $pair) {
            $eq = strpos($pair, '=');
            if (urldecode($eq === false ? $pair : substr($pair, 0, $eq)) !== 'jr_t') {
                $kept[] = $pair;
            }
        }
        if (count($kept) === count($pairs)) {
            return $url;
        }
        return substr($base, 0, $q) . ($kept ? '?' . implode('&', $kept) : '') . $fragment;
    }

    /**
     * Write the joryio_* cookies the order event reads, server-side - so they
     * are set even when the landing page is served from a page cache.
     *
     * @param array<string, string> $picked
     * @param callable|null $setter fn(name, value, expires) - setcookie by default
     */
    public static function set_cookies(array $picked, $setter = null) {
        if (!$picked) {
            return;
        }
        $expires = time() + self::COOKIE_DAYS * 86400;
        foreach ($picked as $key => $value) {
            $name = 'joryio_' . $key;
            if ($setter) {
                call_user_func($setter, $name, $value, $expires);
            } elseif (!headers_sent()) {
                setcookie($name, $value, array(
                    'expires' => $expires,
                    'path' => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
                    'domain' => defined('COOKIE_DOMAIN') ? (string) COOKIE_DOMAIN : '',
                    'secure' => function_exists('is_ssl') ? is_ssl() : false,
                    'httponly' => false,
                    'samesite' => 'Lax',
                ));
                $_COOKIE[$name] = $value;
            }
        }
    }
}
