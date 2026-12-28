<?php
/** The seller's settings, and the plugin's own state, each in one option. */

if (! defined('ABSPATH')) {
    exit;
}

class SGY_Connect_Settings
{
    const DEFAULTS = 'sgy_connect_defaults';
    const AUTO_SEND = 'sgy_connect_auto_send';
    const SENT_ONCE = 'sgy_connect_sent_once';

    /** Every option the plugin writes, for uninstall.php. */
    const ALL = [
        'sgy_connect_key_id', 'sgy_connect_secret', 'sgy_connect_base_override', 'sgy_connect_webhook_secret', 'sgy_connect_site',
        'sgy_connect_account', 'sgy_connect_callback', 'sgy_connect_problem', 'sgy_connect_schema_last', 'sgy_connect_fx_rate',
        'sgy_connect_fx_currency', 'sgy_connect_fx_at', 'sgy_connect_import_job', 'sgy_connect_import_start_lock', 'sgy_connect_send_job',
        'sgy_connect_send_report', 'sgy_connect_check', 'sgy_connect_db', self::DEFAULTS, self::AUTO_SEND, self::SENT_ONCE,
    ];

    /** The answers for every product that has none of its own. */
    public static function defaults()
    {
        return array_filter((array) get_option(self::DEFAULTS, []), function ($v) { return $v !== '' && $v !== null; });
    }

    public static function clean_defaults($given)
    {
        $given = is_array($given) ? wp_unslash($given) : [];
        $text = function ($key) use ($given) { return isset($given[$key]) && is_scalar($given[$key]) ? sanitize_text_field((string) $given[$key]) : ''; };
        $vat = in_array($text('is_vat_inclusive'), ['1', '2'], true) ? $text('is_vat_inclusive') : '';

        return array_filter([
            'brand'                  => mb_substr($text('brand'), 0, 100),
            'country_of_manufacture' => preg_match('/^[A-Z]{2}$/', $text('country_of_manufacture')) ? $text('country_of_manufacture') : '',
            'product_condition'      => in_array($text('product_condition'), ['1', '2', '3'], true) ? $text('product_condition') : '',
            'is_pharma'              => in_array($text('is_pharma'), ['yes', 'no'], true) ? $text('is_pharma') : '',
            'is_vat_inclusive'       => $vat,
            'vat_percentage'         => $vat === '1' && (float) $text('vat_percentage') >= 1 ? (string) min(100, (float) $text('vat_percentage')) : '',
        ], function ($v) { return $v !== ''; });
    }

    /** New products go to Surplus-GY by themselves only after the seller has sent products once. */
    public static function auto_send()
    {
        return get_option(self::SENT_ONCE) === 'yes' && get_option(self::AUTO_SEND, 'yes') === 'yes';
    }

    /** Whether a product that has no listing should get one now. */
    public static function wanted($productId)
    {
        return self::auto_send() || SGY_Connect_Link::get($productId, 'list') === 'yes';
    }
}
