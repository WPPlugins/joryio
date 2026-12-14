<?php
/**
 * Event delivery to Joryio (1.6.49, BACKLOG D190): the first try, and the
 * retries of Joryio_Event_Queue with Joryio_Retry_Policy. Until 1.6.48 a
 * failed event was retried twice, five minutes apart, through WP-Cron and
 * then dropped - an outage longer than ten minutes lost it.
 *
 * send(): the event goes out at once, as before. It is queued instead of
 * sent when the queue is paused (Joryio unreachable, or refusing the key)
 * or when an earlier event of the same order / cart / customer still waits,
 * so the newer one never overtakes it. A failed send is queued with the
 * policy's outcome: back off (and pause the whole queue on an outage), set
 * aside as dead on a permanent refusal, stop on a refused key.
 *
 * flush(): delivers due rows, oldest first, up to MAX_BATCHES_PER_RUN
 * batches within a time budget. Run by its own single WP-Cron event, which
 * is scheduled only while rows wait (a healthy store schedules nothing),
 * and by the 15-minute abandoned-cart check (Joryio_Events::run_due_queued).
 * The same rules as the Magento extension's FlushEvents and the PrestaShop
 * module's JoryioFlusher.
 *
 * No WordPress calls here beyond what is injected (tests/event-queue-test.php
 * runs it against an in-memory queue and a fake transport).
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Event_Delivery {

    const FLUSH_HOOK = 'joryio_flush_event_queue';

    const BATCH_SIZE = 50;
    const MAX_BATCHES_PER_RUN = 10;
    const RUN_BUDGET_SECONDS = 20;
    /** Expire / prune at most this often. */
    const MAINTENANCE_INTERVAL_SECONDS = 3600;

    const OUTCOME_SENT = 'sent';
    const OUTCOME_DEAD = 'dead';
    const OUTCOME_RETRY = 'retry';
    const OUTCOME_STOP = 'stop';
    const OUTCOME_SKIP = 'skip';

    /** Event type -> Joryio endpoint. */
    const ENDPOINTS = array(
        'cart' => '/api/woocommerce/plugin/cart',
        'cart_abandoned' => '/api/woocommerce/plugin/cart/abandon',
        'cart_recovered' => '/api/woocommerce/plugin/cart/recovered',
        'identity' => '/api/woocommerce/plugin/identity',
        'order' => '/api/woocommerce/plugin/order',
        'order_updated' => '/api/woocommerce/plugin/order',
        'product' => '/api/woocommerce/plugin/product',
        'customer' => '/api/woocommerce/plugin/customer',
        // Contact Form 7 / Elementor submissions (Joryio_Forms, 1.6.0). The
        // payload carries its idempotencyKey, so a retry is processed once.
        'form_submission' => '/api/woocommerce/plugin/form-submission',
        // A checkout consent box change (1.6.13, record consent immediately).
        'consent' => '/api/woocommerce/plugin/consent',
    );

    const VALIDATE_ENDPOINT = '/api/woocommerce/plugin/validate';

    /** @var Joryio_Event_Queue */
    private $queue;

    /** @var object post($endpoint, $data, $timeout) / get($endpoint) -> array{status:int, error:string, retryAfter:?string, body:mixed} */
    private $transport;

    /** @var array before_send, on_delivered, log, schedule_flush - callables */
    private $hooks;

    public function __construct($queue, $transport, array $hooks = array()) {
        $this->queue = $queue;
        $this->transport = $transport;
        $this->hooks = array_merge(array(
            'before_send' => function ($type, $data) { return true; },
            'on_delivered' => function ($type, $data) {},
            'log' => function ($message, $level) {},
            'schedule_flush' => function ($at) {},
        ), $hooks);
    }

    /**
     * The first try of an event. Never throws.
     *
     * @param string $type
     * @param array $data
     * @param int $timeout
     * @return string One of the OUTCOME_ constants (OUTCOME_SKIP: queued without a try, or superseded).
     */
    public function send($type, array $data, $timeout = 15) {
        if (!isset(self::ENDPOINTS[$type])) {
            $this->log('Unknown event type: ' . $type, 'warning');
            return self::OUTCOME_DEAD;
        }
        if (!call_user_func($this->hooks['before_send'], $type, $data)) {
            return self::OUTCOME_SKIP;
        }
        $now = time();
        $key = Joryio_Retry_Policy::entity_key($type, $data);
        if ($this->is_stopped($now) || $this->queue->has_pending_entity($key)) {
            $this->queue->enqueue($type, $data);
            $this->schedule_flush($now);
            return self::OUTCOME_SKIP;
        }

        $response = $this->transport->post(self::ENDPOINTS[$type], $data, $timeout);
        if (Joryio_Retry_Policy::classify($response['status']) === Joryio_Retry_Policy::SUCCESS) {
            call_user_func($this->hooks['on_delivered'], $type, $data);
            return self::OUTCOME_SENT;
        }

        // Not delivered: the row records this first try, and the policy decides what follows.
        $error = Joryio_Retry_Policy::describe($response['status'], (string) $response['error']);
        $this->log('Failed to send ' . $type . ' event: ' . $error, 'error');
        $id = $this->queue->enqueue($type, $data, array(
            'attempts' => 1,
            'next_attempt_at' => $now,
            'last_status' => (int) $response['status'],
            'last_error' => $error,
        ));
        if ($id <= 0) {
            return self::OUTCOME_RETRY;
        }
        $row = array('id' => $id, 'event_type' => $type, 'queued_at' => gmdate('Y-m-d H:i:s', $now));
        $outcome = $this->apply_response($row, 1, $response);
        $this->schedule_flush($now);

        return $outcome;
    }

    /**
     * Deliver due rows.
     *
     * @param int $budget_seconds
     * @return int Rows delivered.
     */
    public function flush($budget_seconds = self::RUN_BUDGET_SECONDS) {
        $sent = 0;
        $now = time();
        try {
            $this->maintenance($now);
            if ($this->is_stopped($now)) {
                $this->schedule_flush($now);
                return 0;
            }
            $deadline = $now + max(1, min((int) $budget_seconds, self::RUN_BUDGET_SECONDS));
            $blocked = array();
            for ($batch = 0; $batch < self::MAX_BATCHES_PER_RUN && time() < $deadline; $batch++) {
                $rows = $this->queue->fetch_deliverable(self::BATCH_SIZE, $now);
                if (!$rows) {
                    break;
                }
                $stop = false;
                foreach ($rows as $row) {
                    if (time() >= $deadline) {
                        $stop = true;
                        break;
                    }
                    $key = isset($row['entity_key']) ? (string) $row['entity_key'] : '';
                    if ($key !== '' && isset($blocked[$key])) {
                        continue;
                    }
                    $outcome = $this->deliver($row);
                    if ($outcome === self::OUTCOME_SENT) {
                        $sent++;
                    } elseif ($outcome === self::OUTCOME_RETRY && $key !== '') {
                        $blocked[$key] = true;
                    } elseif ($outcome === self::OUTCOME_STOP) {
                        $stop = true;
                        break;
                    }
                }
                if ($stop || count($rows) < self::BATCH_SIZE) {
                    break;
                }
            }
            if ($sent > 0) {
                $this->queue->set_state(Joryio_Event_Queue::STATE_LAST_SUCCESS_AT, gmdate('Y-m-d H:i:s'));
                $this->queue->set_state(Joryio_Event_Queue::STATE_OUTAGE_FAILURES, null);
            }
            $this->schedule_flush(time());
        } catch (Throwable $e) {
            $this->log('Event delivery failed: ' . $e->getMessage(), 'error');
        }

        return $sent;
    }

    /**
     * "Retry now" on the settings page: every waiting and undelivered row is
     * due again, and the outage pause or refused-key stop ends.
     *
     * @return int Rows made due.
     */
    public function retry_now() {
        $this->queue->clear_stops();
        $count = $this->queue->retry_now();
        $this->schedule_flush(time());

        return $count;
    }

    /**
     * A successful Connect or Test connection: the outage pause and the
     * refused-key stop end, waiting rows go with the next flush.
     */
    public function resume() {
        $this->queue->clear_stops();
        $this->queue->set_state(Joryio_Event_Queue::STATE_LAST_ERROR, null);
        $this->queue->set_state(Joryio_Event_Queue::STATE_LAST_ERROR_AT, null);
        $this->schedule_flush(time());
    }

    /**
     * Disconnect: waiting rows are set aside (they would go to whichever
     * workspace the site connects to next); Retry now sends them.
     *
     * @return int
     */
    public function set_aside_on_disconnect() {
        $count = $this->queue->mark_pending_dead('Set aside when the site was disconnected from Joryio. Retry now sends it.');
        $this->queue->clear_stops();
        $this->queue->set_state(Joryio_Event_Queue::STATE_HAS_PENDING, null);

        return $count;
    }

    /**
     * @param int $now
     * @return bool Delivery is paused (outage) or stopped (refused key).
     */
    public function is_stopped($now) {
        return $this->queue->get_state(Joryio_Event_Queue::STATE_AUTH_BLOCKED) !== null
            || (int) $this->queue->get_state(Joryio_Event_Queue::STATE_PAUSED_UNTIL) > $now;
    }

    private function deliver(array $row) {
        $id = (int) $row['id'];
        $read = (int) $row['attempts'];
        $type = (string) $row['event_type'];

        if (!$this->queue->claim($id, $read)) {
            return self::OUTCOME_SKIP;
        }
        $attempts = $read + 1;

        if (!isset(self::ENDPOINTS[$type])) {
            $this->queue->mark_dead($id, $attempts, 0, sprintf('Unknown event type "%s"', $type));
            return self::OUTCOME_DEAD;
        }
        $payload = json_decode((string) $row['payload'], true);
        if (!is_array($payload)) {
            $this->queue->mark_dead($id, $attempts, 0, 'The queued payload is not valid JSON');
            return self::OUTCOME_DEAD;
        }
        // A checkout consent change a newer change of the same box
        // superseded while it waited: the newer one is what counts.
        if (!call_user_func($this->hooks['before_send'], $type, $payload)) {
            $this->queue->mark_delivered($id);
            return self::OUTCOME_SKIP;
        }

        $response = $this->transport->post(self::ENDPOINTS[$type], $payload, 15);
        if (Joryio_Retry_Policy::classify($response['status']) === Joryio_Retry_Policy::SUCCESS) {
            $this->queue->mark_delivered($id);
            call_user_func($this->hooks['on_delivered'], $type, $payload);
            return self::OUTCOME_SENT;
        }

        return $this->apply_response($row, $attempts, $response);
    }

    /**
     * What a failed response means for its row (and for the queue).
     */
    private function apply_response(array $row, $attempts, array $response) {
        $id = (int) $row['id'];
        $status = (int) $response['status'];
        $error = Joryio_Retry_Policy::describe($status, (string) $response['error']);

        switch (Joryio_Retry_Policy::classify($status)) {
            case Joryio_Retry_Policy::PERMANENT:
                $this->queue->mark_dead($id, $attempts, $status, $error);
                $this->record_error($error);
                return self::OUTCOME_DEAD;

            case Joryio_Retry_Policy::AUTH:
                return $this->handle_auth_refusal($row, $attempts, $status, $error);

            case Joryio_Retry_Policy::OUTAGE:
                $this->pause_queue($response['retryAfter'] ?? null, $error);
                $this->schedule_retry($row, $attempts, $status, $error, $response['retryAfter'] ?? null);
                return self::OUTCOME_STOP;

            default:
                $this->schedule_retry($row, $attempts, $status, $error, $response['retryAfter'] ?? null);
                return self::OUTCOME_RETRY;
        }
    }

    /**
     * 401 / 403: ask /validate whether the key itself is refused. Refused:
     * stop the queue, keep every row, raise the admin notice. Key fine:
     * something about this row - retry it like a transient error.
     */
    private function handle_auth_refusal(array $row, $attempts, $status, $error) {
        $check = $this->transport->get(self::VALIDATE_ENDPOINT);
        $check_status = (int) $check['status'];
        $kind = Joryio_Retry_Policy::classify($check_status);
        $refused = $kind === Joryio_Retry_Policy::AUTH
            || ($kind === Joryio_Retry_Policy::SUCCESS && is_array($check['body']) && array_key_exists('connected', $check['body']) && $check['body']['connected'] === false);

        if ($refused) {
            $message = $kind === Joryio_Retry_Policy::AUTH
                ? 'Joryio refused the API key. The store was disconnected in Joryio, or a new key was generated.'
                : 'Joryio says this store is not connected.';
            // Not delivered: due again at once after reconnecting.
            $this->queue->mark_retry((int) $row['id'], $attempts, time(), $status, $error);
            $this->queue->set_state(Joryio_Event_Queue::STATE_AUTH_BLOCKED, wp_json_encode(array(
                'at' => gmdate('Y-m-d H:i:s'),
                'status' => $kind === Joryio_Retry_Policy::AUTH ? $check_status : $status,
                'message' => $message,
            )));
            $this->record_error($message);
            $this->log('Event delivery stopped: ' . $message . ' Events are kept; reconnect to deliver them.', 'error');
            return self::OUTCOME_STOP;
        }
        if ($kind === Joryio_Retry_Policy::OUTAGE) {
            $this->pause_queue($check['retryAfter'] ?? null, Joryio_Retry_Policy::describe($check_status, (string) $check['error']));
            $this->queue->mark_retry((int) $row['id'], $attempts, time(), $status, $error);
            return self::OUTCOME_STOP;
        }

        $this->schedule_retry($row, $attempts, $status, $error, null);
        return self::OUTCOME_RETRY;
    }

    /** Back the row off, or make it dead once its retry window has passed. */
    private function schedule_retry(array $row, $attempts, $status, $error, $retry_after_header) {
        $id = (int) $row['id'];
        $now = time();
        $queued_at = isset($row['queued_at']) ? strtotime($row['queued_at'] . ' UTC') : false;

        if ($queued_at !== false && Joryio_Retry_Policy::is_past_window($queued_at, $now)) {
            $this->queue->mark_dead($id, $attempts, $status, Joryio_Retry_Policy::truncate(
                sprintf('Gave up after %d days. Last error: %s', Joryio_Retry_Policy::RETRY_WINDOW_DAYS, $error)
            ));
        } else {
            $delay = Joryio_Retry_Policy::delay_seconds(
                $attempts,
                Joryio_Retry_Policy::parse_retry_after($retry_after_header, $now),
                random_int(0, 999) / 1000
            );
            $this->queue->mark_retry($id, $attempts, $now + $delay, $status, $error);
        }
        $this->record_error($error);
    }

    /** Joryio is unreachable: pause the whole queue with the same backoff. */
    private function pause_queue($retry_after_header, $error) {
        $now = time();
        $failures = (int) $this->queue->get_state(Joryio_Event_Queue::STATE_OUTAGE_FAILURES) + 1;
        $delay = Joryio_Retry_Policy::delay_seconds(
            $failures,
            Joryio_Retry_Policy::parse_retry_after($retry_after_header, $now),
            random_int(0, 999) / 1000
        );
        $this->queue->set_state(Joryio_Event_Queue::STATE_OUTAGE_FAILURES, (string) $failures);
        $this->queue->set_state(Joryio_Event_Queue::STATE_PAUSED_UNTIL, (string) ($now + $delay));
        $this->record_error($error);
    }

    private function record_error($error) {
        $this->queue->set_state(Joryio_Event_Queue::STATE_LAST_ERROR, $error);
        $this->queue->set_state(Joryio_Event_Queue::STATE_LAST_ERROR_AT, gmdate('Y-m-d H:i:s'));
    }

    /** Hourly: pending rows past the window become dead, old delivered / dead rows go. */
    private function maintenance($now) {
        if ((int) $this->queue->get_state(Joryio_Event_Queue::STATE_LAST_MAINTENANCE) > $now - self::MAINTENANCE_INTERVAL_SECONDS) {
            return;
        }
        $this->queue->set_state(Joryio_Event_Queue::STATE_LAST_MAINTENANCE, (string) $now);
        $expired = $this->queue->expire_old_pending($now);
        if ($expired > 0) {
            $this->log(sprintf('%d queued events were not delivered within %d days and were set aside.', $expired, Joryio_Retry_Policy::RETRY_WINDOW_DAYS), 'warning');
        }
        $this->queue->prune($now);
    }

    /**
     * Have the flush run when the next row is due (or the pause ends); when
     * nothing waits, clear the has-pending flag so sends skip the table.
     */
    private function schedule_flush($now) {
        $due = $this->queue->next_due_at($now);
        if ($due === null) {
            $this->queue->set_state(Joryio_Event_Queue::STATE_HAS_PENDING, null);
            return;
        }
        $this->queue->set_state(Joryio_Event_Queue::STATE_HAS_PENDING, '1');
        $paused_until = (int) $this->queue->get_state(Joryio_Event_Queue::STATE_PAUSED_UNTIL);
        if ($this->queue->get_state(Joryio_Event_Queue::STATE_AUTH_BLOCKED) !== null) {
            return; // nothing goes until the merchant reconnects or presses Retry now
        }
        // At least a minute from now: a row that just failed is never hammered.
        call_user_func($this->hooks['schedule_flush'], max($due, $paused_until, $now + 60));
    }

    private function log($message, $level) {
        call_user_func($this->hooks['log'], $message, $level);
    }

    /**
     * The delivery the plugin uses: the wpdb queue, the WordPress HTTP API.
     *
     * @return Joryio_Event_Delivery
     */
    public static function instance() {
        static $instance = null;
        if ($instance === null) {
            $instance = new self(new Joryio_Event_Queue(), new Joryio_Event_Transport(), array(
                'before_send' => function ($type, $data) {
                    // A checkout change a newer change of the same box superseded.
                    return !($type === 'consent' && class_exists('Joryio_Consent') && !Joryio_Consent::is_current_change($data));
                },
                'on_delivered' => function ($type, $data) {
                    // 1.6.21: a delivered customer is remembered (the signed customer proof).
                    if ($type === 'customer' && isset($data['externalId'])) {
                        Joryio_Events::mark_customer_synced($data['externalId']);
                    }
                },
                'log' => function ($message, $level) {
                    joryio()->log($message, $level);
                },
                'schedule_flush' => array(__CLASS__, 'schedule_flush_event'),
            ));
        }

        return $instance;
    }

    /**
     * One single WP-Cron event, at `$at` or earlier. WordPress refuses a
     * second identical single event within ten minutes, so a later one is
     * moved forward rather than added.
     *
     * @param int $at
     */
    public static function schedule_flush_event($at) {
        $next = wp_next_scheduled(self::FLUSH_HOOK);
        if ($next !== false && (int) $next <= (int) $at) {
            return;
        }
        if ($next !== false) {
            wp_unschedule_event((int) $next, self::FLUSH_HOOK);
        }
        wp_schedule_single_event((int) $at, self::FLUSH_HOOK);
    }
}

/**
 * The WordPress HTTP API, for Joryio_Event_Delivery.
 */
class Joryio_Event_Transport {

    public function post($endpoint, array $data, $timeout = 15) {
        $response = wp_remote_post(joryio()->get_api_endpoint() . $endpoint, array(
            'timeout' => max(1, (int) $timeout),
            'headers' => joryio()->api_headers(joryio()->get_api_key(), array('Content-Type' => 'application/json')),
            'body' => wp_json_encode($data),
        ));

        return self::result($response);
    }

    public function get($endpoint) {
        $response = wp_remote_get(joryio()->get_api_endpoint() . $endpoint, array(
            'timeout' => 10,
            'headers' => joryio()->api_headers(),
        ));

        return self::result($response);
    }

    private static function result($response) {
        if (is_wp_error($response)) {
            return array('status' => 0, 'error' => $response->get_error_message(), 'retryAfter' => null, 'body' => null);
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);
        $retry_after = function_exists('wp_remote_retrieve_header') ? wp_remote_retrieve_header($response, 'retry-after') : '';

        return array(
            'status' => $status,
            'error' => $status >= 200 && $status < 300 ? '' : substr($body, 0, 300),
            'retryAfter' => is_string($retry_after) && $retry_after !== '' ? $retry_after : null,
            'body' => json_decode($body, true),
        );
    }
}
