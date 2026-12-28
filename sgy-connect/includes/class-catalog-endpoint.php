<?php
/**
 * What Surplus-GY asks this shop for when the seller browses it from their Surplus-GY dashboard: a list of its products, and,
 * after bringing some in there, which listing belongs to which product. Signed with the connection's secret, like every
 * request the other way.
 */

defined('ABSPATH') || exit;

class SGY_Connect_Catalog_Endpoint
{
    const ROUTE = 'sgy-connect/v1';
    const PER_PAGE_MAX = 100;
    const IDS_MAX = 100;

    public function register()
    {
        add_action('rest_api_init', function () {
            register_rest_route(self::ROUTE, '/catalog', [
                'methods'             => 'POST',
                'callback'            => [$this, 'handle'],
                'permission_callback' => '__return_true', // authenticated by HMAC below, not WP auth
            ]);
            register_rest_route(self::ROUTE, '/catalog/link', [
                'methods'             => 'POST',
                'callback'            => [$this, 'handle_link'],
                'permission_callback' => '__return_true',
            ]);
        });
    }

    public function handle(WP_REST_Request $request)
    {
        $auth = $this->authenticate($request);
        if ($auth !== true) {
            return $auth; // WP_REST_Response carrying the error
        }

        $body = json_decode($request->get_body(), true);
        if (! is_array($body)) {
            $body = [];
        }

        // Exact-ids fetch (used by "Import selected"): return just those products, so the marketplace never
        // has to trust product data the browser sent, it re-pulls the rows straight from the store.
        $ids = (isset($body['ids']) && is_array($body['ids']))
            ? array_slice(array_values(array_unique(array_map('intval', $body['ids']))), 0, self::IDS_MAX)
            : [];
        if (! empty($ids)) {
            $products = [];
            foreach ($ids as $pid) {
                $row = get_post_type($pid) === 'product' ? $this->row($pid) : null;
                if ($row) {
                    $products[] = $row;
                }
            }

            return new WP_REST_Response([
                'ok'             => true,
                'store_currency' => get_woocommerce_currency(),
                'page'           => 1,
                'per_page'       => count($products),
                'total'          => count($products),
                'last_page'      => 1,
                'categories'     => [],
                'products'       => $products,
            ], 200);
        }

        $page     = max(1, (int) ($body['page'] ?? 1));
        $perPage  = min(self::PER_PAGE_MAX, max(1, (int) ($body['per_page'] ?? 24)));
        $search   = isset($body['search']) ? sanitize_text_field((string) $body['search']) : '';
        $category = (int) ($body['category'] ?? 0);
        $sort     = isset($body['sort']) ? (string) $body['sort'] : 'date_desc';

        $taxQuery = [['taxonomy' => 'product_type', 'field' => 'slug', 'terms' => ['simple', 'variable']]];
        if ($category > 0) {
            $taxQuery[] = ['taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => $category];
        }
        if (count($taxQuery) > 1) {
            $taxQuery['relation'] = 'AND';
        }

        $args = [
            'post_type'      => 'product',
            'post_status'    => 'publish',
            'posts_per_page' => $perPage,
            'paged'          => $page,
            'no_found_rows'  => false,
            'tax_query'      => $taxQuery,
        ];
        if ($search !== '') {
            $args['s'] = $search;
        }
        $this->apply_sort($args, $sort);

        $query = new WP_Query($args);
        $products = [];
        foreach ($query->posts as $post) {
            $row = $this->row((int) $post->ID);
            if ($row) {
                $products[] = $row;
            }
        }

        $total = (int) $query->found_posts;
        $lastPage = $perPage > 0 ? (int) ceil($total / $perPage) : 1;

        return new WP_REST_Response([
            'ok'             => true,
            'store_currency' => get_woocommerce_currency(),
            'page'           => $page,
            'per_page'       => $perPage,
            'total'          => $total,
            'last_page'      => max(1, $lastPage),
            'categories'     => $this->categories(),
            'products'       => $products,
        ], 200);
    }

    /** The seller brought products in from the Surplus-GY side: from now on this shop keeps them in step. */
    public function handle_link(WP_REST_Request $request)
    {
        $auth = $this->authenticate($request);
        if ($auth !== true) {
            return $auth;
        }

        $body = json_decode($request->get_body(), true);
        $links = (is_array($body) && isset($body['links']) && is_array($body['links'])) ? $body['links'] : [];

        $linked = 0;
        foreach (array_slice($links, 0, 500) as $link) {
            $wooId = (int) ($link['external_id'] ?? 0);
            $surplusId = (int) ($link['surplus_product_id'] ?? 0);
            if ($wooId <= 0 || $surplusId <= 0 || get_post_type($wooId) !== 'product') {
                continue;
            }
            SGY_Connect_Link::attach($wooId, $surplusId, SGY_Connect_Link::from_surplus($wooId) ? 'surplus' : 'store');
            SGY_Connect_Link::settle($wooId, [
                'missing_fields' => isset($link['missing_fields']) ? array_map('sanitize_text_field', (array) $link['missing_fields']) : [],
                'approval'       => isset($link['approval']) ? sanitize_text_field((string) $link['approval']) : 'pending',
            ]);
            SGY_Connect_Sync::queue($wooId);
            $linked++;
        }

        return new WP_REST_Response(['ok' => true, 'linked' => $linked], 200);
    }

    /** One product as it would be sent, and what the browse list shows with it. Null for one that cannot be listed. */
    private function row($productId)
    {
        $product = SGY_Connect_Sync::fresh($productId);
        if (SGY_Connect_Payload::left_out($product) !== '') {
            return null;
        }
        $payload = SGY_Connect_Payload::first_row($product, SGY_Connect_Payload::parts($product));

        $names = wp_get_post_terms($productId, 'product_cat', ['fields' => 'names']);
        $payload['category_name'] = (! is_wp_error($names) && ! empty($names)) ? $names[0] : '';

        $thumbId = get_post_thumbnail_id($productId);
        $thumb = $thumbId ? wp_get_attachment_image_url($thumbId, 'woocommerce_thumbnail') : '';
        if (! $thumb && ! empty($payload['images'])) {
            $thumb = $payload['images'][0];
        }
        $payload['thumb'] = $thumb ?: '';

        $surplusId = SGY_Connect_Link::surplus_id($productId);
        $payload['linked'] = $surplusId > 0;
        $payload['surplus_product_id'] = $surplusId;

        return $payload;
    }

    /** The store's product categories (with counts) for the marketplace's filter dropdown. */
    private function categories()
    {
        $terms = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => true]);
        if (is_wp_error($terms)) {
            return [];
        }
        $out = [];
        foreach ($terms as $term) {
            $out[] = ['id' => (int) $term->term_id, 'name' => $term->name, 'count' => (int) $term->count];
        }

        return $out;
    }

    private function apply_sort(array &$args, $sort)
    {
        switch ($sort) {
            case 'date_asc':   $args['orderby'] = 'date';  $args['order'] = 'ASC';  break;
            case 'title_asc':  $args['orderby'] = 'title'; $args['order'] = 'ASC';  break;
            case 'title_desc': $args['orderby'] = 'title'; $args['order'] = 'DESC'; break;
            case 'price_asc':  $args['orderby'] = 'meta_value_num'; $args['meta_key'] = '_price'; $args['order'] = 'ASC';  break;
            case 'price_desc': $args['orderby'] = 'meta_value_num'; $args['meta_key'] = '_price'; $args['order'] = 'DESC'; break;
            case 'date_desc':
            default:           $args['orderby'] = 'date';  $args['order'] = 'DESC'; break;
        }
    }

    /**
     * Verify the request came from Surplus: X-SGY-Key matches our stored key id, the timestamp is within
     * 5 minutes, and HMAC-SHA256("timestamp\nrawBody") with our API secret matches. Mirrors the
     * marketplace's ConnectApiAuth exactly, so both ends are byte-identical.
     *
     * @return true|WP_REST_Response
     */
    private function authenticate(WP_REST_Request $request)
    {
        $secret = (string) get_option('sgy_connect_secret', '');
        $keyId  = (string) get_option('sgy_connect_key_id', '');
        if ($secret === '' || $keyId === '' || ! SGY_Connect_Connection::ready()) {
            return new WP_REST_Response(['ok' => false, 'error' => 'not_connected'], 503);
        }

        $reqKey    = (string) $request->get_header('X-SGY-Key');
        $timestamp = (string) $request->get_header('X-SGY-Timestamp');
        $signature = (string) $request->get_header('X-SGY-Signature');

        if ($reqKey === '' || $timestamp === '' || $signature === '') {
            return new WP_REST_Response(['ok' => false, 'error' => 'missing_auth_headers'], 401);
        }
        if (! hash_equals($keyId, $reqKey)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'unknown_key'], 401);
        }
        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) {
            return new WP_REST_Response(['ok' => false, 'error' => 'bad_timestamp'], 401);
        }

        $expected = hash_hmac('sha256', $timestamp . "\n" . $request->get_body(), $secret);
        if (! hash_equals($expected, $signature)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'bad_signature'], 401);
        }

        return true;
    }
}
