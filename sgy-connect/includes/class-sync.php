<?php
/**
 * Keeps listings in step with the shop.
 *
 * A change to a product puts one job in WooCommerce's own queue. The job reads the product as it is then and sends what
 * differs from what Surplus-GY last took, always with the present count. A night check does the same for every listed
 * product, which also covers a change another program wrote straight into the database.
 */

if (! defined('ABSPATH')) {
    exit;
}

class SGY_Connect_Sync
{
    const HOOK = 'sgy_connect_push_product';
    const DELETE_HOOK = 'sgy_connect_delete_product';
    const CHECK_HOOK = 'sgy_connect_check';
    const GROUP = 'sgy-connect';

    /** Held while one product is being sent and followed. */
    const LOCK = 'sgy_connect_sending_';

    /** Seconds before a failed job is tried again. After the last one the night check sends the product. */
    const RETRY = [60, 300, 1800, 7200, 21600];

    /** True while something from Surplus-GY is being written here, which must not be sent back to it. */
    private static $quiet = false;

    public static function without_push($callback)
    {
        $before = self::$quiet;
        self::$quiet = true;
        try {
            return call_user_func($callback);
        } finally {
            self::$quiet = $before;
        }
    }

    public static function register()
    {
        foreach (['woocommerce_update_product', 'woocommerce_new_product', 'woocommerce_update_product_variation', 'woocommerce_new_product_variation',
            'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status', 'woocommerce_trash_product_variation'] as $hook) {
            add_action($hook, [__CLASS__, 'changed'], 20, 1);
        }
        add_action('woocommerce_product_set_stock', [__CLASS__, 'counted'], 20, 1);
        add_action('woocommerce_variation_set_stock', [__CLASS__, 'counted'], 20, 1);
        add_action('transition_post_status', [__CLASS__, 'status_changed'], 20, 3);
        add_action('before_delete_post', [__CLASS__, 'deleted'], 20, 1);

        add_action(self::HOOK, [__CLASS__, 'push'], 10, 1);
        add_action(self::DELETE_HOOK, [__CLASS__, 'push_delete'], 10, 3);
        add_action(self::CHECK_HOOK, [__CLASS__, 'check'], 10, 2);
    }

    // ── something changed ─────────────────────────────────────────────────────────────────────────

    public static function changed($productId)
    {
        $productId = (int) (get_post_type($productId) === 'product_variation' ? wp_get_post_parent_id($productId) : $productId);
        if (self::$quiet || ! $productId || ! ( new SGY_Connect_Client() )->is_configured()) {
            return;
        }
        if (SGY_Connect_Link::surplus_id($productId) || (SGY_Connect_Settings::wanted($productId) && get_post_status($productId) === 'publish')) {
            self::queue($productId);
        }
    }

    public static function counted($product)
    {
        if (is_object($product)) {
            self::changed($product->get_id());
        }
    }

    public static function status_changed($new, $old, $post)
    {
        if ($new !== $old && in_array($post->post_type, ['product', 'product_variation'], true)) {
            self::changed($post->ID);
        }
    }

    public static function deleted($postId)
    {
        $type = get_post_type($postId);
        if ($type === 'product_variation') {
            self::changed($postId);
        } elseif ($type === 'product' && SGY_Connect_Link::surplus_id($postId)) {
            as_unschedule_all_actions(self::HOOK, [(int) $postId], self::GROUP);
            if (! SGY_Connect_Link::from_surplus($postId)) {
                as_schedule_single_action(time(), self::DELETE_HOOK, [(int) $postId, 0, SGY_Connect_Link::surplus_id($postId)], self::GROUP);
            }
        }
    }

    /**
     * One waiting job for each product. A job that is due later (a retry, or the day a sale starts) is brought forward,
     * and a job that is running already may have read the product before this change, so it does not count.
     */
    public static function queue($productId, $delay = 5)
    {
        $at = time() + $delay;
        $waiting = as_get_scheduled_actions(['hook' => self::HOOK, 'args' => [(int) $productId], 'group' => self::GROUP, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1]);
        foreach ($waiting as $action) {
            $due = $action->get_schedule()->get_date();
            if ($due && $due->getTimestamp() <= $at) {
                return;
            }
            as_unschedule_all_actions(self::HOOK, [(int) $productId], self::GROUP);
        }
        as_schedule_single_action($at, self::HOOK, [(int) $productId], self::GROUP);
    }

    // ── sending ───────────────────────────────────────────────────────────────────────────────────

    /** The product as the database has it now, whatever this process read earlier. */
    public static function fresh($productId)
    {
        clean_post_cache($productId);
        SGY_Connect_Variations::reread($productId);
        $product = wc_get_product($productId);
        if ($product && $product->is_type('variable')) {
            foreach ($product->get_children() as $childId) {
                clean_post_cache($childId);
            }
        }

        return $product;
    }

    /** The queued job for one product. */
    public static function push($productId)
    {
        $productId = (int) $productId;
        if (! SGY_Connect_Connection::ready() || get_post_type($productId) !== 'product' || SGY_Connect_Link::get($productId, 'making') !== '') {
            return;
        }
        if (! SGY_Connect_Connection::introduced()) {
            self::queue($productId, 300);

            return;
        }
        if (! SGY_Connect_Catalogue::finish_link($productId)) {
            self::queue($productId, 600);

            return;
        }
        if (! self::take($productId)) {
            self::queue($productId, 15);

            return;
        }

        try {
            if (! SGY_Connect_Link::surplus_id($productId)) {
                SGY_Connect_Sender::send_new($productId);

                return;
            }
            $built = self::build($productId, 'changed');
            if ($built === null) {
                return;
            }
            $row = $built['row'];
            unset($row['external_id']);
            $res = ( new SGY_Connect_Client() )->patch('/products/' . $productId, $row);
            SGY_Connect_Connection::note($res);
            if ($res['ok']) {
                self::settle($productId, $built, $res['data']);
            } elseif ($res['status'] === 404 && $res['error'] === 'unknown external_id') {
                self::lost($productId);
            } else {
                self::failed($productId, $res);
            }
        } finally {
            SGY_Connect_Claim::release(self::LOCK . $productId);
            self::queue_next_sale($productId);
        }
    }

    /** The answers of a whole group take time to write, pictures included. @param array<int, int> $held product => since when @return array<int, int> those still ours */
    private static function hold_on(array $held)
    {
        $now = time();

        return array_map(function () use ($now) { return $now; }, array_filter($held, function ($since, $id) use ($now) {
            return SGY_Connect_Claim::renew(self::LOCK . $id, $since, $now);
        }, ARRAY_FILTER_USE_BOTH));
    }

    private static function let_go(array $held)
    {
        foreach (array_keys(self::hold_on($held)) as $id) {
            SGY_Connect_Claim::release(self::LOCK . $id);
        }
    }

    /** Two workers may not send the same product at once: the older count could arrive last. A sale of an option that is being added waits for it too. */
    private static function take($productId)
    {
        $lock = self::LOCK . $productId;
        $since = SGY_Connect_Claim::value($lock);
        if ($since !== null && time() - $since > 180) {
            SGY_Connect_Claim::release($lock);
        }

        return SGY_Connect_Claim::take($lock, time()) !== false;
    }

    /**
     * What to send for a listed product.
     *
     * @param  string $which 'changed' what differs, 'night' the same and the price at the day's rate, 'all' everything
     * @return array{row: array, parts: array, names: string[]}|null null when there is nothing to say
     */
    public static function build($productId, $which)
    {
        $product = self::fresh($productId);
        if (! $product) {
            return null;
        }
        $fromSurplus = SGY_Connect_Link::from_surplus($productId);
        if ($fromSurplus) {
            // Its seller takes it off sale on Surplus-GY. Hidden or without a price here, it still counts and still follows.
            if (! $product->is_type(['simple', 'variable']) || $product->get_status() === 'trash') {
                return null;
            }
        } elseif (SGY_Connect_Payload::left_out($product) !== '') {
            // Off sale here is off sale there.
            $parts = ['status' => 0];
            $names = $which === 'all' ? ['status'] : SGY_Connect_Payload::changed($productId, $parts);

            return $names ? ['row' => ['external_id' => (string) $productId, 'listing' => SGY_Connect_Link::surplus_id($productId), 'status' => 0], 'parts' => $parts, 'names' => $names] : null;
        }

        $parts = SGY_Connect_Payload::parts($product);
        if ($fromSurplus && ! array_filter((array) SGY_Connect_Link::get($productId, 'sent'))) {
            // Brought in before the plugin kept what each side has taken: Surplus-GY's version stands.
            SGY_Connect_Payload::remember($productId, $parts, array_keys($parts));
        }
        // A listing that was written on Surplus-GY keeps its seller's words: only what changes here goes over.
        $keep = $fromSurplus || (int) SGY_Connect_Link::get($productId, 'matched') === 1;
        $names = $which === 'all' && ! $keep ? array_keys($parts) : SGY_Connect_Payload::changed($productId, $parts);
        if ($which === 'all' && ! in_array('status', SGY_Connect_Payload::changed($productId, $parts), true)) {
            $names = array_values(array_diff($names, ['status'])); // taken off sale on Surplus-GY, it stays off sale
        }
        $row = SGY_Connect_Payload::row($product, $parts, $names, $which === 'night' && ! $fromSurplus && get_woocommerce_currency() !== 'GYD');
        $row['listing'] = SGY_Connect_Link::surplus_id($productId); // under a new key it is found by this number
        if (SGY_Connect_Link::get($productId, 'price_paused') === 'resume') {
            $row['resume_price_sync'] = true;
        }
        return ['row' => $row, 'parts' => $parts, 'names' => $names];
    }

    /** Surplus-GY has taken it. */
    public static function settle($productId, array $built, array $answer)
    {
        SGY_Connect_Link::settle($productId, $answer);
        $refused = isset($answer['not_applied']) ? (array) $answer['not_applied'] : [];
        if (! empty($answer['price_sync_paused'])) {
            $refused = array_diff($refused, ['price', 'variations']); // its price is set on Surplus-GY: nothing to offer again
        }
        SGY_Connect_Payload::remember($productId, $built['parts'], $built['names'], $refused);
        if (! empty($answer['product']) && SGY_Connect_Link::from_surplus($productId)) {
            ( new SGY_Connect_Catalogue(new SGY_Connect_Client()) )->follow($productId, (array) $answer['product'], $built['names'], isset($answer['correlation_id']) ? $answer['correlation_id'] : '');
        }
        self::send_a_newer_count($productId, $built);
        $changed = isset($answer['changed']) ? (array) $answer['changed'] : [];
        $warnings = isset($answer['warnings']) ? (array) $answer['warnings'] : [];
        if ($changed || $warnings) {
            SGY_Connect_Logger::log('outbound', 'sync', $warnings ? 'warning' : 'ok',
                SGY_Connect_Link::title($productId) . ': ' . ($changed ? 'updated ' . implode(', ', $changed) : 'nothing changed') . ($warnings ? '. ' . implode('. ', $warnings) : ''),
                isset($answer['correlation_id']) ? $answer['correlation_id'] : '');
        }
    }

    /** A sale in the shop while the message was on its way: a program that writes the count itself tells nobody. */
    public static function send_a_newer_count($productId, array $built)
    {
        if (isset($built['row']['status']) && ! $built['row']['status']) {
            return;
        }
        $product = self::fresh($productId);
        if ($product && SGY_Connect_Payload::counts_in(SGY_Connect_Payload::row($product, [], [])) !== SGY_Connect_Payload::counts_in($built['row'])) {
            self::queue($productId);
        }
    }

    private static function lost($productId)
    {
        SGY_Connect_Link::lose($productId);
        SGY_Connect_Logger::log('outbound', 'sync', 'skipped', SGY_Connect_Link::title($productId) . ': its listing no longer belongs to this shop, so it is not kept in step any more');
    }

    public static function unreadable($productId, Throwable $e)
    {
        SGY_Connect_Link::set($productId, 'error', __('This product could not be read.', 'sgy-connect') . ' ' . $e->getMessage());
        SGY_Connect_Logger::log('outbound', 'sync', 'error', SGY_Connect_Link::title($productId) . ' could not be read: ' . $e->getMessage());
    }

    private static function failed($productId, array $res)
    {
        $message = SGY_Connect_Connection::explain($res);
        SGY_Connect_Link::set($productId, 'error', $message);
        $again = in_array($res['status'], [0, 408, 429], true) || $res['status'] >= 500;
        $attempt = (int) SGY_Connect_Link::get($productId, 'attempts');
        if ($again && isset(self::RETRY[$attempt])) {
            SGY_Connect_Link::set($productId, 'attempts', $attempt + 1);
            self::queue($productId, self::RETRY[$attempt]);
        } else {
            delete_post_meta($productId, '_sgy_attempts');
        }
        SGY_Connect_Logger::log('outbound', 'sync', 'error', SGY_Connect_Link::title($productId) . ': ' . $message);
    }

    /** A sale that starts or ends on a date changes the price without anybody saving the product. */
    public static function queue_next_sale($productId)
    {
        $product = SGY_Connect_Link::surplus_id($productId) ? wc_get_product($productId) : null;
        if (! $product) {
            return;
        }
        $next = null;
        foreach (array_merge([$product], array_map('wc_get_product', $product->is_type('variable') ? $product->get_children() : [])) as $one) {
            foreach ($one ? [$one->get_date_on_sale_from(), $one->get_date_on_sale_to()] : [] as $date) {
                if ($date && $date->getTimestamp() > time() && ($next === null || $date->getTimestamp() < $next)) {
                    $next = $date->getTimestamp();
                }
            }
        }
        if ($next !== null) {
            self::queue($productId, $next - time() + 90);
        }
    }

    public static function push_delete($productId, $attempt = 0, $surplusId = 0)
    {
        if (! SGY_Connect_Connection::ready()) {
            return;
        }
        if (! SGY_Connect_Connection::introduced()) {
            self::delete_again($productId, $attempt, $surplusId);

            return;
        }
        $res = ( new SGY_Connect_Client() )->delete('/products/' . (int) $productId, ['listing' => (int) $surplusId]);
        SGY_Connect_Logger::log('outbound', 'delete', $res['ok'] ? 'ok' : 'error', 'Product ' . (int) $productId . ($res['ok'] ? ' was deleted here, so its listing is off sale' : ' was deleted here, but its listing is still up: ' . SGY_Connect_Connection::explain($res)));
        if (! $res['ok'] && ($res['status'] === 0 || $res['status'] === 429 || $res['status'] >= 500)) {
            self::delete_again($productId, $attempt, $surplusId);
        }
    }

    private static function delete_again($productId, $attempt, $surplusId)
    {
        if ($attempt < 9) {
            as_schedule_single_action(time() + 600 * 2 ** (int) $attempt, self::DELETE_HOOK, [(int) $productId, (int) $attempt + 1, (int) $surplusId], self::GROUP);
        }
    }

    // ── the check of every listed product ─────────────────────────────────────────────────────────

    /** Start it: every night by itself, or now with everything sent again. */
    public static function start_check($which = 'night')
    {
        as_unschedule_all_actions(self::CHECK_HOOK, null, self::GROUP);
        update_option('sgy_connect_check', ['which' => $which, 'status' => 'running', 'done' => 0, 'total' => SGY_Connect_Link::totals()['all'], 'started' => time(), 'updated' => time()], false);
        as_schedule_single_action(time(), self::CHECK_HOOK, [0, $which], self::GROUP);
    }

    public static function check($after, $which)
    {
        if (! SGY_Connect_Connection::ready()) {
            return;
        }
        if (! SGY_Connect_Connection::introduced()) {
            as_schedule_single_action(time() + 300, self::CHECK_HOOK, [(int) $after, $which], self::GROUP);

            return;
        }
        $ids = SGY_Connect_Link::ids_after((int) $after, $which === 'all' ? 5 : 20);
        $built = [];
        foreach ($ids as $id) {
            try {
                $one = SGY_Connect_Link::get($id, 'making') === '' && SGY_Connect_Catalogue::finish_link($id) ? self::build($id, $which) : null;
            } catch (Throwable $e) { // another plugin's product, or a broken one: it may not hold up the rest
                $one = null;
                self::unreadable($id, $e);
            }
            if ($one) {
                $built[$id] = $one;
            }
        }
        $last = $ids ? end($ids) : (int) $after;
        foreach (SGY_Connect_Sender::by_size($built) as $group) {
            // The answer about a product from Surplus-GY may add an option here.
            $held = [];
            foreach (array_filter(array_keys($group), ['SGY_Connect_Link', 'from_surplus']) as $id) {
                if (self::take($id)) {
                    $held[$id] = SGY_Connect_Claim::value(self::LOCK . $id);
                } else {
                    unset($group[$id]);
                    self::queue($id, 60);
                }
            }
            if (! $group) {
                continue;
            }
            $client = new SGY_Connect_Client();
            $client->timeout = 120;
            $res = $client->post('/products/sync', ['products' => array_values(array_map(function ($b) { return $b['row']; }, $group))]);
            SGY_Connect_Connection::note($res);
            if (! $res['ok']) {
                self::let_go($held);
                foreach (array_keys($group) as $id) {
                    self::queue($id, 600); // each on its own, so one of them cannot hold up the others
                }
                continue;
            }
            foreach ((array) $res['data']['results'] as $answer) {
                $id = (int) $answer['external_id'];
                if (! isset($group[$id])) {
                    continue;
                }
                $held = self::hold_on($held);
                if (SGY_Connect_Link::from_surplus($id) && ! isset($held[$id])) {
                    self::queue($id, 60); // somebody else has it by now, so this answer is old

                    continue;
                }
                if ($answer['result'] === 'unknown') {
                    self::lost($id);
                } elseif ($answer['result'] === 'error') {
                    SGY_Connect_Link::set($id, 'error', implode(' ', (array) $answer['errors']));
                } else {
                    try {
                        self::settle($id, $group[$id], $answer);
                    } catch (Throwable $e) {
                        self::unreadable($id, $e);
                    }
                }
            }
            self::let_go($held);
        }

        $state = (array) get_option('sgy_connect_check', []);
        $state['done'] = (int) (isset($state['done']) ? $state['done'] : 0) + count($ids);
        $state['updated'] = time();
        $state['status'] = $ids ? 'running' : 'done';
        update_option('sgy_connect_check', $state, false);
        if ($ids) {
            as_schedule_single_action(time(), self::CHECK_HOOK, [$last, $which], self::GROUP);
        } elseif (SGY_Connect_Settings::auto_send()) {
            SGY_Connect_Sender::start(true); // what was added in the shop and has not been sent
        }
    }
}
