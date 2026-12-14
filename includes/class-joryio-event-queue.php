<?php
/**
 * The durable event queue (1.6.49, BACKLOG D190): {$wpdb->prefix}joryio_event_queue.
 *
 * An event is first sent straight away, as before (Joryio_Event_Delivery::send).
 * Only an event that could not be delivered lands here - so a healthy store
 * writes nothing - and Joryio_Event_Delivery::flush retries it with
 * Joryio_Retry_Policy. The same table and statuses as the PrestaShop
 * module's JoryioQueue and the Magento extension's queue:
 * pending (waiting or backing off), delivered (kept SENT_RETENTION_DAYS),
 * dead (kept DEAD_RETENTION_DAYS, retryable with "Retry now").
 *
 * Queue-wide state (outage pause, refused key, last error) is one
 * non-autoloaded option, so a healthy shopper request reads it from the
 * options cache and never queries the table.
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

// The queue lives in its own table, which has no WordPress API or object
// cache to go through. The table name comes from $wpdb->prefix and a constant
// in this file, never from a request; every value goes through
// $wpdb->prepare() or $wpdb->insert() / update().
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

class Joryio_Event_Queue {

    const TABLE = 'joryio_event_queue';
    const STATE_OPTION = 'joryio_event_queue_state';

    const STATUS_PENDING = 'pending';
    const STATUS_DELIVERED = 'delivered';
    const STATUS_DEAD = 'dead';

    /**
     * Snapshot types where only the LATEST state matters: a new snapshot
     * replaces a queued one of the same entity that was never tried yet.
     */
    const COALESCED_TYPES = array('product', 'cart');

    const STATE_PAUSED_UNTIL = 'paused_until';
    const STATE_OUTAGE_FAILURES = 'outage_failures';
    const STATE_AUTH_BLOCKED = 'auth_blocked';
    const STATE_LAST_SUCCESS_AT = 'last_success_at';
    const STATE_LAST_ERROR = 'last_error';
    const STATE_LAST_ERROR_AT = 'last_error_at';
    /** Set when a row is queued, cleared when a flush finds nothing pending: a healthy send skips the table. */
    const STATE_HAS_PENDING = 'has_pending';
    const STATE_LAST_MAINTENANCE = 'last_maintenance';

    /** @var array|null */
    private $state = null;

    public static function table() {
        global $wpdb;

        return $wpdb->prefix . self::TABLE;
    }

    /** CREATE TABLE IF NOT EXISTS (activation and the once-per-version upgrade). */
    public static function create_table() {
        global $wpdb;
        $table = self::table();
        $charset_collate = $wpdb->get_charset_collate();
        $wpdb->query("CREATE TABLE IF NOT EXISTS {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event_type varchar(32) NOT NULL,
            entity_key varchar(128) DEFAULT NULL,
            payload longtext NOT NULL,
            status varchar(16) NOT NULL DEFAULT 'pending',
            attempts smallint(5) unsigned NOT NULL DEFAULT 0,
            next_attempt_at datetime DEFAULT NULL,
            last_status smallint(5) unsigned DEFAULT NULL,
            last_error varchar(500) DEFAULT NULL,
            queued_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            delivered_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY idx_due (status, next_attempt_at),
            KEY idx_entity (entity_key, status),
            KEY idx_updated (status, updated_at)
        ) {$charset_collate}");
    }

    private static function utc($ts) {
        return gmdate('Y-m-d H:i:s', (int) $ts);
    }

    /**
     * Add a row. Never throws (a hook must never break the store).
     *
     * @param string $type
     * @param array $payload
     * @param array $row status, attempts, next_attempt_at (unix), last_status, last_error
     * @return int The row id, 0 when it could not be written (or was coalesced into an existing row).
     */
    public function enqueue($type, array $payload, array $row = array()) {
        global $wpdb;
        try {
            $json = wp_json_encode($payload);
            if (!is_string($json)) {
                return 0;
            }
            $key = Joryio_Retry_Policy::entity_key($type, $payload);
            $now = self::utc(time());
            $status = isset($row['status']) ? (string) $row['status'] : self::STATUS_PENDING;
            $attempts = isset($row['attempts']) ? (int) $row['attempts'] : 0;

            if ($key !== null && $status === self::STATUS_PENDING && $attempts === 0 && in_array($type, self::COALESCED_TYPES, true)) {
                // Replace the newest untried snapshot of this entity - only if
                // it is the LAST row of the entity, so order is never broken.
                $table = self::table();
                $last_id = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT MAX(id) FROM {$table} WHERE entity_key = %s AND status = %s",
                    $key,
                    self::STATUS_PENDING
                ));
                if ($last_id > 0) {
                    $changed = $wpdb->query($wpdb->prepare(
                        "UPDATE {$table} SET payload = %s, updated_at = %s WHERE id = %d AND status = %s AND event_type = %s AND attempts = 0",
                        $json,
                        $now,
                        $last_id,
                        self::STATUS_PENDING,
                        $type
                    ));
                    if ($changed) {
                        return 0;
                    }
                }
            }

            $data = array(
                'event_type' => (string) $type,
                'entity_key' => $key,
                'payload' => $json,
                'status' => $status,
                'attempts' => min($attempts, 65535),
                'next_attempt_at' => isset($row['next_attempt_at']) ? self::utc($row['next_attempt_at']) : null,
                'last_status' => isset($row['last_status']) ? (int) $row['last_status'] : null,
                'last_error' => isset($row['last_error']) ? Joryio_Retry_Policy::truncate($row['last_error']) : null,
                'queued_at' => $now,
                'updated_at' => $now,
            );
            if (!$wpdb->insert(self::table(), $data)) {
                joryio()->log('Could not queue a ' . $type . ' event: ' . $wpdb->last_error, 'error');
                return 0;
            }
            if ($status === self::STATUS_PENDING) {
                $this->set_state(self::STATE_HAS_PENDING, '1');
            }

            return (int) $wpdb->insert_id;
        } catch (Throwable $e) {
            joryio()->log('Could not queue a ' . $type . ' event: ' . $e->getMessage(), 'error');
            return 0;
        }
    }

    /**
     * @param string|null $key
     * @return bool An earlier row of this entity still waits - a new event must queue behind it.
     */
    public function has_pending_entity($key) {
        if ($key === null || !$this->get_state(self::STATE_HAS_PENDING)) {
            return false;
        }
        global $wpdb;
        $table = self::table();

        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$table} WHERE entity_key = %s AND status = %s LIMIT 1",
            $key,
            self::STATUS_PENDING
        ));
    }

    /**
     * Pending rows whose backoff has elapsed, oldest first, minus rows that
     * must wait for an earlier row of the same entity still backing off.
     *
     * @param int $limit
     * @param int $now
     * @return array[]
     */
    public function fetch_deliverable($limit, $now) {
        global $wpdb;
        $table = self::table();
        $now_sql = self::utc($now);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT q.* FROM {$table} q
            WHERE q.status = %s
              AND (q.next_attempt_at IS NULL OR q.next_attempt_at <= %s)
              AND (q.entity_key IS NULL OR NOT EXISTS (
                    SELECT 1 FROM {$table} p
                    WHERE p.entity_key = q.entity_key AND p.status = %s
                      AND p.id < q.id AND p.next_attempt_at > %s))
            ORDER BY q.id ASC
            LIMIT %d",
            self::STATUS_PENDING,
            $now_sql,
            self::STATUS_PENDING,
            $now_sql,
            (int) $limit
        ), ARRAY_A);

        return is_array($rows) ? $rows : array();
    }

    /**
     * Count the try BEFORE sending (compare-and-set on the attempts read): a
     * second flush that read the same row loses the claim instead of sending
     * it twice, and enqueue() never coalesces into a row on the wire.
     *
     * @return bool
     */
    public function claim($id, $attempts_read) {
        global $wpdb;
        $table = self::table();

        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET attempts = LEAST(attempts + 1, 65535), updated_at = %s WHERE id = %d AND status = %s AND attempts = %d",
            self::utc(time()),
            (int) $id,
            self::STATUS_PENDING,
            (int) $attempts_read
        )) === 1;
    }

    public function mark_delivered($id) {
        global $wpdb;
        $now = self::utc(time());
        $wpdb->update(self::table(), array(
            'status' => self::STATUS_DELIVERED,
            'last_error' => null,
            'last_status' => null,
            'delivered_at' => $now,
            'updated_at' => $now,
        ), array('id' => (int) $id));
    }

    public function mark_retry($id, $attempts, $next_attempt_at, $status, $error) {
        global $wpdb;
        $wpdb->update(self::table(), array(
            'attempts' => min((int) $attempts, 65535),
            'next_attempt_at' => self::utc($next_attempt_at),
            'last_status' => (int) $status,
            'last_error' => Joryio_Retry_Policy::truncate($error),
            'updated_at' => self::utc(time()),
        ), array('id' => (int) $id));
    }

    public function mark_dead($id, $attempts, $status, $error) {
        global $wpdb;
        $wpdb->update(self::table(), array(
            'status' => self::STATUS_DEAD,
            'attempts' => min((int) $attempts, 65535),
            'last_status' => (int) $status,
            'last_error' => Joryio_Retry_Policy::truncate($error),
            'updated_at' => self::utc(time()),
        ), array('id' => (int) $id));
    }

    /**
     * "Retry now": every dead and every backing-off row is due again with a
     * fresh retry window (the event's own time travels in its payload).
     *
     * @return int Rows made due.
     */
    public function retry_now() {
        global $wpdb;
        $table = self::table();
        $now = self::utc(time());
        $count = (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = %s, next_attempt_at = NULL, queued_at = %s, updated_at = %s WHERE status IN (%s, %s)",
            self::STATUS_PENDING,
            $now,
            $now,
            self::STATUS_PENDING,
            self::STATUS_DEAD
        ));
        if ($count > 0) {
            $this->set_state(self::STATE_HAS_PENDING, '1');
        }

        return $count;
    }

    /**
     * On disconnect: waiting rows would otherwise go to whichever workspace
     * the site connects to next. Set them aside (dead, with the reason);
     * "Retry now" after reconnecting sends them.
     *
     * @return int
     */
    public function mark_pending_dead($reason) {
        global $wpdb;
        $table = self::table();

        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = %s, last_error = %s, updated_at = %s WHERE status = %s",
            self::STATUS_DEAD,
            Joryio_Retry_Policy::truncate($reason),
            self::utc(time()),
            self::STATUS_PENDING
        ));
    }

    /** Pending rows older than the retry window become dead (never deleted here). */
    public function expire_old_pending($now) {
        global $wpdb;
        $table = self::table();
        $prefix = sprintf('Not delivered within %d days: ', Joryio_Retry_Policy::RETRY_WINDOW_DAYS);

        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = %s, updated_at = %s,
                last_error = LEFT(CONCAT(%s, COALESCE(last_error, 'never delivered')), 500)
            WHERE status = %s AND queued_at < %s",
            self::STATUS_DEAD,
            self::utc($now),
            $prefix,
            self::STATUS_PENDING,
            self::utc($now - Joryio_Retry_Policy::RETRY_WINDOW_DAYS * 86400)
        ));
    }

    /** Delivered rows after SENT_RETENTION_DAYS, dead rows after DEAD_RETENTION_DAYS. Pending: never. */
    public function prune($now) {
        global $wpdb;
        $table = self::table();
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE status = %s AND updated_at < %s LIMIT 5000",
            self::STATUS_DELIVERED,
            self::utc($now - Joryio_Retry_Policy::SENT_RETENTION_DAYS * 86400)
        ));
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE status = %s AND updated_at < %s LIMIT 5000",
            self::STATUS_DEAD,
            self::utc($now - Joryio_Retry_Policy::DEAD_RETENTION_DAYS * 86400)
        ));
    }

    /**
     * @return int|null Unix time the next pending row is due (now when one is due already), null when none waits.
     */
    public function next_due_at($now) {
        global $wpdb;
        $table = self::table();
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS n, MIN(COALESCE(next_attempt_at, %s)) AS due FROM {$table} WHERE status = %s",
            self::utc($now),
            self::STATUS_PENDING
        ), ARRAY_A);
        if (!is_array($row) || (int) $row['n'] === 0) {
            return null;
        }
        $due = strtotime($row['due'] . ' UTC');

        return $due === false ? (int) $now : max((int) $now, (int) $due);
    }

    /**
     * Numbers for the settings page.
     *
     * @return array
     */
    public function stats() {
        global $wpdb;
        $table = self::table();
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT
                SUM(status = %s) AS pending,
                SUM(status = %s AND attempts > 0) AS retrying,
                SUM(status = %s) AS dead,
                MIN(CASE WHEN status = %s THEN queued_at END) AS oldest_pending
            FROM {$table}",
            self::STATUS_PENDING,
            self::STATUS_PENDING,
            self::STATUS_DEAD,
            self::STATUS_PENDING
        ), ARRAY_A);
        $last_dead = $wpdb->get_var($wpdb->prepare(
            "SELECT last_error FROM {$table} WHERE status = %s ORDER BY updated_at DESC LIMIT 1",
            self::STATUS_DEAD
        ));

        return array(
            'pending' => is_array($row) ? (int) $row['pending'] : 0,
            'retrying' => is_array($row) ? (int) $row['retrying'] : 0,
            'dead' => is_array($row) ? (int) $row['dead'] : 0,
            'oldest_pending' => is_array($row) && $row['oldest_pending'] ? (string) $row['oldest_pending'] : null,
            'last_dead_error' => $last_dead ? (string) $last_dead : null,
        );
    }

    // ---- queue-wide state (one non-autoloaded option) ----

    public function get_state($key) {
        if ($this->state === null) {
            $value = get_option(self::STATE_OPTION, array());
            $this->state = is_array($value) ? $value : array();
        }

        return isset($this->state[$key]) ? (string) $this->state[$key] : null;
    }

    public function set_state($key, $value) {
        $this->get_state($key);
        $current = isset($this->state[$key]) ? (string) $this->state[$key] : null;
        $next = $value === null ? null : (string) $value;
        if ($current === $next) {
            return;
        }
        if ($next === null) {
            unset($this->state[$key]);
        } else {
            $this->state[$key] = $next;
        }
        update_option(self::STATE_OPTION, $this->state, false);
    }

    /** Start delivering again: no outage pause, no refused-key stop. */
    public function clear_stops() {
        $this->set_state(self::STATE_AUTH_BLOCKED, null);
        $this->set_state(self::STATE_PAUSED_UNTIL, null);
        $this->set_state(self::STATE_OUTAGE_FAILURES, null);
    }
}
