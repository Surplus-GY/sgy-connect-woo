<?php
/**
 * One product of this shop in the shape Surplus-GY takes. The first send, every later change and the browse list on
 * Surplus-GY all build it here, so they cannot say different things about the same product.
 */

if (! defined('ABSPATH')) {
    exit;
}

class SGY_Connect_Payload
{
    /** What "always in stock" is sent as. */
    const UNLIMITED = 999998;
    const UNLIMITED_FROM = 999990;
    const DESCRIPTION_MAX = 2000;
    const MAX_IMAGES = 5;

    /** Surplus-GY keeps these for a product that began there; the shop's own are not sent over them. */
    const NOT_FOR_SURPLUS_PRODUCTS = ['upc', 'brand', 'source_category', 'images', 'options', 'status'];

    // ── whether a product can be sold on Surplus-GY ───────────────────────────────────────────────

    /** Why this product is not listed, in the seller's words, or '' when it can be. */
    public static function left_out($product)
    {
        if (! $product) {
            return __('It no longer exists.', 'sgy-connect');
        }
        if ($product->get_status() !== 'publish') {
            return __('It is not published in your shop.', 'sgy-connect');
        }
        if ($product->get_post_password() !== '') {
            return __('It is behind a password in your shop.', 'sgy-connect');
        }
        $choice = SGY_Connect_Link::get($product->get_id(), 'list');
        if ($choice === 'no') {
            return __('You chose not to list it on Surplus-GY.', 'sgy-connect');
        }
        if ($choice !== 'yes' && $product->get_catalog_visibility() === 'hidden') {
            return __('It is hidden in your shop. To list it, choose "Yes" under Surplus-GY in the product.', 'sgy-connect');
        }
        if (! $product->is_type(['simple', 'variable'])) {
            return $product->is_type('external')
                ? __('It is sold on another website.', 'sgy-connect')
                : __('It is a grouped or special kind of product. The products inside it are sent on their own.', 'sgy-connect');
        }
        if ($product->is_type('simple')) {
            if ($product->is_virtual() || $product->is_downloadable()) {
                return __('It is a virtual or downloadable product, so there is nothing to deliver.', 'sgy-connect');
            }

            return self::prices($product) === null ? __('It has no price.', 'sgy-connect') : '';
        }

        $built = SGY_Connect_Variations::rows($product);
        if (! $built['rows']) {
            return $built['left_out'] ? implode(' ', $built['left_out']) : __('None of its variations is for sale.', 'sgy-connect');
        }
        foreach ($built['rows'] as $row) {
            if (! $row['variation']->is_virtual()) {
                return '';
            }
        }

        return __('Its variations are virtual, so there is nothing to deliver.', 'sgy-connect');
    }

    // ── the parts of a product, each compared with what was last sent ─────────────────────────────

    /** @return array<string, mixed> part => its value now */
    public static function parts($product)
    {
        $id = $product->get_id();
        $fromSurplus = SGY_Connect_Link::from_surplus($id);
        $parts = [
            'title'            => trim(wp_strip_all_tags(html_entity_decode($product->get_name(), ENT_QUOTES, 'UTF-8'))),
            'long_description' => self::description($product),
            'sku'              => (string) $product->get_sku(),
            'upc'              => self::barcode($product),
            'brand'            => self::brand($product),
            'source_category'  => self::category_slug($product),
            'images'           => self::images($product),
            'status'           => 1,
        ];

        if (SGY_Connect_Variations::is_variable($product)) {
            $parts['price'] = [];
            $parts['options'] = [];
            foreach (SGY_Connect_Variations::rows($product)['rows'] as $key => $row) {
                $parts['price'][$key] = self::prices($row['variation']);
                $parts['options'][$key] = ['options' => $row['options'], 'sku' => (string) $row['variation']->get_sku('edit'), 'image' => SGY_Connect_Variations::image_of($row['variation'])];
            }
        } else {
            $parts += array_filter(['price' => self::prices($product)]);
        }
        foreach (self::answers($product, ! $fromSurplus) + self::measures($product) as $key => $value) {
            $parts['surplus.' . $key] = $value;
        }

        return $fromSurplus ? array_diff_key($parts, array_flip(self::NOT_FOR_SURPLUS_PRODUCTS)) : $parts;
    }

    public static function print_of($value)
    {
        return md5((string) wp_json_encode($value));
    }

    /** The parts that differ from what Surplus-GY last took. */
    public static function changed($productId, array $parts)
    {
        $sent = (array) SGY_Connect_Link::get($productId, 'sent');
        $out = [];
        foreach ($parts as $name => $value) {
            if (! isset($sent[$name]) || $sent[$name] !== self::print_of($value)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /** Remember parts as taken by Surplus-GY, so they are not sent again until they change here. */
    public static function remember($productId, array $parts, array $names, array $refused = [])
    {
        if (in_array('variations', $refused, true)) {
            $refused = array_merge($refused, ['price', 'options']);
        }
        $sent = array_filter((array) SGY_Connect_Link::get($productId, 'sent'));
        foreach ($names as $name) {
            if (in_array($name, $refused, true)) {
                unset($sent[$name]);
            } elseif (array_key_exists($name, $parts)) {
                $sent[$name] = self::print_of($parts[$name]);
            }
        }
        SGY_Connect_Link::set($productId, 'sent', $sent);
    }

    /**
     * The message for these parts. The count always goes with it, together with the Surplus-GY sales already in it.
     *
     * @param  string[] $names
     * @param  bool     $unchangedPrice  send the price again only so that it follows the day's exchange rate
     */
    public static function row($product, array $parts, array $names, $unchangedPrice = false)
    {
        $id = $product->get_id();
        $row = ['external_id' => (string) $id];
        $withPrice = in_array('price', $names, true) || $unchangedPrice;
        if ($withPrice) {
            $row['currency'] = get_woocommerce_currency();
            if ($unchangedPrice && ! in_array('price', $names, true)) {
                $row['price_unchanged'] = true;
            }
        }
        foreach ($names as $name) {
            if (strpos($name, 'surplus.') === 0) {
                $row['surplus'][substr($name, 8)] = $parts[$name];
            } elseif (! in_array($name, ['price', 'options'], true)) {
                $row[$name] = $parts[$name];
            }
        }

        $variable = SGY_Connect_Variations::is_variable($product);
        $built = $variable ? SGY_Connect_Variations::rows($product) : null;
        list($counts, $row['applied_changes']) = SGY_Connect_Stock::read($id, $variable ? array_map(function ($r) { return $r['variation']; }, $built['rows']) : ['' => $product]);
        if (! $variable) {
            $row['stock'] = $counts[''];

            return $withPrice ? $row + $parts['price'] : $row;
        }

        $withOptions = in_array('options', $names, true);
        if ($withOptions && ! in_array('price', $names, true)) {
            $row['price_unchanged'] = true; // there for an option that is new over there
        }
        $row['variations'] = [];
        $row['variations_complete'] = $built['complete'];
        foreach ($built['rows'] as $key => $r) {
            $line = ['options' => $r['options'], 'stock' => $counts[$key]];
            if ($withPrice || $withOptions) {
                $row['currency'] = get_woocommerce_currency();
                $line += self::prices($r['variation']);
            }
            if ($withOptions && isset($parts['options'][$key])) {
                $line += array_filter(['sku' => $parts['options'][$key]['sku'], 'image' => $parts['options'][$key]['image']]);
            }
            $row['variations'][] = $line;
        }
        if ($withOptions) {
            $row['attributes'] = self::choices_sold($product, $built['rows']);
        }

        return $row;
    }

    /** The counts in a message, to compare two of them. */
    public static function counts_in(array $row)
    {
        return isset($row['variations'])
            ? array_map(function ($v) { return [$v['options'], $v['stock']]; }, $row['variations'])
            : (isset($row['stock']) ? $row['stock'] : null);
    }

    /** The whole product, for its first listing. */
    public static function first_row($product, array $parts)
    {
        $row = self::row($product, $parts, array_keys($parts));
        $row['match_existing'] = true; // a listing with the same stock code is this product, not a second one
        $row += array_filter(['listing' => SGY_Connect_Link::was($product->get_id())]);
        if (SGY_Connect_Variations::is_variable($product)) {
            $row['is_variable'] = true;
        }

        return $row + (isset($row['surplus']) ? $row['surplus'] : []);
    }

    /** The choices with only the values some variation is sold in. */
    private static function choices_sold($product, array $rows)
    {
        $out = [];
        foreach (SGY_Connect_Variations::choices_of($product) as $choice) {
            $used = [];
            foreach ($rows as $row) {
                $used[$row['options'][$choice['name']]] = true;
            }
            $out[] = ['name' => $choice['name'], 'options' => array_values(array_filter($choice['options'], function ($o) use ($used) { return isset($used[$o]); }))];
        }

        return $out;
    }

    // ── each value ────────────────────────────────────────────────────────────────────────────────

    /** What a shopper pays now, or null when there is no price. A sale that has not begun or has ended does not count. */
    public static function prices($product)
    {
        $regular = $product->get_regular_price();
        $regular = $regular === '' ? $product->get_price() : $regular;
        if ((float) $regular <= 0) {
            return null;
        }
        $sale = $product->is_on_sale() ? (string) $product->get_sale_price() : '';
        $tax = self::tax_to_add($product);

        return [
            'price'            => self::money((float) $regular * (1 + $tax / 100)),
            'discounted_price' => $sale !== '' && (float) $sale > 0 && (float) $sale < (float) $regular ? self::money((float) $sale * (1 + $tax / 100)) : null,
        ];
    }

    private static function money($amount)
    {
        return (string) round($amount, max(2, (int) wc_get_price_decimals()));
    }

    /** The shop's own tax on a product, as a percentage. Only a shop in Guyana charges the tax that Surplus-GY shows. */
    private static function shop_tax($product)
    {
        if (! wc_tax_enabled() || WC()->countries->get_base_country() !== 'GY') {
            return null;
        }
        if (! $product->is_taxable()) {
            return 0.0;
        }
        $rate = 0.0;
        foreach (WC_Tax::get_base_tax_rates($product->get_tax_class('unfiltered')) as $line) {
            $rate += (float) $line['rate'];
        }

        return $rate;
    }

    /** A price on Surplus-GY includes tax. A shop that enters its prices without tax adds it at its till, so it is added here. */
    public static function tax_to_add($product)
    {
        $parent = $product->is_type('variation') ? $product->get_parent_id() : $product->get_id();
        if (wc_prices_include_tax() || (int) SGY_Connect_Link::get($parent, 'is_vat_inclusive') === 2) {
            return 0.0;
        }

        return (float) self::shop_tax($product);
    }

    /** The Surplus-GY details: the seller's answer for the product, then the shop's tax settings, then the answers for every product. */
    public static function answers($product, $withDefaults = true)
    {
        $id = $product->get_id();
        $defaults = $withDefaults ? SGY_Connect_Settings::defaults() : [];
        $own = [];
        foreach (['category_id', 'country_of_manufacture', 'product_condition', 'is_pharma', 'is_vat_inclusive', 'vat_percentage'] as $key) {
            $own[$key] = (string) SGY_Connect_Link::get($id, $key);
        }
        $pick = function ($key) use ($own, $defaults) {
            return $own[$key] !== '' ? $own[$key] : (string) (isset($defaults[$key]) ? $defaults[$key] : '');
        };

        $out = [];
        if ((int) $own['category_id'] > 0) {
            $out['category_id'] = (int) $own['category_id'];
        }
        if ($pick('country_of_manufacture') !== '') {
            $out['country_of_manufacture'] = $pick('country_of_manufacture');
        }
        if ((int) $pick('product_condition') > 0) {
            $out['product_condition'] = (int) $pick('product_condition');
        }
        if ($pick('is_pharma') !== '') {
            $out['is_pharma'] = $pick('is_pharma') === 'yes' ? 1 : 0;
        }

        $vat = (int) $own['is_vat_inclusive'];
        $rate = $own['vat_percentage'];
        if (! $vat && $withDefaults) {
            $shop = self::shop_tax($product);
            if ($shop !== null) {
                $vat = $shop >= 1 ? 1 : 2;
                $rate = $shop;
            } else {
                $vat = (int) $pick('is_vat_inclusive');
                $rate = $pick('vat_percentage');
            }
        }
        if ($vat === 2) {
            $out += ['is_vat_inclusive' => 2, 'vat_percentage' => 0];
        } elseif ($vat === 1 && (float) $rate >= 1) {
            $out += ['is_vat_inclusive' => 1, 'vat_percentage' => (float) $rate];
        }

        return $out;
    }

    /** Weight in pounds and size in inches, which is how Surplus-GY prices delivery. Its smallest is 1. */
    public static function measures($product)
    {
        $out = [];
        foreach (['weight' => 'max_weight', 'length' => 'max_length', 'width' => 'max_width', 'height' => 'max_height'] as $ours => $theirs) {
            $get = 'get_' . $ours;
            $value = (float) $product->$get();
            if ($value <= 0 && SGY_Connect_Variations::is_variable($product)) {
                foreach (SGY_Connect_Variations::rows($product)['rows'] as $row) {
                    $value = max($value, (float) $row['variation']->$get());
                }
            }
            if ($value > 0) {
                $out[$theirs] = max(1.0, round($ours === 'weight' ? wc_get_weight($value, 'lbs') : wc_get_dimension($value, 'in'), 2));
            }
        }

        return $out;
    }

    /** The description with its paragraphs, lists and headings, and without what only works inside the shop. */
    public static function description($product)
    {
        $text = $product->get_description() ?: $product->get_short_description();
        $text = preg_replace('/<!--.*?-->/s', '', $text);
        $text = preg_replace('#<(script|style|iframe|form|noscript)\b.*?</\1>#is', '', $text);
        $text = preg_replace('/\[\/?[a-z][a-z0-9_-]*(?:\s[^\]]*)?\/?\]/i', '', strip_shortcodes($text)); // of plugins no longer there
        $text = wp_kses(wpautop($text), ['p' => [], 'br' => [], 'ul' => [], 'ol' => [], 'li' => [], 'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'h2' => [], 'h3' => [], 'h4' => []]);
        $text = trim(preg_replace(['/<(p|h2|h3|h4|li)>(\s|&nbsp;)*<\/\1>/', '/\n\s*\n+/'], ['', "\n"], $text));
        if (mb_strlen($text) <= self::DESCRIPTION_MAX) {
            return $text;
        }

        // Whole blocks for as long as they fit, so that the text ends at a sentence and not inside a tag.
        $kept = '';
        foreach (preg_split('#(?<=</p>|</ul>|</ol>|</h2>|</h3>|</h4>)#', $text) as $block) {
            if (mb_strlen($kept . $block) > self::DESCRIPTION_MAX) {
                break;
            }
            $kept .= $block;
        }
        if (mb_strlen($kept) < self::DESCRIPTION_MAX / 2) {
            $kept = mb_substr(trim(wp_strip_all_tags($text)), 0, self::DESCRIPTION_MAX - 3);
            $kept = preg_replace('/\s+\S*$/u', '', $kept) . '...';
        }

        return trim($kept);
    }

    /**
     * The barcode, or '' when it is not one. Surplus-GY groups the same goods of several sellers by it, so a made-up or
     * mistyped number is left out and the product is sent without it.
     */
    public static function barcode($product)
    {
        $code = trim((string) (method_exists($product, 'get_global_unique_id') ? $product->get_global_unique_id() : $product->get_meta('_global_unique_id')));
        if (! ctype_digit($code) || ! in_array(strlen($code), [8, 12, 13], true)) {
            return '';
        }
        $sum = 0;
        foreach (array_reverse(str_split(substr($code, 0, -1))) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 ? 1 : 3);
        }

        return (10 - $sum % 10) % 10 === (int) substr($code, -1) ? $code : '';
    }

    private static function brand($product)
    {
        foreach (['product_brand', 'pwb-brand', 'yith_product_brand', 'berocket_brand', 'pa_brand'] as $taxonomy) {
            $names = taxonomy_exists($taxonomy) ? wp_get_post_terms($product->get_id(), $taxonomy, ['fields' => 'names']) : [];
            if (! is_wp_error($names) && $names) {
                return html_entity_decode($names[0], ENT_QUOTES, 'UTF-8');
            }
        }
        $own = trim((string) $product->get_attribute('brand'));
        $defaults = SGY_Connect_Settings::defaults();

        return $own !== '' ? trim(strtok($own, '|,')) : (string) (isset($defaults['brand']) ? $defaults['brand'] : '');
    }

    /** The shop category to place the product by: one the seller has matched, the most exact first. */
    private static function category_slug($product)
    {
        $matched = SGY_Connect_Schema::saved_mappings();
        $best = '';
        $depth = -1;
        $terms = array_filter(array_map(function ($id) { return get_term($id, 'product_cat'); }, $product->get_category_ids()), function ($t) { return $t && ! is_wp_error($t); });
        foreach ($terms as $term) {
            $line = array_merge([$term->term_id], get_ancestors($term->term_id, 'product_cat', 'taxonomy'));
            foreach ($line as $i => $termId) {
                $slug = $i ? get_term($termId, 'product_cat')->slug : $term->slug;
                if (! empty($matched[$slug]) && count($line) - $i > $depth) {
                    $best = $slug;
                    $depth = count($line) - $i;
                }
            }
        }

        return $best !== '' || ! $terms ? $best : reset($terms)->slug;
    }

    private static function images($product)
    {
        $ids = array_merge([(int) $product->get_image_id()], array_map('intval', $product->get_gallery_image_ids()));
        if (! array_filter($ids) && SGY_Connect_Variations::is_variable($product)) {
            foreach (SGY_Connect_Variations::rows($product)['rows'] as $row) {
                $ids[] = (int) $row['variation']->get_image_id('edit');
            }
        }
        $urls = array_filter(array_map(function ($id) { return (string) wp_get_attachment_image_url($id, 'full'); }, array_unique(array_filter($ids))));

        return array_slice(array_values($urls), 0, self::MAX_IMAGES);
    }

    /** Small things about a product the seller should know when it is sent. */
    public static function notes($product)
    {
        $notes = SGY_Connect_Variations::is_variable($product) ? SGY_Connect_Variations::rows($product)['left_out'] : [];
        $code = trim((string) (method_exists($product, 'get_global_unique_id') ? $product->get_global_unique_id() : $product->get_meta('_global_unique_id')));
        if ($code !== '' && self::barcode($product) === '') {
            /* translators: %s: the barcode as entered */
            $notes[] = sprintf(__('"%s" is not a valid UPC or EAN, so the barcode was left out.', 'sgy-connect'), $code);
        }

        return $notes;
    }
}
