<?php
/** What Surplus-GY asks of a product (GET /schema), kept for a quarter of an hour, and for longer while it cannot be reached. */

if (! defined('ABSPATH')) {
    exit;
}

class SGY_Connect_Schema
{
    const TRANSIENT = 'sgy_connect_schema';
    const TTL = 900;

    public static function get($refresh = false)
    {
        $cached = $refresh ? false : get_transient(self::TRANSIENT);
        if (is_array($cached)) {
            return $cached;
        }
        $client = new SGY_Connect_Client();
        $client->timeout = 10;
        $res = $client->is_configured() ? $client->get('/schema') : ['ok' => false];
        $kept = (array) get_option('sgy_connect_schema_last', []);
        if ($res['ok'] && ! empty($res['data']['fields'])) {
            $kept = $res['data'];
            update_option('sgy_connect_schema_last', $kept, false);
        }
        set_transient(self::TRANSIENT, $kept, $res['ok'] ? self::TTL : 60);

        return $kept;
    }

    public static function categories()
    {
        $schema = self::get();

        return isset($schema['categories']) ? (array) $schema['categories'] : [];
    }

    /** The seller's own matches: shop category slug => Surplus-GY category. */
    public static function saved_mappings()
    {
        $schema = self::get();

        return isset($schema['category_mappings']) ? (array) $schema['category_mappings'] : [];
    }

    /** The name of a field, and where in this shop it is filled in. */
    public static function field($key)
    {
        $names = [
            'category_id'            => [__('Category', 'sgy-connect'), __('match your category on the Send screen, or choose one here', 'sgy-connect')],
            'max_weight'             => [__('Weight', 'sgy-connect'), __('Shipping tab', 'sgy-connect')],
            'max_length'             => [__('Length', 'sgy-connect'), __('Shipping tab', 'sgy-connect')],
            'max_width'              => [__('Width', 'sgy-connect'), __('Shipping tab', 'sgy-connect')],
            'max_height'             => [__('Height', 'sgy-connect'), __('Shipping tab', 'sgy-connect')],
            'country_of_manufacture' => [__('Country it is made in', 'sgy-connect'), __('below', 'sgy-connect')],
            'is_vat_inclusive'       => [__('VAT', 'sgy-connect'), __('below', 'sgy-connect')],
            'vat_percentage'         => [__('VAT rate', 'sgy-connect'), __('below', 'sgy-connect')],
            'is_pharma'              => [__('Medicine or not', 'sgy-connect'), __('below', 'sgy-connect')],
            'product_condition'      => [__('Condition', 'sgy-connect'), __('below', 'sgy-connect')],
            'brand_name'             => [__('Brand', 'sgy-connect'), __('Brands box beside the product', 'sgy-connect')],
            'brand'                  => [__('Brand', 'sgy-connect'), __('Brands box beside the product', 'sgy-connect')],
            'images'                 => [__('Pictures', 'sgy-connect'), __('Product image box', 'sgy-connect')],
            'title'                  => [__('Name', 'sgy-connect'), __('top of the page', 'sgy-connect')],
            'long_description'       => [__('Description', 'sgy-connect'), __('description box', 'sgy-connect')],
            'price'                  => [__('Price', 'sgy-connect'), __('General tab', 'sgy-connect')],
            'sku'                    => [__('SKU', 'sgy-connect'), __('Inventory tab', 'sgy-connect')],
        ];
        if (isset($names[$key])) {
            return $names[$key];
        }
        $schema = self::get();
        foreach (isset($schema['fields']) ? (array) $schema['fields'] : [] as $field) {
            if (isset($field['key'], $field['label']) && $field['key'] === $key) {
                return [$field['label'], ''];
            }
        }

        return [ucfirst(str_replace('_', ' ', $key)), ''];
    }

    public static function flush()
    {
        delete_transient(self::TRANSIENT);
    }
}
