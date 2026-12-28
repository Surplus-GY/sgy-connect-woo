<?php
/**
 * One-winner claims on a name, stored as a row in wp_options.
 *
 * add_option() cannot do this: it checks the cache and then runs INSERT ... ON DUPLICATE KEY UPDATE,
 * so two requests racing on the same name both "succeed". INSERT IGNORE against the unique option_name
 * index lets exactly one of them insert the row, and the affected-row count says which one it was.
 * Used for the inbound webhook's replay check and for the bulk import's start lock.
 */

if (! defined('ABSPATH')) {
    exit;
}

class SGY_Connect_Claim
{
    /**
     * Claim $name, storing $value (an integer, usually a unix time) with it.
     *
     * @return bool|null true when this call claimed it, false when it was already held, null on a
     *                   database error (the caller decides whether that fails open or closed).
     */
    public static function take($name, $value)
    {
        global $wpdb;
        $rows = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $name,
            (string) (int) $value
        ));
        if ($rows === false) {
            return null;
        }

        return (int) $rows === 1;
    }

    /** The value stored with a claim, or null when nobody holds it. Read past the options cache. */
    public static function value($name)
    {
        global $wpdb;
        $value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));

        return $value === null ? null : (int) $value;
    }

    /** Hold a claim for longer. @return bool false when it is somebody else's by now */
    public static function renew($name, $old, $new)
    {
        global $wpdb;
        if ($old !== $new) {
            $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) (int) $new, $name, (string) (int) $old));
        }

        return self::value($name) === (int) $new;
    }

    public static function release($name)
    {
        global $wpdb;
        $wpdb->delete($wpdb->options, ['option_name' => $name]);
    }

    /** Delete every claim under $prefix whose stored value is below $before. */
    public static function prune($prefix, $before)
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d",
            $wpdb->esc_like($prefix) . '%',
            (int) $before
        ));
    }
}
