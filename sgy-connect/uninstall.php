<?php
/** Runs when the plugin is deleted: takes away everything it stored. The shop's products and the listings on Surplus-GY stay. */

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/includes/class-link.php';

function sgy_connect_remove_everything()
{
    global $wpdb;
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'sgy\\_connect\\_%' OR option_name LIKE '\\_transient\\_sgy\\_connect\\_%' OR option_name LIKE '\\_transient\\_timeout\\_sgy\\_connect\\_%'");
    foreach (array_merge(SGY_Connect_Link::ANSWERS, SGY_Connect_Link::LISTING) as $key) {
        delete_metadata('post', 0, '_sgy_' . $key, '', true);
    }
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}sgy_connect_logs, {$wpdb->prefix}sgy_connect_changes");
    wp_cache_flush();
}

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $sgy_site) {
        switch_to_blog($sgy_site);
        sgy_connect_remove_everything();
        restore_current_blog();
    }
} else {
    sgy_connect_remove_everything();
}
