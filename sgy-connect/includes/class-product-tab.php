<?php
/** Surplus-GY inside a product and in the list of products. */

if (! defined('ABSPATH')) {
    exit;
}

class SGY_Connect_Product_Tab
{
    public function register()
    {
        add_filter('woocommerce_product_data_tabs', [$this, 'tab']);
        add_action('woocommerce_product_data_panels', [$this, 'panel']);
        add_action('woocommerce_process_product_meta', [$this, 'save'], 20);

        add_filter('manage_edit-product_columns', function ($columns) { return $columns + ['sgy' => __('Surplus-GY', 'sgy-connect')]; });
        add_action('manage_product_posts_custom_column', [$this, 'column'], 10, 2);
        add_filter('bulk_actions-edit-product', [$this, 'bulk_actions']);
        add_filter('handle_bulk_actions-edit-product', [$this, 'bulk'], 10, 3);
        add_action('admin_notices', [$this, 'bulk_notice']);
        add_action('pre_get_posts', [$this, 'filter_list']);
    }

    public function tab($tabs)
    {
        $tabs['sgy'] = ['label' => __('Surplus-GY', 'sgy-connect'), 'target' => 'sgy_product_data', 'class' => [], 'priority' => 75];

        return $tabs;
    }

    public function panel()
    {
        global $post;
        $id = (int) $post->ID;
        echo '<div id="sgy_product_data" class="panel woocommerce_options_panel hidden">';
        if (! ( new SGY_Connect_Client() )->is_configured()) {
            echo '<p class="form-field">' . wp_kses_post(sprintf(__('This shop is not connected to Surplus-GY. <a href="%s">Connect it</a>.', 'sgy-connect'), esc_url(SGY_Connect_Admin::url('settings')))) . '</p></div>';

            return;
        }

        $this->standing($id);
        $fromSurplus = SGY_Connect_Link::from_surplus($id);
        $defaults = $fromSurplus ? [] : SGY_Connect_Settings::defaults();
        $usual = function ($key, array $words) use ($defaults) {
            $value = isset($defaults[$key]) ? (string) $defaults[$key] : '';

            /* translators: %s: the answer given for every product */
            return ['' => isset($words[$value]) ? sprintf(__('As every product: %s', 'sgy-connect'), $words[$value]) : __('Not answered', 'sgy-connect')] + $words;
        };

        echo '<div class="options_group">';
        if (! $fromSurplus) {
            woocommerce_wp_select([
                'id' => '_sgy_list', 'label' => __('List on Surplus-GY', 'sgy-connect'), 'value' => (string) SGY_Connect_Link::get($id, 'list'),
                'options' => ['' => __('Yes, unless it is hidden in the shop', 'sgy-connect'), 'yes' => __('Yes', 'sgy-connect'), 'no' => __('No', 'sgy-connect')],
            ]);
        }
        $categories = array_column(SGY_Connect_Schema::categories(), 'title', 'id');
        asort($categories);
        woocommerce_wp_select(['id' => '_sgy_category_id', 'label' => __('Category', 'sgy-connect'), 'value' => (string) SGY_Connect_Link::get($id, 'category_id'), 'options' => ['' => __('The one matched to its shop category', 'sgy-connect')] + $categories]);
        woocommerce_wp_select(['id' => '_sgy_country_of_manufacture', 'label' => __('Made in', 'sgy-connect'), 'value' => (string) SGY_Connect_Link::get($id, 'country_of_manufacture'), 'options' => $usual('country_of_manufacture', WC()->countries->get_countries())]);
        woocommerce_wp_select(['id' => '_sgy_product_condition', 'label' => __('Condition', 'sgy-connect'), 'value' => (string) SGY_Connect_Link::get($id, 'product_condition'), 'options' => $usual('product_condition', ['1' => __('New', 'sgy-connect'), '2' => __('Used', 'sgy-connect'), '3' => __('Refurbished', 'sgy-connect')])]);
        woocommerce_wp_select(['id' => '_sgy_is_pharma', 'label' => __('Medicine', 'sgy-connect'), 'value' => (string) SGY_Connect_Link::get($id, 'is_pharma'), 'options' => $usual('is_pharma', ['no' => __('No', 'sgy-connect'), 'yes' => __('Yes', 'sgy-connect')])]);
        $vat = ['1' => __('In the price', 'sgy-connect'), '2' => __('None', 'sgy-connect')];
        $fromShop = ! $fromSurplus && wc_tax_enabled() && WC()->countries->get_base_country() === 'GY';
        woocommerce_wp_select(['id' => '_sgy_is_vat_inclusive', 'label' => __('VAT', 'sgy-connect'), 'value' => (string) SGY_Connect_Link::get($id, 'is_vat_inclusive'), 'options' => $fromShop ? ['' => __('From the shop\'s tax settings', 'sgy-connect')] + $vat : $usual('is_vat_inclusive', $vat)]);
        woocommerce_wp_text_input(['id' => '_sgy_vat_percentage', 'label' => __('VAT rate (%)', 'sgy-connect'), 'value' => (string) SGY_Connect_Link::get($id, 'vat_percentage'), 'type' => 'number', 'custom_attributes' => ['step' => '0.01', 'min' => '0', 'max' => '100']]);
        echo '<input type="hidden" name="_sgy_panel" value="1"></div></div>';
    }

    /** Where the listing stands and what it still needs. */
    private function standing($id)
    {
        list($tone, $label) = SGY_Connect_Link::standing($id);
        echo '<div class="options_group sgy-standing"><p class="form-field"><label>' . esc_html__('On Surplus-GY', 'sgy-connect') . '</label><span class="sgy-tag sgy-' . esc_attr($tone) . '">' . esc_html($label) . '</span>';
        $url = SGY_Connect_Link::get($id, 'url');
        if ($url) {
            echo ' <a href="' . esc_url($url) . '" target="_blank" rel="noopener">' . esc_html__('See the listing', 'sgy-connect') . '</a>';
        }
        echo '</p>';

        $lines = [];
        if (SGY_Connect_Link::get($id, 'error')) {
            $lines[] = SGY_Connect_Link::get($id, 'error');
        }
        $product = wc_get_product($id);
        $reason = $product && get_post_status($id) !== 'auto-draft' ? SGY_Connect_Payload::left_out($product) : '';
        if ($reason !== '' && ! SGY_Connect_Link::from_surplus($id)) {
            $lines[] = $reason;
        } elseif ($product && $reason === '') {
            $lines = array_merge($lines, SGY_Connect_Payload::notes($product));
        }
        if (SGY_Connect_Link::surplus_id($id)) {
            foreach (array_filter((array) SGY_Connect_Link::get($id, 'missing')) as $key) {
                list($name, $where) = SGY_Connect_Schema::field($key);
                /* translators: 1: the missing detail 2: where to fill it in */
                $lines[] = $where ? sprintf(__('Needs: %1$s (%2$s)', 'sgy-connect'), $name, $where) : sprintf(__('Needs: %s', 'sgy-connect'), $name);
            }
            $lines = array_merge($lines, array_filter((array) SGY_Connect_Link::get($id, 'warnings')));
        }
        if ($lines) {
            echo '<ul>';
            foreach (array_unique($lines) as $line) {
                echo '<li>' . esc_html($line) . '</li>';
            }
            echo '</ul>';
        }
        if (SGY_Connect_Link::get($id, 'price_paused') && ! SGY_Connect_Link::from_surplus($id)) {
            echo '<p class="form-field"><label for="_sgy_resume">' . esc_html__('Price', 'sgy-connect') . '</label><input type="checkbox" class="checkbox" id="_sgy_resume" name="_sgy_resume" value="yes"> <span class="description">'
                . esc_html__('Use the shop\'s price again. The price on sale now was set on Surplus-GY.', 'sgy-connect') . '</span></p>';
        }
        echo '</div>';
    }

    /** WooCommerce has checked its own form token before this runs. */
    public function save($id)
    {
        if (empty($_POST['_sgy_panel']) || ! current_user_can('edit_post', $id)) {
            return;
        }
        foreach (SGY_Connect_Link::ANSWERS as $key) {
            if (isset($_POST['_sgy_' . $key]) && is_scalar($_POST['_sgy_' . $key])) {
                SGY_Connect_Link::set($id, $key, sanitize_text_field(wp_unslash($_POST['_sgy_' . $key])));
            }
        }
        if (! empty($_POST['_sgy_resume'])) {
            SGY_Connect_Link::set($id, 'price_paused', 'resume');
            $sent = array_filter((array) SGY_Connect_Link::get($id, 'sent'));
            unset($sent['price']);
            SGY_Connect_Link::set($id, 'sent', $sent);
        }
        SGY_Connect_Sync::changed($id);
    }

    public function column($column, $id)
    {
        if ($column === 'sgy') {
            list($tone, $label) = SGY_Connect_Link::standing($id);
            echo '<span class="sgy-tag sgy-' . esc_attr($tone) . '">' . esc_html($label) . '</span>';
        }
    }

    public function bulk_actions($actions)
    {
        return ( new SGY_Connect_Client() )->is_configured()
            ? $actions + ['sgy_send' => __('List on Surplus-GY', 'sgy-connect'), 'sgy_keep_off' => __('Take off Surplus-GY', 'sgy-connect')]
            : $actions;
    }

    public function bulk($back, $action, $ids)
    {
        if (! in_array($action, ['sgy_send', 'sgy_keep_off'], true)) {
            return $back;
        }
        foreach (array_filter(array_map('intval', (array) $ids), function ($id) { return current_user_can('edit_post', $id); }) as $id) {
            SGY_Connect_Link::set($id, 'list', $action === 'sgy_send' ? 'yes' : 'no');
            SGY_Connect_Sync::queue($id, 0);
        }

        return add_query_arg(['sgy_done' => count($ids), 'sgy_what' => $action], $back);
    }

    public function bulk_notice()
    {
        if (! empty($_GET['sgy_done'])) {
            $n = (int) $_GET['sgy_done'];
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(sprintf(isset($_GET['sgy_what']) && $_GET['sgy_what'] === 'sgy_keep_off'
                ? _n('%d product is being taken off Surplus-GY.', '%d products are being taken off Surplus-GY.', $n, 'sgy-connect')
                : _n('%d product is on its way to Surplus-GY.', '%d products are on their way to Surplus-GY.', $n, 'sgy-connect'), $n)) . '</p></div>';
        }
    }

    /** The figures on the overview open the list of their products. */
    public function filter_list($query)
    {
        $which = isset($_GET['sgy']) ? sanitize_key(wp_unslash($_GET['sgy'])) : '';
        if ($which === '' || ! is_admin() || ! $query->is_main_query() || $query->get('post_type') !== 'product') {
            return;
        }
        $linked = ['key' => '_sgy_product_id', 'value' => 0, 'compare' => '>', 'type' => 'NUMERIC'];
        $undecided = ['relation' => 'OR', ['key' => '_sgy_approval', 'compare' => 'NOT EXISTS'], ['key' => '_sgy_approval', 'value' => ['approved', 'rejected'], 'compare' => 'NOT IN']];
        $nothingMissing = ['relation' => 'OR', ['key' => '_sgy_missing', 'compare' => 'NOT EXISTS'], ['key' => '_sgy_missing', 'value' => ['', 'a:0:{}'], 'compare' => 'IN']];
        $sets = [
            'live'     => [$linked, ['key' => '_sgy_approval', 'value' => 'approved'], ['key' => '_sgy_listed', 'value' => '1']],
            'off'      => [$linked, ['key' => '_sgy_approval', 'value' => 'approved'], ['key' => '_sgy_listed', 'value' => '1', 'compare' => '!=']],
            'rejected' => [$linked, ['key' => '_sgy_approval', 'value' => 'rejected']],
            'details'  => [$linked, $undecided, ['key' => '_sgy_missing', 'value' => ['', 'a:0:{}'], 'compare' => 'NOT IN']],
            'waiting'  => [$linked, $undecided, $nothingMissing],
        ];
        if (isset($sets[$which])) {
            $query->set('meta_query', array_merge((array) ($query->get('meta_query') ?: []), $sets[$which]));
        }
    }
}
