<?php
/**
 * AI visits (1.6.51): the pure part.
 *
 * AI assistants (ChatGPT, Claude, Perplexity, Google, Meta AI ...) fetch store
 * pages to answer their users, to index them for search and to train. They
 * run no JavaScript, so the web SDK never sees them - only the store's server
 * does. The plugin counts those fetches per UTC day, agent, page path and
 * product, keeps the counts on the store, and sends them to Joryio for the
 * AI visits report.
 *
 *  - Which User-Agents are AI agents: Joryio's list
 *    (GET /api/<platform>/plugin/ai-visits/patterns, asked again every 24
 *    hours), or the list bundled here until the first answer. A token matches
 *    anywhere in the User-Agent, case-insensitively.
 *  - A visitor's request does one regular-expression scan of its User-Agent
 *    against the stored list, nothing more: no remote call, and no database
 *    query unless the request IS an AI agent's.
 *  - The counts wait in a table, at most MAX_BUCKETS buckets (a visit that
 *    needs a new bucket past that is counted as dropped), and are sent every
 *    15 minutes by the platform's scheduler (POST /api/<platform>/plugin/ai-visits,
 *    at most MAX_BATCH per call). What Joryio took (2xx) is taken off the
 *    counts; anything else stays for the next run. Buckets older than
 *    MAX_AGE_DAYS are deleted unsent.
 *  - No personal data: no IP address, cookie or full User-Agent is kept -
 *    only the agent id the User-Agent matched.
 *
 * The SAME CODE runs in the Magento extension (Model/AiVisits/AiVisits.php)
 * and the PrestaShop module (classes/JoryioAiVisits.php): everything between
 * the "ai-visits-core" markers is byte-identical in the three copies, and so
 * is the shared part of tests/ai-visits-test.php. Change one, change all
 * three. Which request counts (front-end pages only), where the list is kept
 * and which scheduler sends are each platform's own
 * (Joryio_Ai_Visits_Recorder here).
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Ai_Visits {

    // ---- joryio-ai-visits-core:begin ----

    /** GET {api} . sprintf(PATTERNS_ROUTE, platform): the AI agents and their User-Agent tokens. */
    const PATTERNS_ROUTE = '/api/%s/plugin/ai-visits/patterns';
    /** POST {api} . sprintf(VISITS_ROUTE, platform): {"visits": [...]} -> {"accepted": n, "ignored": m}. */
    const VISITS_ROUTE = '/api/%s/plugin/ai-visits';
    /** The agent list is asked for again after this many seconds. */
    const PATTERNS_TTL_SECONDS = 86400;
    /** After a failed ask, not again before this many seconds (the last good list, or the bundled one, stays). */
    const PATTERNS_RETRY_SECONDS = 3600;
    /** The send runs at most once per this many seconds. */
    const FLUSH_INTERVAL_SECONDS = 900;
    /** Seconds one call to Joryio waits (it runs in the scheduler, never in a visitor's page). */
    const SEND_TIMEOUT_SECONDS = 10;
    /** Buckets per POST (the server's limit). */
    const MAX_BATCH = 500;
    /** Buckets kept on the store at most; a visit that needs a new one past this is counted as dropped. */
    const MAX_BUCKETS = 5000;
    /** A bucket older than this many days (UTC) is deleted unsent. */
    const MAX_AGE_DAYS = 7;
    const MAX_PATH_LENGTH = 512;
    const MAX_AGENTS = 200;
    const MAX_TOKENS = 500;
    const MAX_TOKEN_LENGTH = 100;
    /** Only the start of a User-Agent is scanned. */
    const MAX_USER_AGENT_BYTES = 1024;
    /** The bucket row that counts the visits not recorded because the buffer was full. */
    const DROPPED_KEY = 'dropped';
    /** The version of the list bundled below. */
    const BUNDLED_VERSION = 'bundled-2026-12-18';

    /**
     * The list used until Joryio's is fetched (the same shape as Joryio's answer).
     *
     * @return array{version: string, agents: array}
     */
    public static function bundled_patterns() {
        $agents = array();
        foreach (array(
            array('ChatGPT-User', 'chatgpt', 'live'),
            array('OAI-SearchBot', 'chatgpt', 'search'),
            array('GPTBot', 'chatgpt', 'training'),
            array('Claude-User', 'claude', 'live'),
            array('Claude-SearchBot', 'claude', 'search'),
            array('ClaudeBot', 'claude', 'training'),
            array('Perplexity-User', 'perplexity', 'live'),
            array('PerplexityBot', 'perplexity', 'search'),
            array('Google-Agent', 'google', 'live'),
            array('meta-externalfetcher', 'meta', 'live'),
            array('meta-externalagent', 'meta', 'training'),
            array('meta-webindexer', 'meta', 'search'),
            array('MistralAI-User', 'mistral', 'live'),
            array('DuckAssistBot', 'duckassist', 'live'),
            array('Amzn-User', 'amazon', 'live'),
            array('Amazonbot', 'amazon', 'training'),
            array('CCBot', 'commoncrawl', 'training'),
            array('Bytespider', 'bytedance', 'training'),
        ) as $agent) {
            $agents[] = array('id' => strtolower($agent[0]), 'assistant' => $agent[1], 'kind' => $agent[2], 'ua' => array($agent[0]));
        }
        return array('version' => self::BUNDLED_VERSION, 'agents' => $agents);
    }

    /**
     * Joryio's answer (decoded JSON), checked: agents with a kebab-case id and
     * at least one non-empty token. Null when it is not a list of agents, or
     * none of its agents is usable.
     *
     * @param mixed $doc
     * @return array|null {version: string, agents: list<{id, assistant, kind, ua: string[]}>}
     */
    public static function parse_patterns($doc) {
        if (!is_array($doc) || !isset($doc['agents']) || !is_array($doc['agents'])) {
            return null;
        }
        $version = isset($doc['version']) && is_scalar($doc['version']) ? substr((string) $doc['version'], 0, 64) : '';
        $agents = array();
        $seen = array();
        $tokens = 0;
        foreach ($doc['agents'] as $agent) {
            if (count($agents) >= self::MAX_AGENTS) {
                break;
            }
            if (!is_array($agent) || !isset($agent['id']) || !is_string($agent['id'])
                || !preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $agent['id']) || isset($seen[$agent['id']])) {
                continue;
            }
            $ua = array();
            if (isset($agent['ua']) && is_array($agent['ua'])) {
                foreach ($agent['ua'] as $token) {
                    $token = is_string($token) ? trim($token) : '';
                    if ($token !== '' && strlen($token) <= self::MAX_TOKEN_LENGTH && $tokens < self::MAX_TOKENS) {
                        $ua[] = $token;
                        $tokens++;
                    }
                }
            }
            if (!$ua) {
                continue;
            }
            $seen[$agent['id']] = true;
            $agents[] = array(
                'id' => $agent['id'],
                'assistant' => isset($agent['assistant']) && is_string($agent['assistant']) ? substr($agent['assistant'], 0, 64) : '',
                'kind' => isset($agent['kind']) && is_string($agent['kind']) ? substr($agent['kind'], 0, 32) : '',
                'ua' => $ua,
            );
        }
        if (!$agents && count($doc['agents']) > 0) {
            return null;
        }
        return array('version' => $version, 'agents' => $agents);
    }

    /**
     * A checked list made ready for matching: one case-insensitive regular
     * expression of every token (longest first) and token -> agent id. Stored
     * as it is, so a visitor's request builds nothing.
     *
     * @param array $parsed parse_patterns() or bundled_patterns()
     * @return array{version: string, regex: string, map: array<string, string>}
     */
    public static function compile_patterns(array $parsed) {
        $map = array();
        foreach ($parsed['agents'] as $agent) {
            foreach ($agent['ua'] as $token) {
                $lower = strtolower((string) $token);
                if (!isset($map[$lower])) {
                    $map[$lower] = (string) $agent['id'];
                }
            }
        }
        $tokens = array();
        foreach (array_keys($map) as $token) {
            $tokens[] = (string) $token;
        }
        usort($tokens, function ($a, $b) {
            return strlen($a) !== strlen($b) ? strlen($b) - strlen($a) : strcmp($a, $b);
        });
        $parts = array();
        foreach ($tokens as $token) {
            $parts[] = preg_quote($token, '/');
        }
        return array(
            'version' => isset($parsed['version']) ? (string) $parsed['version'] : '',
            'regex' => $parts ? '/' . implode('|', $parts) . '/i' : '',
            'map' => $map,
        );
    }

    /**
     * @param mixed $compiled
     * @return bool A compile_patterns() result (as stored and read back).
     */
    public static function valid_compiled($compiled) {
        return is_array($compiled) && isset($compiled['regex'], $compiled['map'])
            && is_string($compiled['regex']) && is_array($compiled['map'])
            && ($compiled['regex'] === '' || (substr($compiled['regex'], 0, 1) === '/' && substr($compiled['regex'], -2) === '/i'));
    }

    /**
     * The list to match with: the stored one when it is usable, else the bundled one.
     *
     * @param mixed $state the stored state (refresh_patterns())
     * @return array compile_patterns()
     */
    public static function active_patterns($state) {
        if (is_array($state) && isset($state['compiled']) && self::valid_compiled($state['compiled'])) {
            return $state['compiled'];
        }
        static $bundled = null;
        if ($bundled === null) {
            $bundled = self::compile_patterns(self::bundled_patterns());
        }
        return $bundled;
    }

    /**
     * The AI agent a User-Agent belongs to: one case-insensitive scan.
     *
     * @param array $compiled active_patterns()
     * @param mixed $user_agent
     * @return string the agent id, '' for anything else
     */
    public static function match_agent(array $compiled, $user_agent) {
        if (!is_string($user_agent) || $user_agent === '' || empty($compiled['regex'])) {
            return '';
        }
        if (!preg_match($compiled['regex'], substr($user_agent, 0, self::MAX_USER_AGENT_BYTES), $m)) {
            return '';
        }
        $token = strtolower($m[0]);
        return isset($compiled['map'][$token]) ? (string) $compiled['map'][$token] : '';
    }

    /**
     * @param mixed $state
     * @param int $now
     * @return bool Time to ask Joryio for the list again.
     */
    public static function patterns_due($state, $now) {
        $fetched = is_array($state) && isset($state['fetchedAt']) ? (int) $state['fetchedAt'] : 0;
        $failed = is_array($state) && isset($state['failedAt']) ? (int) $state['failedAt'] : 0;
        return (int) $now - $fetched >= self::PATTERNS_TTL_SECONDS && (int) $now - $failed >= self::PATTERNS_RETRY_SECONDS;
    }

    /**
     * Ask Joryio for the list when it is due.
     *
     * @param mixed $state the stored state
     * @param int $now
     * @param callable $fetch function (): array{status: int, body: mixed} (body = decoded JSON)
     * @return array|null the state to store, null when nothing was asked
     */
    public static function refresh_patterns($state, $now, $fetch) {
        if (!self::patterns_due($state, $now)) {
            return null;
        }
        $state = is_array($state) ? $state : array();
        $response = call_user_func($fetch);
        $parsed = null;
        if (is_array($response) && isset($response['status']) && self::is_success((int) $response['status']) && isset($response['body'])) {
            $parsed = self::parse_patterns($response['body']);
        }
        if ($parsed === null) {
            $state['failedAt'] = (int) $now;
            return $state;
        }
        return array('compiled' => self::compile_patterns($parsed), 'fetchedAt' => (int) $now, 'failedAt' => 0);
    }

    /**
     * The path of a request: no query string or fragment, no scheme or host,
     * bytes outside printable ASCII percent-encoded, at most MAX_PATH_LENGTH
     * (never cut inside a %XX).
     *
     * @param mixed $uri the request URI
     * @return string
     */
    public static function normalize_path($uri) {
        $uri = is_string($uri) ? $uri : '';
        $path = (string) substr($uri, 0, strcspn($uri, '?#'));
        if (preg_match('#^[a-z][a-z0-9+.-]*://[^/]*#i', $path, $m)) {
            $path = (string) substr($path, strlen($m[0]));
        }
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }
        $path = (string) preg_replace_callback('/[^\x21-\x7E]/', function ($m) {
            return '%' . strtoupper(bin2hex($m[0]));
        }, $path);
        if (strlen($path) > self::MAX_PATH_LENGTH) {
            $path = substr($path, 0, self::MAX_PATH_LENGTH);
            $percent = strrpos(substr($path, -2), '%');
            if ($percent !== false) {
                $path = substr($path, 0, self::MAX_PATH_LENGTH - 2 + $percent);
            }
        }
        return $path;
    }

    /**
     * @param mixed $id the store's own product id (the one the product sync sends)
     * @return string the id, '' when there is none
     */
    public static function product_id($id) {
        $id = is_scalar($id) ? trim((string) $id) : '';
        return $id !== '' && $id !== '0' && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $id) ? $id : '';
    }

    /**
     * The bucket one visit counts in: UTC day, agent, path, product.
     *
     * @param int $now
     * @param string $agent_id match_agent()
     * @param mixed $uri the request URI
     * @param mixed $product_id
     * @return array|null {visit_date, agent_id, path, product_id, bucket_key}
     */
    public static function bucket($now, $agent_id, $uri, $product_id) {
        if (!is_string($agent_id) || $agent_id === '') {
            return null;
        }
        $bucket = array(
            'visit_date' => gmdate('Y-m-d', (int) $now),
            'agent_id' => $agent_id,
            'path' => self::normalize_path($uri),
            'product_id' => self::product_id($product_id),
        );
        $bucket['bucket_key'] = sha1($bucket['visit_date'] . "\n" . $bucket['agent_id'] . "\n" . $bucket['path'] . "\n" . $bucket['product_id']);
        return $bucket;
    }

    /**
     * @param int $now
     * @return array The bucket that counts the visits not recorded (buffer full).
     */
    public static function dropped_bucket($now) {
        return array('bucket_key' => self::DROPPED_KEY, 'visit_date' => gmdate('Y-m-d', (int) $now), 'agent_id' => '', 'path' => '', 'product_id' => '');
    }

    /**
     * @param int $buckets the buckets kept now (the dropped row not counted)
     * @return bool A new bucket may be added.
     */
    public static function may_add_bucket($buckets) {
        return (int) $buckets < self::MAX_BUCKETS;
    }

    /**
     * @param int $status
     * @return bool
     */
    public static function is_success($status) {
        return (int) $status >= 200 && (int) $status < 300;
    }

    /**
     * What a send does with the stored rows: delete the expired ones, post
     * the others oldest day first, in batches of MAX_BATCH.
     *
     * @param array $rows select_sql() rows
     * @param int $now
     * @return array{expired: string[], batches: list<array{body: array, counts: array<string, int>}>, dropped: int}
     */
    public static function plan_flush(array $rows, $now) {
        $oldest = gmdate('Y-m-d', (int) $now - self::MAX_AGE_DAYS * 86400);
        $expired = array();
        $live = array();
        $dropped = 0;
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['bucket_key'])) {
                continue;
            }
            $key = (string) $row['bucket_key'];
            $visits = isset($row['visits']) ? (int) $row['visits'] : 0;
            if ($key === self::DROPPED_KEY) {
                $dropped = max(0, $visits);
                continue;
            }
            $day = isset($row['visit_date']) ? substr((string) $row['visit_date'], 0, 10) : '';
            $agent = isset($row['agent_id']) ? (string) $row['agent_id'] : '';
            $path = isset($row['path']) ? (string) $row['path'] : '';
            $product = isset($row['product_id']) ? (string) $row['product_id'] : '';
            if ($visits <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || strcmp($day, $oldest) < 0 || $agent === '' || $path === '') {
                $expired[] = $key;
                continue;
            }
            $live[] = array('key' => $key, 'day' => $day, 'agent' => $agent, 'path' => $path, 'product' => $product, 'visits' => $visits);
        }
        usort($live, function ($a, $b) {
            $c = strcmp($a['day'], $b['day']);
            return $c !== 0 ? $c : strcmp($a['key'], $b['key']);
        });
        $batches = array();
        foreach (array_chunk($live, self::MAX_BATCH) as $chunk) {
            $visits = array();
            $counts = array();
            foreach ($chunk as $bucket) {
                $item = array('date' => $bucket['day'], 'agentId' => $bucket['agent'], 'path' => $bucket['path']);
                if ($bucket['product'] !== '') {
                    $item['productId'] = $bucket['product'];
                }
                $item['count'] = $bucket['visits'];
                $visits[] = $item;
                $counts[$bucket['key']] = $bucket['visits'];
            }
            $batches[] = array('body' => array('visits' => $visits), 'counts' => $counts);
        }
        return array('expired' => $expired, 'batches' => $batches, 'dropped' => $dropped);
    }

    /**
     * Send the stored buckets. Stops at the first batch Joryio does not take
     * (anything but 2xx): that batch and the rest stay for the next run.
     *
     * @param array $rows select_sql() rows
     * @param int $now
     * @param callable $send function (array $body): int the HTTP status (0 = no answer)
     * @param callable|null $taken function (array $counts): void, after each batch Joryio took
     *        (bucket key => visits sent) - take them off at once, so a run cut short never sends them twice
     * @return array{expired: string[], sent: array<string, int>, visits: int, batches: int, status: int, failed: bool, dropped: int}
     */
    public static function flush(array $rows, $now, $send, $taken = null) {
        $plan = self::plan_flush($rows, $now);
        $out = array('expired' => $plan['expired'], 'sent' => array(), 'visits' => 0, 'batches' => 0, 'status' => 0, 'failed' => false, 'dropped' => $plan['dropped']);
        foreach ($plan['batches'] as $batch) {
            $status = (int) call_user_func($send, $batch['body']);
            $out['status'] = $status;
            if (!self::is_success($status)) {
                $out['failed'] = true;
                break;
            }
            $out['batches']++;
            foreach ($batch['counts'] as $key => $count) {
                $out['sent'][(string) $key] = (int) $count;
                $out['visits'] += (int) $count;
            }
            if ($taken !== null) {
                call_user_func($taken, $batch['counts']);
            }
        }
        return $out;
    }

    // The table. Every platform keeps the buckets in a MySQL table and runs
    // the same statements; it passes its database in as functions:
    // $exec: function (string $sql): int, the affected rows;
    // $value: function (string $sql): mixed, the first column of the first row;
    // $rows: function (string $sql): array, every row as column => value.

    /**
     * One visit into its bucket: one UPDATE when the bucket exists, else a
     * count and an INSERT - into the dropped row when the buffer is full.
     *
     * @param string $table
     * @param array $bucket bucket()
     * @param int $now
     * @param callable $quote
     * @param array $scope
     * @param callable $exec
     * @param callable $value
     * @return string 'counted', 'added' or 'dropped'
     */
    public static function add_visit($table, array $bucket, $now, $quote, array $scope, $exec, $value) {
        if ((int) call_user_func($exec, self::increment_sql($table, $bucket['bucket_key'], $quote, $scope)) > 0) {
            return 'counted';
        }
        if (self::may_add_bucket((int) call_user_func($value, self::count_sql($table, $quote, $scope)))) {
            call_user_func($exec, self::insert_sql($table, $bucket, $quote, $scope));
            return 'added';
        }
        call_user_func($exec, self::insert_sql($table, self::dropped_bucket($now), $quote, $scope));
        return 'dropped';
    }

    /**
     * A send: post the stored buckets (flush()), take off what Joryio took,
     * reset the dropped count, delete the expired and emptied buckets.
     *
     * @param string $table
     * @param int $now
     * @param callable $quote
     * @param array $scope
     * @param callable $exec
     * @param callable $rows
     * @param callable $send flush()
     * @return array flush()
     */
    public static function send_stored($table, $now, $quote, array $scope, $exec, $rows, $send) {
        $stored = call_user_func($rows, self::select_sql($table, $scope));
        $result = self::flush(is_array($stored) ? $stored : array(), $now, $send, function ($counts) use ($table, $quote, $scope, $exec) {
            call_user_func($exec, self::subtract_sql($table, $counts, $quote, $scope));
        });
        if (!$stored) {
            return $result;
        }
        if ($result['dropped'] > 0) {
            call_user_func($exec, self::subtract_sql($table, array(self::DROPPED_KEY => $result['dropped']), $quote, $scope));
        }
        call_user_func($exec, self::delete_sql($table, $result['expired'], $quote, $scope));
        return $result;
    }

    /**
     * What a send has to say in the platform's log (warnings; nothing when all went well).
     *
     * @param array $result send_stored()
     * @return string[]
     */
    public static function report(array $result) {
        $lines = array();
        if ($result['dropped'] > 0) {
            $lines[] = sprintf('AI visits: %d visits were not counted because %d pages were already waiting to be sent', $result['dropped'], self::MAX_BUCKETS);
        }
        if ($result['failed']) {
            $lines[] = sprintf('AI visits: Joryio answered %d; the counts are kept and sent with the next run', $result['status']);
        }
        return $lines;
    }

    // SQL (MySQL - every platform's database). $table is the full table name;
    // $quote: function (string $value): string, the value as a quoted SQL
    // string literal; $scope: column => int, e.g. array('id_shop' => 1).

    /**
     * @param string $table
     * @param array $scope_columns column names (each INT UNSIGNED, first in the key)
     * @param string $options the table options, e.g. 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
     * @return string
     */
    public static function table_sql($table, array $scope_columns, $options) {
        $columns = '';
        foreach ($scope_columns as $column) {
            $columns .= '`' . $column . '` INT UNSIGNED NOT NULL DEFAULT 0, ';
        }
        return 'CREATE TABLE IF NOT EXISTS `' . $table . '` (' . $columns
            . '`bucket_key` VARCHAR(40) NOT NULL, `visit_date` DATE NOT NULL, '
            . "`agent_id` VARCHAR(64) NOT NULL DEFAULT '', `path` VARCHAR(512) NOT NULL DEFAULT '', "
            . "`product_id` VARCHAR(64) NOT NULL DEFAULT '', `visits` INT NOT NULL DEFAULT 0, `updated_at` DATETIME NOT NULL, "
            . 'PRIMARY KEY (' . ($scope_columns ? '`' . implode('`, `', $scope_columns) . '`, ' : '') . '`bucket_key`)) ' . $options;
    }

    /**
     * @param array $scope
     * @return string
     */
    private static function scope_sql(array $scope) {
        $sql = '';
        foreach ($scope as $column => $value) {
            $sql .= ' AND `' . $column . '` = ' . (int) $value;
        }
        return $sql;
    }

    /**
     * One more visit in an existing bucket (affected rows 0 = no such bucket yet).
     *
     * @return string
     */
    public static function increment_sql($table, $key, $quote, array $scope) {
        return 'UPDATE `' . $table . '` SET `visits` = `visits` + 1, `updated_at` = UTC_TIMESTAMP() WHERE `bucket_key` = '
            . call_user_func($quote, (string) $key) . self::scope_sql($scope);
    }

    /**
     * The buckets kept, the dropped row not counted (may_add_bucket()).
     *
     * @return string
     */
    public static function count_sql($table, $quote, array $scope) {
        return 'SELECT COUNT(*) FROM `' . $table . '` WHERE `bucket_key` <> ' . call_user_func($quote, self::DROPPED_KEY) . self::scope_sql($scope);
    }

    /**
     * A new bucket with one visit (or one more, when it was added meanwhile).
     *
     * @param array $bucket bucket() or dropped_bucket()
     * @return string
     */
    public static function insert_sql($table, array $bucket, $quote, array $scope) {
        $columns = array_keys($scope);
        $values = array();
        foreach ($scope as $value) {
            $values[] = (string) (int) $value;
        }
        foreach (array('bucket_key', 'visit_date', 'agent_id', 'path', 'product_id') as $column) {
            $columns[] = $column;
            $values[] = call_user_func($quote, (string) $bucket[$column]);
        }
        return 'INSERT INTO `' . $table . '` (`' . implode('`, `', $columns) . '`, `visits`, `updated_at`) VALUES ('
            . implode(', ', $values) . ', 1, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE `visits` = `visits` + 1, `updated_at` = UTC_TIMESTAMP()';
    }

    /**
     * Every row, for a send (at most MAX_BUCKETS + 1: the buckets and the dropped row).
     *
     * @return string
     */
    public static function select_sql($table, array $scope) {
        return 'SELECT `bucket_key`, `visit_date`, `agent_id`, `path`, `product_id`, `visits` FROM `' . $table . '` WHERE 1 = 1'
            . self::scope_sql($scope) . ' LIMIT ' . (self::MAX_BUCKETS + 1);
    }

    /**
     * Take what was sent off its buckets: a visit recorded while sending stays.
     *
     * @param array $counts bucket key => visits sent (flush()['sent'], and DROPPED_KEY => dropped)
     * @return string '' when there is nothing to take off
     */
    public static function subtract_sql($table, array $counts, $quote, array $scope) {
        if (!$counts) {
            return '';
        }
        $cases = '';
        $keys = array();
        foreach ($counts as $key => $count) {
            $quoted = call_user_func($quote, (string) $key);
            $cases .= ' WHEN ' . $quoted . ' THEN ' . (int) $count;
            $keys[] = $quoted;
        }
        return 'UPDATE `' . $table . '` SET `visits` = `visits` - CASE `bucket_key`' . $cases . ' ELSE 0 END WHERE `bucket_key` IN ('
            . implode(', ', $keys) . ')' . self::scope_sql($scope);
    }

    /**
     * Delete the expired buckets and the ones with nothing left to send.
     *
     * @param string[] $expired flush()['expired']
     * @return string
     */
    public static function delete_sql($table, array $expired, $quote, array $scope) {
        $keys = array();
        foreach ($expired as $key) {
            $keys[] = call_user_func($quote, (string) $key);
        }
        return 'DELETE FROM `' . $table . '` WHERE (`visits` <= 0' . ($keys ? ' OR `bucket_key` IN (' . implode(', ', $keys) . ')' : '') . ')'
            . self::scope_sql($scope);
    }

    // ---- joryio-ai-visits-core:end ----
}
