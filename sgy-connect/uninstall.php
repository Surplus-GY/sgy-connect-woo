<?php
/** Runs when the plugin is deleted: takes away everything it stored. The shop's products and the listings on Surplus-GY stay. */

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-link.php';

global $wpdb;
foreach (SGY_Connect_Settings::ALL as $option) {
    delete_option($option);
}
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'sgy\\_connect\\_%'");
foreach (array_merge(SGY_Connect_Link::ANSWERS, SGY_Connect_Link::LISTING) as $key) {
    delete_metadata('post', 0, '_sgy_' . $key, '', true);
}
delete_transient('sgy_connect_schema');
delete_transient('sgy_connect_scheduled');
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}sgy_connect_logs, {$wpdb->prefix}sgy_connect_changes");
