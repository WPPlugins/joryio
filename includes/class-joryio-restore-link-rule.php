<?php
/**
 * Joryio Restore Link Rule - one recovery link, one restored copy (1.6.17).
 * Pure: tests/restore-link-test.php runs every case. The same rule, with the
 * same names, as the Magento extension (Model\Cart\RestoreLinkRule) and the
 * PrestaShop module (JoryioRestoreLinkRule) - store parity.
 *
 * Owner QA 2026-10-27 (Magento 1.4.15): one recovery link created FIVE
 * restored copies - four from a phone's link previews before the real click.
 * Every GET of the link restored the cart, and email security scanners
 * (Safe Links and the like) fetch links the same way. Now:
 *  - opening the link (GET / HEAD) changes nothing: it shows a small page
 *    whose script - or its "Restore my cart" button - POSTs back with a
 *    nonce; a preview or scanner that runs no script restores nothing;
 *  - the copy a link restored is recorded against the link (a hash of the
 *    token) and a later restore with the same link in the SAME browser
 *    REUSES it while it is open (reuse()). A different browser never gets
 *    that copy (security review 2026-10-27: handing the remembered copy to
 *    another browser raced with the first browser typing its email or
 *    address into it between the check and the take-over); it gets a fresh
 *    copy of the saved cart's products (lines and coupon only), recorded
 *    against the same original cart, so one recovery and one re-abandon
 *    reminder per original still hold;
 *  - restores per link are capped (rate()), a backstop.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Restore_Link_Rule {

    /** How long a link reuses the copy it restored (setting joryio_restore_reuse_days). */
    const REUSE_DAYS_DEFAULT = 7;
    const REUSE_DAYS_MAX = 30;

    /** Restores per link per hour - a backstop against a link opened in a loop. */
    const MAX_RESTORES_PER_HOUR = 10;
    const RATE_WINDOW_SECONDS = 3600;

    const REUSE = 'reuse';
    const COMPLETED = 'completed';
    const FRESH = 'fresh';

    /**
     * The key a link is recorded under: the token itself is never stored.
     *
     * @param string $token
     * @return string 64 hex characters
     */
    public static function token_hash($token) {
        return hash('sha256', (string) $token);
    }

    /**
     * One more restore with this link: a fixed one-hour window per link.
     *
     * @param array|null $row {window_started_at:int|null, attempts:int} or null (never used)
     * @param int $now
     * @return array{allowed:bool, window_started_at:int, attempts:int} what to store
     */
    public static function rate($row, $now) {
        $now = (int) $now;
        $start = is_array($row) && isset($row['window_started_at']) ? (int) $row['window_started_at'] : 0;
        $attempts = is_array($row) ? (int) ($row['attempts'] ?? 0) : 0;
        if ($start <= 0 || $now - $start >= self::RATE_WINDOW_SECONDS || $now < $start) {
            return array('allowed' => true, 'window_started_at' => $now, 'attempts' => 1);
        }
        if ($attempts >= self::MAX_RESTORES_PER_HOUR) {
            return array('allowed' => false, 'window_started_at' => $start, 'attempts' => $attempts);
        }

        return array('allowed' => true, 'window_started_at' => $start, 'attempts' => $attempts + 1);
    }

    /**
     * What a restore with a link that already restored a copy does.
     *
     *  - FRESH: no copy recorded, the copy is older than the reuse window, it
     *    is gone or closed without an order, it has no products, somebody
     *    typed their details into it (a forwarded link never shows anybody's
     *    email, name or address), or a registered customer owns it now -
     *    restore as before (a new copy);
     *  - COMPLETED: an order was placed from the copy - "You already
     *    completed this order.", nothing restored. Safer than a second copy:
     *    no second purchase of the same cart from one link, and no second
     *    recovery counted for it;
     *  - FRESH as well when the restore comes from another browser than the
     *    one holding the copy (same_browser false): a different browser never
     *    gets the copy, so nothing typed into it in one browser can reach
     *    another - whatever happens between this check and the restore. It
     *    gets a fresh copy of the saved cart's products, recorded against
     *    the same original cart (one recovery, one re-abandon reminder per
     *    original);
     *  - REUSE: the same browser restores into the copy it holds; no other
     *    is made.
     *
     * @param array|null $link {copy_copied_at:int}
     * @param array|null $copy {exists:bool, active:bool, ordered:bool, items:int, personal:bool, owner:int, same_browser:bool}
     * @param int $now
     * @param int $reuse_days
     * @return string
     */
    public static function reuse($link, $copy, $now, $reuse_days) {
        if (!is_array($link) || !is_array($copy)) {
            return self::FRESH;
        }
        if (!empty($copy['ordered'])) {
            return self::COMPLETED;
        }
        $copied_at = (int) ($link['copy_copied_at'] ?? 0);
        if ($copied_at <= 0 || (int) $now - $copied_at > self::reuse_days($reuse_days) * 86400) {
            return self::FRESH;
        }
        if (empty($copy['exists']) || empty($copy['active'])) {
            return self::FRESH;
        }
        if ((int) ($copy['items'] ?? 0) <= 0) {
            return self::FRESH;
        }
        if (!empty($copy['personal'])) {
            return self::FRESH;
        }
        if ((int) ($copy['owner'] ?? 0) > 0) {
            return self::FRESH;
        }
        if (empty($copy['same_browser'])) {
            return self::FRESH;
        }

        return self::REUSE;
    }

    /**
     * The restore form's anti-CSRF key (security review 2026-10-28): an HMAC
     * of the link under a random secret kept in THIS browser's WooCommerce
     * session. 1.6.17 as first merged relied on wp_verify_nonce() alone, and
     * for a signed-out visitor a WordPress nonce is the same for every guest
     * (user 0, no session token; WooCommerce only swaps in its session id for
     * actions named woocommerce*): anyone could read it off their own restore
     * page and make another guest's browser POST a restore. '' without a
     * secret - and '' never validates (form_key_valid()).
     *
     * @param string $secret the session's random secret
     * @param string $token  the recovery link's token
     * @return string 64 hex characters, or ''
     */
    public static function form_key($secret, $token) {
        $secret = (string) $secret;
        if ($secret === '' || (string) $token === '') {
            return '';
        }

        return hash_hmac('sha256', 'joryio-restore|' . self::token_hash($token), $secret);
    }

    /**
     * Whether a restore POST carries this browser's form key for this link
     * (constant-time). No secret, no key posted, a wrong key or another
     * link's key: false - nothing is restored, nothing copied.
     *
     * @param string $secret the session's secret ('' when it has none)
     * @param string $token  the link's token
     * @param mixed  $posted the posted joryio_restore_key
     * @return bool
     */
    public static function form_key_valid($secret, $token, $posted) {
        $expected = self::form_key($secret, $token);
        if ($expected === '' || !is_string($posted) || $posted === '') {
            return false;
        }

        return hash_equals($expected, $posted);
    }

    /**
     * A POST another site made (Fetch Metadata Sec-Fetch-Site cross-site or
     * same-site). A browser that sends no such header is not refused here -
     * the form key still applies. The same check as PrestaShop's
     * JoryioRestoreLinkRule::isCrossSitePost and Magento's
     * RestoreLinkRule::isCrossSitePost.
     *
     * @param string $site Sec-Fetch-Site ('' when not sent)
     * @return bool
     */
    public static function is_cross_site_post($site) {
        $site = strtolower(trim((string) $site));

        return $site !== '' && $site !== 'same-origin' && $site !== 'none';
    }

    /**
     * The reuse window in days: 1-30, default 7.
     *
     * @param mixed $setting
     * @return int
     */
    public static function reuse_days($setting) {
        if ($setting === null || $setting === '' || $setting === false || !is_numeric($setting)) {
            return self::REUSE_DAYS_DEFAULT;
        }
        $days = (int) $setting;
        if ($days < 1) {
            return 1;
        }

        return min($days, self::REUSE_DAYS_MAX);
    }
}
