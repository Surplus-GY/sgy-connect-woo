<?php
/**
 * Products that begin on Surplus-GY: bringing them into this shop, and following their changes afterwards.
 *
 * Only what changed on Surplus-GY since the last time is written, so the seller's own work on the shop's copy stays.
 * The count is set once, when the product is made. After that it moves by change (SGY_Connect_Stock).
 */

defined('ABSPATH') || exit;

class SGY_Connect_Catalogue
{
    /** Parts of a Surplus-GY product that this shop follows, and the fields each is made of. */
    const PARTS = [
        'title'       => ['title'],
        'description' => ['long_description'],
        'sku'         => ['sku'],
        'price'       => ['price', 'discounted_price'],
        'category'    => ['category_title'],
        'size'        => ['max_length', 'max_width', 'max_height', 'max_weight'],
        'answers'     => ['category_id', 'country_code', 'is_vat_inclusive', 'vat_percentage', 'is_pharma', 'product_condition'],
        'images'      => ['images'],
    ];

    /** @var SGY_Connect_Client */
    private $client;

    public function __construct(SGY_Connect_Client $client)
    {
        $this->client = $client;
    }

    /** One page of the seller's Surplus-GY products, priced in this shop's currency too. */
    public function fetch($page = 1, $search = '', $category = 0, $sort = 'newest', $perPage = 24)
    {
        $query = ['page' => max(1, (int) $page), 'per_page' => $perPage, 'currency' => get_woocommerce_currency()];
        $query += array_filter(['search' => (string) $search, 'category' => (int) $category, 'sort' => $sort === 'newest' ? '' : (string) $sort]);
        $res = $this->client->get('/catalogue', $query);
        if ($res['ok'] && ! empty($res['data']['fx_rate'])) {
            self::keep_rate((float) $res['data']['fx_rate']);
        }

        return $res;
    }

    private static function keep_rate($rate)
    {
        update_option('sgy_connect_fx_rate', $rate, false);
        update_option('sgy_connect_fx_currency', get_woocommerce_currency(), false);
        update_option('sgy_connect_fx_at', time(), false);
    }

    /** This shop's currency for 1 Guyana dollar. 1 for a shop in Guyana dollars, null when it is not known. */
    public function rate()
    {
        $currency = get_woocommerce_currency();
        if ($currency === 'GYD') {
            return 1.0;
        }
        $known = get_option('sgy_connect_fx_currency') === $currency ? (float) get_option('sgy_connect_fx_rate') : 0.0;
        if ($known <= 0 || time() - (int) get_option('sgy_connect_fx_at') > 6 * HOUR_IN_SECONDS) {
            $res = $this->client->get('/catalogue', ['page' => 1, 'per_page' => 1, 'currency' => $currency]);
            if ($res['ok'] && ! empty($res['data']['fx_rate'])) {
                $known = (float) $res['data']['fx_rate'];
                self::keep_rate($known);
            }
        }

        return $known > 0 ? $known : null;
    }

    // ── bringing a product in ─────────────────────────────────────────────────────────────────────

    /**
     * @return array{result: string, woo_id: int, message: string, link: array|null} link: what to tell Surplus-GY
     */
    public function bring_in(array $row)
    {
        $surplusId = (int) (isset($row['surplus_product_id']) ? $row['surplus_product_id'] : 0);
        $say = function ($result, $id = 0, $message = '', $link = null) { return ['result' => $result, 'woo_id' => (int) $id, 'message' => $message, 'link' => $link]; };
        if ($surplusId <= 0) {
            return $say('error', 0, __('This product could not be read.', 'sgy-connect'));
        }
        if (! empty($row['is_bundle']) || ! empty($row['is_custom']) || ! empty($row['is_digital'])) {
            return $say('skipped', 0, __('Bundles, digital and made-to-order products cannot be brought into WooCommerce.', 'sgy-connect'));
        }

        $id = self::find($surplusId);
        $link = ['surplus_product_id' => $surplusId, 'external_id' => (string) $id];
        if ($id && ! SGY_Connect_Link::from_surplus($id) && SGY_Connect_Link::get($id, 'to_link') !== '') {
            return $say('matched', $id, '', $link + ['matched' => true]);
        }
        if ($id && ! SGY_Connect_Link::from_surplus($id)) {
            return $say('skipped', $id, __('It is in your shop already.', 'sgy-connect'));
        }
        if ($id && get_post_status($id) === 'trash') {
            return $say('skipped', $id, __('It is in your shop\'s bin. Restore it or delete it for good first.', 'sgy-connect'));
        }
        if ($id && SGY_Connect_Link::get($id, 'to_link') !== '') {
            return $say('created', $id, '', $link);
        }
        if ($id) {
            // Here already and linked: everything is taken afresh, through the same road as any later change.
            delete_post_meta($id, '_sgy_received');
            SGY_Connect_Sync::push($id);

            return $say('updated', $id, (string) SGY_Connect_Link::get($id, 'error'));
        }
        $rate = $this->rate();
        if ($rate === null) {
            return $say('error', 0, __('The exchange rate could not be read, so nothing was priced. Try again in a few minutes.', 'sgy-connect'));
        }
        $withOptions = (int) (isset($row['product_type']) ? $row['product_type'] : 1) === 2 && ! empty($row['variants']) && ! empty($row['attributes']);

        // The shop sells this already under the same stock code: the two are tied together and neither is rewritten.
        $same = ! empty($row['sku']) ? (int) wc_get_product_id_by_sku((string) $row['sku']) : 0;
        if ($same) {
            $product = wc_get_product($same);
            if (! $product || $product->is_type('variation') || SGY_Connect_Link::surplus_id($same) || $product->is_type('variable') !== $withOptions) {
                /* translators: %s: stock code */
                return $say('skipped', $same, sprintf(__('Another product in your shop uses the stock code %s.', 'sgy-connect'), $row['sku']));
            }
            SGY_Connect_Link::attach($same, $surplusId, 'store');
            SGY_Connect_Link::settle($same, self::standing_of($row) + ['price_sync_paused' => true]);
            SGY_Connect_Link::set($same, 'matched', 1);
            SGY_Connect_Link::set($same, 'to_link', 'matched');
            $parts = SGY_Connect_Payload::parts($product);
            SGY_Connect_Payload::remember($same, $parts, array_keys($parts));
            return $say('matched', $same, '', ['surplus_product_id' => $surplusId, 'external_id' => (string) $same, 'matched' => true]);
        }

        try {
            $id = SGY_Connect_Sync::without_push(function () use ($row, $rate, $withOptions) {
                return $this->write($withOptions ? new WC_Product_Variable() : new WC_Product_Simple(), $row, array_keys(self::PARTS), $rate, $withOptions, true);
            });
        } catch (Throwable $e) {
            return $say('error', 0, $e->getMessage());
        }

        return $say('created', $id, '', ['surplus_product_id' => $surplusId, 'external_id' => (string) $id]);
    }

    /** Bring one product in and tell Surplus-GY which one it is here. */
    public function bring_in_and_link(array $row)
    {
        $out = $this->bring_in($row);
        if ($out['link'] && ! $this->link([$out['link']])) {
            $out['message'] = __('It is in your shop, but Surplus-GY could not be told. Bring it in again to finish.', 'sgy-connect');
        }

        return $out;
    }

    /**
     * Tell Surplus-GY which products these are here. From then on it keeps every sale for this shop, and it answers with
     * its stock at that moment: whatever was sold since the count was copied is made good.
     */
    public function link(array $links)
    {
        if (! $links) {
            return true;
        }
        $res = $this->client->post('/catalogue/link-batch', ['links' => array_values($links)]);
        SGY_Connect_Connection::note($res);
        if (! $res['ok']) {
            return false;
        }
        $stock = isset($res['data']['stock']) ? (array) $res['data']['stock'] : [];
        foreach ($links as $link) {
            $id = (int) $link['external_id'];
            $copied = SGY_Connect_Link::get($id, 'to_link');
            if (! isset($stock[$link['surplus_product_id']])) {
                SGY_Connect_Link::forget($id); // deleted on Surplus-GY meanwhile
                continue;
            }
            if (is_array($copied)) {
                SGY_Connect_Stock::catch_up($id, $copied, (array) $stock[$link['surplus_product_id']]);
            }
            delete_post_meta($id, '_sgy_to_link');
            SGY_Connect_Sync::queue($id); // what changed here meanwhile, the count included
        }

        return true;
    }

    /** Finish a link that Surplus-GY has not heard of yet. @return bool false when it still has not */
    public static function finish_link($productId)
    {
        if (SGY_Connect_Link::get($productId, 'to_link') === '') {
            return true;
        }
        $link = ['surplus_product_id' => SGY_Connect_Link::surplus_id($productId), 'external_id' => (string) $productId];

        return ( new self(new SGY_Connect_Client()) )->link([$link + (SGY_Connect_Link::from_surplus($productId) ? [] : ['matched' => true])]);
    }

    /**
     * A product that began on Surplus-GY, as it is there now.
     *
     * @param  string[] $justSent  parts this shop sent in the same exchange: Surplus-GY's figure is this shop's own, turned
     *                             into its currency and units and back, so it is not written over what the seller typed
     */
    public function follow($productId, array $row, array $justSent = [], $correlationId = '')
    {
        $product = SGY_Connect_Sync::fresh($productId);
        if (! $product || $product->get_status() === 'trash') {
            return;
        }
        $received = array_filter((array) SGY_Connect_Link::get($productId, 'received'));
        $own = $this->parts_of($justSent, $product, $row);
        $names = [];
        foreach (self::prints($row) as $name => $print) {
            if (in_array($name, $own, true)) {
                $received[$name] = $print;
            } elseif (! isset($received[$name]) || $received[$name] !== $print) {
                $names[] = $name;
            }
        }
        if ($own) {
            SGY_Connect_Link::set($productId, 'received', $received);
        }
        if (! $names) {
            return;
        }
        $rate = $this->rate();
        if ($rate === null) {
            $names = array_diff($names, ['price', 'options']);
        }
        try {
            SGY_Connect_Sync::without_push(function () use ($product, $row, $names, $rate) {
                $this->write($product, $row, $names, $rate, $product->is_type('variable'), false);
            });
            SGY_Connect_Logger::log('inbound', 'product.updated', 'ok', $product->get_name() . ': ' . implode(', ', $names) . ' taken from Surplus-GY', $correlationId);
        } catch (Throwable $e) {
            SGY_Connect_Logger::log('inbound', 'product.updated', 'error', $product->get_name() . ': ' . $e->getMessage(), $correlationId);
        }
    }

    /** The names above for parts of a message. A size that is new on Surplus-GY is taken even when prices were just sent. */
    private function parts_of(array $sent, $product, array $row)
    {
        $out = [];
        foreach ($sent as $name) {
            $map = ['title' => 'title', 'long_description' => 'description', 'sku' => 'sku', 'price' => 'price', 'options' => 'options'];
            $out[] = isset($map[$name]) ? $map[$name] : (strpos($name, 'surplus.max_') === 0 ? 'size' : (strpos($name, 'surplus.') === 0 ? 'answers' : ''));
        }
        if (array_intersect(['price', 'options'], $out) && ! empty($row['variants'])) {
            $out[] = 'options';
            foreach ($row['variants'] as $variant) {
                if (! SGY_Connect_Variations::find($product, (array) $variant['options'])) {
                    return array_diff($out, ['options']);
                }
            }
        }

        return array_unique(array_filter($out));
    }

    /** Write some parts of a Surplus-GY product onto the shop's product. @return int its id */
    private function write($product, array $row, array $names, $rate, $withOptions, $isNew)
    {
        $has = function ($name) use ($names, $isNew) { return $isNew || in_array($name, $names, true); };
        if ($has('title')) {
            $product->set_name(sanitize_text_field((string) $row['title']));
        }
        if ($has('description')) {
            $product->set_description(wp_kses_post((string) (isset($row['long_description']) ? $row['long_description'] : '')));
        }
        if ($has('sku') && ! empty($row['sku'])) {
            $holder = (int) wc_get_product_id_by_sku((string) $row['sku']);
            if (! $holder || $holder === (int) $product->get_id()) {
                $product->set_sku((string) $row['sku']);
            }
        }
        if ($isNew && wc_tax_enabled() && WC()->countries->get_base_country() === 'GY' && (int) (isset($row['is_vat_inclusive']) ? $row['is_vat_inclusive'] : 0) === 2) {
            $product->set_tax_status('none'); // no VAT on it, so the till must not add any
        }
        if (! $isNew && $has('answers')) {
            self::write_answers($product->get_id(), $row); // before the price, which depends on them
        }
        if (! $withOptions && $has('price')) {
            $regular = self::store_price($row, 'price', $rate, $product);
            if ($regular !== null) {
                $sale = self::store_price($row, 'discounted_price', $rate, $product);
                $product->set_regular_price((string) $regular);
                $product->set_sale_price($sale === null ? '' : (string) $sale);
            }
        }
        if ($has('size')) {
            foreach (['max_length' => 'length', 'max_width' => 'width', 'max_height' => 'height', 'max_weight' => 'weight'] as $theirs => $ours) {
                if (! empty($row[$theirs])) {
                    $set = 'set_' . $ours;
                    $product->$set((string) round($ours === 'weight'
                        ? wc_get_weight((float) $row[$theirs], get_option('woocommerce_weight_unit'), 'lbs')
                        : wc_get_dimension((float) $row[$theirs], get_option('woocommerce_dimension_unit'), 'in'), 3));
                }
            }
        }
        if ($has('category') && ! empty($row['category_title'])) {
            $term = self::ensure_category((string) $row['category_title']);
            if ($term) {
                $product->set_category_ids($isNew ? [$term] : array_unique(array_merge($product->get_category_ids(), [$term])));
            }
        }
        if ($isNew) {
            $withOptions ? $product->set_manage_stock(false) : self::set_count($product, (int) (isset($row['stock']) ? $row['stock'] : 0));
            $product->set_status((int) (isset($row['status']) ? $row['status'] : 0) === 1 ? 'publish' : 'draft');
        }
        $id = (int) $product->save();
        if (! $id) {
            throw new RuntimeException(__('WooCommerce did not save the product.', 'sgy-connect'));
        }
        if ($isNew) {
            SGY_Connect_Link::attach($id, $row['surplus_product_id'], 'surplus');
            SGY_Connect_Link::set($id, 'to_link', ['total' => (int) (isset($row['stock']) ? $row['stock'] : 0), 'options' => array_map(function ($v) {
                return ['options' => (array) $v['options'], 'stock' => (int) $v['stock']];
            }, $withOptions ? (array) $row['variants'] : [])]);
            self::write_answers($id, $row);
        }
        if ($withOptions && ($isNew || array_intersect(['options', 'price'], $names))) {
            SGY_Connect_Variations::apply_to_woo(wc_get_product($id), $row, $rate, $isNew, $rate !== null);
        }
        if ($has('images') && ! empty($row['images'])) {
            $this->write_images($id, (array) $row['images']);
        }

        SGY_Connect_Link::settle($id, self::standing_of($row));
        $received = $isNew ? [] : array_filter((array) SGY_Connect_Link::get($id, 'received'));
        $prints = self::prints($row);
        SGY_Connect_Link::set($id, 'received', $isNew ? $prints : array_intersect_key($prints, array_flip($names)) + $received);

        // What was just taken from Surplus-GY is not news to it.
        $parts = SGY_Connect_Payload::parts(SGY_Connect_Sync::fresh($id));
        $taken = ['title' => 'title', 'description' => 'long_description', 'sku' => 'sku', 'price' => 'price', 'options' => 'price'];
        $sent = $isNew ? array_keys($parts) : array_values(array_intersect_key($taken, array_flip($names)));
        foreach (array_keys($parts) as $part) {
            if (strpos($part, 'surplus.') === 0 && $has(strpos($part, 'surplus.max_') === 0 ? 'size' : 'answers')) {
                $sent[] = $part;
            }
        }
        SGY_Connect_Payload::remember($id, $parts, $sent);

        return $id;
    }

    private static function write_answers($id, array $row)
    {
        foreach (['category_id' => 'category_id', 'country_of_manufacture' => 'country_code', 'is_vat_inclusive' => 'is_vat_inclusive', 'vat_percentage' => 'vat_percentage', 'product_condition' => 'product_condition'] as $ours => $theirs) {
            SGY_Connect_Link::set($id, $ours, isset($row[$theirs]) ? (string) $row[$theirs] : '');
        }
        SGY_Connect_Link::set($id, 'is_pharma', empty($row['is_pharma']) ? 'no' : 'yes');
    }

    private static function standing_of(array $row)
    {
        $approval = (int) (isset($row['approval_status']) ? $row['approval_status'] : 0);
        $listed = (int) (isset($row['status']) ? $row['status'] : 0);

        return [
            'approval' => $approval === 1 ? 'approved' : ($approval === 0 ? 'pending' : 'rejected'),
            'status'   => $listed,
            'url'      => $approval === 1 && $listed === 1 && ! empty($row['url']) ? esc_url_raw($row['url']) : '',
        ];
    }

    /** @return array<string, string> part => print of its present value on Surplus-GY */
    private static function prints(array $row)
    {
        $out = [];
        foreach (self::PARTS as $name => $fields) {
            $out[$name] = SGY_Connect_Payload::print_of(array_map(function ($f) use ($row) { return isset($row[$f]) ? $row[$f] : null; }, $fields));
        }
        if (! empty($row['variants'])) {
            $out['options'] = SGY_Connect_Payload::print_of([
                isset($row['attributes']) ? $row['attributes'] : null,
                array_map(function ($v) { return [$v['options'], $v['regular_price'], $v['sale_price']]; }, $row['variants']),
            ]);
        }

        return $out;
    }

    // ── helpers ───────────────────────────────────────────────────────────────────────────────────

    /**
     * A Surplus-GY price as this shop writes it, or null when there is none: in its currency and, where the shop adds tax
     * at its till, without that tax. Whole Guyana dollars stay whole.
     */
    public static function store_price(array $row, $key, $rate, $product)
    {
        $price = isset($row[$key . '_converted']) ? (float) $row[$key . '_converted']
            : ($rate !== null && isset($row[$key]) ? round((float) $row[$key] * $rate, 2) : 0.0);
        $tax = SGY_Connect_Payload::tax_to_add($product);

        return $price > 0 ? ($tax > 0 ? round($price / (1 + $tax / 100), 4) : $price) : null;
    }

    public static function set_count($product, $count)
    {
        $counted = $count < SGY_Connect_Payload::UNLIMITED_FROM;
        $product->set_manage_stock($counted);
        if ($counted) {
            $product->set_stock_quantity($count);
        }
        $product->set_stock_status($count > 0 ? 'instock' : 'outofstock');
    }

    /** The shop's product for a Surplus-GY listing, one in the bin included. */
    public static function find($surplusId)
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_sgy_product_id' AND m.meta_value = %s WHERE p.post_type = 'product' ORDER BY (p.post_status = 'trash'), p.ID",
            (string) (int) $surplusId
        ));
        foreach ($ids as $id) {
            if (SGY_Connect_Link::surplus_id((int) $id)) {
                return (int) $id;
            }
        }

        return 0;
    }

    private static function ensure_category($name)
    {
        $name = trim($name);
        $term = get_term_by('name', $name, 'product_cat');
        if ($term) {
            return (int) $term->term_id;
        }
        $made = wp_insert_term($name, 'product_cat');

        return is_wp_error($made) ? (int) $made->get_error_data('term_exists') : (int) $made['term_id'];
    }

    /** The listing's pictures in the listing's order, then whatever the seller added here. */
    private function write_images($productId, array $urls)
    {
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $known = array_filter((array) SGY_Connect_Link::get($productId, 'image_map'));
        $now = [];
        foreach (array_slice($urls, 0, SGY_Connect_Payload::MAX_IMAGES) as $url) {
            $url = esc_url_raw($url);
            $id = isset($known[$url]) && wp_attachment_is_image($known[$url]) ? (int) $known[$url] : media_sideload_image($url, $productId, null, 'id');
            if ($url && ! is_wp_error($id)) {
                $now[$url] = (int) $id;
            }
        }
        if (! $now) {
            return;
        }
        $product = wc_get_product($productId);
        $own = array_diff(array_filter(array_merge([(int) $product->get_image_id()], $product->get_gallery_image_ids())), $known, $now);
        $all = array_merge(array_values($now), array_values($own));
        $product->set_image_id(array_shift($all));
        $product->set_gallery_image_ids($all);
        $product->save();
        SGY_Connect_Link::set($productId, 'image_map', $now);
    }
}
