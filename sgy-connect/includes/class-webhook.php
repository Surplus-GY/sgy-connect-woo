<?php
/** What Surplus-GY sends to this shop: a sale, a decision on a product and, for products that began there, its changes. */

if (! defined('ABSPATH')) {
    exit;
}

class SGY_Connect_Webhook
{
    const ROUTE = 'sgy-connect/v1';

    /** Seconds either side of now in which a signature counts. */
    const WINDOW = 300;

    /** wp_options prefix of the signatures already used inside the window. */
    const SEEN_PREFIX = 'sgy_connect_seen_';

    public static function callback_url()
    {
        return rest_url(self::ROUTE . '/events');
    }

    public static function register()
    {
        add_action('rest_api_init', function () {
            register_rest_route(self::ROUTE, '/events', [
                'methods'             => 'POST',
                'callback'            => [__CLASS__, 'handle'],
                'permission_callback' => '__return_true', // the signature is the permission
            ]);
        });
    }

    public static function handle(WP_REST_Request $request)
    {
        $secret = (string) get_option('sgy_connect_webhook_secret', '');
        if ($secret === '' || ! SGY_Connect_Connection::ready()) {
            return new WP_REST_Response(['ok' => false, 'error' => 'not_configured'], 503);
        }

        $raw = $request->get_body();
        $timestamp = (string) $request->get_header('X-SGY-Timestamp');
        $signature = (string) $request->get_header('X-SGY-Signature');
        if (! ctype_digit($timestamp) || $signature === '' || abs(time() - (int) $timestamp) > self::WINDOW) {
            return new WP_REST_Response(['ok' => false, 'error' => 'bad_timestamp'], 401);
        }
        if (! hash_equals(hash_hmac('sha256', $timestamp . "\n" . $raw, $secret), $signature)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'bad_signature'], 401);
        }
        // A copy of a delivery somebody caught is refused. Every real delivery, a repeated one included, is signed afresh.
        $claimed = SGY_Connect_Claim::take(self::SEEN_PREFIX . strtolower($signature), (int) $timestamp);
        if ($claimed === null) {
            return new WP_REST_Response(['ok' => false, 'error' => 'storage_unavailable'], 503);
        }
        if ($claimed === false) {
            return new WP_REST_Response(['ok' => false, 'error' => 'replayed'], 409);
        }

        $body = json_decode($raw, true);
        $event = isset($body['event']) ? (string) $body['event'] : '';
        $data = isset($body['data']) ? (array) $body['data'] : [];
        $correlationId = isset($body['correlation_id']) ? (string) $body['correlation_id'] : '';

        return self::act($event, $data, $correlationId)
            ? new WP_REST_Response(['ok' => true], 200)
            : new WP_REST_Response(['ok' => false, 'error' => 'not_applied'], 500); // Surplus-GY sends it again
    }

    private static function act($event, array $data, $correlationId)
    {
        if ($event === 'order.stock_decrement') {
            return SGY_Connect_Stock::apply($data, $correlationId);
        }
        $productId = (int) (isset($data['external_id']) ? $data['external_id'] : 0);
        if ($event === 'connection.test' || ! $productId || ! SGY_Connect_Link::surplus_id($productId)) {
            return true;
        }

        switch ($event) {
            case 'product.approved':
            case 'product.rejected':
                SGY_Connect_Link::set($productId, 'approval', substr($event, 8));
                if ($event === 'product.approved') {
                    SGY_Connect_Link::set($productId, 'listed', 1);
                }
                SGY_Connect_Logger::log('inbound', $event, 'ok', SGY_Connect_Link::title($productId) . ($event === 'product.approved' ? ' is approved and on sale' : ' was not accepted'), $correlationId);
                break;
            case 'product.fields_missing_changed':
                SGY_Connect_Link::set($productId, 'missing', isset($data['missing_fields']) ? (array) $data['missing_fields'] : []);
                break;
            case 'product.updated':
                $approval = (int) (isset($data['approval_status']) ? $data['approval_status'] : 0);
                $listed = (int) (isset($data['status']) ? $data['status'] : 0);
                SGY_Connect_Link::set($productId, 'approval', $approval === 1 ? 'approved' : ($approval === 0 ? 'pending' : 'rejected'));
                SGY_Connect_Link::set($productId, 'listed', $listed);
                SGY_Connect_Link::set($productId, 'url', $approval === 1 && $listed === 1 && ! empty($data['url']) ? esc_url_raw($data['url']) : '');
                SGY_Connect_Link::set($productId, 'price_paused', empty($data['price_sync_paused']) ? 0 : 1);
                // This shop is in charge of what it sent itself. Only a product that began on Surplus-GY follows it: the
                // queued job sends this shop's own changes first and then takes the present state from the answer.
                if (SGY_Connect_Link::from_surplus($productId)) {
                    SGY_Connect_Sync::queue($productId);
                }
                break;
        }

        return true;
    }
}
