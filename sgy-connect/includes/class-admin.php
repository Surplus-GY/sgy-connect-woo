<?php
/** The Surplus-GY screens in wp-admin and the requests they make. */

if (! defined('ABSPATH')) {
    exit;
}

class SGY_Connect_Admin
{
    const PAGES = ['sgy-connect' => 'overview', 'sgy-connect-send' => 'send', 'sgy-connect-import' => 'import', 'sgy-connect-settings' => 'settings', 'sgy-connect-activity' => 'activity'];

    public function register()
    {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_action('admin_notices', [$this, 'notices']);
        add_filter('plugin_action_links_' . SGY_CONNECT_BASENAME, [$this, 'plugin_links']);
        foreach (['connect', 'disconnect', 'reconnect', 'copy', 'moved', 'mappings', 'send_start', 'send_progress', 'send_stop', 'send_resume', 'check_all', 'fetch', 'bring_in', 'all_start', 'all_progress', 'all_stop'] as $name) {
            add_action('wp_ajax_sgy_connect_' . $name, function () use ($name) {
                if (! current_user_can('manage_woocommerce') || ! check_ajax_referer('sgy_connect', 'nonce', false)) {
                    wp_send_json_error(['message' => __('Your sign-in has expired. Reload the page.', 'sgy-connect')], 403);
                }
                $this->{'ajax_' . $name}();
            });
        }
    }

    public function menu()
    {
        add_menu_page(__('Surplus-GY', 'sgy-connect'), __('Surplus-GY', 'sgy-connect'), 'manage_woocommerce', 'sgy-connect', [$this, 'render'], 'dashicons-store', 56);
        $titles = [
            'overview' => __('Overview', 'sgy-connect'), 'send' => __('Send to Surplus-GY', 'sgy-connect'), 'import' => __('Bring in from Surplus-GY', 'sgy-connect'),
            'settings' => __('Settings', 'sgy-connect'), 'activity' => __('Activity', 'sgy-connect'),
        ];
        foreach (self::PAGES as $slug => $view) {
            add_submenu_page('sgy-connect', $titles[$view], $titles[$view], 'manage_woocommerce', $slug, [$this, 'render']);
        }
    }

    public static function url($view, array $args = [])
    {
        return add_query_arg($args, admin_url('admin.php?page=' . array_search($view, self::PAGES, true)));
    }

    public function plugin_links($links)
    {
        return array_merge(['<a href="' . esc_url(self::url('settings')) . '">' . esc_html__('Settings', 'sgy-connect') . '</a>'], (array) $links);
    }

    private static function current()
    {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';

        return isset(self::PAGES[$page]) ? self::PAGES[$page] : '';
    }

    public function register_settings()
    {
        register_setting('sgy_connect_answers', SGY_Connect_Settings::DEFAULTS, ['sanitize_callback' => ['SGY_Connect_Settings', 'clean_defaults'], 'default' => []]);
        register_setting('sgy_connect_answers', SGY_Connect_Settings::AUTO_SEND, ['sanitize_callback' => function ($v) { return $v === 'yes' ? 'yes' : 'no'; }]);
        add_filter('option_page_capability_sgy_connect_answers', function () { return 'manage_woocommerce'; });
        // A new answer goes to every product that has none of its own. WordPress reports the first save as an added option.
        $send = function () {
            if (SGY_Connect_Connection::ready()) {
                SGY_Connect_Sync::start_check('night');
            }
        };
        add_action('add_option_' . SGY_Connect_Settings::DEFAULTS, $send);
        add_action('update_option_' . SGY_Connect_Settings::DEFAULTS, $send);
    }

    public function assets()
    {
        $view = self::current();
        $screen = get_current_screen();
        if ($view === '' && ! ($screen && $screen->post_type === 'product')) {
            return;
        }
        wp_enqueue_style('sgy-connect', SGY_CONNECT_URL . 'assets/admin.css', [], SGY_CONNECT_VERSION);
        if ($view === '') {
            return;
        }
        wp_enqueue_script('sgy-connect', SGY_CONNECT_URL . 'assets/admin.js', [], SGY_CONNECT_VERSION, true);
        wp_localize_script('sgy-connect', 'SGYConnect', [
            'url'   => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('sgy_connect'),
            'say'   => [
                'offline'    => __('The request did not go through. Check your internet connection and try again.', 'sgy-connect'),
                'connecting' => __('Connecting…', 'sgy-connect'),
                'saved'      => __('Saved', 'sgy-connect'),
                'disconnect' => __('Disconnect this shop? Your listings stay on Surplus-GY, but prices, details and stock are no longer kept in step.', 'sgy-connect'),
                'progress'   => __('%1$s of %2$s products', 'sgy-connect'),
                'sent'       => __('%1$s sent for the first time, %2$s brought up to date, %3$s matched to a listing you had, %4$s left out, %5$s failed.', 'sgy-connect'),
                'brought'    => __('%1$s brought in, %2$s matched to a product you had, %3$s passed over, %4$s failed.', 'sgy-connect'),
                'stopped'    => __('Stopped.', 'sgy-connect'),
                'none'       => __('No products found.', 'sgy-connect'),
                'bring'      => __('Bring in', 'sgy-connect'),
                'again'      => __('Take everything again', 'sgy-connect'),
                'here'       => __('In your shop', 'sgy-connect'),
                'busy'       => __('Bringing in…', 'sgy-connect'),
                'done'       => __('Done', 'sgy-connect'),
                'stock'      => __('%s in stock', 'sgy-connect'),
                'always'     => __('Always in stock', 'sgy-connect'),
                'page'       => __('Page %1$s of %2$s', 'sgy-connect'),
                'previous'   => __('Previous', 'sgy-connect'),
                'next'       => __('Next', 'sgy-connect'),
                'choose'     => __('Choose %s', 'sgy-connect'),
                'chosen'     => __('Bring in %s chosen', 'sgy-connect'),
                'bringAll'   => __('Bring every product you sell on Surplus-GY into this shop? It runs in the background, so you can leave the page.', 'sgy-connect'),
            ],
        ]);
    }

    public function render()
    {
        $view = self::current();
        if (! current_user_can('manage_woocommerce') || $view === '') {
            return;
        }
        $client = new SGY_Connect_Client();
        $connected = $client->is_configured();
        if (! $connected && $view !== 'activity') {
            $view = 'settings';
        }
        echo '<div class="wrap sgy">';
        include SGY_CONNECT_DIR . 'views/header.php';
        include SGY_CONNECT_DIR . 'views/' . $view . '.php';
        echo '</div>';
    }

    /** What stops the connection, on every screen of the shop's own admin until it is solved. */
    public function notices()
    {
        if (! current_user_can('manage_woocommerce') || ! ( new SGY_Connect_Client() )->is_configured()) {
            return;
        }
        if (SGY_Connect_Connection::is_copy()) {
            include SGY_CONNECT_DIR . 'views/copy-notice.php';

            return;
        }
        $problem = (array) get_option('sgy_connect_problem', []);
        if (! empty($problem['message'])) {
            echo '<div class="notice notice-error"><p><strong>' . esc_html__('Surplus-GY is not being kept in step.', 'sgy-connect') . '</strong> ' . esc_html($problem['message'])
                . ' <a href="' . esc_url(self::url('settings')) . '">' . esc_html__('Open settings', 'sgy-connect') . '</a></p></div>';
        }
    }

    // ── requests ──────────────────────────────────────────────────────────────────────────────────

    private static function text($key)
    {
        return isset($_POST[$key]) && is_scalar($_POST[$key]) ? trim(sanitize_text_field(wp_unslash($_POST[$key]))) : ''; // the nonce is checked in register()
    }

    private function ajax_connect()
    {
        $secret = self::text('secret');
        $out = SGY_Connect_Connection::connect(self::text('key'), $secret !== '' ? $secret : (string) get_option('sgy_connect_secret', ''));
        $out['ok'] ? wp_send_json_success($out) : wp_send_json_error($out);
    }

    private function ajax_disconnect()
    {
        SGY_Connect_Connection::disconnect();
        wp_send_json_success();
    }

    private function ajax_reconnect()
    {
        $out = SGY_Connect_Connection::connect((string) get_option('sgy_connect_key_id', ''), (string) get_option('sgy_connect_secret', ''));
        $out['ok'] ? wp_send_json_success($out) : wp_send_json_error($out);
    }

    private function ajax_copy()
    {
        SGY_Connect_Connection::release_copy();
        wp_send_json_success();
    }

    private function ajax_moved()
    {
        SGY_Connect_Connection::move_here();
        wp_send_json_success();
    }

    private function ajax_mappings()
    {
        $clean = [];
        foreach (isset($_POST['mappings']) && is_array($_POST['mappings']) ? wp_unslash($_POST['mappings']) : [] as $slug => $category) {
            if ((int) $category > 0) {
                $clean[sanitize_text_field((string) $slug)] = (int) $category;
            }
        }
        $res = ( new SGY_Connect_Client() )->put('/mappings/categories', ['category_mappings' => $clean ?: (object) []]);
        SGY_Connect_Schema::flush();
        if (! $res['ok']) {
            wp_send_json_error(['message' => SGY_Connect_Connection::explain($res)]);
        }
        if (SGY_Connect_Link::totals()['details']) {
            SGY_Connect_Sync::start_check('night'); // products that were waiting for a category
        }
        wp_send_json_success();
    }

    private function ajax_send_start()
    {
        SGY_Connect_Sender::start();
        wp_send_json_success(SGY_Connect_Sender::job());
    }

    private function ajax_send_progress()
    {
        wp_send_json_success(SGY_Connect_Sender::progress());
    }

    private function ajax_send_stop()
    {
        SGY_Connect_Sender::stop();
        wp_send_json_success(SGY_Connect_Sender::job());
    }

    private function ajax_send_resume()
    {
        SGY_Connect_Sender::resume();
        wp_send_json_success(SGY_Connect_Sender::job());
    }

    private function ajax_check_all()
    {
        SGY_Connect_Stock::collect();
        SGY_Connect_Sync::start_check('all');
        wp_send_json_success();
    }

    private function ajax_fetch()
    {
        $res = ( new SGY_Connect_Catalogue(new SGY_Connect_Client()) )->fetch((int) self::text('page'), self::text('search'), (int) self::text('category'), self::text('sort'));
        if (! $res['ok']) {
            wp_send_json_error(['message' => SGY_Connect_Connection::explain($res)]);
        }
        foreach ($res['data']['products'] as &$row) {
            $row['here'] = SGY_Connect_Catalogue::find((int) $row['surplus_product_id']);
            $row['from_here'] = $row['here'] && ! SGY_Connect_Link::from_surplus($row['here']);
        }
        unset($row);
        wp_send_json_success($res['data']);
    }

    /** The row the seller sees in the list, which their own signed-in browser sends back. */
    private function ajax_bring_in()
    {
        $row = json_decode(isset($_POST['row']) ? (string) wp_unslash($_POST['row']) : '', true);
        if (! is_array($row) || empty($row['surplus_product_id'])) {
            wp_send_json_error(['message' => __('This product could not be read.', 'sgy-connect')]);
        }
        $out = ( new SGY_Connect_Catalogue(new SGY_Connect_Client()) )->bring_in_and_link($row);
        $out['result'] === 'error' ? wp_send_json_error($out) : wp_send_json_success($out);
    }

    private function ajax_all_start()
    {
        SGY_Connect_Bulk::start();
        wp_send_json_success(SGY_Connect_Bulk::job());
    }

    private function ajax_all_progress()
    {
        wp_send_json_success(SGY_Connect_Bulk::progress());
    }

    private function ajax_all_stop()
    {
        SGY_Connect_Bulk::stop();
        wp_send_json_success(SGY_Connect_Bulk::job());
    }
}
