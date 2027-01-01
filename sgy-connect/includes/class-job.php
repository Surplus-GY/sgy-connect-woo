<?php
/**
 * A long job that goes through products a few at a time in WooCommerce's own queue, so no page has to stay open.
 * Each job names its HOOK, the OPTION that holds its state, its LOCK, how long a lock counts (LOCK_SECONDS) and how much
 * longer it waits after every failed try (RETRY_SECONDS).
 */

defined('ABSPATH') || exit;

abstract class SGY_Connect_Job
{
    /** Whether the next group may go. */
    abstract protected static function may_run();

    /** Do the next group. @return array the job as it is afterwards */
    abstract protected static function advance(array $job);

    public static function register()
    {
        add_action(static::HOOK, [static::class, 'step'], 10, 0);
    }

    public static function job()
    {
        return (array) get_option(static::OPTION, []) + ['status' => 'idle', 'updated' => 0, 'total' => 0, 'done' => 0];
    }

    public static function stop($message = '')
    {
        $job = static::job();
        if ($job['status'] === 'running') {
            update_option(static::OPTION, ['status' => 'stopped', 'message' => $message, 'updated' => time()] + $job, false);
        }
        as_unschedule_all_actions(static::HOOK, null, SGY_Connect_Sync::GROUP);
    }

    /** The open page asks how far it is, and does the next step itself where the shop's own queue is not running. */
    public static function progress()
    {
        $job = static::job();
        if ($job['status'] === 'running' && time() - $job['updated'] > 15) {
            static::step();
            $job = static::job();
        }

        return $job;
    }

    public static function step()
    {
        $since = SGY_Connect_Claim::value(static::LOCK);
        if ($since !== null && time() - $since > static::LOCK_SECONDS) {
            SGY_Connect_Claim::release(static::LOCK);
        }
        if (SGY_Connect_Claim::take(static::LOCK, time()) === false) {
            return;
        }
        try {
            wp_cache_delete(static::OPTION, 'options');
            $job = static::job();
            if ($job['status'] !== 'running' || ! static::may_run()) {
                return;
            }
            $job = static::advance($job);
            // Stopped by the seller while this group was on its way: its results count, but nothing follows.
            wp_cache_delete(static::OPTION, 'options');
            if (static::job()['status'] !== 'running' && $job['status'] === 'running') {
                $job['status'] = 'stopped';
            }
            update_option(static::OPTION, ['updated' => time()] + $job, false);
            as_unschedule_all_actions(static::HOOK, null, SGY_Connect_Sync::GROUP);
            if ($job['status'] === 'running') {
                as_schedule_single_action(time() + static::RETRY_SECONDS * $job['tries'], static::HOOK, [], SGY_Connect_Sync::GROUP);
            }
        } finally {
            SGY_Connect_Claim::release(static::LOCK);
        }
    }
}
