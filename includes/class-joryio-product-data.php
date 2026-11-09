<?php
/**
 * Product payload helpers: the pure part.
 *
 * No WordPress or WooCommerce calls in here, so it can be exercised with plain
 * PHP (tests/product-data-test.php). Joryio_Events::format_product_data reads
 * the product and hands the raw values to these.
 *
 * The plain-text rules mirror the backend's toPlainTextDescription
 * (packages/backend/src/modules/ecommerce/woocommerce/woocommerce-product.mapper.ts);
 * the backend still converts the raw HTML itself, so a store on an older
 * plugin and the REST webhook end in the same text.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Product_Data {

    /** Same bound as the backend's catalog description. */
    const DESCRIPTION_MAX = 5000;

    /** Brand taxonomies, in order: WooCommerce core Brands (9.6+), Perfect Brands, YITH Brands. */
    const BRAND_TAXONOMIES = array('product_brand', 'pwb-brand', 'yith_product_brand');

    const TEXT_MAX = 255;
    const ATTRIBUTE_NAMES_MAX = 50;
    const ATTRIBUTE_VALUES_MAX = 100;

    /**
     * HTML (+ shortcodes) to bounded plain text.
     *
     * @param mixed $html Raw description.
     * @param int   $max  Maximum length in characters.
     * @return string Empty string when there is no text.
     */
    public static function plain_text($html, $max = self::DESCRIPTION_MAX) {
        if (!is_string($html) || trim($html) === '') {
            return '';
        }
        $s = preg_replace('/<!--.*?-->/s', ' ', $html);
        $s = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $s);
        $s = preg_replace('/<\/?(p|div|br|li|ul|ol|h[1-6]|tr|td|th|table|section|article|blockquote|hr)\b[^>]*>/i', ' ', $s);
        $s = preg_replace('/<[^>]*>/', '', $s);
        $s = self::strip_shortcodes($s);
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = trim(preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', $s)));
        if ($s === '') {
            return '';
        }
        if (mb_strlen($s, 'UTF-8') <= $max) {
            return $s;
        }
        $cut = mb_substr($s, 0, $max - 1, 'UTF-8');
        $last_space = mb_strrpos($cut, ' ', 0, 'UTF-8');
        if ($last_space !== false && $last_space > $max * 0.8) {
            $cut = mb_substr($cut, 0, $last_space, 'UTF-8');
        }
        return rtrim($cut) . "\xE2\x80\xA6";
    }

    /**
     * Remove shortcode tags a page builder left as literal text, keeping the
     * text they wrap. Removed: every closing tag, and an opening tag that is
     * closed somewhere, carries key=value attributes, is self-closing, or has
     * an underscore in its name. A bare "[size M]" stays.
     *
     * @param string $s Text.
     * @return string
     */
    public static function strip_shortcodes($s) {
        $closing = array();
        if (preg_match_all('/\[\/([a-z][\w-]*)\]/i', $s, $m)) {
            foreach ($m[1] as $name) {
                $closing[strtolower($name)] = true;
            }
        }
        $s = preg_replace_callback(
            '/\[([a-z][\w-]*)((?:\s[^\[\]]*)?\/?)\]/i',
            function ($m) use ($closing) {
                $name = strtolower($m[1]);
                $rest = $m[2];
                if (isset($closing[$name]) || strpos($name, '_') !== false || strpos($rest, '=') !== false || preg_match('/\/\s*$/', $rest)) {
                    return ' ';
                }
                return $m[0];
            },
            $s
        );
        return preg_replace('/\[\/[a-z][\w-]*\]/i', ' ', $s);
    }

    /**
     * Brand names from the first brand taxonomy that has any for the product.
     *
     * @param array $names_by_taxonomy taxonomy => list of term names (only taxonomies that exist).
     * @return array List of names (may be empty).
     */
    public static function brand_names($names_by_taxonomy) {
        foreach (self::BRAND_TAXONOMIES as $taxonomy) {
            if (empty($names_by_taxonomy[$taxonomy]) || !is_array($names_by_taxonomy[$taxonomy])) {
                continue;
            }
            $names = self::clean_list($names_by_taxonomy[$taxonomy]);
            if ($names) {
                return $names;
            }
        }
        return array();
    }

    /**
     * Structured attributes: label => values, trimmed, de-duplicated, bounded.
     *
     * @param array $pairs List of array(label, values[]).
     * @return array
     */
    public static function attributes($pairs) {
        $out = array();
        foreach ((array) $pairs as $pair) {
            if (!is_array($pair) || count($pair) < 2) {
                continue;
            }
            $label = self::clean_text($pair[0]);
            if ($label === '' || !is_array($pair[1])) {
                continue;
            }
            $values = array_slice(self::clean_list($pair[1]), 0, self::ATTRIBUTE_VALUES_MAX);
            if (!$values) {
                continue;
            }
            if (isset($out[$label])) {
                $out[$label] = array_slice(array_values(array_unique(array_merge($out[$label], $values))), 0, self::ATTRIBUTE_VALUES_MAX);
            } elseif (count($out) < self::ATTRIBUTE_NAMES_MAX) {
                $out[$label] = $values;
            }
        }
        return $out;
    }

    /**
     * A UNIX time as the UTC string the backend orders writes by
     * (same format as WooCommerce REST `date_modified_gmt`).
     *
     * @param int|null $timestamp
     * @return string|null
     */
    public static function gmt($timestamp) {
        if (!is_int($timestamp) && !(is_string($timestamp) && ctype_digit($timestamp))) {
            return null;
        }
        return gmdate('Y-m-d\TH:i:s', (int) $timestamp);
    }

    /**
     * GTIN / UPC / EAN / ISBN as a trimmed string ('' when the product has none).
     *
     * @param mixed $value
     * @return string
     */
    public static function gtin($value) {
        if (!is_string($value) && !is_int($value)) {
            return '';
        }
        return substr(trim((string) $value), 0, 64);
    }

    /**
     * @param mixed $value
     * @return string
     */
    private static function clean_text($value) {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return '';
        }
        $s = trim(preg_replace('/\s+/u', ' ', (string) $value));
        return mb_substr($s, 0, self::TEXT_MAX, 'UTF-8');
    }

    /**
     * @param array $list
     * @return array Non-empty, unique, in order.
     */
    private static function clean_list($list) {
        $out = array();
        foreach ((array) $list as $v) {
            $c = self::clean_text($v);
            if ($c !== '' && !in_array($c, $out, true)) {
                $out[] = $c;
            }
        }
        return $out;
    }
}
