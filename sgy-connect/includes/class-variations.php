<?php
/**
 * WooCommerce variations and Surplus-GY options, in one place, both directions.
 *
 * A Surplus-GY option is one exact combination ("Size: Large, Colour: Blue") with its own price and count. A WooCommerce
 * variation may leave a choice open ("Any colour"), which here becomes one row for each value of that choice, all
 * reading and moving the same variation's count, exactly as the shop's own page sells it.
 */

defined('ABSPATH') || exit;

class SGY_Connect_Variations
{
    /** Surplus-GY takes no more than this for one product. */
    const MAX_ROWS = 100;
    const MAX_CHOICES = 6;

    /** @var array<int, array> rows of the products read in this request */
    private static $read = [];

    /** Read a product's variations afresh next time: a long-running worker handles the same product more than once. */
    public static function reread($productId)
    {
        unset(self::$read[(int) $productId]);
    }

    public static function is_variable($product)
    {
        return $product && $product->is_type('variable');
    }

    /** The choices a shopper makes, in the shop's own order and words: [['name' => 'Size', 'options' => ['S', 'M']]]. */
    public static function choices_of($product)
    {
        $out = [];
        foreach ($product->get_attributes() as $attribute) {
            if (! is_object($attribute) || ! $attribute->get_variation()) {
                continue; // a specification such as the material, not a choice
            }
            $options = [];
            if ($attribute->is_taxonomy()) {
                foreach ((array) $attribute->get_terms() as $term) {
                    $options[] = $term->name;
                }
            } else {
                $options = array_map('trim', (array) $attribute->get_options());
            }
            $options = array_values(array_filter($options, function ($o) { return $o !== ''; }));
            $name = wc_attribute_label($attribute->get_name(), $product);
            if ($name !== '' && $options) {
                $out[] = ['name' => $name, 'options' => $options];
            }
        }

        return array_slice($out, 0, self::MAX_CHOICES);
    }

    /**
     * Every combination the shop sells, and why any variation is not among them.
     *
     * @return array{rows: array<string, array{options: array, variation: WC_Product_Variation}>, left_out: string[], complete: bool}
     */
    public static function rows($product)
    {
        $id = (int) $product->get_id();
        if (! isset(self::$read[$id])) {
            self::$read = array_slice(self::$read, -20, null, true) + [$id => self::read_rows($product)];
        }

        return self::$read[$id];
    }

    private static function read_rows($product)
    {
        $choices = self::choices_of($product);
        $rows = [];
        $taken = [];
        $noPrice = 0;
        $over = 0;
        $complete = true;

        foreach ($product->get_children() as $childId) {
            $variation = wc_get_product($childId);
            if (! $variation) {
                $complete = false;
                continue;
            }
            if ($variation->get_status() !== 'publish') {
                continue; // switched off in the shop
            }
            $priced = SGY_Connect_Payload::prices($variation) !== null;
            $noPrice += $priced ? 0 : 1;
            foreach (self::combinations($choices, self::options_of($variation, $product)) as $options) {
                $key = self::key($options);
                if (isset($taken[$key])) {
                    continue; // the shop sells the first variation that fits, so that one stands
                }
                $taken[$key] = true;
                if (! $priced) {
                    continue;
                }
                if (count($rows) >= self::MAX_ROWS) {
                    $over++;
                    continue;
                }
                $rows[$key] = ['options' => $options, 'variation' => $variation];
            }
        }

        $leftOut = [];
        if ($noPrice) {
            /* translators: %d: number of variations */
            $leftOut[] = sprintf(_n('%d variation has no price, so it was left out.', '%d variations have no price, so they were left out.', $noPrice, 'sgy-connect'), $noPrice);
        }
        if ($over) {
            /* translators: 1: the most combinations allowed 2: how many were left out */
            $leftOut[] = sprintf(__('Surplus-GY lists up to %1$d combinations for one product, so %2$d were left out.', 'sgy-connect'), self::MAX_ROWS, $over);
        }

        // An option that began on Surplus-GY has its price there, so having none here does not take it off sale.
        $complete = $complete && ! ($noPrice && SGY_Connect_Link::from_surplus($product->get_id()));

        return ['rows' => $rows, 'left_out' => $leftOut, 'complete' => $complete];
    }

    /** Every exact combination a variation stands for. None when it names a value the product no longer offers. */
    private static function combinations(array $choices, array $given)
    {
        $out = [[]];
        foreach ($choices as $choice) {
            $value = isset($given[$choice['name']]) ? $given[$choice['name']] : '';
            $values = $choice['options'];
            if ($value !== '') {
                $values = array_filter($values, function ($option) use ($value) { return self::same($option, $value); });
            }
            $next = [];
            foreach ($out as $so_far) {
                foreach ($values as $option) {
                    $next[] = $so_far + [$choice['name'] => $option];
                    if (count($next) > 5 * self::MAX_ROWS) {
                        break 2; // far more than can be listed; rows() counts what it leaves out
                    }
                }
            }
            $out = $next;
        }

        return $choices ? $out : [];
    }

    private static function same($a, $b)
    {
        return mb_strtolower(trim((string) $a)) === mb_strtolower(trim((string) $b));
    }

    /** One variation's values in the words the shopper reads, '' for a choice it leaves open. */
    public static function options_of($variation, $parent)
    {
        $out = [];
        foreach ((array) $variation->get_attributes() as $key => $value) {
            $value = (string) $value;
            if ($value !== '' && taxonomy_exists($key)) {
                $term = get_term_by('slug', $value, $key);
                $value = $term && ! is_wp_error($term) ? $term->name : $value;
            }
            $label = wc_attribute_label($key, $parent);
            if ($label !== '') {
                $out[$label] = $value;
            }
        }

        return $out;
    }

    /** The variation the shop would sell for these options, or null. */
    public static function find($product, array $options)
    {
        $rows = self::rows($product)['rows'];
        $key = self::key($options);
        if (isset($rows[$key])) {
            return $rows[$key]['variation'];
        }
        // One without a price is not for sale, but it can still hold a count that has to move.
        foreach ($product->get_children() as $childId) {
            $variation = wc_get_product($childId);
            if ($variation && self::key(self::options_of($variation, $product)) === $key) {
                return $variation;
            }
        }

        return null;
    }

    public static function image_of($variation)
    {
        $id = $variation->get_image_id('edit'); // its own picture only: the parent's is not this option's
        $url = $id ? wp_get_attachment_image_url($id, 'full') : '';

        return $url ? $url : '';
    }

    /**
     * Write Surplus-GY's options onto a product that came from there. Variations are updated where they are, never made
     * again, because this shop's orders point at them, and one Surplus-GY no longer has goes out of stock.
     *
     * @param  bool $counts  true only for a product being made now: afterwards each shop's count moves by change
     */
    public static function apply_to_woo($product, array $row, $fxRate, $counts, $prices = true)
    {
        $choices = isset($row['attributes']) ? (array) $row['attributes'] : [];
        $variants = isset($row['variants']) ? (array) $row['variants'] : [];
        if (! $choices || ! $variants) {
            return;
        }

        // Custom attributes: a shop-wide one would change more than this product and could not be undone with it.
        $attributes = [];
        foreach ($choices as $position => $choice) {
            $attribute = new WC_Product_Attribute();
            $attribute->set_name((string) $choice['name']);
            $attribute->set_options(array_values((array) $choice['options']));
            $attribute->set_position((int) $position);
            $attribute->set_visible(true);
            $attribute->set_variation(true);
            $attributes[] = $attribute;
        }
        $product->set_attributes($attributes);
        $product->save();

        $existing = [];
        foreach ($product->get_children() as $childId) {
            $child = wc_get_product($childId);
            if ($child) {
                $existing[self::key(self::options_of($child, $product))] = $child;
            }
        }

        foreach ($variants as $variant) {
            $options = isset($variant['options']) ? (array) $variant['options'] : [];
            if (! $options) {
                continue;
            }
            $key = self::key($options);
            $isNew = ! isset($existing[$key]);
            $variation = $isNew ? new WC_Product_Variation() : $existing[$key];
            unset($existing[$key]);
            $variation->set_parent_id($product->get_id());
            $map = [];
            foreach ($options as $name => $value) {
                $map[sanitize_title((string) $name)] = (string) $value;
            }
            $variation->set_attributes($map);

            if ($isNew || $prices) {
                $taxed = $isNew ? $product : $variation;
                $regular = SGY_Connect_Catalogue::store_price($variant, 'regular_price', $fxRate, $taxed);
                if ($regular !== null) {
                    $sale = SGY_Connect_Catalogue::store_price($variant, 'sale_price', $fxRate, $taxed);
                    $variation->set_regular_price((string) $regular);
                    $variation->set_sale_price($sale === null ? '' : (string) $sale);
                }
            }
            if ($isNew || $counts) {
                SGY_Connect_Catalogue::set_count($variation, isset($variant['stock']) ? (int) $variant['stock'] : 0);
            }
            $variation->save();
            if ($isNew && ! empty($variant['waiting_changes'])) {
                SGY_Connect_Stock::in_count_already($product->get_id(), (array) $variant['waiting_changes']);
            }
        }

        foreach ($existing as $child) {
            if ($child->managing_stock()) {
                $child->set_stock_quantity(0);
            }
            $child->set_stock_status('outofstock');
            $child->save();
        }

        WC_Product_Variable::sync($product->get_id());
        wc_delete_product_transients($product->get_id());
    }

    /** The same for a combination whatever the order of its choices or the case of its words. */
    public static function key(array $options)
    {
        $pairs = [];
        foreach ($options as $name => $value) {
            $name = self::plain($name);
            $value = self::plain($value);
            if ($name !== '' && $value !== '') {
                $pairs[$name] = $value;
            }
        }
        ksort($pairs);
        $out = [];
        foreach ($pairs as $name => $value) {
            $out[] = $name . '=' . $value;
        }

        return implode('|', $out);
    }

    /** Surplus-GY keeps an option without commas and colons, which part one option from the next there. */
    private static function plain($text)
    {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower(str_replace([',', ':'], ['', ' '], (string) $text))));
    }
}
