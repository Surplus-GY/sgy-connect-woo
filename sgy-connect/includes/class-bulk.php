<?php

/**
 * Background bulk import of the whole Surplus catalogue (Surplus -> Woo). Built for reliability at
 * scale: instead of one long request that would time out or exhaust memory on thousands of products,
 * it walks the catalogue one page at a time through Action Scheduler. Each scheduled action imports a
 * page (~24 products), links them back to Surplus in a single batched call, records progress, then
 * schedules the next page a couple of seconds later. That paced, chunked approach never blocks a web
 * request, survives the browser tab closing, and keeps a light, steady load on Surplus. A progress
 * option is polled by the UI.
 *
 * @package SGY_Connect
 */

defined('ABSPATH') || exit;

class SGY_Connect_Bulk
{
    const HOOK   = 'sgy_connect_bulk_import_page';
    const GROUP  = 'sgy-connect';
    const OPTION = 'sgy_connect_import_job';

    /** Held while start_all() sets up a job, so a double click or a second admin cannot start another. */
    const START_LOCK = 'sgy_connect_import_start_lock';

    /** Tries for one page before the job is marked failed (30 seconds apart: about two minutes). */
    const MAX_PAGE_ATTEMPTS = 5;

    /** A running job with no progress for this long is treated as dead and may be replaced. */
    const STALE_AFTER = 900;

    /** @var SGY_Connect_Client */
    private $client;

    public function __construct(SGY_Connect_Client $client)
    {
        $this->client = $client;
    }

    public function register()
    {
        add_action(self::HOOK, [$this, 'process_page'], 10, 2);
    }

    /** Is this job running and still making progress? */
    private static function is_live_job($job)
    {
        if (! is_array($job) || ($job['status'] ?? '') !== 'running') {
            return false;
        }
        $last = (int) ($job['updated'] ?? ($job['started'] ?? 0));

        return time() - $last < self::STALE_AFTER;
    }

    /** Kick off a background import of the entire Surplus catalogue. Returns the initial job state. */
    public function start_all()
    {
        $busy = ['ok' => false, 'message' => 'An import is already running. Wait for it to finish or stop it first.'];
        if (self::is_live_job(get_option(self::OPTION))) {
            return $busy;
        }

        // One starter at a time. The first page fetch takes a few seconds, which is exactly the gap two
        // clicks used to fall into, each writing its own job over the other. A lock left by a request
        // that died is cleared after two minutes.
        $lockedAt = SGY_Connect_Claim::value(self::START_LOCK);
        if ($lockedAt !== null && time() - $lockedAt > 120) {
            SGY_Connect_Claim::release(self::START_LOCK);
        }
        if (SGY_Connect_Claim::take(self::START_LOCK, time()) !== true) {
            return $busy;
        }

        try {
            if (self::is_live_job(get_option(self::OPTION))) {
                return $busy; // another start finished while this one waited for the lock
            }
            // A dead job may still have a retry queued; clear it so it cannot run against the new job.
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions(self::HOOK, [], self::GROUP);
            }

            $catalogue = new SGY_Connect_Catalogue($this->client);
            $first = $catalogue->fetch(1);
            if (empty($first['ok'])) {
                return ['ok' => false, 'message' => isset($first['error']) ? $first['error'] : 'Could not reach Surplus.'];
            }

            $total = (int) (isset($first['data']['total']) ? $first['data']['total'] : 0);
            update_option(self::OPTION, [
                'id'        => function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(16)),
                'status'    => 'running',
                'total'     => $total,
                'done'      => 0,
                'errors'    => 0,
                'page'      => 1,
                'attempts'  => 0,
                'last_page' => (int) (isset($first['data']['last_page']) ? $first['data']['last_page'] : 1),
                'started'   => time(),
                'updated'   => time(),
            ], false);

            // Import page 1 now, then hand the rest to Action Scheduler so no single request runs long.
            $this->import_page_data($first['data']);
            $this->advance(1, (int) $first['data']['last_page']);
        } finally {
            SGY_Connect_Claim::release(self::START_LOCK);
        }

        return ['ok' => true, 'total' => $total];
    }

    /** Action Scheduler worker: import one page then schedule the next (or finish). */
    public function process_page($page, $jobId = null)
    {
        // Action Scheduler passes the args positionally; older callers passed one array.
        if (is_array($page)) {
            $jobId = isset($page['job']) ? (string) $page['job'] : null;
            $page = isset($page['page']) ? (int) $page['page'] : 1;
        }
        $page = max(1, (int) $page);

        $job = get_option(self::OPTION);
        if (! is_array($job) || ($job['status'] ?? '') !== 'running') {
            return; // cancelled or finished
        }
        // An action left over from an earlier job (one scheduled before 0.6.3 carries no id) must not
        // advance or count towards this one.
        if (! empty($job['id']) && $jobId !== null && $jobId !== (string) $job['id']) {
            return;
        }
        if ($page !== (int) ($job['page'] ?? $page)) {
            return; // not the page this job is waiting for: a duplicate action
        }

        $catalogue = new SGY_Connect_Catalogue($this->client);
        $res = $catalogue->fetch($page);
        if (empty($res['ok'])) {
            $job['attempts'] = (int) ($job['attempts'] ?? 0) + 1;
            $job['updated'] = time();
            if ($job['attempts'] >= self::MAX_PAGE_ATTEMPTS) {
                // Give up instead of retrying every 30 seconds for ever with the job stuck on "running".
                $job['status'] = 'failed';
                $job['message'] = 'Stopped on page ' . $page . ' after ' . $job['attempts'] . ' failed tries: '
                    . (isset($res['error']) ? (string) $res['error'] : 'Surplus did not answer') . '. Start the import again to continue.';
                update_option(self::OPTION, $job, false);
                SGY_Connect_Logger::log('inbound', 'bulk_import', 'error', $job['message']);

                return;
            }
            update_option(self::OPTION, $job, false);
            as_schedule_single_action(time() + 30, self::HOOK, self::action_args($page, $job), self::GROUP);

            return;
        }

        $this->import_page_data($res['data']);
        $this->advance($page, (int) (isset($res['data']['last_page']) ? $res['data']['last_page'] : $page));
    }

    private static function action_args($page, $job)
    {
        return empty($job['id']) ? ['page' => (int) $page] : ['page' => (int) $page, 'job' => (string) $job['id']];
    }

    /** Import every product on a page, batch-link them, and update the progress counters. */
    private function import_page_data($data)
    {
        $catalogue = new SGY_Connect_Catalogue($this->client);
        $fx = isset($data['fx_rate']) ? (float) $data['fx_rate'] : 0.0;
        $products = isset($data['products']) && is_array($data['products']) ? $data['products'] : [];

        $done = 0;
        $errors = 0;
        $pairs = [];

        SGY_Connect_Sync::without_push(function () use ($products, $catalogue, $fx, &$done, &$errors, &$pairs) {
            foreach ($products as $row) {
                $result = $catalogue->import_product($row, $fx);
                if ($result['result'] === 'error') {
                    $errors++;
                } else {
                    $done++;
                    if (! empty($row['surplus_product_id']) && (int) $result['woo_id'] > 0) {
                        $pairs[] = ['surplus_product_id' => (int) $row['surplus_product_id'], 'external_id' => (string) $result['woo_id']];
                    }
                }
            }
        });

        // One batched link call per page instead of one per product.
        if ($pairs) {
            $catalogue->link_batch($pairs);
        }

        $job = get_option(self::OPTION);
        if (is_array($job)) {
            $job['done'] = (int) $job['done'] + $done;
            $job['errors'] = (int) $job['errors'] + $errors;
            $job['total'] = max((int) $job['total'], (int) $job['done'] + (int) $job['errors']);
            update_option(self::OPTION, $job, false);
        }
    }

    /** Schedule the next page, or mark the job finished. */
    private function advance($page, $lastPage)
    {
        $job = get_option(self::OPTION);
        if (! is_array($job)) {
            return;
        }
        if (($job['status'] ?? '') !== 'running') {
            return; // cancelled while this page was importing: do not schedule the next one
        }
        $job['updated'] = time();
        $job['attempts'] = 0;
        if ($page < $lastPage && function_exists('as_schedule_single_action')) {
            $job['page'] = $page + 1;
            update_option(self::OPTION, $job, false);
            as_schedule_single_action(time() + 2, self::HOOK, self::action_args($page + 1, $job), self::GROUP);
        } else {
            $job['status'] = 'done';
            update_option(self::OPTION, $job, false);
        }
    }

    /** Current job state for the polling UI. */
    public static function progress()
    {
        $job = get_option(self::OPTION);

        return is_array($job) ? $job : ['status' => 'idle'];
    }

    /** Stop an in-flight bulk import. */
    public static function cancel()
    {
        $job = get_option(self::OPTION);
        if (is_array($job)) {
            $job['status'] = 'cancelled';
            update_option(self::OPTION, $job, false);
        }
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::HOOK, [], self::GROUP);
        }
    }
}
