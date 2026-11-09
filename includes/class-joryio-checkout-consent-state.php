<?php
/**
 * Record consent immediately (1.6.13, owner decision 2026-10-26): the pure
 * part. No WordPress or WooCommerce calls in here, so it runs with plain PHP
 * (tests/checkout-consent-immediate-test.php). The hooks live in
 * class-joryio-consent.php.
 *
 * A checkout box the SHOPPER changes (a trusted change event in the browser -
 * never a script, never the box rendering) is recorded for the visitor's
 * session and, in "record consent immediately" mode, sent to Joryio at once:
 * a tick as a consent event, an untick in the same checkout as the withdrawal
 * of that tick. The cart/abandon event carries the boxes as the shopper left
 * them. decide() is the whole rule; it mirrors the Magento extension's
 * QuoteConsent::decide() (store parity):
 *
 *  - a change that does not change the stored state does nothing;
 *  - a tick is sent unless a tick is already the last thing sent; an untick
 *    is sent only when a tick was sent (nothing to withdraw otherwise);
 *  - without a known email nothing is sent (and nothing marked sent): the
 *    abandon and the order carry the choice instead;
 *  - "only when the order is placed": recorded, never sent.
 *
 * Every change gets a sequence number. The background sender drops a change
 * that a newer one superseded before it went out (is_current), so a tick
 * retried after its own untick can never land last.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Checkout_Consent_State {

    const CHANNELS = array('email', 'sms');
    const LOCATIONS = array('checkout', 'block_checkout');

    const TICK = 'tick';
    const REVOKE = 'revoke';

    /** "When a shopper ticks the checkout opt-in" option values. */
    const MODE_IMMEDIATE = 'immediate';
    const MODE_ORDER = 'order';

    /**
     * The mode an option value means. 1.6.14: anything but "immediate" is
     * the default, "only when the order is placed" (security review
     * 2026-10-27).
     *
     * @param mixed $value
     * @return string
     */
    public static function mode($value) {
        return $value === self::MODE_IMMEDIATE ? self::MODE_IMMEDIATE : self::MODE_ORDER;
    }

    /**
     * Did the SHOPPER tick a posted box (owner 2026-10-26, "a tick only
     * counts if the shopper made it")? A box that starts unticked can only
     * be ticked by the shopper. A box pre-ticked by "Ticked by default"
     * counts only when the shopper interacted with it (a trusted change
     * event sets its `_touched` field): left untouched it is not consent,
     * in either mode, on the order or the registration form.
     *
     * @param bool $ticked          The posted box is ticked
     * @param bool $touched         The shopper changed it (the `_touched` field)
     * @param bool $default_checked The box was shown pre-ticked
     * @return bool
     */
    public static function shopper_ticked($ticked, $touched, $default_checked) {
        return (bool) $ticked && (!$default_checked || (bool) $touched);
    }

    /**
     * 1.6.27: the shopper's ANSWER on a posted box, as the order and the
     * registration send it: true = they ticked it, false = they left (or
     * made) it unticked, null = no answer - a box pre-ticked by "Ticked by
     * default" and never touched. It is not consent (shopper_ticked), and it
     * is not an untick either: with "An unticked opt-in box unsubscribes the
     * person" on, Joryio unsubscribes only for a box submitted unticked, and
     * a shopper who left a ticked box ticked unticked nothing.
     *
     * @param bool $ticked          The posted box is ticked
     * @param bool $touched         The shopper changed it (the `_touched` field)
     * @param bool $default_checked The box was shown pre-ticked
     * @return bool|null
     */
    public static function shopper_answer($ticked, $touched, $default_checked) {
        if ($default_checked && (bool) $ticked && !(bool) $touched) {
            return null;
        }
        return self::shopper_ticked($ticked, $touched, $default_checked);
    }

    /**
     * An empty state for one checkout. `checkout` tells this checkout apart
     * from the session's earlier ones: a signed-in customer keeps one
     * WooCommerce session id across orders, and an untick must only ever
     * withdraw a tick made in the same checkout. The state is dropped when
     * the order is placed.
     *
     * @param string $checkout_id
     * @return array
     */
    public static function blank($checkout_id) {
        return array(
            'checkout' => (string) $checkout_id,
            'seq' => 0,
            'location' => 'checkout',
            'email' => array('value' => null, 'sent' => null, 'at' => null, 'seq' => 0),
            'sms' => array('value' => null, 'sent' => null, 'at' => null, 'seq' => 0),
        );
    }

    /**
     * One change the shopper made.
     *
     * @param array|null $state      The session's state (null = none yet)
     * @param string     $channel    email | sms
     * @param bool       $value      The box is ticked now
     * @param string     $location   checkout | block_checkout
     * @param bool       $immediate  "Record consent immediately" is on
     * @param bool       $email_known The shopper's email is known to the store
     * @param string     $at         ISO-8601 time of the change
     * @param string     $checkout_id A new checkout's id (used when there is no state yet)
     * @return array{state: array|null, queue: string|null} state = what to store (null = nothing changed)
     */
    public static function decide($state, $channel, $value, $location, $immediate, $email_known, $at, $checkout_id = '') {
        if (!in_array($channel, self::CHANNELS, true) || !in_array($location, self::LOCATIONS, true)) {
            return array('state' => null, 'queue' => null);
        }
        $state = is_array($state) ? $state : self::blank($checkout_id);
        $v = $value ? 1 : 0;
        if (isset($state[$channel]['value']) && $state[$channel]['value'] === $v) {
            return array('state' => null, 'queue' => null);
        }
        $state['seq'] = (int) $state['seq'] + 1;
        $state['location'] = $location;
        $state[$channel]['value'] = $v;
        $state[$channel]['at'] = $at;
        $state[$channel]['seq'] = $state['seq'];

        $queue = null;
        if ($immediate && $email_known) {
            $sent = $state[$channel]['sent'];
            if ($v === 1 && $sent !== 1) {
                $queue = self::TICK;
                $state[$channel]['sent'] = 1;
            } elseif ($v === 0 && $sent === 1) {
                $queue = self::REVOKE;
                $state[$channel]['sent'] = 0;
            }
        }

        return array('state' => $state, 'queue' => $queue);
    }

    /**
     * The checkout's id as Joryio records it: `<session>:<checkout>`.
     *
     * @param array  $state
     * @param string $session_id
     * @return string
     */
    public static function checkout_session_id($state, $session_id) {
        $checkout = isset($state['checkout']) ? (string) $state['checkout'] : '';

        return $checkout === '' ? (string) $session_id : $session_id . ':' . $checkout;
    }

    /**
     * The consent event for one change (POST /api/woocommerce/plugin/consent).
     *
     * @param array $args channel, action, state, session_id, email, customer_id,
     *                    label, sms_label, phone, country, store_url, shopper_ip
     *                    (1.6.15: the shopper's IP on a tick - the event is
     *                    sent later by WP-Cron, so Joryio cannot see it)
     * @return array
     */
    public static function change_payload($args) {
        $state = $args['state'];
        $channel = $args['channel'];
        $consent = array(
            'location' => $state['location'],
            'cartSessionId' => self::checkout_session_id($state, $args['session_id']),
            'collectedAt' => (string) $state[$channel]['at'],
            'storeUrl' => (string) $args['store_url'],
        );
        if ($args['action'] === self::REVOKE) {
            $consent['revoke'] = array($channel => true);
        } elseif ($channel === 'sms') {
            $consent['sms'] = true;
            $consent['smsConsentText'] = (string) $args['sms_label'];
            $consent['phone'] = (string) $args['phone'];
            $consent['country'] = strtoupper((string) $args['country']);
        } else {
            $consent['email'] = true;
            $consent['consentText'] = (string) $args['label'];
        }

        $payload = array(
            'sessionId' => (string) $args['session_id'],
            'email' => (string) $args['email'],
            'customerId' => (int) $args['customer_id'],
            'changeChannel' => $channel,
            'changeSeq' => (int) $state[$channel]['seq'],
            'marketingConsent' => $consent,
        );
        if ($args['action'] !== self::REVOKE && !empty($args['shopper_ip'])) {
            $payload['shopperIp'] = (string) $args['shopper_ip'];
        }

        return $payload;
    }

    /**
     * The `marketingConsent` a cart/abandon carries: the boxes the shopper
     * changed, as they left them. Null when they changed none.
     *
     * @param array|null $state
     * @param array      $args session_id, label, sms_label, phone, country, store_url
     * @return array|null
     */
    public static function abandon_payload($state, $args) {
        // 1.6.15: a checkout whose tick went over the opt-in cap carries no consent.
        if (!is_array($state) || !empty($state['limited'])) {
            return null;
        }
        $consent = array('location' => $state['location'], 'cartSessionId' => self::checkout_session_id($state, $args['session_id']));
        $latest = null;
        foreach (self::CHANNELS as $channel) {
            if (!isset($state[$channel]['value']) || $state[$channel]['value'] === null) {
                continue;
            }
            if ($channel === 'sms') {
                $consent['sms'] = $state['sms']['value'] === 1;
                $consent['smsConsentText'] = (string) $args['sms_label'];
                $consent['phone'] = (string) $args['phone'];
                $consent['country'] = strtoupper((string) $args['country']);
            } else {
                $consent['email'] = $state['email']['value'] === 1;
                $consent['consentText'] = (string) $args['label'];
            }
            if ($state[$channel]['at'] && ($latest === null || strcmp($state[$channel]['at'], $latest) > 0)) {
                $latest = $state[$channel]['at'];
            }
        }
        if (!isset($consent['email']) && !isset($consent['sms'])) {
            return null;
        }
        if ($latest) {
            $consent['collectedAt'] = $latest;
        }
        $consent['storeUrl'] = (string) $args['store_url'];

        return $consent;
    }

    /**
     * Is this queued change still the latest change of its box in its
     * session? A superseded one is dropped by the sender (the newer change of
     * that box is sent instead, or there was nothing left to send).
     *
     * @param array|null $state The session's current state
     * @param array      $payload
     * @return bool
     */
    public static function is_current($state, $payload) {
        $channel = isset($payload['changeChannel']) ? $payload['changeChannel'] : '';
        if (!is_array($state) || !isset($payload['changeSeq']) || !isset($state[$channel]['seq'])) {
            return true;
        }

        return (int) $state[$channel]['seq'] <= (int) $payload['changeSeq'];
    }
}
