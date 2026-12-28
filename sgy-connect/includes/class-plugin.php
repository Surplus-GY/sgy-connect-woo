<?php
/** Starts the plugin's parts, and keeps its two tables and its repeating jobs in place. */

if (! defined('ABSPATH')) {
    exit;
}

class SGY_Connect_Plugin
{
    const LOG_TABLE = 'sgy_connect_logs';
    const LOG_DAYS = 30;
    const NIGHT_HOOK = 'sgy_connect_night';

    /** Raised when a table changes, because an update does not run the activation hook. */
    const DB_VERSION = '2';

    public static function boot()
    {
        if (get_option('sgy_connect_db') !== self::DB_VERSION) {
            self::install();
        }

        SGY_Connect_Sync::register();
        SGY_Connect_Stock::register();
        SGY_Connect_Sender::register();
        SGY_Connect_Bulk::register();
        SGY_Connect_Webhook::register();
        ( new SGY_Connect_Catalog_Endpoint() )->register();
        ( new SGY_Connect_Updater() )->register();
        if (is_admin()) {
            ( new SGY_Connect_Admin() )->register();
            ( new SGY_Connect_Product_Tab() )->register();
            ( new SGY_Connect_Exporter() )->register();
        }
        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('sgy', 'SGY_Connect_CLI');
        }

        add_action('init', [__CLASS__, 'schedule'], 20, 0);
        add_action(self::NIGHT_HOOK, [__CLASS__, 'night']);
        add_filter('woocommerce_duplicate_product_exclude_meta', [__CLASS__, 'not_copied']);
    }

    /** The jobs that repeat, looked at once an hour in case something removed them. */
    public static function schedule($now = false)
    {
        if (! $now && get_transient('sgy_connect_scheduled')) {
            return;
        }
        if (! function_exists('as_has_scheduled_action') || ! ( new SGY_Connect_Client() )->is_configured()) {
            return;
        }
        set_transient('sgy_connect_scheduled', 1, HOUR_IN_SECONDS);
        if (! as_has_scheduled_action(SGY_Connect_Stock::POLL_HOOK, [], SGY_Connect_Sync::GROUP)) {
            as_schedule_recurring_action(time() + 60, SGY_Connect_Stock::POLL_EVERY, SGY_Connect_Stock::POLL_HOOK, [], SGY_Connect_Sync::GROUP);
        }
        if (! as_has_scheduled_action(self::NIGHT_HOOK, [], SGY_Connect_Sync::GROUP)) {
            // Between one and four in the morning in Guyana, at a minute of each shop's own, so they do not all come at once.
            as_schedule_recurring_action(strtotime('tomorrow 05:00 UTC') + crc32(SGY_Connect_Connection::site()) % (3 * HOUR_IN_SECONDS), DAY_IN_SECONDS, self::NIGHT_HOOK, [], SGY_Connect_Sync::GROUP);
        }
    }

    public static function unschedule()
    {
        delete_transient('sgy_connect_scheduled');
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('', [], SGY_Connect_Sync::GROUP);
        }
    }

    public static function night()
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM ' . self::log_table() . ' WHERE created_at < %s LIMIT 50000', gmdate('Y-m-d H:i:s', time() - self::LOG_DAYS * DAY_IN_SECONDS)));
        SGY_Connect_Claim::prune(SGY_Connect_Webhook::SEEN_PREFIX, time() - 2 * SGY_Connect_Webhook::WINDOW);
        SGY_Connect_Claim::prune('sgy_connect_sending_', time() - HOUR_IN_SECONDS);
        SGY_Connect_Stock::prune();
        if (SGY_Connect_Connection::ready()) {
            if (! SGY_Connect_Connection::is_direct()) {
                SGY_Connect_Connection::register_callback(new SGY_Connect_Client()); // it may be reachable by now
            }
            SGY_Connect_Sync::start_check('night');
        }
    }

    /** "Duplicate" in WooCommerce makes a new product, which has no listing yet. */
    public static function not_copied($meta)
    {
        return array_merge((array) $meta, array_map(function ($key) { return '_sgy_' . $key; }, SGY_Connect_Link::LISTING));
    }

    public static function log_table()
    {
        global $wpdb;

        return $wpdb->prefix . self::LOG_TABLE;
    }

    public static function install()
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        dbDelta('CREATE TABLE ' . self::log_table() . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at DATETIME NOT NULL,
            direction VARCHAR(10) NOT NULL,
            action VARCHAR(60) NOT NULL,
            correlation_id VARCHAR(40) NULL,
            result VARCHAR(20) NOT NULL,
            message TEXT NULL,
            context TEXT NULL,
            PRIMARY KEY  (id),
            KEY correlation_id (correlation_id),
            KEY created_at (created_at)
        ) {$charset};");
        dbDelta('CREATE TABLE ' . SGY_Connect_Stock::table() . " (
            uid VARCHAR(26) NOT NULL,
            product_id BIGINT UNSIGNED NOT NULL,
            quantity INT NOT NULL,
            applied_at DATETIME NOT NULL,
            PRIMARY KEY  (uid),
            KEY product_id (product_id, applied_at)
        ) {$charset};");
        // Connected by a version that did not keep the address.
        if ((string) get_option('sgy_connect_key_id', '') !== '' && (string) get_option('sgy_connect_site', '') === '') {
            SGY_Connect_Connection::keep_site();
        }
        update_option('sgy_connect_db', self::DB_VERSION, true);
    }

    public static function on_deactivate()
    {
        self::unschedule();
    }
}
