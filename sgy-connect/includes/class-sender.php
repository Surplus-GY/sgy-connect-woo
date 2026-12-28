<?php
/**
 * Sends the shop's products to Surplus-GY: all of them when the seller asks, and later each new one by itself.
 *
 * It goes through the shop a few products at a time in WooCommerce's own queue, so no page has to stay open and nothing
 * runs into a time limit. Surplus-GY fetches the pictures of each new product while it answers, which is why the groups
 * are small and get smaller when an answer takes too long. Every product that is not listed is named with its reason.
 */

if (! defined('ABSPATH')) {
    exit;
}

class SGY_Connect_Sender
{
    const HOOK = 'sgy_connect_send_step';
    const JOB = 'sgy_connect_send_job';
    const REPORT = 'sgy_connect_send_report';
    const LOCK = 'sgy_connect_send_lock';

    const GROUP_SIZE = 4;
    const GROUP_BYTES = 300000;
    const GROUP_OPTIONS = 400;
    const REPORT_ROWS = 1000;

    public static function register()
    {
        add_action(self::HOOK, [__CLASS__, 'step'], 10, 0);
    }

    // ── the job ───────────────────────────────────────────────────────────────────────────────────

    /** @param bool $newOnly only what is not listed yet (the nightly run) */
    public static function start($newOnly = false)
    {
        $job = self::job();
        if ($job['status'] === 'running' && time() - $job['updated'] < 900) {
            return $job;
        }
        as_unschedule_all_actions(self::HOOK, null, SGY_Connect_Sync::GROUP);
        $total = self::count_after(0);
        $job = ['status' => $total ? 'running' : 'done', 'new_only' => $newOnly, 'total' => $total, 'after' => 0, 'done' => 0, 'size' => self::GROUP_SIZE, 'tries' => 0,
            'created' => 0, 'updated_rows' => 0, 'matched' => 0, 'left_out' => 0, 'failed' => 0, 'message' => '', 'started' => time(), 'updated' => time()];
        update_option(self::JOB, $job, false);
        if (! $newOnly) {
            update_option(self::REPORT, [], false);
            update_option(SGY_Connect_Settings::SENT_ONCE, 'yes', false);
        }
        as_schedule_single_action(time(), self::HOOK, [], SGY_Connect_Sync::GROUP);

        return $job;
    }

    public static function job()
    {
        return (array) get_option(self::JOB, []) + ['status' => 'idle', 'updated' => 0, 'total' => 0, 'done' => 0, 'new_only' => false];
    }

    /** Carry on where it stopped. */
    public static function resume()
    {
        $job = self::job();
        if ($job['status'] === 'stopped') {
            update_option(self::JOB, ['status' => 'running', 'message' => '', 'tries' => 0, 'updated' => time()] + $job, false);
            as_schedule_single_action(time(), self::HOOK, [], SGY_Connect_Sync::GROUP);
        }
    }

    public static function stop($message = '')
    {
        $job = self::job();
        if ($job['status'] === 'running') {
            update_option(self::JOB, ['status' => 'stopped', 'message' => $message, 'updated' => time()] + $job, false);
        }
        as_unschedule_all_actions(self::HOOK, null, SGY_Connect_Sync::GROUP);
    }

    /** The open page asks how far it is, and does the next step itself where the shop's own queue is not running. */
    public static function progress()
    {
        $job = self::job();
        if ($job['status'] === 'running' && time() - $job['updated'] > 15) {
            self::step();
            $job = self::job();
        }

        return $job;
    }

    public static function step()
    {
        $since = SGY_Connect_Claim::value(self::LOCK);
        if ($since !== null && time() - $since > 300) {
            SGY_Connect_Claim::release(self::LOCK);
        }
        if (SGY_Connect_Claim::take(self::LOCK, time()) === false) {
            return;
        }
        try {
            wp_cache_delete(self::JOB, 'options');
            $job = self::job();
            if ($job['status'] !== 'running') {
                return;
            }
            if (! SGY_Connect_Connection::ready()) {
                self::stop(__('This shop is not connected.', 'sgy-connect'));

                return;
            }
            if (! SGY_Connect_Connection::introduced()) {
                self::stop(__('Surplus-GY could not be told where this shop is, which has to come first. Press Continue in a few minutes.', 'sgy-connect'));

                return;
            }
            $job = self::advance($job);
            // Stopped by the seller while this group was on its way: its results count, but nothing follows.
            wp_cache_delete(self::JOB, 'options');
            if (self::job()['status'] !== 'running' && $job['status'] === 'running') {
                $job['status'] = 'stopped';
            }
            update_option(self::JOB, ['updated' => time()] + $job, false);
            as_unschedule_all_actions(self::HOOK, null, SGY_Connect_Sync::GROUP);
            if ($job['status'] === 'running') {
                as_schedule_single_action(time() + ($job['tries'] ? 20 * $job['tries'] : 0), self::HOOK, [], SGY_Connect_Sync::GROUP);
            }
        } finally {
            SGY_Connect_Claim::release(self::LOCK);
        }
    }

    private static function advance(array $job)
    {
        $ids = self::ids_after($job['after'], $job['size']);
        if (! $ids) {
            return ['status' => 'done'] + $job;
        }
        $built = [];
        $leftOut = [];
        foreach ($ids as $id) {
            if ($job['new_only'] && SGY_Connect_Link::surplus_id($id)) {
                continue;
            }
            try {
                $one = self::build($id);
            } catch (Throwable $e) {
                SGY_Connect_Sync::unreadable($id, $e);
                $one = __('This product could not be read.', 'sgy-connect') . ' ' . $e->getMessage();
            }
            if (is_array($one)) {
                $built[$id] = $one;
            } else {
                $leftOut[$id] = $one;
            }
        }
        // Nothing is lost when a group is too large to go at once: the rest follows in the next step.
        $groups = self::by_size($built);
        $group = $groups ? $groups[0] : [];
        if (count($groups) > 1) {
            $next = array_keys($groups[1])[0];
            $ids = array_filter($ids, function ($id) use ($next) { return $id < $next; });
        }

        if ($group) {
            $res = self::post($group);
            if (! $res['ok']) {
                return self::refused($job, $group, $res);
            }
            foreach ((array) $res['data']['results'] as $answer) {
                $id = (int) (isset($answer['external_id']) ? $answer['external_id'] : 0);
                if (isset($group[$id])) {
                    $result = self::settle($id, $group[$id], $answer);
                    $job[$result]++;
                }
            }
        }
        foreach (array_intersect_key($leftOut, array_flip($ids)) as $id => $reason) {
            $job['left_out']++;
            if (! $job['new_only']) {
                self::report($id, 'left_out', $reason);
            }
        }
        $job['done'] += count($ids);
        $job['after'] = end($ids);
        $job['tries'] = 0;
        $job['size'] = min(self::GROUP_SIZE, $job['size'] + 1);

        return $job;
    }

    /** A group was not taken. A smaller one is tried; a product that fails on its own three times is named and passed over. */
    private static function refused(array $job, array $group, array $res)
    {
        SGY_Connect_Connection::note($res);
        $message = SGY_Connect_Connection::explain($res);
        SGY_Connect_Logger::log('outbound', 'send', 'error', $message);
        if (in_array($res['status'], [401, 403], true)) {
            return ['status' => 'stopped', 'message' => $message] + $job;
        }
        if (count($group) > 1) {
            $job['size'] = max(1, (int) floor(count($group) / 2));

            return $job;
        }
        $job['size'] = 1;
        $job['tries']++;
        if ($job['tries'] < 3) {
            return $job;
        }
        if (! ( new SGY_Connect_Client() )->get('/ping')['ok']) {
            return ['status' => 'stopped', 'message' => $message, 'tries' => 0] + $job;
        }
        $id = array_keys($group)[0];
        SGY_Connect_Link::set($id, 'error', $message);
        self::report($id, 'failed', $message);

        return ['tries' => 0, 'after' => $id, 'done' => $job['done'] + 1, 'failed' => $job['failed'] + 1] + $job;
    }

    // ── one product ───────────────────────────────────────────────────────────────────────────────

    /** @return array{row: array, parts: array, names: string[], notes: string[]}|string the message, or why there is none */
    private static function build($productId)
    {
        $product = SGY_Connect_Sync::fresh($productId);
        if (SGY_Connect_Link::surplus_id($productId) && SGY_Connect_Link::from_surplus($productId)) {
            return __('It came from Surplus-GY, so it is there already.', 'sgy-connect');
        }
        $reason = SGY_Connect_Payload::left_out($product);
        if ($reason !== '') {
            return $reason;
        }
        if (SGY_Connect_Link::surplus_id($productId)) {
            $built = SGY_Connect_Sync::build($productId, 'all') + ['notes' => SGY_Connect_Payload::notes($product)];
            $built['row']['known'] = true; // Surplus-GY answers "unknown" to one it has no link for, instead of listing it twice

            return $built;
        }
        $parts = SGY_Connect_Payload::parts($product);

        return ['row' => SGY_Connect_Payload::first_row($product, $parts), 'parts' => $parts, 'names' => array_keys($parts), 'notes' => SGY_Connect_Payload::notes($product)];
    }

    /** The job of a new product: list it if it can be listed. */
    public static function send_new($productId)
    {
        if (! SGY_Connect_Settings::wanted($productId)) {
            return;
        }
        $built = self::build($productId);
        if (! is_array($built)) {
            return;
        }
        $res = self::post([$productId => $built]);
        if (! $res['ok']) {
            SGY_Connect_Connection::note($res);
            SGY_Connect_Link::set($productId, 'error', SGY_Connect_Connection::explain($res)); // the night check sends it again

            return;
        }
        foreach ((array) $res['data']['results'] as $answer) {
            self::settle($productId, $built, $answer);
        }
    }

    /** A product whose listing is there, under a link that Surplus-GY has lost. */
    public static function find_again($productId)
    {
        $product = SGY_Connect_Sync::fresh($productId);
        $parts = SGY_Connect_Payload::parts($product);
        $built = ['row' => SGY_Connect_Payload::first_row($product, $parts), 'parts' => $parts, 'names' => array_keys($parts), 'notes' => []];
        $res = self::post([$productId => $built]);
        if ($res['ok']) {
            self::settle($productId, $built, $res['data']['results'][0]);
        } else {
            SGY_Connect_Link::set($productId, 'error', SGY_Connect_Connection::explain($res));
        }
    }

    private static function post(array $group)
    {
        $client = new SGY_Connect_Client();
        $client->timeout = 120;

        return $client->post('/products/import', ['products' => array_values(array_map(function ($b) { return $b['row']; }, $group))]);
    }

    /** @return string which figure of the job it counts in */
    private static function settle($productId, array $built, array $answer)
    {
        $result = isset($answer['result']) ? $answer['result'] : 'error';
        if ($result === 'unknown') {
            // Another connection had its link. It goes as a new product, which finds its listing again by its number.
            SGY_Connect_Link::lose($productId);
            $built = self::build($productId);
            $res = is_array($built) ? self::post([$productId => $built]) : null;
            $answer = $res && $res['ok'] ? $res['data']['results'][0] : ['errors' => $res ? SGY_Connect_Connection::explain($res) : $built];
            $result = isset($answer['result']) ? $answer['result'] : 'error';
        }
        if ($result === 'created') { // whatever an earlier listing was
            SGY_Connect_Link::set($productId, 'source', 'store');
            delete_post_meta($productId, '_sgy_matched');
        }
        if ($result === 'error') {
            $message = implode(' ', (array) (isset($answer['errors']) ? $answer['errors'] : []));
            SGY_Connect_Link::set($productId, 'error', $message);
            self::report($productId, 'failed', $message);

            return 'failed';
        }
        if ($result === 'matched') {
            // The listing was made on Surplus-GY and stays as its seller wrote it. What changes here from now on goes over.
            $again = SGY_Connect_Link::was($productId) && ! empty($answer['moved']);
            if (empty($answer['moved'])) {
                SGY_Connect_Link::set($productId, 'source', 'store'); // a new link: Surplus-GY takes the product for the shop's own
            }
            $fromSurplus = SGY_Connect_Link::from_surplus($productId);
            $own = $again && ! $fromSurplus && (int) SGY_Connect_Link::get($productId, 'matched') !== 1;
            SGY_Connect_Link::settle($productId, $answer);
            if (! $own && ! $fromSurplus) {
                SGY_Connect_Link::set($productId, 'matched', 1);
            }
            // One this shop had listed itself goes on as before: all but whether it is on sale is compared again.
            SGY_Connect_Payload::remember($productId, $built['parts'], $own ? ['status'] : $built['names']);
            if ($again) {
                SGY_Connect_Sync::queue($productId);
            }
            SGY_Connect_Sync::send_a_newer_count($productId, $built);
        } else {
            SGY_Connect_Sync::settle($productId, $built, $answer);
        }
        foreach ($built['notes'] as $note) {
            self::report($productId, 'note', $note);
        }
        SGY_Connect_Sync::queue_next_sale($productId);

        return $result === 'created' ? 'created' : ($result === 'matched' ? 'matched' : 'updated_rows');
    }

    // ── helpers ───────────────────────────────────────────────────────────────────────────────────

    /** Groups small enough for one request. @return array<int, array<int, array>> */
    public static function by_size(array $built)
    {
        $groups = [];
        $bytes = 0;
        $options = 0;
        foreach ($built as $id => $one) {
            $size = strlen((string) wp_json_encode($one['row']));
            $count = isset($one['row']['variations']) ? count($one['row']['variations']) : 1;
            if (! $groups || $bytes + $size > self::GROUP_BYTES || $options + $count > self::GROUP_OPTIONS) {
                $groups[] = [];
                $bytes = 0;
                $options = 0;
            }
            $groups[count($groups) - 1][$id] = $one;
            $bytes += $size;
            $options += $count;
        }

        return $groups;
    }

    private static function report($productId, $kind, $message)
    {
        $report = (array) get_option(self::REPORT, []);
        if (count($report) < self::REPORT_ROWS) {
            $report[] = ['id' => (int) $productId, 'kind' => $kind, 'message' => (string) $message];
            update_option(self::REPORT, $report, false);
        }
    }

    private static function ids_after($after, $limit)
    {
        global $wpdb;

        return array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID LIMIT %d", $after, $limit)));
    }

    private static function count_after($after)
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d", $after));
    }
}
