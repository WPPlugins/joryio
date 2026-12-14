<?php
/**
 * Event retry rules (1.6.49, BACKLOG D190). The same policy as the Magento
 * extension (Model/Queue/RetryPolicy.php, 1.4.0) and the PrestaShop module
 * (classes/Queue/RetryPolicy.php): the three store plugins retry alike.
 * Pure PHP, no WordPress calls (tests/event-queue-test.php).
 *
 * What the queue promises: an event is never dropped because Joryio was
 * unreachable for minutes or hours. A row is retried with exponential
 * backoff (1, 2, 4, 8, 16, 32 minutes, then every hour) for RETRY_WINDOW_DAYS
 * after it was queued; only then, or on a permanent refusal, does it become
 * dead - and a dead row is kept, with its last error, for DEAD_RETENTION_DAYS
 * so the merchant sees it on the settings page and can press "Retry now".
 *
 * Failure kinds (classify):
 *  - OUTAGE: no answer (network, DNS, TLS, timeout = status 0), 408, 425, 429,
 *    502, 503, 504. The row backs off AND the whole queue pauses
 *    (Retry-After honoured), so a down Joryio costs one timeout per backoff
 *    step, not one per queued row or per shopper request.
 *  - TRANSIENT: any other 5xx and 3xx. This row backs off on its own.
 *  - AUTH: 401 / 403. The flush asks /validate whether the key still works;
 *    if Joryio refuses it the queue stops and the admin gets a notice.
 *  - PERMANENT: every other 4xx. Retrying the same bytes cannot succeed, so
 *    the row is dead at once - it never holds up the queue.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Retry_Policy {

    const SUCCESS = 'success';
    const OUTAGE = 'outage';
    const TRANSIENT = 'transient';
    const AUTH = 'auth';
    const PERMANENT = 'permanent';

    /** First retry after one minute. */
    const BASE_DELAY_SECONDS = 60;

    /** Backoff doubles up to one hour, then stays there. */
    const MAX_DELAY_SECONDS = 3600;

    /** How long an undelivered row keeps being retried after it was queued. */
    const RETRY_WINDOW_DAYS = 7;

    /** How long a dead row stays visible (and retryable) before it is deleted. */
    const DEAD_RETENTION_DAYS = 30;

    /** How long a delivered row is kept (for support) before it is deleted. */
    const SENT_RETENTION_DAYS = 3;

    /** A Retry-After longer than this is capped. */
    const MAX_RETRY_AFTER_SECONDS = 3600;

    /** last_error column width. */
    const MAX_ERROR_LENGTH = 500;

    /**
     * @param int $status HTTP status, 0 = no response at all
     * @return string
     */
    public static function classify($status) {
        $status = (int) $status;
        if ($status >= 200 && $status < 300) {
            return self::SUCCESS;
        }
        if ($status === 0 || in_array($status, array(408, 425, 429, 502, 503, 504), true)) {
            return self::OUTAGE;
        }
        if ($status === 401 || $status === 403) {
            return self::AUTH;
        }
        if ($status >= 400 && $status < 500) {
            return self::PERMANENT;
        }

        return self::TRANSIENT;
    }

    /**
     * Seconds to wait after `$failures` consecutive failures (1 = the first):
     * 60 * 2^(failures-1), capped at an hour; a longer Retry-After wins
     * (itself capped); `$jitter` in [0, 1) adds up to 20%.
     *
     * @param int $failures
     * @param int|null $retry_after
     * @param float $jitter
     * @return int
     */
    public static function delay_seconds($failures, $retry_after = null, $jitter = 0.0) {
        $failures = max(1, (int) $failures);
        $delay = min(self::MAX_DELAY_SECONDS, self::BASE_DELAY_SECONDS * (2 ** min($failures - 1, 6)));
        $jitter = max(0.0, min((float) $jitter, 0.999));
        $delay = (int) round($delay * (1 + 0.2 * $jitter));

        if ($retry_after !== null && (int) $retry_after > 0) {
            $delay = max($delay, min((int) $retry_after, self::MAX_RETRY_AFTER_SECONDS));
        }

        return $delay;
    }

    /**
     * Retry-After as delta-seconds or an HTTP date -> seconds from `$now`, or
     * null when absent / unreadable / in the past.
     *
     * @param string|null $header
     * @param int $now
     * @return int|null
     */
    public static function parse_retry_after($header, $now) {
        if ($header === null || is_array($header)) {
            return null;
        }
        $header = trim((string) $header);
        if ($header === '') {
            return null;
        }
        if (ctype_digit($header)) {
            $seconds = (int) $header;

            return $seconds > 0 ? $seconds : null;
        }
        $at = strtotime($header);
        if ($at === false || $at <= $now) {
            return null;
        }

        return $at - (int) $now;
    }

    /**
     * @param int $queued_at unix time the row was queued
     * @param int $now
     * @return bool The next failure makes the row dead instead of rescheduling it.
     */
    public static function is_past_window($queued_at, $now) {
        return (int) $now - (int) $queued_at >= self::RETRY_WINDOW_DAYS * 86400;
    }

    /**
     * Which entity a queued event changes. Rows with the same key are
     * delivered in the order they were queued (a later cart snapshot never
     * lands before an earlier one that is backing off); rows of different
     * entities do not wait for each other. Null = no ordering constraint.
     *
     * Cart, abandonment, recovery, identity and a checkout consent change
     * share the cart's session key, as on Magento and PrestaShop.
     *
     * @param string $event_type
     * @param array $payload
     * @return string|null
     */
    public static function entity_key($event_type, array $payload) {
        $id = null;
        switch ($event_type) {
            case 'order':
            case 'order_updated':
                $id = $payload['externalId'] ?? ($payload['orderId'] ?? null);
                $prefix = 'order';
                break;
            case 'product':
            case 'customer':
                $id = $payload['externalId'] ?? null;
                $prefix = $event_type;
                break;
            case 'cart':
            case 'cart_abandoned':
            case 'cart_recovered':
            case 'identity':
                $id = $payload['sessionId'] ?? null;
                $prefix = 'session';
                break;
            case 'consent':
                if (isset($payload['sessionId']) && is_scalar($payload['sessionId']) && (string) $payload['sessionId'] !== '') {
                    $id = (string) $payload['sessionId'];
                    $prefix = 'session';
                    break;
                }
                $id = isset($payload['email']) && is_scalar($payload['email']) ? strtolower(trim((string) $payload['email'])) : null;
                $prefix = 'consent';
                break;
            default:
                return null;
        }
        if ($id === null || !is_scalar($id) || (string) $id === '') {
            return null;
        }
        $key = $prefix . ':' . (string) $id;

        // The column is 128 wide; a hash keeps a long id unique and short.
        return strlen($key) <= 128 ? $key : $prefix . ':' . sha1((string) $id);
    }

    /**
     * A short, single-line error for the last_error column and the settings page.
     *
     * @param int $status
     * @param string $message
     * @return string
     */
    public static function describe($status, $message = '') {
        $message = trim((string) preg_replace('/\s+/', ' ', (string) $message));
        $text = (int) $status === 0
            ? 'No response from Joryio' . ($message !== '' ? ': ' . $message : '')
            : 'HTTP ' . (int) $status . ($message !== '' ? ': ' . $message : '');

        return self::truncate($text);
    }

    /**
     * @param string $text
     * @return string Cut to the column width without splitting a UTF-8 character.
     */
    public static function truncate($text) {
        return function_exists('mb_substr')
            ? mb_substr((string) $text, 0, self::MAX_ERROR_LENGTH)
            : substr((string) $text, 0, self::MAX_ERROR_LENGTH);
    }
}
