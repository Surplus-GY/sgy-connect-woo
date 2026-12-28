<?php
/**
 * The plugin from the command line, for shops that are set up by script.
 */

if (! defined('ABSPATH')) {
    exit;
}

class SGY_Connect_CLI
{
    /**
     * Connect this shop to Surplus-GY.
     *
     * ## OPTIONS
     *
     * [--key=<id>]
     * : The Key ID. The saved one when left out.
     *
     * [--secret=<secret>]
     * : The Secret. The saved one when left out.
     *
     * [--base-url=<base>]
     * : Another Surplus-GY address, for testing with a test key.
     *
     * [--require-callback]
     * : Fail when Surplus-GY cannot reach this website directly.
     */
    public function connect($args, $assoc)
    {
        $key = trim((string) (isset($assoc['key']) ? $assoc['key'] : get_option('sgy_connect_key_id', '')));
        $secret = trim((string) (isset($assoc['secret']) ? $assoc['secret'] : get_option('sgy_connect_secret', '')));
        $out = SGY_Connect_Connection::connect($key, $secret, isset($assoc['base-url']) ? rtrim(trim((string) $assoc['base-url']), '/') : null);
        if (! $out['ok'] || (! $out['direct'] && ! empty($assoc['require-callback']))) {
            WP_CLI::error($out['message']);
        }
        WP_CLI::success($out['message']);
    }

    /** End the connection. Listings stay on Surplus-GY. */
    public function disconnect()
    {
        SGY_Connect_Connection::disconnect();
        WP_CLI::success('Disconnected.');
    }

    /** Say whether the connection works and where the products stand. */
    public function status()
    {
        $res = ( new SGY_Connect_Client() )->get('/ping');
        if (! $res['ok']) {
            WP_CLI::error(SGY_Connect_Connection::explain($res));
        }
        WP_CLI::log('Connected (' . $res['data']['environment'] . '), ' . (SGY_Connect_Connection::is_direct() ? 'sales arrive as they happen' : 'sales are collected every five minutes'));
        foreach (SGY_Connect_Link::totals() as $name => $count) {
            WP_CLI::log(str_pad($name, 10) . $count);
        }
    }

    /** Send every product to Surplus-GY and wait for the end. */
    public function send()
    {
        if (! SGY_Connect_Connection::ready()) {
            WP_CLI::error('This shop is not connected.');
        }
        SGY_Connect_Sender::stop();
        SGY_Connect_Sender::start();
        do {
            SGY_Connect_Sender::step();
            $job = SGY_Connect_Sender::job();
            WP_CLI::log($job['done'] . ' of ' . $job['total']);
        } while ($job['status'] === 'running');
        foreach ((array) get_option(SGY_Connect_Sender::REPORT, []) as $line) {
            WP_CLI::log(SGY_Connect_Link::title($line['id']) . ' (' . $line['kind'] . '): ' . $line['message']);
        }
        $said = sprintf('%d new, %d up to date, %d matched, %d left out, %d failed', $job['created'], $job['updated_rows'], $job['matched'], $job['left_out'], $job['failed']);
        $job['status'] === 'done' ? WP_CLI::success($said) : WP_CLI::error($job['message'] . ' ' . $said);
    }

    /**
     * Compare every listed product with Surplus-GY in the background.
     *
     * [--all]
     * : Send every detail again, changed or not.
     */
    public function check($args, $assoc)
    {
        SGY_Connect_Sync::start_check(empty($assoc['all']) ? 'night' : 'all');
        WP_CLI::success('The check has started.');
    }

    /** Fetch the stock changes that are waiting on Surplus-GY. */
    public function collect()
    {
        WP_CLI::success(SGY_Connect_Stock::collect() . ' changes made.');
    }
}
