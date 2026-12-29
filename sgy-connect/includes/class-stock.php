<?php
/**
 * Stock sold on Surplus-GY.
 *
 * Surplus-GY tells this shop the change ("two fewer"), never a level. Each change has an id that is written down in the
 * same transaction as the count it moves, so a change delivered twice, late or beside a sale in the shop is made
 * exactly once. The ids go back with the shop's next count, which is how Surplus-GY knows what that count holds.
 *
 * A change arrives as a signed message. The shop also asks for whatever is waiting every five minutes, which is how a
 * shop that cannot be reached from the internet hears of a sale.
 */

if (! defined('ABSPATH')) {
    exit;
}

class SGY_Connect_Stock
{
    const TABLE = 'sgy_connect_changes';
    const POLL_HOOK = 'sgy_connect_collect_changes';
    const POLL_EVERY = 300;
    const KEEP_DAYS = 30;

    public static function register()
    {
        add_action(self::POLL_HOOK, [__CLASS__, 'collect']);
    }

    public static function table()
    {
        global $wpdb;

        return $wpdb->prefix . self::TABLE;
    }

    /**
     * Counts and the changes already in them, read past every cache and so that neither moved while the other was read.
     *
     * @param  array<string, WC_Product> $products
     * @return array{0: array<string, int>, 1: string[]}
     */
    public static function read($productId, array $products)
    {
        $applied = self::applied($productId);
        for ($try = 0; $try < 5; $try++) {
            $counts = array_map([__CLASS__, 'count_of'], $products);
            $after = self::applied($productId);
            if ($after === $applied) {
                break;
            }
            $applied = $after;
        }

        return [$counts, $applied];
    }

    private static function count_of($product)
    {
        global $wpdb;
        if (! $product->managing_stock()) {
            return $product->is_in_stock() ? SGY_Connect_Payload::UNLIMITED : 0;
        }
        $count = (int) $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_stock' LIMIT 1", $product->get_stock_managed_by_id()));

        // At this many or fewer the shop itself stops selling.
        return $count <= (int) get_option('woocommerce_notify_no_stock_amount', 0) ? 0 : $count;
    }

    /** @return string[] ids of the changes made to a product lately */
    private static function applied($productId)
    {
        global $wpdb;

        return $wpdb->get_col($wpdb->prepare('SELECT uid FROM ' . self::table() . ' WHERE product_id = %d ORDER BY applied_at DESC, uid LIMIT 200', $productId));
    }

    /**
     * Make one change to the shop's count, once.
     *
     * @return bool false when it could not be made now and has to be sent again
     */
    public static function apply(array $change, $correlationId = '')
    {
        global $wpdb;
        $uid = substr((string) (isset($change['change_id']) ? $change['change_id'] : ''), 0, 26);
        $productId = (int) (isset($change['external_id']) ? $change['external_id'] : 0);
        $quantity = (int) (isset($change['change']) ? $change['change'] : 0);
        if ($uid === '' && isset($change['new_stock'])) {
            return false; // a level from a Surplus-GY older than this plugin: refused, so it is kept there and staff see it
        }
        if ($uid === '' || ! $productId || ! $quantity) {
            return true; // nothing that can ever be made
        }

        $wpdb->query('START TRANSACTION');
        try {
            $written = $wpdb->query($wpdb->prepare('INSERT IGNORE INTO ' . self::table() . ' (uid, product_id, quantity, applied_at) VALUES (%s, %d, %d, %s)', $uid, $productId, $quantity, gmdate('Y-m-d H:i:s')));
            if ($written === false) {
                throw new RuntimeException($wpdb->last_error);
            }
            if (! $written) {
                $wpdb->query('COMMIT');

                return true; // made before
            }

            $product = SGY_Connect_Sync::fresh($productId);
            $target = $product && ! empty($change['options']) && SGY_Connect_Variations::is_variable($product)
                ? SGY_Connect_Variations::find($product, (array) $change['options'])
                : $product;
            $adding = $product && ! $target ? SGY_Connect_Claim::value(SGY_Connect_Sync::LOCK . $productId) : null;
            if ($adding !== null && time() - $adding < 180) {
                throw new RuntimeException('its option may be on its way into this shop');
            }
            $moved = $target && $target->managing_stock();
            if ($moved) {
                self::move($target, $quantity);
            }
            $wpdb->query('COMMIT');
            if ($moved) {
                clean_post_cache($target->get_stock_managed_by_id()); // another page may have read the count before the commit
            }
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK');
            clean_post_cache($productId);
            SGY_Connect_Logger::log('inbound', 'stock', 'error', sprintf('Product %d: a change of %+d could not be made (%s). It will be sent again.', $productId, $quantity, $e->getMessage()), $correlationId);

            return false;
        }

        SGY_Connect_Logger::log('inbound', 'stock', $moved ? 'ok' : 'skipped', $moved
            ? sprintf('%s: stock changed by %+d (%s)', $target->get_name(), $quantity, isset($change['reason']) ? $change['reason'] : 'sale')
            : sprintf('Product %d: %s, so its stock stays as it is', $productId, $target ? 'stock is not counted' : 'it is no longer in this shop'), $correlationId);

        return true;
    }

    /** Add to a count, and make sure that it moved: another plugin may answer for WooCommerce here without doing it. */
    private static function move($target, $quantity)
    {
        global $wpdb;
        $read = $wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_stock' LIMIT 1", $target->get_stock_managed_by_id());
        $before = $wpdb->get_var($read . ' FOR UPDATE');
        $done = wc_update_product_stock($target, abs($quantity), $quantity > 0 ? 'increase' : 'decrease');
        if ($done === false || (float) $wpdb->get_var($read) === (float) $before) {
            throw new RuntimeException('the count could not be written');
        }
    }

    /**
     * Surplus-GY's stock moved between the moment a product was copied into this shop and the moment the two were linked.
     *
     * @param  array $copied, $now  ['total' => 5, 'options' => [['options' => ['Size' => 'S'], 'stock' => 2]]]
     */
    public static function catch_up($productId, array $copied, array $now)
    {
        $product = SGY_Connect_Sync::fresh($productId);
        if (! $product) {
            return;
        }
        $pairs = [];
        if (SGY_Connect_Variations::is_variable($product)) {
            $was = [];
            foreach ($copied['options'] as $one) {
                $was[SGY_Connect_Variations::key((array) $one['options'])] = (int) $one['stock'];
            }
            foreach ((array) $now['options'] as $one) {
                $key = SGY_Connect_Variations::key((array) $one['options']);
                if (isset($was[$key])) {
                    $pairs[] = [SGY_Connect_Variations::find($product, (array) $one['options']), $was[$key], (int) $one['stock']];
                }
            }
        } else {
            $pairs[] = [$product, (int) $copied['total'], (int) $now['total']];
        }
        SGY_Connect_Sync::without_push(function () use ($pairs) {
            foreach ($pairs as list($target, $before, $after)) {
                if (! $target || $before === $after) {
                    continue;
                }
                if (max($before, $after) >= SGY_Connect_Payload::UNLIMITED_FROM) {
                    SGY_Connect_Catalogue::set_count($target, $after);
                    $target->save();
                } elseif ($target->managing_stock()) {
                    wc_update_product_stock($target, abs($after - $before), $after > $before ? 'increase' : 'decrease');
                }
            }
        });
    }

    /** These changes are in a count that was just copied, so they are not to be made again. */
    public static function in_count_already($productId, array $uids)
    {
        global $wpdb;
        foreach ($uids as $uid) {
            $wpdb->query($wpdb->prepare('INSERT IGNORE INTO ' . self::table() . ' (uid, product_id, quantity, applied_at) VALUES (%s, %d, 0, %s)', substr((string) $uid, 0, 26), $productId, gmdate('Y-m-d H:i:s')));
        }
    }

    /** Ask Surplus-GY for changes that have not reached this shop. */
    public static function collect()
    {
        if (! SGY_Connect_Connection::ready() || ! SGY_Connect_Connection::introduced()) {
            return 0;
        }
        $client = new SGY_Connect_Client();
        $made = 0;
        for ($round = 0; $round < 5; $round++) {
            $res = $client->get('/stock/changes');
            SGY_Connect_Connection::note($res);
            $changes = $res['ok'] && ! empty($res['data']['changes']) ? (array) $res['data']['changes'] : [];
            $done = [];
            foreach ($changes as $change) {
                if (self::apply((array) $change)) {
                    $done[] = $change['change_id'];
                }
            }
            if (! $done) {
                break;
            }
            $made += count($done);
            $client->post('/stock/changes/ack', ['ids' => $done]);
            if (empty($res['data']['more'])) {
                break;
            }
        }

        return $made;
    }

    public static function prune()
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . ' WHERE applied_at < %s LIMIT 20000', gmdate('Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS)));
    }
}
