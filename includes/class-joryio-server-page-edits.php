<?php
/**
 * Server-side page edits (1.6.45, BACKLOG D450): the pure part.
 *
 * Joryio page-edit campaigns change elements of the store's own pages
 * (replace a text, an image, a link, hide an element, insert a placement).
 * The web SDK applies them in the browser; this class applies the ones that
 * are the SAME FOR EVERY VISITOR in the HTML before it is sent, so there is
 * no flicker and a page cache keeps the edited page. Joryio decides which
 * those are (GET /v1/in-app/server-page-edits, backend
 * common/web-experience/server-page-edits.ts): audience everyone, one
 * treatment and no control, no personalization. A/B variants and personalized
 * edits stay in the browser - the visitor's variant is assigned per person,
 * which a page cache cannot reproduce.
 *
 * The SAME CODE runs in the Magento extension (Model/PageEdits/ServerPageEdits.php)
 * and the PrestaShop module (classes/JoryioServerPageEdits.php): everything
 * between the "shared core" markers is byte-identical in the three copies,
 * pinned by the backend's server-page-edits-parity.spec.ts. Change one, change
 * all three.
 *
 * How it applies, and why not DOMDocument: the page is NEVER re-serialized.
 * A small HTML tokenizer (the HTML standard's tokenizer rules: raw text,
 * comments, attributes, void elements, implied end tags) builds the element
 * tree with byte offsets, the CSS selector is matched on that tree, and each
 * edit is a splice of the original bytes - so a page whose markup libxml
 * would "repair" (inline scripts, HTML5 elements, SVG) comes out byte for byte
 * the same except the edited spots. Whenever the tree may differ from the one
 * a browser builds (misnested formatting tags, table foster-parenting, content
 * before <body>, an unsupported selector), nothing is applied for that edit or
 * that page - and the web SDK applies it in the browser exactly as before.
 *
 * Operations: replace_text as text (escaped, never HTML), replace_image and
 * replace_link with absolute http(s) addresses only, hide, and
 * insert_placement as an empty placeholder the SDK fills. No raw HTML is ever
 * written. Marker for the SDK (it never re-applies or double-counts these):
 * a JSON data block (type application/json, id joryio-server-page-edits, built
 * by the platform: on WordPress with wp_get_inline_script_tag()),
 * data-joryio-applied="<campaignId>:<editId>" on each changed element, the
 * undo data in data-joryio-orig (and a <template data-joryio-orig> with a
 * replaced element's original content), data-joryio-server-spot on an
 * inserted placeholder.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Server_Page_Edits {

    // ---- joryio-shared-core:begin ----

    /** GET {api}/v1/in-app/server-page-edits - the SDK key in the query string only. */
    const ROUTE = '/v1/in-app/server-page-edits';
    const MARKER_ID = 'joryio-server-page-edits';
    const APPLIED_ATTR = 'data-joryio-applied';
    const ORIG_ATTR = 'data-joryio-orig';
    const SPOT_ATTR = 'data-joryio-server-spot';
    const MARKER_VERSION = 1;
    /** Seconds an answer is kept (Joryio says it in ttlSeconds; never longer than this). */
    const TTL_SECONDS = 60;
    /** Seconds the store waits for Joryio at most; then the page goes out unedited. */
    const TIMEOUT_SECONDS = 1.0;
    /** After a failed fetch, no new attempt for this long (one slow wait, not one per page). */
    const FAILURE_BACKOFF_SECONDS = 30;
    /** Pages larger than this are sent unedited (the browser applies the edits). */
    const MAX_HTML_BYTES = 3000000;

    /**
     * Server-filled placement slots (BACKLOG D466, backend common/placements/server-slot-fills.ts):
     * a slot whose winning answer is the same for every visitor arrives in the answer's `fills`,
     * already drawn the way the web SDK draws it; the slot element gets FILLED_ATTR, the fill's
     * wrapper carries FILL_ATTR, and the marker block lists the fills written.
     */
    const FILLED_ATTR = 'data-joryio-server-filled';
    const FILL_ATTR = 'data-joryio-server-fill';
    const SLOT_ATTR = 'data-joryio-placement';
    const STATE_ATTR = 'data-joryio-placement-state';
    const FILL_KINDS = array('html', 'products');
    const MAX_FILLS = 20;
    const MAX_FILL_BYTES = 200000;
    // Hex length of a fill's `rev` (backend SERVER_SLOT_FILLS.revLength), copied into the marker.
    const FILL_REV_LENGTH = 16;

    /**
     * Reserved height (owner 2026-12-15, backend common/placements/placement-reserved-height.ts):
     * the space a placement slot keeps while its content loads, from the placement's settings -
     * the same for every visitor, so safe in a shared page cache. Written as one style element
     * (id HEIGHTS_STYLE_ID, built by the platform's $style_tag) after <head> for every slot on the
     * page, filled here or left to the browser; the web SDK sets
     * COLLAPSED_ATTR on a slot that ends up empty, which the rule leaves out. Mobile = a viewport
     * at most MOBILE_MAX_WIDTH_PX wide, the breakpoint placement content itself uses.
     */
    const HEIGHTS_STYLE_ID = 'joryio-placement-heights';
    const COLLAPSED_ATTR = 'data-joryio-placement-collapsed';
    const MOBILE_MAX_WIDTH_PX = 480;
    const RESERVED_HEIGHT_MAX = 2000;
    const MAX_HEIGHTS = 50;

    const OPERATIONS = array('replace_text', 'replace_image', 'replace_link', 'hide', 'insert_placement');
    // 'replace' ("Instead of it"): the element is hidden and the placeholder put right after it.
    const POSITIONS = array('before', 'after', 'prepend', 'append', 'replace');

    private static $void = array('area' => 1, 'base' => 1, 'br' => 1, 'col' => 1, 'embed' => 1, 'hr' => 1, 'img' => 1, 'input' => 1, 'link' => 1, 'meta' => 1, 'source' => 1, 'track' => 1, 'wbr' => 1, 'param' => 1, 'keygen' => 1, 'basefont' => 1, 'bgsound' => 1, 'frame' => 1);
    private static $raw_text = array('script' => 1, 'style' => 1, 'xmp' => 1, 'iframe' => 1, 'noembed' => 1, 'noframes' => 1, 'noscript' => 1, 'textarea' => 1, 'title' => 1);
    /** Start tags that close an open <p> (HTML standard "in body"). */
    private static $closes_p = array('address' => 1, 'article' => 1, 'aside' => 1, 'blockquote' => 1, 'center' => 1, 'details' => 1, 'dialog' => 1, 'dir' => 1, 'div' => 1, 'dl' => 1, 'fieldset' => 1, 'figcaption' => 1, 'figure' => 1, 'footer' => 1, 'form' => 1, 'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1, 'header' => 1, 'hgroup' => 1, 'hr' => 1, 'main' => 1, 'menu' => 1, 'nav' => 1, 'ol' => 1, 'p' => 1, 'pre' => 1, 'listing' => 1, 'search' => 1, 'section' => 1, 'summary' => 1, 'table' => 1, 'ul' => 1, 'li' => 1, 'dd' => 1, 'dt' => 1, 'xmp' => 1);
    private static $breaks_out_of_foreign = array('b' => 1, 'big' => 1, 'blockquote' => 1, 'body' => 1, 'br' => 1, 'center' => 1, 'code' => 1, 'dd' => 1, 'div' => 1, 'dl' => 1, 'dt' => 1, 'em' => 1, 'embed' => 1, 'font' => 1, 'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1, 'head' => 1, 'hr' => 1, 'i' => 1, 'img' => 1, 'li' => 1, 'listing' => 1, 'menu' => 1, 'meta' => 1, 'nobr' => 1, 'ol' => 1, 'p' => 1, 'pre' => 1, 'ruby' => 1, 's' => 1, 'small' => 1, 'span' => 1, 'strong' => 1, 'strike' => 1, 'sub' => 1, 'sup' => 1, 'table' => 1, 'tt' => 1, 'u' => 1, 'ul' => 1, 'var' => 1);
    /** End tags that close their element through any element in between (when it is in scope). */
    private static $block_end = array('address' => 1, 'article' => 1, 'aside' => 1, 'blockquote' => 1, 'button' => 1, 'center' => 1, 'details' => 1, 'dialog' => 1, 'dir' => 1, 'div' => 1, 'dl' => 1, 'fieldset' => 1, 'figcaption' => 1, 'figure' => 1, 'footer' => 1, 'header' => 1, 'hgroup' => 1, 'listing' => 1, 'main' => 1, 'menu' => 1, 'nav' => 1, 'ol' => 1, 'pre' => 1, 'search' => 1, 'section' => 1, 'summary' => 1, 'ul' => 1, 'li' => 1, 'dd' => 1, 'dt' => 1, 'p' => 1, 'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1);
    private static $table_end = array('table' => 1, 'thead' => 1, 'tbody' => 1, 'tfoot' => 1, 'tr' => 1, 'td' => 1, 'th' => 1, 'select' => 1, 'template' => 1);
    private static $default_scope = array('applet' => 1, 'caption' => 1, 'html' => 1, 'table' => 1, 'td' => 1, 'th' => 1, 'marquee' => 1, 'object' => 1, 'template' => 1);
    private static $headings = array('h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1);
    /** Formatting elements: misnesting them runs the adoption agency algorithm - never modelled, the page is left alone. */
    private static $formatting = array('a' => 1, 'b' => 1, 'big' => 1, 'code' => 1, 'em' => 1, 'font' => 1, 'i' => 1, 'nobr' => 1, 's' => 1, 'small' => 1, 'strike' => 1, 'strong' => 1, 'tt' => 1, 'u' => 1);
    /** The "special" category: an unmatched end tag stops at one of these (and is ignored). */
    private static $special = array('address' => 1, 'applet' => 1, 'area' => 1, 'article' => 1, 'aside' => 1, 'base' => 1, 'basefont' => 1, 'bgsound' => 1, 'blockquote' => 1, 'body' => 1, 'br' => 1, 'button' => 1, 'caption' => 1, 'center' => 1, 'col' => 1, 'colgroup' => 1, 'dd' => 1, 'details' => 1, 'dir' => 1, 'div' => 1, 'dl' => 1, 'dt' => 1, 'embed' => 1, 'fieldset' => 1, 'figcaption' => 1, 'figure' => 1, 'footer' => 1, 'form' => 1, 'frame' => 1, 'frameset' => 1, 'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1, 'head' => 1, 'header' => 1, 'hgroup' => 1, 'hr' => 1, 'html' => 1, 'iframe' => 1, 'img' => 1, 'input' => 1, 'keygen' => 1, 'li' => 1, 'link' => 1, 'listing' => 1, 'main' => 1, 'marquee' => 1, 'menu' => 1, 'meta' => 1, 'nav' => 1, 'noembed' => 1, 'noframes' => 1, 'noscript' => 1, 'object' => 1, 'ol' => 1, 'p' => 1, 'param' => 1, 'plaintext' => 1, 'pre' => 1, 'script' => 1, 'search' => 1, 'section' => 1, 'select' => 1, 'source' => 1, 'style' => 1, 'summary' => 1, 'table' => 1, 'tbody' => 1, 'td' => 1, 'template' => 1, 'textarea' => 1, 'tfoot' => 1, 'th' => 1, 'thead' => 1, 'title' => 1, 'tr' => 1, 'track' => 1, 'ul' => 1, 'wbr' => 1, 'xmp' => 1);
    /** Elements implicitly closed by their parent's end tag ("generate implied end tags"). */
    private static $implied_end = array('dd' => 1, 'dt' => 1, 'li' => 1, 'optgroup' => 1, 'option' => 1, 'p' => 1, 'rb' => 1, 'rp' => 1, 'rt' => 1, 'rtc' => 1);
    private static $button_scope = array('applet' => 1, 'caption' => 1, 'html' => 1, 'table' => 1, 'td' => 1, 'th' => 1, 'marquee' => 1, 'object' => 1, 'template' => 1, 'button' => 1);
    private static $table_family = array('table' => 1, 'thead' => 1, 'tbody' => 1, 'tfoot' => 1, 'tr' => 1, 'td' => 1, 'th' => 1, 'caption' => 1, 'colgroup' => 1, 'col' => 1);
    private static $head_ok = array('base' => 1, 'basefont' => 1, 'bgsound' => 1, 'link' => 1, 'meta' => 1, 'title' => 1, 'noscript' => 1, 'noframes' => 1, 'style' => 1, 'script' => 1, 'template' => 1);
    /** A placeholder <div> may not be written inside these (the parser would move it, or the element holds no flow content). */
    private static $no_div_inside = array('p' => 1, 'table' => 1, 'thead' => 1, 'tbody' => 1, 'tfoot' => 1, 'tr' => 1, 'colgroup' => 1, 'select' => 1, 'optgroup' => 1, 'option' => 1, 'head' => 1, 'html' => 1, 'template' => 1, 'datalist' => 1, 'ruby' => 1, 'object' => 1, 'picture' => 1, 'audio' => 1, 'video' => 1, 'frameset' => 1);
    /** replace_text is written only into elements whose content is plain flow content. */
    private static $no_text_inside = array('select' => 1, 'optgroup' => 1, 'table' => 1, 'thead' => 1, 'tbody' => 1, 'tfoot' => 1, 'tr' => 1, 'colgroup' => 1, 'head' => 1, 'html' => 1, 'body' => 1, 'template' => 1, 'picture' => 1, 'audio' => 1, 'video' => 1, 'object' => 1, 'ruby' => 1, 'frameset' => 1);

    /**
     * The store's setting "Don't apply web personalization on the server"
     * (WordPress plugin 1.6.48, Magento 1.4.36, PrestaShop 1.2.30; off by
     * default). Ticked: the plugin never asks Joryio for a page's edits or slot
     * fills, starts no output buffer and never touches the HTML - the web SDK
     * applies every edit and fills every placement slot in the browser. For a page cache or another plugin that clashes with
     * changes made on the server. Each platform passes its saved checkbox value.
     *
     * @param mixed $server_off the saved setting (null or false = never saved / off)
     * @return bool true when the server-side step may run
     */
    public static function runs_on_server($server_off) {
        return !in_array($server_off, array(true, 1, '1', 'yes', 'on', 'true'), true);
    }

    /**
     * The address to ask, or null without a key or a page.
     *
     * @param string $api_base e.g. https://api-eu1.joryio.com (no /api)
     * @param string $sdk_key
     * @param string $page_url the page's absolute URL
     * @return string|null
     */
    public static function request_url($api_base, $sdk_key, $page_url) {
        $base = rtrim(trim((string) $api_base), '/');
        if (substr($base, -4) === '/api') {
            $base = substr($base, 0, -4);
        }
        $url = self::page_key($page_url);
        if ($base === '' || !preg_match('#^https?://#i', $base) || (string) $sdk_key === '' || $url === null) {
            return null;
        }
        return $base . '/api' . self::ROUTE . '?sdkKey=' . rawurlencode((string) $sdk_key) . '&url=' . rawurlencode($url);
    }

    /**
     * The page as Joryio matches it: origin + path, lowercased, no query, no
     * fragment, no trailing slash (but "/"). Also the cache key of its answer.
     *
     * @param string $page_url
     * @return string|null
     */
    public static function page_key($page_url) {
        $u = trim((string) $page_url);
        if (strlen($u) > 2048 || !preg_match('#^(https?)://([^/?\#\s]+)([^?\#\s]*)#i', $u, $m)) {
            return null;
        }
        $path = strtolower($m[3] === '' ? '/' : $m[3]);
        if (strlen($path) > 1) {
            $path = rtrim($path, '/');
            if ($path === '') {
                $path = '/';
            }
        }
        return strtolower($m[1] . '://' . $m[2]) . $path;
    }

    /**
     * Joryio's answer as the store keeps it, or null when it is not one (then
     * nothing is applied - the browser path). Every edit is re-checked here;
     * an edit this class would not apply is dropped.
     *
     * @param string|null $body the response body
     * @return array|null {enabled: bool, active: bool, ttl: int, experiences: array, fills: array, heights: array}
     */
    public static function parse_answer($body) {
        $data = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($data) || empty($data['success'])) {
            return null;
        }
        $ttl = isset($data['ttlSeconds']) && is_numeric($data['ttlSeconds']) ? (int) $data['ttlSeconds'] : self::TTL_SECONDS;
        $ttl = max(5, min(self::TTL_SECONDS, $ttl));
        $enabled = !empty($data['enabled']);
        $active = $enabled && !empty($data['active']);
        $experiences = array();
        if ($active && isset($data['experiences']) && is_array($data['experiences'])) {
            foreach (array_slice($data['experiences'], 0, 10) as $x) {
                if (!is_array($x) || !isset($x['id']) || !is_string($x['id']) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $x['id'])) {
                    continue;
                }
                // Show when (web SDK 1.4.0-beta.9): a campaign whose content is revealed later in the
                // page view (after N seconds, a scroll, exit intent, an event) is never written into
                // the HTML - the SDK applies it at that moment. The backend never sends one (reason
                // `show_when`); this is the plugin's own guard. Any value other than `load`, unknown
                // or malformed ones included, skips the whole campaign, never applies it at once.
                if (isset($x['showWhen']) && (!is_array($x['showWhen']) || !isset($x['showWhen']['kind']) || $x['showWhen']['kind'] !== 'load')) {
                    continue;
                }
                $edits = array();
                foreach ((isset($x['edits']) && is_array($x['edits']) ? array_slice($x['edits'], 0, 50) : array()) as $e) {
                    $e = self::trusted_edit($e);
                    if ($e !== null) {
                        $edits[] = $e;
                    }
                }
                if ($edits) {
                    $variant = isset($x['variantId']) && is_string($x['variantId']) && strlen($x['variantId']) <= 64 ? $x['variantId'] : null;
                    $experiences[] = array('id' => $x['id'], 'variantId' => $variant, 'edits' => $edits);
                }
            }
        }
        $fills = array();
        if ($active && isset($data['fills']) && is_array($data['fills'])) {
            $seen = array();
            foreach (array_slice($data['fills'], 0, self::MAX_FILLS) as $f) {
                $f = self::trusted_fill($f);
                if ($f !== null && !isset($seen[$f['placementKey']])) {
                    $seen[$f['placementKey']] = true;
                    $fills[] = $f;
                }
            }
        }
        $heights = array();
        if ($active && isset($data['reservedHeights']) && is_array($data['reservedHeights'])) {
            $seen = array();
            foreach (array_slice($data['reservedHeights'], 0, self::MAX_HEIGHTS) as $h) {
                $h = self::trusted_height($h);
                if ($h !== null && !isset($seen[$h['placementKey']])) {
                    $seen[$h['placementKey']] = true;
                    $heights[] = $h;
                }
            }
        }
        return array('enabled' => $enabled, 'active' => $active, 'ttl' => $ttl, 'experiences' => $experiences, 'fills' => $fills, 'heights' => $heights);
    }

    /**
     * One placement's reserved heights as this class writes them, or null: a placement key and
     * at least one whole number 1-2000 (anything else is "none").
     *
     * @param mixed $h
     * @return array|null {placementKey, desktop: int|null, mobile: int|null}
     */
    public static function trusted_height($h) {
        if (!is_array($h) || !isset($h['placementKey']) || !is_string($h['placementKey']) || !preg_match('/^[a-z0-9][a-z0-9_]{0,63}$/', $h['placementKey'])) {
            return null;
        }
        $desktop = self::height_or_null(isset($h['reservedHeightDesktop']) ? $h['reservedHeightDesktop'] : null);
        $mobile = self::height_or_null(isset($h['reservedHeightMobile']) ? $h['reservedHeightMobile'] : null);
        if ($desktop === null && $mobile === null) {
            return null;
        }
        return array('placementKey' => $h['placementKey'], 'desktop' => $desktop, 'mobile' => $mobile);
    }

    private static function height_or_null($v) {
        if (is_int($v) || (is_float($v) && floor($v) === $v)) {
            $n = (int) $v;
            return $n >= 1 && $n <= self::RESERVED_HEIGHT_MAX ? $n : null;
        }
        return null;
    }

    /**
     * The CSS of one placement's reservation - byte for byte the backend's and the web SDK's
     * placementReservedHeightCss. Empty when neither height is set.
     *
     * @param string   $key a trusted placement key
     * @param int|null $desktop
     * @param int|null $mobile
     * @return string
     */
    public static function reserved_height_css($key, $desktop, $mobile) {
        $sel = '[' . self::SLOT_ATTR . '="' . $key . '"]:not([' . self::COLLAPSED_ATTR . '])';
        return ($desktop !== null ? '@media (min-width:' . (self::MOBILE_MAX_WIDTH_PX + 1) . 'px){' . $sel . '{min-height:' . $desktop . 'px}}' : '')
            . ($mobile !== null ? '@media (max-width:' . self::MOBILE_MAX_WIDTH_PX . 'px){' . $sel . '{min-height:' . $mobile . 'px}}' : '');
    }

    /**
     * The CSS of several placements' reservations, in the answer's order.
     *
     * @param array      $heights from parse_answer()
     * @param array|null $keys placement key => true: only these (the slots on a page); null = all
     * @return string
     */
    public static function reserved_heights_css(array $heights, $keys = null) {
        $css = '';
        foreach ($heights as $h) {
            if ($keys === null || isset($keys[$h['placementKey']])) {
                $css .= self::reserved_height_css($h['placementKey'], $h['desktop'], $h['mobile']);
            }
        }
        return $css;
    }

    /**
     * One slot fill as this class writes it, or null. Joryio renders it (only
     * markup the web SDK would draw, nothing per person); this re-checks what
     * a store page can never take: the exact wrapper the SDK draws, no
     * script / frame / object / form / svg element, no on* handler, no
     * javascript: address, no srcdoc, at most one declarative shadow root.
     *
     * @param mixed $f
     * @return array|null {placementKey, campaignId, variantId, kind, products, html, rev?}
     */
    public static function trusted_fill($f) {
        if (!is_array($f) || !isset($f['placementKey'], $f['campaignId'], $f['kind'], $f['html']) || !is_string($f['placementKey']) || !is_string($f['campaignId']) || !is_string($f['html'])) {
            return null;
        }
        $key = $f['placementKey'];
        $campaign = $f['campaignId'];
        $variant = isset($f['variantId']) && is_string($f['variantId']) ? $f['variantId'] : null;
        if (!preg_match('/^[a-z0-9][a-z0-9_]{0,63}$/', $key) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $campaign) || ($variant !== null && !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $variant))) {
            return null;
        }
        if (!in_array($f['kind'], self::FILL_KINDS, true)) {
            return null;
        }
        // Show when other than "Page loads" is never written into the HTML (the backend never sends one).
        if (isset($f['showWhen']) && (!is_array($f['showWhen']) || !isset($f['showWhen']['kind']) || $f['showWhen']['kind'] !== 'load')) {
            return null;
        }
        $products = array();
        foreach ((isset($f['products']) && is_array($f['products']) ? $f['products'] : array()) as $p) {
            if (!is_string($p) || $p === '' || strlen($p) > 128 || count($products) >= 24) {
                return null;
            }
            $products[] = $p;
        }
        // What the fill was drawn from (backend serverFillRev): copied into the marker as-is, so the
        // web SDK can tell a fill a page cache kept from before an edit. Anything else = none.
        $rev = isset($f['rev']) && is_string($f['rev']) && preg_match('/^[a-f0-9]{' . self::FILL_REV_LENGTH . '}$/', $f['rev']) ? $f['rev'] : null;
        $html = $f['html'];
        $token = $key . ':' . $campaign . ':' . ($variant === null ? '' : $variant);
        $open = '<div class="joryio-placement" ' . 'data-joryio-placement-key="' . $key . '" ' . self::FILL_ATTR . '="' . self::esc($token) . '">';
        if (strlen($html) > self::MAX_FILL_BYTES || strpos($html, $open) !== 0 || substr($html, -6) !== '</div>' || !preg_match('//u', $html) || strpos($html, "\0") !== false) {
            return null;
        }
        if (preg_match('#<\s*/?\s*(?:script|iframe|frame|frameset|object|embed|applet|base|meta|link|form|svg|math|noscript|portal|title|html|head|body)\b#i', $html)
            || preg_match('#[\s"\'/]on[a-z]+\s*=#i', $html)
            || preg_match('#srcdoc|data-joryio-action|data-jry-form|' . preg_quote(self::MARKER_ID, '#') . '|' . self::APPLIED_ATTR . '|' . self::FILLED_ATTR . '#i', $html)
            || preg_match('#j\s*a\s*v\s*a\s*s\s*c\s*r\s*i\s*p\s*t\s*:|v\s*b\s*s\s*c\s*r\s*i\s*p\s*t\s*:#i', html_entity_decode(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) {
            return null;
        }
        // At most one shadow root, written as the backend writes it.
        $templates = preg_match_all('#<template\b#i', $html);
        if ($templates > 1 || $templates !== preg_match_all('#</template>#i', $html) || ($templates === 1 && strpos($html, '<template shadowrootmode="open">') === false)) {
            return null;
        }
        $out = array('placementKey' => $key, 'campaignId' => $campaign, 'variantId' => $variant, 'kind' => $f['kind'], 'products' => $products, 'html' => $html);
        if ($rev !== null) {
            $out['rev'] = $rev;
        }
        return $out;
    }

    /**
     * The fills a store may write: an HTML fill only where the site lets the
     * web SDK draw HTML in-app content (`allowHtmlJsInAppMessages`) - the SDK
     * would not draw it there either. Product cards need no such setting.
     *
     * @param array $fills from parse_answer()
     * @param bool  $allow_html the store's "allow HTML in-app messages" setting
     * @return array
     */
    public static function fills_for_site(array $fills, $allow_html) {
        $out = array();
        foreach ($fills as $f) {
            if ($allow_html || $f['kind'] !== 'html') {
                $out[] = $f;
            }
        }
        return $out;
    }

    /**
     * One edit as this class applies it, or null. The rules of the web SDK
     * (sdk-web core/page-edits.ts trustedEdit) and the server.
     *
     * @param mixed $e
     * @return array|null
     */
    public static function trusted_edit($e) {
        if (!is_array($e) || !isset($e['id'], $e['selector'], $e['operation']) || !is_string($e['id']) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $e['id'])) {
            return null;
        }
        // A per-device edit (web SDK 1.4.0-beta.8: `device` mobile or desktop) depends on the
        // visitor's viewport, which the server cannot know: it is never written into the HTML,
        // the SDK applies it in the browser. The backend never sends one; this is the plugin's
        // own guard. An unknown device is refused the same way, never applied to everyone.
        if (isset($e['device']) && $e['device'] !== 'all') {
            return null;
        }
        $selector = is_string($e['selector']) ? trim($e['selector']) : '';
        if ($selector === '' || strlen($selector) > 500 || preg_match('/[{};<@\x00-\x1f\x7f]/', $selector) || strpos($selector, '/*') !== false || strpos($selector, '*/') !== false) {
            return null;
        }
        $out = array('id' => $e['id'], 'selector' => $selector, 'operation' => $e['operation']);
        $value = isset($e['value']) && is_string($e['value']) ? $e['value'] : null;
        switch ($e['operation']) {
            case 'hide':
                return $out;
            case 'replace_text':
                if ($value === null || strlen($value) > 8000 || self::utf8_length($value) > 2000 || preg_match('/\{\{|\{%/', $value)) {
                    return null;
                }
                $out['value'] = $value;
                return $out;
            case 'replace_image':
            case 'replace_link':
                $value = $value === null ? '' : trim($value);
                if ($value === '' || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f]/', $value) || !preg_match('#^https?://[^/?\#\s]+#i', $value) || preg_match('/\{\{|\{%/', $value)) {
                    return null;
                }
                $out['value'] = $value;
                return $out;
            case 'insert_placement':
                $key = isset($e['placementKey']) && is_string($e['placementKey']) ? $e['placementKey'] : '';
                if (!preg_match('/^[a-z0-9][a-z0-9_]{0,63}$/', $key)) {
                    return null;
                }
                $out['placementKey'] = $key;
                $out['position'] = isset($e['position']) && in_array($e['position'], self::POSITIONS, true) ? $e['position'] : 'after';
                return $out;
        }
        return null;
    }

    /**
     * Apply the experiences to one HTML page. Pure: the same input gives the
     * same output, nothing is fetched or stored.
     *
     * @param string   $html the whole page
     * @param array    $experiences from parse_answer()
     * @param callable $marker_tag function (string $json, string $id): string - the platform's
     *                 JSON data block (type application/json) with that id; without it nothing is applied
     * @param array    $fills from parse_answer() / fills_for_site(): slots to fill (D466)
     * @param array    $heights from parse_answer(): reserved heights (owner 2026-12-15), written for
     *                 the slots on the page whether or not they are filled here
     * @param callable|null $style_tag function (string $css, string $id): string - the platform's
     *                 style element with that id; without it no height is written
     * @return array {html: string, applied: int, filled: int} - applied = edits that changed at least
     *               one element, filled = slot elements filled
     */
    public static function apply($html, array $experiences, $marker_tag, array $fills = array(), array $heights = array(), $style_tag = null) {
        $unchanged = array('html' => $html, 'applied' => 0, 'filled' => 0);
        if (!is_callable($style_tag)) {
            $heights = array();
        }
        if ((!$experiences && !$fills && !$heights) || !is_callable($marker_tag) || !is_string($html) || $html === '' || strlen($html) > self::MAX_HTML_BYTES) {
            return $unchanged;
        }
        // Already applied (a second output buffer, a cached page passed through again).
        if (strpos($html, self::MARKER_ID) !== false || strpos($html, self::APPLIED_ATTR) !== false || strpos($html, self::FILLED_ATTR) !== false || strpos($html, self::FILL_ATTR) !== false || strpos($html, 'id="' . self::HEIGHTS_STYLE_ID . '"') !== false) {
            return $unchanged;
        }
        // Only a UTF-8 page: offsets are bytes, values are UTF-8.
        if (!preg_match('//u', $html)) {
            return $unchanged;
        }
        $doc = self::parse($html);
        if ($doc === null) {
            return $unchanged;
        }
        $plan = array(
            'attrs' => array(),     // node index => [name => value|null]
            'orig' => array(),      // node index => [token => undo]
            'content' => array(),   // node index => [from, to, text, token]
            'inserts' => array(),   // [offset, html, node index (anchor), seq]
            'busy' => array(),      // node index => true (an ancestor's content is replaced: skip)
            'fills' => array(),     // placement key => fill (D466)
            'filled' => array(),    // placement key => true: written at least once
            'slot_attrs' => array(), // node index => [name => value]: a theme slot filled
            'spot_keys' => array(),  // placement key => true: an inserted slot (insert_placement)
        );
        foreach ($fills as $f) {
            $plan['fills'][$f['placementKey']] = $f;
        }
        $applied_edits = array();
        foreach ($experiences as $x) {
            $done = array();
            foreach ($x['edits'] as $edit) {
                $match = self::select($doc, $edit['selector']);
                if ($match === null) {
                    continue; // unsupported selector: the browser applies it
                }
                $token = $x['id'] . ':' . $edit['id'];
                $count = 0;
                foreach ($match as $i) {
                    if (self::plan_edit($doc, $plan, $i, $edit, $token)) {
                        $count++;
                    }
                }
                if ($count) {
                    $done[] = $edit;
                }
            }
            if ($done) {
                $applied_edits[] = array('id' => $x['id'], 'variantId' => $x['variantId'], 'edits' => $done);
            }
        }
        // Slots already in the theme: every element the web SDK would fill (`[data-joryio-placement]`).
        if ($plan['fills']) {
            foreach (self::select($doc, '[' . self::SLOT_ATTR . ']') as $i) {
                self::plan_theme_fill($doc, $plan, $i);
            }
        }
        $applied_fills = array();
        foreach ($plan['fills'] as $key => $f) {
            if (isset($plan['filled'][$key])) {
                $entry = array('placementKey' => $key, 'campaignId' => $f['campaignId'], 'variantId' => $f['variantId'], 'products' => $f['products']);
                if (isset($f['rev']) && is_string($f['rev'])) {
                    $entry['rev'] = $f['rev'];
                }
                $applied_fills[] = $entry;
            }
        }
        // Reserved heights: for every placement with a slot on the page - the theme's, or one
        // inserted above - filled here or left to the browser alike.
        $css = '';
        if ($heights) {
            $on_page = $plan['spot_keys'];
            foreach (self::select($doc, '[' . self::SLOT_ATTR . ']') as $i) {
                $key = self::attr($doc['nodes'][$i], self::SLOT_ATTR);
                if ($key !== null) {
                    $on_page[$key] = true;
                }
            }
            $css = self::reserved_heights_css($heights, $on_page);
        }
        if (!$applied_edits && !$applied_fills && $css === '') {
            return $unchanged;
        }
        $marker_at = self::marker_offset($doc);
        if ($marker_at === null) {
            return $unchanged;
        }
        $splices = $applied_edits || $applied_fills ? self::splices($doc, $plan, $html) : array();
        if ($applied_edits || $applied_fills) {
            $marker = array('v' => self::MARKER_VERSION, 'experiences' => $applied_edits);
            if ($applied_fills) {
                $marker['fills'] = $applied_fills;
            }
            $json = json_encode($marker, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
            if (!is_string($json)) {
                return $unchanged;
            }
            $tag = call_user_func($marker_tag, $json, self::MARKER_ID);
            if (!is_string($tag) || strpos($tag, self::MARKER_ID) === false || strpos($tag, $json) === false) {
                return $unchanged;
            }
            $splices[] = array($marker_at, $marker_at, $tag, -1);
        }
        if ($css !== '') {
            // Before the marker: plain CSS, nothing in it the page or the visitor wrote.
            $style = call_user_func($style_tag, $css, self::HEIGHTS_STYLE_ID);
            if (!is_string($style) || strpos($style, 'id="' . self::HEIGHTS_STYLE_ID . '"') === false || strpos($style, $css) === false) {
                if (!$splices) {
                    return $unchanged;
                }
            } else {
                $splices[] = array($marker_at, $marker_at, $style, -2);
            }
        }
        usort($splices, array(__CLASS__, 'by_offset_desc'));
        $out = $html;
        foreach ($splices as $s) {
            $out = substr($out, 0, $s[0]) . $s[2] . substr($out, $s[1]);
        }
        $count = 0;
        foreach ($applied_edits as $x) {
            $count += count($x['edits']);
        }
        return array('html' => $out, 'applied' => $count, 'filled' => count($plan['slot_attrs']) + (isset($plan['spot_fills']) ? $plan['spot_fills'] : 0));
    }

    /** The token on a filled slot: placement key, campaign, variant (empty when none). */
    private static function fill_token(array $f) {
        return $f['placementKey'] . ':' . $f['campaignId'] . ':' . ($f['variantId'] === null ? '' : $f['variantId']);
    }

    /**
     * Fill one slot element of the theme: the fill appended inside it (where
     * the web SDK appends its drawing), FILLED_ATTR and the "filled" state on
     * it. Left alone (the browser fills it) when it is not a plain element
     * that holds a <div>, already has content state, or lies in edited content.
     */
    private static function plan_theme_fill(array $doc, array &$plan, $i) {
        $n = $doc['nodes'][$i];
        $key = self::attr($n, self::SLOT_ATTR);
        if ($key === null || !isset($plan['fills'][$key]) || $n['foreign'] || $n['in_template'] || empty($n['explicit_end']) || isset($plan['busy'][$i]) || self::inside_replaced($doc, $plan, $i)) {
            return;
        }
        if (self::attr($n, self::STATE_ATTR) !== null || self::attr($n, self::FILLED_ATTR) !== null || !self::div_allowed_in($doc, $i)) {
            return;
        }
        foreach ($plan['content'] as $c) {
            if ($n['end_start'] >= $c[0] && $n['end_start'] <= $c[1]) {
                return;
            }
        }
        $f = $plan['fills'][$key];
        $plan['slot_attrs'][$i] = array(self::FILLED_ATTR => self::fill_token($f), self::STATE_ATTR => 'filled');
        $seq = count($plan['inserts']);
        // Before the element's end tag, after anything planned at the same offset for its content.
        $plan['inserts'][] = array($n['end_start'], $f['html'], $i, 300000 + $seq);
        $plan['filled'][$key] = true;
    }

    /** Later offsets first, so earlier ones stay valid; at one offset, the higher sequence first. */
    private static function by_offset_desc($a, $b) {
        if ($a[0] !== $b[0]) {
            return $a[0] < $b[0] ? 1 : -1;
        }
        return $a[3] < $b[3] ? 1 : ($a[3] > $b[3] ? -1 : 0);
    }

    // ---- planning ----

    private static function plan_edit(array $doc, array &$plan, $i, array $edit, $token) {
        $n = $doc['nodes'][$i];
        if ($n['foreign'] || isset($plan['busy'][$i]) || self::inside_replaced($doc, $plan, $i)) {
            return false;
        }
        $tag = $n['tag'];
        switch ($edit['operation']) {
            case 'replace_text':
                if (!empty($n['void']) || empty($n['explicit_end']) || isset(self::$raw_text[$tag]) || isset(self::$no_text_inside[$tag]) || isset($plan['content'][$i])) {
                    return false;
                }
                $from = $n['start_end'];
                $to = $n['end_start'];
                $inner = substr($doc['html'], $from, $to - $from);
                if (preg_match('/<(?:script|template)[\s>\/]/i', $inner)) {
                    return false; // the original content is kept in a <template>; a script there would never run again
                }
                // Nothing planned may sit inside the replaced content.
                foreach ($plan['attrs'] as $j => $unused) {
                    if (self::is_descendant($doc, $j, $i)) {
                        return false;
                    }
                }
                foreach ($plan['inserts'] as $ins) {
                    if ($ins[0] >= $from && $ins[0] <= $to) {
                        return false;
                    }
                }
                $plan['content'][$i] = array($from, $to, $edit['value'], $token);
                foreach (self::descendants($doc, $i) as $d) {
                    $plan['busy'][$d] = true;
                }
                self::mark($plan, $i, $token, array('text' => 1));
                return true;
            case 'replace_image':
                if ($tag !== 'img') {
                    return false;
                }
                $undo = array('src' => self::attr($n, 'src'), 'srcset' => self::attr($n, 'srcset'));
                if (!self::mark($plan, $i, $token, $undo)) {
                    return false;
                }
                $plan['attrs'][$i]['src'] = $edit['value'];
                $plan['attrs'][$i]['srcset'] = null;
                return true;
            case 'replace_link':
                if ($tag !== 'a') {
                    return false;
                }
                if (!self::mark($plan, $i, $token, array('href' => self::attr($n, 'href')))) {
                    return false;
                }
                $plan['attrs'][$i]['href'] = $edit['value'];
                return true;
            case 'hide':
                $current = array_key_exists('style', isset($plan['attrs'][$i]) ? $plan['attrs'][$i] : array()) ? $plan['attrs'][$i]['style'] : self::attr($n, 'style');
                if (!self::mark($plan, $i, $token, array('style' => self::attr($n, 'style')))) {
                    return false;
                }
                $base = $current === null ? '' : rtrim(trim($current), ';');
                $plan['attrs'][$i]['style'] = ($base === '' ? '' : $base . ';') . 'display:none !important';
                return true;
            case 'insert_placement':
                $pos = $edit['position'];
                if ($pos === 'prepend' || $pos === 'append') {
                    $parent = $i;
                    if (!empty($n['void']) || isset(self::$raw_text[$tag]) || $pos === 'append' && empty($n['explicit_end'])) {
                        return false;
                    }
                    $at = $pos === 'prepend' ? $n['start_end'] : $n['end_start'];
                } else {
                    $parent = $n['parent'];
                    if (($pos === 'after' || $pos === 'replace') && empty($n['explicit_end']) && empty($n['void'])) {
                        return false; // the placeholder would land inside the element, not after it
                    }
                    $at = $pos === 'before' ? $n['start'] : $n['end_end'];
                }
                if (!self::div_allowed_in($doc, $parent)) {
                    return false;
                }
                foreach ($plan['content'] as $c) {
                    if ($at >= $c[0] && $at <= $c[1]) {
                        return false;
                    }
                }
                $undo = array('spot' => $pos);
                if ($pos === 'replace') {
                    // Hidden exactly as 'hide' does (the web SDK undoes both the same way).
                    $current = array_key_exists('style', isset($plan['attrs'][$i]) ? $plan['attrs'][$i] : array()) ? $plan['attrs'][$i]['style'] : self::attr($n, 'style');
                    $undo['style'] = self::attr($n, 'style');
                }
                if (!self::mark($plan, $i, $token, $undo)) {
                    return false;
                }
                if ($pos === 'replace') {
                    $base = $current === null ? '' : rtrim(trim($current), ';');
                    $plan['attrs'][$i]['style'] = ($base === '' ? '' : $base . ';') . 'display:none !important';
                }
                $spot = '<div data-joryio-placement="' . self::esc($edit['placementKey']) . '" data-joryio-edit="' . self::esc($edit['id']) . '" ' . self::SPOT_ATTR . '="' . self::esc($token) . '"></div>';
                if (isset($plan['fills'][$edit['placementKey']])) {
                    // D466: the inserted slot arrives filled, like a slot of the theme.
                    $f = $plan['fills'][$edit['placementKey']];
                    $spot = substr($spot, 0, -7) . ' ' . self::FILLED_ATTR . '="' . self::esc(self::fill_token($f)) . '" ' . self::STATE_ATTR . '="filled">' . $f['html'] . '</div>';
                    $plan['filled'][$edit['placementKey']] = true;
                    $plan['spot_fills'] = (isset($plan['spot_fills']) ? $plan['spot_fills'] : 0) + 1;
                }
                // At one offset the browser's order: after / prepend spots nearest the
                // anchor last-in-first (insertAdjacentElement), then before / append in order.
                $seq = count($plan['inserts']);
                $plan['inserts'][] = array($at, $spot, $i, $pos === 'after' || $pos === 'replace' || $pos === 'prepend' ? 100000 - $seq : 200000 + $seq);
                $plan['spot_keys'][$edit['placementKey']] = true;
                return true;
        }
        return false;
    }

    /** Record the token and its undo data on the element; false when the token is already there. */
    private static function mark(array &$plan, $i, $token, array $undo) {
        if (isset($plan['orig'][$i][$token])) {
            return false;
        }
        $plan['orig'][$i][$token] = $undo;
        if (!isset($plan['attrs'][$i])) {
            $plan['attrs'][$i] = array();
        }
        return true;
    }

    private static function inside_replaced(array $doc, array $plan, $i) {
        foreach ($plan['content'] as $j => $unused) {
            if (self::is_descendant($doc, $i, $j)) {
                return true;
            }
        }
        return false;
    }

    /** May a <div> be written as a child of this node and parse to the same tree? */
    private static function div_allowed_in(array $doc, $i) {
        if ($i === null || $i < 0) {
            return false;
        }
        $n = $doc['nodes'][$i];
        if ($n['foreign'] || !empty($n['void']) || isset(self::$raw_text[$n['tag']]) || isset(self::$no_div_inside[$n['tag']])) {
            return false;
        }
        // An open <p> above, inside the button scope, would be closed by the <div>.
        for ($j = $i; $j !== null && $j >= 0; $j = $doc['nodes'][$j]['parent']) {
            $t = $doc['nodes'][$j]['tag'];
            if ($t === 'p') {
                return false;
            }
            if (isset(self::$button_scope[$t])) {
                break;
            }
        }
        return true;
    }

    private static function is_descendant(array $doc, $i, $ancestor) {
        for ($j = $doc['nodes'][$i]['parent']; $j !== null && $j >= 0; $j = $doc['nodes'][$j]['parent']) {
            if ($j === $ancestor) {
                return true;
            }
        }
        return false;
    }

    private static function descendants(array $doc, $i) {
        $out = array();
        $stack = $doc['nodes'][$i]['children'];
        while ($stack) {
            $j = array_pop($stack);
            $out[] = $j;
            foreach ($doc['nodes'][$j]['children'] as $k) {
                $stack[] = $k;
            }
        }
        return $out;
    }

    /** The decoded value of an attribute, or null when absent. */
    private static function attr(array $n, $name) {
        return isset($n['attrs'][$name]) ? $n['attrs'][$name]['value'] : null;
    }

    private static function esc($s) {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function utf8_length($s) {
        return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : (int) preg_match_all('/./us', $s);
    }

    /** Where the JSON marker goes: right after <head ...>, so it is in the DOM before any script runs. */
    private static function marker_offset(array $doc) {
        foreach ($doc['nodes'] as $n) {
            if ($n['tag'] === 'head' && !$n['foreign']) {
                return $n['start_end'];
            }
        }
        return null;
    }

    /** Turn the plan into [from, to, replacement, sequence] splices of the original bytes. */
    private static function splices(array $doc, array $plan, $html) {
        $out = array();
        foreach ($plan['attrs'] as $i => $changes) {
            $n = $doc['nodes'][$i];
            $tokens = array_keys($plan['orig'][$i]);
            $existing = self::attr($n, self::APPLIED_ATTR);
            $changes[self::APPLIED_ATTR] = trim(($existing === null ? '' : $existing . ' ') . implode(' ', $tokens));
            $changes[self::ORIG_ATTR] = json_encode((object) $plan['orig'][$i], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $append = '';
            foreach ($changes as $name => $value) {
                if (isset($n['attrs'][$name])) {
                    $a = $n['attrs'][$name];
                    $out[] = array($a['from'], $a['to'], $value === null ? '' : $name . '="' . self::esc($value) . '"', 0);
                } elseif ($value !== null) {
                    $append .= ' ' . $name . '="' . self::esc($value) . '"';
                }
            }
            if ($append !== '') {
                $at = !empty($n['slash']) ? $n['tag_close'] - 1 : $n['tag_close'];
                $out[] = array($at, $at, $append, 0);
            }
        }
        foreach ($plan['content'] as $i => $c) {
            $text = self::esc(str_replace("\0", "\xEF\xBF\xBD", $c[2]));
            $original = substr($html, $c[0], $c[1] - $c[0]);
            $out[] = array($c[0], $c[1], $text . '<template ' . self::ORIG_ATTR . '="' . self::esc($c[3]) . '">' . $original . '</template>', 1);
        }
        foreach ($plan['slot_attrs'] as $i => $attrs) {
            $n = $doc['nodes'][$i];
            $append = '';
            foreach ($attrs as $name => $value) {
                $append .= ' ' . $name . '="' . self::esc($value) . '"';
            }
            $at = !empty($n['slash']) ? $n['tag_close'] - 1 : $n['tag_close'];
            $out[] = array($at, $at, $append, 0);
        }
        foreach ($plan['inserts'] as $ins) {
            $out[] = array($ins[0], $ins[0], $ins[1], $ins[3]);
        }
        return $out;
    }

    // ---- the HTML tree, with byte offsets ----

    /**
     * Tokenize and build the element tree. Null whenever the browser's tree
     * could differ from this one - then nothing is applied on the page.
     *
     * Node: tag, attrs [name => {value, from, to}], start ('<'), tag_close
     * (offset of the start tag's '>'), start_end (after it), end_start (the
     * end tag's '<', or where the element was implicitly closed), end_end,
     * explicit_end, void, foreign, parent, children, in_template.
     *
     * @param string $html
     * @return array|null {html, nodes}
     */
    public static function parse($html) {
        $len = strlen($html);
        $nodes = array();
        $stack = array();         // open element indexes, innermost last
        $root_children = array();
        $seen_body = false;
        $in_head = false;
        $seen_head = false;
        if (!preg_match('/^(?:\xEF\xBB\xBF)?\s*(?:<!--.*?-->\s*)*<!doctype\s+html[\s>]/is', $html)) {
            return null; // quirks mode changes the tree rules; not modelled
        }
        $pos = 0;
        while ($pos < $len) {
            $lt = strpos($html, '<', $pos);
            if ($lt === false) {
                $text = substr($html, $pos);
                if (!self::text_ok($nodes, $stack, $text, $in_head, $seen_body)) {
                    return null;
                }
                break;
            }
            if ($lt > $pos && !self::text_ok($nodes, $stack, substr($html, $pos, $lt - $pos), $in_head, $seen_body)) {
                return null;
            }
            $next = isset($html[$lt + 1]) ? $html[$lt + 1] : '';
            if (substr($html, $lt, 4) === '<!--') {
                $end = strpos($html, '-->', $lt + 4);
                if ($end === false) {
                    return null;
                }
                $pos = $end + 3;
                continue;
            }
            if ($next === '!' || $next === '?') {
                $end = strpos($html, '>', $lt);
                if ($end === false) {
                    return null;
                }
                $pos = $end + 1;
                continue;
            }
            if ($next === '/') {
                if (!preg_match('/\G<\/([a-zA-Z][^\s\/>]*)/', $html, $m, 0, $lt)) {
                    if (substr($html, $lt, 3) === '</>') {
                        $pos = $lt + 3;
                        continue;
                    }
                    return null; // a bogus comment; rare enough to leave the page alone
                }
                $name = strtolower($m[1]);
                $tag = self::scan_attributes($html, $lt + strlen($m[0]));
                if ($tag === null) {
                    return null;
                }
                $close = $tag['close'];
                if (!self::end_tag($nodes, $stack, $name, $lt, $close + 1, $in_head)) {
                    return null;
                }
                $pos = $close + 1;
                continue;
            }
            if (!preg_match('/\G<([a-zA-Z][^\s\/>]*)/', $html, $m, 0, $lt)) {
                $pos = $lt + 1; // a lone '<' is text
                continue;
            }
            $raw_name = $m[1];
            $name = strtolower($raw_name);
            $tag = self::scan_attributes($html, $lt + strlen($m[0]));
            if ($tag === null) {
                return null;
            }
            $close = $tag['close'];
            $parent = $stack ? $stack[count($stack) - 1] : -1;
            $foreign = $parent >= 0 && $nodes[$parent]['foreign'] && $nodes[$parent]['tag'] !== 'foreignobject';
            if ($foreign && isset(self::$breaks_out_of_foreign[$name])) {
                return null; // the parser leaves the <svg> / <math> here: not modelled
            }
            if (!$foreign && ($name === 'svg' || $name === 'math')) {
                $foreign = true;
            }
            if (!$foreign) {
                $r = self::start_tag_rules($nodes, $stack, $name, $lt, $in_head, $seen_head, $seen_body);
                if ($r === false) {
                    return null;
                }
                $parent = $stack ? $stack[count($stack) - 1] : -1;
            }
            $idx = count($nodes);
            $in_template = $parent >= 0 && ($nodes[$parent]['in_template'] || $nodes[$parent]['tag'] === 'template');
            $void = !$foreign && isset(self::$void[$name]);
            $self_closing = $tag['self_closing'] && $foreign;
            $nodes[] = array(
                'tag' => $name,
                'attrs' => $tag['attrs'],
                'start' => $lt,
                'tag_close' => $close,
                'start_end' => $close + 1,
                'end_start' => $close + 1,
                'end_end' => $close + 1,
                'explicit_end' => false,
                'slash' => $tag['self_closing'],
                'void' => $void || $self_closing,
                'foreign' => $foreign,
                'parent' => $parent,
                'children' => array(),
                'in_template' => $in_template,
            );
            if ($parent >= 0) {
                $nodes[$parent]['children'][] = $idx;
            } else {
                $root_children[] = $idx;
            }
            if ($name === 'head' && !$foreign) {
                $in_head = true;
                $seen_head = true;
            }
            if ($name === 'body' && !$foreign) {
                $seen_body = true;
                $in_head = false;
            }
            $pos = $close + 1;
            if ($void || $self_closing) {
                continue;
            }
            $stack[] = $idx;
            if (!$foreign && isset(self::$raw_text[$name])) {
                // Raw text / RCDATA: everything up to the matching end tag is text.
                if (!preg_match('/<\/' . $name . '[\s\/>]/i', $html, $em, PREG_OFFSET_CAPTURE, $pos)) {
                    return null;
                }
                $end_lt = $em[0][1];
                $content = substr($html, $pos, $end_lt - $pos);
                if ($name === 'script' && strpos($content, '<!--') !== false && preg_match('/<(?:script)[\s>\/]/i', $content)) {
                    return null; // the "script data double escaped" states: not modelled
                }
                $gt = strpos($html, '>', $end_lt);
                if ($gt === false) {
                    return null;
                }
                array_pop($stack);
                $nodes[$idx]['end_start'] = $end_lt;
                $nodes[$idx]['end_end'] = $gt + 1;
                $nodes[$idx]['explicit_end'] = true;
                $pos = $gt + 1;
            }
            if ($name === 'plaintext') {
                return null;
            }
        }
        // End of the document: everything still open closes here.
        while ($stack) {
            $i = array_pop($stack);
            $nodes[$i]['end_start'] = $len;
            $nodes[$i]['end_end'] = $len;
        }
        if (!$seen_body || !$seen_head) {
            return null;
        }
        return array('html' => $html, 'nodes' => $nodes, 'roots' => $root_children);
    }

    /** Text between tags: only whitespace where the browser would move or reparent text. */
    private static function text_ok(array $nodes, array $stack, $text, $in_head, $seen_body) {
        if (trim($text, " \t\n\r\f") === '') {
            return true;
        }
        $cur = $stack ? $nodes[$stack[count($stack) - 1]] : null;
        if ($cur === null || $cur['foreign']) {
            return $cur !== null || $seen_body;
        }
        if (!$seen_body && ($in_head || $cur['tag'] === 'html' || $cur['tag'] === 'head')) {
            return false; // text before <body> starts the body early
        }
        if (in_array($cur['tag'], array('table', 'thead', 'tbody', 'tfoot', 'tr', 'colgroup', 'select', 'optgroup', 'html'), true)) {
            return $cur['tag'] === 'select' || $cur['tag'] === 'optgroup'; // foster-parented in a table
        }
        return true;
    }

    /**
     * Implied end tags and the cases not modelled, for one HTML start tag.
     * Pops what the browser pops; false = the tree could differ.
     */
    private static function start_tag_rules(array &$nodes, array &$stack, $name, $at, &$in_head, $seen_head, $seen_body) {
        $cur = $stack ? $stack[count($stack) - 1] : -1;
        $cur_tag = $cur >= 0 ? $nodes[$cur]['tag'] : '';
        if ($name === 'html') {
            return $cur === -1 && !$nodes ? true : false;
        }
        if ($name === 'head') {
            return !$seen_head && $cur_tag === 'html';
        }
        if ($name === 'body') {
            if ($seen_body) {
                return false;
            }
            if ($cur_tag === 'head') {
                return false; // <body> inside an unclosed <head>: the head is implied closed - fine for the browser, but keep it simple
            }
            return $cur_tag === 'html';
        }
        if (!$seen_body) {
            // Before <body>: only head content, inside <head>.
            if (!$in_head || $cur_tag === '' || !isset(self::$head_ok[$name]) && !$nodes[$cur]['in_template'] && $cur_tag !== 'template' && $cur_tag !== 'noscript') {
                return false;
            }
            return true;
        }
        if (in_array($name, array('frameset', 'frame', 'image', 'isindex', 'plaintext', 'caption', 'colgroup', 'col'), true)) {
            return false;
        }
        // Inside a table: only table structure (foster parenting otherwise).
        if (in_array($cur_tag, array('table', 'thead', 'tbody', 'tfoot', 'tr'), true)) {
            $ok = array('script' => 1, 'style' => 1, 'template' => 1, 'thead' => 1, 'tbody' => 1, 'tfoot' => 1, 'tr' => 1, 'td' => 1, 'th' => 1);
            if (!isset($ok[$name])) {
                return false;
            }
        }
        if ($cur_tag === 'select' || $cur_tag === 'optgroup' || $cur_tag === 'option') {
            if (!in_array($name, array('option', 'optgroup', 'script', 'template', 'hr'), true)) {
                return false;
            }
        }
        switch ($name) {
            case 'tbody':
            case 'thead':
            case 'tfoot':
                // Closes an open row group of the same table.
                if (!self::pop_to_table_context($nodes, $stack, array('table'), $at)) {
                    return false;
                }
                return true;
            case 'tr':
                if (!self::pop_to_table_context($nodes, $stack, array('tbody', 'thead', 'tfoot', 'table'), $at)) {
                    return false;
                }
                $top = $nodes[$stack[count($stack) - 1]]['tag'];
                return $top !== 'table'; // the browser would add a <tbody> here: not modelled
            case 'td':
            case 'th':
                if (!self::pop_to_table_context($nodes, $stack, array('tr'), $at)) {
                    return false;
                }
                return true;
            case 'li':
                self::close_list_item($nodes, $stack, array('li'), $at);
                break;
            case 'dd':
            case 'dt':
                self::close_list_item($nodes, $stack, array('dd', 'dt'), $at);
                break;
            case 'option':
                if ($cur_tag === 'option') {
                    self::pop($nodes, $stack, $at);
                }
                return true;
            case 'optgroup':
                if ($cur_tag === 'option') {
                    self::pop($nodes, $stack, $at);
                }
                if ($stack && $nodes[$stack[count($stack) - 1]]['tag'] === 'optgroup') {
                    self::pop($nodes, $stack, $at);
                }
                return true;
            case 'a':
                foreach ($stack as $i) {
                    if ($nodes[$i]['tag'] === 'a') {
                        return false; // adoption agency
                    }
                }
                break;
            case 'form':
                foreach ($stack as $i) {
                    if ($nodes[$i]['tag'] === 'form') {
                        return false; // the parser ignores a nested form
                    }
                }
                break;
            case 'button':
                foreach ($stack as $i) {
                    if ($nodes[$i]['tag'] === 'button') {
                        return false;
                    }
                }
                break;
            case 'select':
            case 'table':
            case 'svg':
            case 'math':
                break;
        }
        if (isset(self::$closes_p[$name])) {
            if (!self::close_p_in_button_scope($nodes, $stack, $at)) {
                return false;
            }
            if (isset(self::$headings[$name]) && $stack && isset(self::$headings[$nodes[$stack[count($stack) - 1]]['tag']])) {
                self::pop($nodes, $stack, $at);
            }
        }
        return true;
    }

    private static function pop(array &$nodes, array &$stack, $at) {
        $i = array_pop($stack);
        $nodes[$i]['end_start'] = $at;
        $nodes[$i]['end_end'] = $at;
        return $i;
    }

    /** Pop up to (not including) the nearest of $context; false when a non-table element is in the way. */
    private static function pop_to_table_context(array &$nodes, array &$stack, array $context, $at) {
        $closable = array('tr' => 1, 'td' => 1, 'th' => 1, 'tbody' => 1, 'thead' => 1, 'tfoot' => 1);
        for ($k = count($stack) - 1; $k >= 0; $k--) {
            $t = $nodes[$stack[$k]]['tag'];
            if (in_array($t, $context, true)) {
                while (count($stack) - 1 > $k) {
                    $i = self::pop($nodes, $stack, $at);
                    if (!isset($closable[$nodes[$i]['tag']])) {
                        return false;
                    }
                }
                return true;
            }
            if ($t === 'table' || !isset($closable[$t])) {
                return false;
            }
        }
        return false;
    }

    private static function close_p_in_button_scope(array &$nodes, array &$stack, $at) {
        for ($k = count($stack) - 1; $k >= 0; $k--) {
            $t = $nodes[$stack[$k]]['tag'];
            if ($t === 'p' && !$nodes[$stack[$k]]['foreign']) {
                while (count($stack) - 1 >= $k) {
                    $i = self::pop($nodes, $stack, $at);
                    // A formatting element closed this way is reopened by the browser later.
                    if (isset(self::$formatting[$nodes[$i]['tag']])) {
                        return false;
                    }
                    if ($nodes[$i]['tag'] === 'p') {
                        break;
                    }
                }
                return true;
            }
            if (isset(self::$button_scope[$t]) || $nodes[$stack[$k]]['foreign']) {
                return true;
            }
        }
        return true;
    }

    private static function close_list_item(array &$nodes, array &$stack, array $names, $at) {
        for ($k = count($stack) - 1; $k >= 0; $k--) {
            $t = $nodes[$stack[$k]]['tag'];
            if (in_array($t, $names, true)) {
                while (count($stack) > $k) {
                    self::pop($nodes, $stack, $at);
                }
                return;
            }
            if (isset(self::$special[$t]) && !in_array($t, array('address', 'div', 'p'), true)) {
                return;
            }
        }
    }

    /** One end tag. False = the tree could differ (adoption agency, an end tag the parser turns into an element). */
    private static function end_tag(array &$nodes, array &$stack, $name, $lt, $after, &$in_head) {
        if ($name === 'body' || $name === 'html') {
            foreach ($stack as $i) {
                if ($nodes[$i]['tag'] === $name) {
                    if ($name === 'body') {
                        // Later content still goes into <body>; remember where the tag was.
                        $nodes[$i]['body_end_at'] = $lt;
                    }
                    return true;
                }
            }
            return true;
        }
        if ($name === 'br' || $name === 'p' && !self::in_scope($nodes, $stack, 'p')) {
            return false; // the parser turns these into elements
        }
        if (isset(self::$void[$name])) {
            return true;
        }
        $top = $stack ? $stack[count($stack) - 1] : -1;
        if ($top >= 0 && $nodes[$top]['foreign']) {
            // Foreign content: the end tag closes the matching foreign element.
            for ($k = count($stack) - 1; $k >= 0; $k--) {
                $n = $nodes[$stack[$k]];
                if (strtolower($n['tag']) === $name) {
                    while (count($stack) - 1 > $k) {
                        self::pop($nodes, $stack, $lt);
                    }
                    $i = array_pop($stack);
                    $nodes[$i]['end_start'] = $lt;
                    $nodes[$i]['end_end'] = $after;
                    $nodes[$i]['explicit_end'] = true;
                    return true;
                }
                if (!$n['foreign']) {
                    break;
                }
            }
            return false;
        }
        if (isset(self::$formatting[$name])) {
            // Only the simple case: the formatting element is the current node.
            if ($top >= 0 && $nodes[$top]['tag'] === $name) {
                array_pop($stack);
                $nodes[$top]['end_start'] = $lt;
                $nodes[$top]['end_end'] = $after;
                $nodes[$top]['explicit_end'] = true;
                return true;
            }
            foreach ($stack as $i) {
                if ($nodes[$i]['tag'] === $name) {
                    return false; // misnested: adoption agency
                }
            }
            return true; // no such element open: ignored
        }
        if ($name === 'head') {
            if ($top >= 0 && $nodes[$top]['tag'] === 'head') {
                array_pop($stack);
                $nodes[$top]['end_start'] = $lt;
                $nodes[$top]['end_end'] = $after;
                $nodes[$top]['explicit_end'] = true;
                $in_head = false;
                return true;
            }
            return false;
        }
        if ($name === 'form') {
            // The form element pointer: only a form that is the current node closes like any element.
            if ($top >= 0 && $nodes[$top]['tag'] === 'form') {
                return self::close_at($nodes, $stack, count($stack) - 1, $lt, $after);
            }
            foreach ($stack as $i) {
                if ($nodes[$i]['tag'] === 'form') {
                    return false;
                }
            }
            return true;
        }
        if (isset(self::$block_end[$name]) || isset(self::$table_end[$name])) {
            // Close the element (any heading for a heading) if it is in scope; otherwise the tag is ignored.
            $table = isset(self::$table_end[$name]);
            for ($k = count($stack) - 1; $k >= 0; $k--) {
                $t = $nodes[$stack[$k]]['tag'];
                if ($t === $name || isset(self::$headings[$name]) && isset(self::$headings[$t])) {
                    return self::close_at($nodes, $stack, $k, $lt, $after);
                }
                if ($nodes[$stack[$k]]['foreign'] || ($table ? $t === 'html' || $t === 'template' || $t === 'table' : isset(self::$default_scope[$t]))) {
                    return true;
                }
            }
            return true;
        }
        // Any other end tag: the nearest open element of that name, unless a "special" element comes first.
        for ($k = count($stack) - 1; $k >= 0; $k--) {
            $n = $nodes[$stack[$k]];
            if ($n['tag'] === $name) {
                return self::close_at($nodes, $stack, $k, $lt, $after);
            }
            if (isset(self::$special[$n['tag']])) {
                return true; // ignored
            }
        }
        return true;
    }

    /** Pop the stack down to and including $k (closed by an explicit end tag at $lt). False when a formatting element is popped on the way - the browser would reopen it. */
    private static function close_at(array &$nodes, array &$stack, $k, $lt, $after) {
        while (count($stack) - 1 > $k) {
            $i = self::pop($nodes, $stack, $lt);
            if (isset(self::$formatting[$nodes[$i]['tag']])) {
                return false;
            }
        }
        $i = array_pop($stack);
        $nodes[$i]['end_start'] = $lt;
        $nodes[$i]['end_end'] = $after;
        $nodes[$i]['explicit_end'] = true;
        return true;
    }

    private static function in_scope(array $nodes, array $stack, $name) {
        for ($k = count($stack) - 1; $k >= 0; $k--) {
            $t = $nodes[$stack[$k]]['tag'];
            if ($t === $name) {
                return true;
            }
            if (isset(self::$button_scope[$t])) {
                return false;
            }
        }
        return false;
    }

    /**
     * Attributes of a tag from $pos to its '>' (the HTML tokenizer's
     * attribute states). Values are decoded; `from`/`to` cover the whole
     * attribute. The first of two same-named attributes wins.
     */
    private static function scan_attributes($html, $pos) {
        $len = strlen($html);
        $attrs = array();
        $self_closing = false;
        while ($pos < $len) {
            $c = $html[$pos];
            if ($c === '>') {
                return array('attrs' => $attrs, 'close' => $pos, 'self_closing' => $self_closing);
            }
            if (strpos(" \t\n\r\f", $c) !== false) {
                $pos++;
                continue;
            }
            if ($c === '/') {
                $self_closing = isset($html[$pos + 1]) && $html[$pos + 1] === '>';
                $pos++;
                continue;
            }
            $self_closing = false;
            $from = $pos;
            // The name: the first character may be '='.
            if (!preg_match('/\G[^\s\/>][^\s\/>=]*/', $html, $m, 0, $pos)) {
                return null;
            }
            $name = strtolower($m[0]);
            $pos += strlen($m[0]);
            $value = '';
            $to = $pos;
            $p = $pos;
            while ($p < $len && strpos(" \t\n\r\f", $html[$p]) !== false) {
                $p++;
            }
            if ($p < $len && $html[$p] === '=') {
                $p++;
                while ($p < $len && strpos(" \t\n\r\f", $html[$p]) !== false) {
                    $p++;
                }
                if ($p >= $len) {
                    return null;
                }
                $q = $html[$p];
                if ($q === '"' || $q === "'") {
                    $end = strpos($html, $q, $p + 1);
                    if ($end === false) {
                        return null;
                    }
                    $value = substr($html, $p + 1, $end - $p - 1);
                    $pos = $end + 1;
                } else {
                    preg_match('/\G[^\s>]*/', $html, $vm, 0, $p);
                    $value = $vm[0];
                    $pos = $p + strlen($value);
                }
                $to = $pos;
            }
            if (!isset($attrs[$name])) {
                $attrs[$name] = array('value' => html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'from' => $from, 'to' => $to);
            }
        }
        return null;
    }

    // ---- CSS selectors on the tree ----

    /**
     * The elements a selector matches, in document order - or null when the
     * selector uses something not supported here (then the browser applies
     * the edit). Supported: type, *, #id, .class, [attr], [attr=|~=|^=|$=|*=||=v (i)],
     * the descendant, >, + and ~ combinators, selector lists, and
     * :first-child, :last-child, :only-child, :first-of-type, :last-of-type,
     * :only-of-type, :nth-child(), :nth-last-child(), :nth-of-type(),
     * :nth-last-of-type(), :not(<compound selectors>), :root.
     *
     * @param array  $doc from parse()
     * @param string $selector
     * @return int[]|null node indexes
     */
    public static function select(array $doc, $selector) {
        $list = self::parse_selector_list($selector);
        if ($list === null) {
            return null;
        }
        $out = array();
        foreach ($doc['nodes'] as $i => $n) {
            if ($n['in_template'] || $n['tag'] === '') {
                continue;
            }
            foreach ($list as $complex) {
                if (self::match_complex($doc, $i, $complex, count($complex) - 1)) {
                    $out[] = $i;
                    break;
                }
            }
        }
        return $out;
    }

    /** A list of complex selectors; each is [[combinator, compound], ...], the first combinator ''. */
    private static function parse_selector_list($s) {
        $pos = 0;
        $len = strlen($s);
        $list = array();
        $complex = array();
        $combinator = '';
        while (true) {
            $ws = self::skip_ws($s, $pos);
            if ($pos >= $len) {
                break;
            }
            $c = $s[$pos];
            if ($c === ',') {
                if (!$complex) {
                    return null;
                }
                $list[] = $complex;
                $complex = array();
                $combinator = '';
                $pos++;
                continue;
            }
            if ($c === '>' || $c === '+' || $c === '~') {
                if (!$complex || $combinator !== '' && $combinator !== ' ') {
                    return null;
                }
                $combinator = $c;
                $pos++;
                continue;
            }
            if ($complex && $combinator === '') {
                if (!$ws) {
                    return null;
                }
                $combinator = ' ';
            }
            $compound = self::parse_compound($s, $pos);
            if ($compound === null) {
                return null;
            }
            $complex[] = array($complex ? $combinator : '', $compound);
            $combinator = '';
        }
        if (!$complex || $combinator !== '' && $combinator !== ' ') {
            return null;
        }
        $list[] = $complex;
        return $list;
    }

    private static function skip_ws($s, &$pos) {
        $start = $pos;
        $len = strlen($s);
        while ($pos < $len && strpos(" \t\n\r\f", $s[$pos]) !== false) {
            $pos++;
        }
        return $pos > $start;
    }

    /** One compound selector: a list of [kind, ...] simple selectors. */
    private static function parse_compound($s, &$pos) {
        $len = strlen($s);
        $parts = array();
        if ($pos < $len && $s[$pos] === '*') {
            $pos++;
            $parts[] = array('*');
        } elseif (($ident = self::ident($s, $pos)) !== null) {
            $parts[] = array('type', strtolower($ident));
        }
        while ($pos < $len) {
            $c = $s[$pos];
            if ($c === '#') {
                $pos++;
                $ident = self::ident($s, $pos, true);
                if ($ident === null) {
                    return null;
                }
                $parts[] = array('id', $ident);
            } elseif ($c === '.') {
                $pos++;
                $ident = self::ident($s, $pos);
                if ($ident === null) {
                    return null;
                }
                $parts[] = array('class', $ident);
            } elseif ($c === '[') {
                $pos++;
                $a = self::parse_attribute($s, $pos);
                if ($a === null) {
                    return null;
                }
                $parts[] = $a;
            } elseif ($c === ':') {
                $pos++;
                if ($pos < $len && $s[$pos] === ':') {
                    return null; // pseudo-elements never match an element
                }
                $name = self::ident($s, $pos);
                if ($name === null) {
                    return null;
                }
                $name = strtolower($name);
                if (in_array($name, array('first-child', 'last-child', 'only-child', 'first-of-type', 'last-of-type', 'only-of-type', 'root'), true)) {
                    $parts[] = array('pseudo', $name);
                } elseif (in_array($name, array('nth-child', 'nth-last-child', 'nth-of-type', 'nth-last-of-type', 'not'), true)) {
                    if ($pos >= $len || $s[$pos] !== '(') {
                        return null;
                    }
                    $close = self::matching_paren($s, $pos);
                    if ($close === null) {
                        return null;
                    }
                    $arg = trim(substr($s, $pos + 1, $close - $pos - 1));
                    $pos = $close + 1;
                    if ($name === 'not') {
                        $inner = array();
                        foreach (explode(',', $arg) as $piece) {
                            $p = 0;
                            $piece = trim($piece);
                            $compound = self::parse_compound($piece, $p);
                            if ($compound === null || $p !== strlen($piece) || !$compound) {
                                return null;
                            }
                            $inner[] = $compound;
                        }
                        $parts[] = array('not', $inner);
                    } else {
                        $ab = self::parse_nth($arg);
                        if ($ab === null) {
                            return null;
                        }
                        $parts[] = array('nth', $name, $ab[0], $ab[1]);
                    }
                } else {
                    return null; // :hover, :has(), :is(), :checked, ... - the browser decides
                }
            } else {
                break;
            }
        }
        return $parts ? $parts : null;
    }

    private static function matching_paren($s, $open) {
        $depth = 0;
        $len = strlen($s);
        for ($p = $open; $p < $len; $p++) {
            if ($s[$p] === '(') {
                $depth++;
            } elseif ($s[$p] === ')') {
                $depth--;
                if ($depth === 0) {
                    return $p;
                }
            } elseif ($s[$p] === '"' || $s[$p] === "'" || $s[$p] === '\\') {
                return null;
            }
        }
        return null;
    }

    /** an+b, odd, even, n, -n+3, 5 -> [a, b]. */
    private static function parse_nth($arg) {
        $arg = strtolower(str_replace(' ', '', $arg));
        if ($arg === 'odd') {
            return array(2, 1);
        }
        if ($arg === 'even') {
            return array(2, 0);
        }
        if (preg_match('/^[+-]?\d+$/', $arg)) {
            return array(0, (int) $arg);
        }
        if (preg_match('/^([+-]?\d*)n([+-]\d+)?$/', $arg, $m)) {
            $a = $m[1] === '' || $m[1] === '+' ? 1 : ($m[1] === '-' ? -1 : (int) $m[1]);
            return array($a, isset($m[2]) ? (int) $m[2] : 0);
        }
        return null;
    }

    private static function parse_attribute($s, &$pos) {
        self::skip_ws($s, $pos);
        $name = self::ident($s, $pos);
        if ($name === null) {
            return null;
        }
        self::skip_ws($s, $pos);
        $len = strlen($s);
        if ($pos < $len && $s[$pos] === ']') {
            $pos++;
            return array('attr', strtolower($name), null, null, false);
        }
        if (!preg_match('/\G([~|^$*]?)=/', $s, $m, 0, $pos)) {
            return null;
        }
        $op = $m[1] . '=';
        $pos += strlen($m[0]);
        self::skip_ws($s, $pos);
        if ($pos >= $len) {
            return null;
        }
        $q = $s[$pos];
        if ($q === '"' || $q === "'") {
            $end = $pos + 1;
            $value = '';
            while ($end < $len && $s[$end] !== $q) {
                if ($s[$end] === '\\') {
                    $esc = self::unescape($s, $end);
                    if ($esc === null) {
                        return null;
                    }
                    $value .= $esc;
                    continue;
                }
                $value .= $s[$end];
                $end++;
            }
            if ($end >= $len) {
                return null;
            }
            $pos = $end + 1;
        } else {
            $value = self::ident($s, $pos);
            if ($value === null) {
                return null;
            }
        }
        self::skip_ws($s, $pos);
        $insensitive = false;
        if ($pos < $len && ($s[$pos] === 'i' || $s[$pos] === 'I')) {
            $insensitive = true;
            $pos++;
            self::skip_ws($s, $pos);
        } elseif ($pos < $len && ($s[$pos] === 's' || $s[$pos] === 'S')) {
            $pos++;
            self::skip_ws($s, $pos);
        }
        if ($pos >= $len || $s[$pos] !== ']') {
            return null;
        }
        $pos++;
        return array('attr', strtolower($name), $op, $value, $insensitive);
    }

    /** A CSS identifier (escapes decoded), or null. $hash: an id may start with a digit. */
    private static function ident($s, &$pos, $hash = false) {
        $len = strlen($s);
        $out = '';
        $start = $pos;
        while ($pos < $len) {
            $c = $s[$pos];
            if ($c === '\\') {
                $esc = self::unescape($s, $pos);
                if ($esc === null) {
                    return null;
                }
                $out .= $esc;
                continue;
            }
            if (ctype_alnum($c) || $c === '-' || $c === '_' || ord($c) >= 0x80) {
                $out .= $c;
                $pos++;
                continue;
            }
            break;
        }
        if ($out === '' || $pos === $start) {
            return null;
        }
        if (!$hash && $s[$start] !== '\\' && (ctype_digit($out[0]) || $out[0] === '-' && isset($out[1]) && ctype_digit($out[1]))) {
            return null;
        }
        return $out;
    }

    /** A CSS escape at $pos (the backslash); advances past it. */
    private static function unescape($s, &$pos) {
        $len = strlen($s);
        if ($pos + 1 >= $len) {
            return null;
        }
        if (preg_match('/\G\\\\([0-9a-fA-F]{1,6})[ \t\n\r\f]?/', $s, $m, 0, $pos)) {
            $pos += strlen($m[0]);
            $cp = hexdec($m[1]);
            if ($cp === 0 || $cp > 0x10FFFF || ($cp >= 0xD800 && $cp <= 0xDFFF)) {
                $cp = 0xFFFD;
            }
            return self::utf8_char($cp);
        }
        $pos += 2;
        return $s[$pos - 1];
    }

    private static function utf8_char($cp) {
        if ($cp < 0x80) {
            return chr($cp);
        }
        if ($cp < 0x800) {
            return chr(0xC0 | ($cp >> 6)) . chr(0x80 | ($cp & 0x3F));
        }
        if ($cp < 0x10000) {
            return chr(0xE0 | ($cp >> 12)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
        }
        return chr(0xF0 | ($cp >> 18)) . chr(0x80 | (($cp >> 12) & 0x3F)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
    }

    /** Does node $i match $complex[0..$k], right to left? */
    private static function match_complex(array $doc, $i, array $complex, $k) {
        if (!self::match_compound($doc, $i, $complex[$k][1])) {
            return false;
        }
        if ($k === 0) {
            return true;
        }
        $combinator = $complex[$k][0];
        $nodes = $doc['nodes'];
        if ($combinator === '>' || $combinator === ' ') {
            for ($p = $nodes[$i]['parent']; $p !== null && $p >= 0; $p = $nodes[$p]['parent']) {
                if (self::match_complex($doc, $p, $complex, $k - 1)) {
                    return true;
                }
                if ($combinator === '>') {
                    return false;
                }
            }
            return false;
        }
        $siblings = self::siblings($doc, $i);
        $at = array_search($i, $siblings, true);
        for ($s = $at - 1; $s >= 0; $s--) {
            if (self::match_complex($doc, $siblings[$s], $complex, $k - 1)) {
                return true;
            }
            if ($combinator === '+') {
                return false;
            }
        }
        return false;
    }

    private static function siblings(array $doc, $i) {
        $p = $doc['nodes'][$i]['parent'];
        return $p !== null && $p >= 0 ? $doc['nodes'][$p]['children'] : $doc['roots'];
    }

    private static function match_compound(array $doc, $i, array $parts) {
        $n = $doc['nodes'][$i];
        foreach ($parts as $part) {
            switch ($part[0]) {
                case '*':
                    break;
                case 'type':
                    if (strtolower($n['tag']) !== $part[1]) {
                        return false;
                    }
                    break;
                case 'id':
                    if (self::attr($n, 'id') !== $part[1]) {
                        return false;
                    }
                    break;
                case 'class':
                    $class = self::attr($n, 'class');
                    if ($class === null || !in_array($part[1], preg_split('/[ \t\n\r\f]+/', trim($class)), true)) {
                        return false;
                    }
                    break;
                case 'attr':
                    if (!self::match_attribute(self::attr($n, $part[1]), $part[2], $part[3], $part[4])) {
                        return false;
                    }
                    break;
                case 'pseudo':
                    if (!self::match_pseudo($doc, $i, $part[1])) {
                        return false;
                    }
                    break;
                case 'nth':
                    if (!self::match_nth($doc, $i, $part[1], $part[2], $part[3])) {
                        return false;
                    }
                    break;
                case 'not':
                    foreach ($part[1] as $inner) {
                        if (self::match_compound($doc, $i, $inner)) {
                            return false;
                        }
                    }
                    break;
                default:
                    return false;
            }
        }
        return true;
    }

    private static function match_attribute($actual, $op, $value, $insensitive) {
        if ($actual === null) {
            return false;
        }
        if ($op === null) {
            return true;
        }
        if ($insensitive) {
            $actual = strtolower($actual);
            $value = strtolower($value);
        }
        switch ($op) {
            case '=':
                return $actual === $value;
            case '~=':
                return $value !== '' && strpbrk($value, " \t\n\r\f") === false && in_array($value, preg_split('/[ \t\n\r\f]+/', trim($actual)), true);
            case '|=':
                return $actual === $value || strpos($actual, $value . '-') === 0;
            case '^=':
                return $value !== '' && strpos($actual, $value) === 0;
            case '$=':
                return $value !== '' && substr($actual, -strlen($value)) === $value;
            case '*=':
                return $value !== '' && strpos($actual, $value) !== false;
        }
        return false;
    }

    private static function match_pseudo(array $doc, $i, $name) {
        if ($name === 'root') {
            $p = $doc['nodes'][$i]['parent'];
            return ($p === null || $p < 0) && $doc['nodes'][$i]['tag'] === 'html';
        }
        $siblings = self::siblings($doc, $i);
        $tag = $doc['nodes'][$i]['tag'];
        if (substr($name, -8) === '-of-type') {
            $same = array();
            foreach ($siblings as $s) {
                if ($doc['nodes'][$s]['tag'] === $tag) {
                    $same[] = $s;
                }
            }
            $siblings = $same;
        }
        if ($name === 'first-child' || $name === 'first-of-type') {
            return $siblings[0] === $i;
        }
        if ($name === 'last-child' || $name === 'last-of-type') {
            return $siblings[count($siblings) - 1] === $i;
        }
        return count($siblings) === 1;
    }

    private static function match_nth(array $doc, $i, $name, $a, $b) {
        $siblings = self::siblings($doc, $i);
        if ($name === 'nth-of-type' || $name === 'nth-last-of-type') {
            $tag = $doc['nodes'][$i]['tag'];
            $same = array();
            foreach ($siblings as $s) {
                if ($doc['nodes'][$s]['tag'] === $tag) {
                    $same[] = $s;
                }
            }
            $siblings = $same;
        }
        $index = array_search($i, $siblings, true);
        $pos = $name === 'nth-last-child' || $name === 'nth-last-of-type' ? count($siblings) - $index : $index + 1;
        if ($a === 0) {
            return $pos === $b;
        }
        $n = ($pos - $b) / $a;
        return $n >= 0 && floor($n) == $n;
    }

    // ---- joryio-shared-core:end ----
}
