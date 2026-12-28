<?php
/**
 * What this shop knows about a product's listing on Surplus-GY, kept in the product's _sgy_* meta.
 *
 * _sgy_source says who the product belongs to: 'store' was sent from here, so this shop is in charge of its details;
 * 'surplus' was brought in from Surplus-GY.
 */

if (! defined('ABSPATH')) {
    exit;
}

class SGY_Connect_Link
{
    /** The seller's own answers. They belong to the product, so a copy of the product keeps them. */
    const ANSWERS = ['category_id', 'country_of_manufacture', 'is_vat_inclusive', 'vat_percentage', 'is_pharma', 'product_condition', 'list'];

    /** What belongs to the listing. A copy of the product must not have it, or two products would move one listing. */
    const LISTING = ['product_id', 'linked_id', 'source', 'state', 'approval', 'listed', 'url', 'missing', 'warnings', 'price_paused', 'sent', 'received', 'attempts', 'image_map', 'matched', 'to_link', 'making', 'was', 'error', 'synced_at'];

    /** The Surplus-GY listing of a product, or 0. */
    public static function surplus_id($productId)
    {
        $surplusId = (int) get_post_meta($productId, '_sgy_product_id', true);
        if (! $surplusId) {
            return 0;
        }
        // Another plugin may copy a product with all its meta. The listing belongs to the original.
        $owner = (int) get_post_meta($productId, '_sgy_linked_id', true);
        if ($owner && $owner !== (int) $productId) {
            self::forget($productId);

            return 0;
        }

        return $surplusId;
    }

    public static function from_surplus($productId)
    {
        return get_post_meta($productId, '_sgy_source', true) === 'surplus';
    }

    public static function get($productId, $key)
    {
        return get_post_meta($productId, '_sgy_' . $key, true);
    }

    /** The product's name as typed, for a log or a list: get_the_title() writes it for a page. */
    public static function title($productId)
    {
        return (string) get_post_field('post_title', $productId, 'raw');
    }

    public static function set($productId, $key, $value)
    {
        update_post_meta($productId, '_sgy_' . $key, $value);
    }

    public static function attach($productId, $surplusId, $source)
    {
        self::set($productId, 'product_id', (int) $surplusId);
        self::set($productId, 'linked_id', (int) $productId);
        self::set($productId, 'source', $source);
        delete_post_meta($productId, '_sgy_was');
    }

    /** Keep Surplus-GY's answer about one product. */
    public static function settle($productId, array $row)
    {
        if (! empty($row['product_id'])) {
            self::attach($productId, $row['product_id'], self::from_surplus($productId) ? 'surplus' : 'store');
        }
        $map = ['approval' => 'approval', 'state' => 'state', 'status' => 'listed', 'missing_fields' => 'missing', 'warnings' => 'warnings', 'price_sync_paused' => 'price_paused', 'url' => 'url'];
        foreach ($map as $from => $to) {
            if (array_key_exists($from, $row)) {
                self::set($productId, $to, is_bool($row[$from]) ? (int) $row[$from] : ($row[$from] === null ? '' : $row[$from]));
            }
        }
        self::set($productId, 'synced_at', time());
        delete_post_meta($productId, '_sgy_error');
        delete_post_meta($productId, '_sgy_attempts');
    }

    /** Surplus-GY does not know this link: another key made it. The number stays, so that the listing is found again and not made twice. */
    public static function lose($productId)
    {
        $keep = ['was' => (int) self::get($productId, 'product_id'), 'linked_id' => (int) $productId, 'source' => self::get($productId, 'source'), 'matched' => self::get($productId, 'matched')];
        self::forget($productId);
        foreach (array_filter($keep) as $key => $value) {
            self::set($productId, $key, $value);
        }
    }

    /** The number of the listing a product had under an earlier key, or 0. A copy made by another plugin has none. */
    public static function was($productId)
    {
        return (int) self::get($productId, 'linked_id') === (int) $productId ? (int) self::get($productId, 'was') : 0;
    }

    /** The product is no longer tied to a listing. The seller's answers stay. */
    public static function forget($productId)
    {
        foreach (self::LISTING as $key) {
            delete_post_meta($productId, '_sgy_' . $key);
        }
    }

    public static function forget_all()
    {
        foreach (self::LISTING as $key) {
            delete_metadata('post', 0, '_sgy_' . $key, '', true);
        }
    }

    /** Where the listing stands, in words: [tone, label]. */
    public static function standing($productId)
    {
        if (! self::surplus_id($productId)) {
            return self::get($productId, 'error') !== ''
                ? ['bad', __('Not sent', 'sgy-connect')]
                : ['none', __('Not on Surplus-GY', 'sgy-connect')];
        }
        $approval = self::get($productId, 'approval');
        $missing = array_filter((array) self::get($productId, 'missing'));
        if ($approval === 'approved') {
            return (int) self::get($productId, 'listed') === 1
                ? ['good', __('On sale', 'sgy-connect')]
                : ['none', __('Off sale', 'sgy-connect')];
        }
        if ($approval === 'rejected') {
            return ['bad', __('Not accepted', 'sgy-connect')];
        }
        if ($missing) {
            /* translators: %d: how many details are still needed */
            return ['warn', sprintf(_n('%d detail needed', '%d details needed', count($missing), 'sgy-connect'), count($missing))];
        }

        return ['wait', __('Waiting for approval', 'sgy-connect')];
    }

    /** Products tied to a listing, a page at a time, in the order of their numbers. */
    public static function ids_after($lastId, $limit)
    {
        global $wpdb;

        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_sgy_product_id' AND m.meta_value > 0
             WHERE p.post_type = 'product' AND p.ID > %d ORDER BY p.ID LIMIT %d",
            $lastId, $limit
        )));
    }

    /** How many products are at each standing: on sale, waiting, needing details, not accepted, off sale. */
    public static function totals()
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT a.meta_value AS approval, l.meta_value AS listed, (mi.meta_value IS NOT NULL AND mi.meta_value NOT IN ('', 'a:0:{}')) AS missing, COUNT(*) AS n
             FROM {$wpdb->posts} p
             JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_sgy_product_id' AND s.meta_value > 0
             LEFT JOIN {$wpdb->postmeta} a ON a.post_id = p.ID AND a.meta_key = '_sgy_approval'
             LEFT JOIN {$wpdb->postmeta} l ON l.post_id = p.ID AND l.meta_key = '_sgy_listed'
             LEFT JOIN {$wpdb->postmeta} mi ON mi.post_id = p.ID AND mi.meta_key = '_sgy_missing'
             WHERE p.post_type = 'product' AND p.post_status <> 'trash' GROUP BY 1, 2, 3"
        );
        $out = ['live' => 0, 'waiting' => 0, 'details' => 0, 'rejected' => 0, 'off' => 0, 'all' => 0];
        foreach ($rows as $row) {
            $n = (int) $row->n;
            $out['all'] += $n;
            if ($row->approval === 'approved') {
                $out[(int) $row->listed === 1 ? 'live' : 'off'] += $n;
            } elseif ($row->approval === 'rejected') {
                $out['rejected'] += $n;
            } else {
                $out[(int) $row->missing === 1 ? 'details' : 'waiting'] += $n;
            }
        }

        return $out;
    }
}
