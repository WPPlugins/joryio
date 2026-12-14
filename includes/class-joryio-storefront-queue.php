<?php
/**
 * Storefront events queued on the server, sent from the browser: the pure part.
 *
 * Why a queue: an add to cart can arrive three ways - the classic AJAX button
 * (jQuery `added_to_cart`), the single-product form POST that reloads the
 * page, and the WooCommerce Blocks buttons that call the Store API. Only the
 * first ever reached the browser snippet. `woocommerce_add_to_cart` fires for
 * all three, so the plugin records the event there and the browser sends it
 * (it carries the visitor's anonymous client id, which the server does not
 * have).
 *
 * The dedupe rule, in one place: every queued event has an `eventId`.
 *   - The server hands a queued event out once (drain empties the queue).
 *   - The browser remembers the ids it has sent (per tab session) and skips a
 *     repeat, so two overlapping pulls cannot send one add twice.
 *   - The browser no longer builds add_to_cart from the button itself, so the
 *     old jQuery path and the server path cannot both report one add.
 *
 * No WordPress or WooCommerce calls in here (tests/storefront-queue-test.php).
 *
 * @package Joryio
 */

if (!defined('ABSPATH')) {
    exit;
}

class Joryio_Storefront_Queue {

    /** A visitor never needs more than this many unsent events kept. */
    const MAX_QUEUED = 20;

    /**
     * WooCommerce stock status -> the one wire vocabulary all three store
     * snippets send (in_stock / out_of_stock / backorder).
     *
     * @param mixed $status 'instock' | 'outofstock' | 'onbackorder' | other
     * @return string|null
     */
    public static function stock_status($status) {
        switch ($status) {
            case 'instock':
                return 'in_stock';
            case 'outofstock':
                return 'out_of_stock';
            case 'onbackorder':
                return 'backorder';
            default:
                return null;
        }
    }

    /**
     * Build the add_to_cart wire event. 1.6.50: the property names are the
     * ones Joryio stores and the SDKs send (product_id, variant_id, in_stock,
     * stock_status); Joryio still renames the camelCase names older versions
     * sent.
     *
     * @param array $a product_id, variation_id, quantity, price, currency, name, sku, in_stock, stock_status, event_id
     * @return array|null null when there is no product id
     */
    public static function add_to_cart_event(array $a) {
        $product_id = isset($a['product_id']) ? (int) $a['product_id'] : 0;
        if ($product_id <= 0) {
            return null;
        }
        $variation_id = isset($a['variation_id']) ? (int) $a['variation_id'] : 0;
        $quantity = isset($a['quantity']) ? (float) $a['quantity'] : 1;
        if ($quantity <= 0) {
            $quantity = 1;
        }
        // Whole quantities as ints (2, not 2.0) - decimal quantities exist with
        // some plugins and are kept as they are.
        if ($quantity == (int) $quantity) {
            $quantity = (int) $quantity;
        }

        $data = array(
            'product_id' => (string) $product_id,
            'variant_id' => $variation_id > 0 ? (string) $variation_id : null,
            'quantity' => $quantity,
            'price' => isset($a['price']) && $a['price'] !== '' ? (float) $a['price'] : null,
            'currency' => !empty($a['currency']) ? (string) $a['currency'] : null,
            'name' => isset($a['name']) ? (string) $a['name'] : null,
            'sku' => isset($a['sku']) && $a['sku'] !== '' ? (string) $a['sku'] : null,
            'in_stock' => isset($a['in_stock']) ? (bool) $a['in_stock'] : null,
            'stock_status' => self::stock_status(isset($a['stock_status']) ? $a['stock_status'] : null),
        );

        return array(
            'eventId' => (string) $a['event_id'],
            'eventType' => 'add_to_cart',
            'data' => array_filter($data, function ($v) {
                return $v !== null;
            }),
        );
    }

    /**
     * Append an event, ignoring a repeat of an id already queued and keeping
     * only the newest MAX_QUEUED.
     *
     * @param mixed $queue whatever the session held (non-arrays reset it)
     * @param array|null $event
     * @return array
     */
    public static function enqueue($queue, $event) {
        $queue = self::clean($queue);
        if (!is_array($event) || empty($event['eventId']) || empty($event['eventType'])) {
            return $queue;
        }
        foreach ($queue as $queued) {
            if ($queued['eventId'] === $event['eventId']) {
                return $queue;
            }
        }
        $queue[] = $event;
        if (count($queue) > self::MAX_QUEUED) {
            $queue = array_slice($queue, -self::MAX_QUEUED);
        }
        return $queue;
    }

    /**
     * Only well-formed events survive a round trip through the session.
     *
     * @param mixed $queue
     * @return array
     */
    public static function clean($queue) {
        if (!is_array($queue)) {
            return array();
        }
        $out = array();
        foreach ($queue as $e) {
            if (is_array($e) && !empty($e['eventId']) && is_string($e['eventId'])
                && !empty($e['eventType']) && is_string($e['eventType'])) {
                $out[] = array(
                    'eventId' => $e['eventId'],
                    'eventType' => $e['eventType'],
                    'data' => isset($e['data']) && is_array($e['data']) ? $e['data'] : array(),
                );
            }
        }
        return array_values($out);
    }

    /**
     * Category page payload (wire event collection_viewed -> Product List Viewed).
     *
     * @return array|null
     */
    public static function category_payload($term_id, $name, $url) {
        $term_id = (int) $term_id;
        if ($term_id <= 0) {
            return null;
        }
        return array(
            'category_id' => (string) $term_id,
            'category_name' => (string) $name,
            'url' => (string) $url,
        );
    }

    /** At most this many lines on an event; past it items_truncated (Joryio's own cap). */
    const MAX_LINES = 50;

    /**
     * The cart lines of a cart / checkout event, in the shape Joryio stores
     * and the SDKs send (1.6.50): items (product_id - the parent product,
     * variant_id - the variation, name, price, quantity, sku), product_ids
     * (distinct, strings), itemCount (the quantities' sum) and
     * items_truncated past MAX_LINES lines.
     *
     * @param array $lines each: product_id, variation_id, name, price, quantity, sku
     * @return array
     */
    public static function cart_lines(array $lines) {
        $items = array();
        $ids = array();
        $distinct = array();
        $lineCount = 0;
        $count = 0;
        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue;
            }
            $quantity = isset($line['quantity']) ? (float) $line['quantity'] : 0;
            $quantity = ($quantity == (int) $quantity) ? (int) $quantity : $quantity;
            $count += $quantity;
            $productId = isset($line['product_id']) ? (int) $line['product_id'] : 0;
            if ($productId <= 0) {
                continue;
            }
            $lineCount++;
            // Distinct product ids of every line, up to the cap - a 60-line cart
            // of three products still names all three.
            $distinct[(string) $productId] = true;
            if (count($ids) < self::MAX_LINES && !in_array((string) $productId, $ids, true)) {
                $ids[] = (string) $productId;
            }
            if (count($items) >= self::MAX_LINES) {
                continue;
            }
            $variantId = isset($line['variation_id']) ? (int) $line['variation_id'] : 0;
            $price = isset($line['price']) && $line['price'] !== '' && is_numeric($line['price']) ? round((float) $line['price'], 2) : null;
            $item = array(
                'product_id' => (string) $productId,
                'name' => self::line_text(isset($line['name']) ? $line['name'] : null),
                'price' => $price,
                'quantity' => $quantity,
                'variant_id' => $variantId > 0 ? (string) $variantId : null,
                'sku' => self::line_text(isset($line['sku']) ? $line['sku'] : null),
            );
            $items[] = array_filter($item, function ($v) {
                return $v !== null;
            });
        }
        $out = array('items' => $items, 'product_ids' => $ids, 'itemCount' => $count);
        if ($lineCount > count($items) || count($distinct) > count($ids)) {
            $out['items_truncated'] = true;
        }

        return $out;
    }

    /**
     * A line's text value, trimmed and cut to 200 characters (Joryio's own
     * limit per item value), or null when empty.
     */
    private static function line_text($v) {
        if (!is_string($v) && !is_int($v) && !is_float($v)) {
            return null;
        }
        $s = trim((string) $v);
        if ($s === '') {
            return null;
        }

        return function_exists('mb_substr') ? mb_substr($s, 0, 200) : substr($s, 0, 200);
    }
}
