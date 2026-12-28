<?php
/** Brings every Surplus-GY product of the seller into this shop, a few at a time in WooCommerce's own queue. */

defined('ABSPATH') || exit;

class SGY_Connect_Bulk
{
    const HOOK = 'sgy_connect_bring_in_page';
    const OPTION = 'sgy_connect_import_job';
    const LOCK = 'sgy_connect_import_start_lock';

    /** Few, because each product's pictures are downloaded while it is made. */
    const PER_PAGE = 5;
    const TRIES = 5;

    public static function register()
    {
        add_action(self::HOOK, [__CLASS__, 'step'], 10, 0);
    }

    public static function job()
    {
        return (array) get_option(self::OPTION, []) + ['status' => 'idle', 'updated' => 0, 'total' => 0, 'done' => 0];
    }

    public static function start()
    {
        $job = self::job();
        if ($job['status'] === 'running' && time() - $job['updated'] < 900) {
            return $job;
        }
        as_unschedule_all_actions(self::HOOK, null, SGY_Connect_Sync::GROUP);
        $job = ['status' => 'running', 'page' => 1, 'total' => 0, 'done' => 0, 'created' => 0, 'matched' => 0, 'skipped' => 0, 'failed' => 0, 'tries' => 0, 'notes' => [], 'message' => '', 'updated' => time()];
        update_option(self::OPTION, $job, false);
        as_schedule_single_action(time(), self::HOOK, [], SGY_Connect_Sync::GROUP);

        return $job;
    }

    public static function stop()
    {
        $job = self::job();
        if ($job['status'] === 'running') {
            update_option(self::OPTION, ['status' => 'stopped'] + $job, false);
        }
        as_unschedule_all_actions(self::HOOK, null, SGY_Connect_Sync::GROUP);
    }

    /** For the open page, which does the next step itself where the shop's own queue is not running. */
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
        if ($since !== null && time() - $since > 600) {
            SGY_Connect_Claim::release(self::LOCK);
        }
        if (SGY_Connect_Claim::take(self::LOCK, time()) === false) {
            return;
        }
        try {
            wp_cache_delete(self::OPTION, 'options');
            $job = self::job();
            if ($job['status'] !== 'running' || ! SGY_Connect_Connection::ready()) {
                return;
            }
            $job = self::advance($job);
            wp_cache_delete(self::OPTION, 'options');
            if (self::job()['status'] !== 'running' && $job['status'] === 'running') {
                $job['status'] = 'stopped';
            }
            update_option(self::OPTION, ['updated' => time()] + $job, false);
            if ($job['status'] === 'running') {
                as_schedule_single_action(time() + 30 * $job['tries'], self::HOOK, [], SGY_Connect_Sync::GROUP);
            }
        } finally {
            SGY_Connect_Claim::release(self::LOCK);
        }
    }

    private static function advance(array $job)
    {
        $catalogue = new SGY_Connect_Catalogue(new SGY_Connect_Client());
        // Oldest first, so that a product added on Surplus-GY meanwhile does not push others onto a page already done.
        $res = $catalogue->fetch($job['page'], '', 0, 'oldest', self::PER_PAGE);
        if (! $res['ok']) {
            SGY_Connect_Connection::note($res);
            $job['tries']++;

            return $job['tries'] < self::TRIES && ! in_array($res['status'], [401, 403], true) ? $job : ['status' => 'stopped', 'message' => SGY_Connect_Connection::explain($res)] + $job;
        }

        $before = $job;
        $links = [];
        foreach ((array) $res['data']['products'] as $row) {
            $out = $catalogue->bring_in((array) $row);
            $figure = $out['result'] === 'error' ? 'failed' : ($out['result'] === 'updated' ? 'created' : $out['result']);
            $job[$figure]++;
            $job['done']++;
            if ($out['message'] !== '' && count($job['notes']) < 200) {
                $job['notes'][] = (string) $row['title'] . ': ' . $out['message'];
            }
            if ($out['link']) {
                $links[] = $out['link'];
            }
        }
        if (! $catalogue->link($links)) {
            // What was made stays, and the same page is gone through again: a product made already only has its link sent.
            $before['tries']++;

            return $before['tries'] < self::TRIES ? $before : ['status' => 'stopped', 'message' => __('Surplus-GY could not be told about the products just made. Start again to finish.', 'sgy-connect')] + $before;
        }
        $job['total'] = (int) $res['data']['total'];
        $job['tries'] = 0;
        if ($job['page'] >= (int) $res['data']['last_page']) {
            return ['status' => 'done'] + $job;
        }
        $job['page']++;

        return $job;
    }
}
