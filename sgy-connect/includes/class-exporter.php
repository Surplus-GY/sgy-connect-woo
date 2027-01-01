<?php

/** The shop's products as a CSV file, in one press, for a seller who does not know WooCommerce's own Tools, Export. */

defined('ABSPATH') || exit;

class SGY_Connect_Exporter
{
    const ACTION = 'sgy_connect_export_csv';

    public function register()
    {
        // admin-post handler (a normal form POST, not AJAX, so the browser downloads the file).
        add_action('admin_post_' . self::ACTION, [$this, 'download']);
    }

    /** One pass, where WooCommerce would take 50 at a time. A very large shop uses Tools, Export instead. */
    public function download()
    {
        if (! current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You are not allowed to export products.', 'sgy-connect'), 403);
        }

        check_admin_referer(self::ACTION);

        include_once WC_ABSPATH . 'includes/export/class-wc-product-csv-exporter.php'; // WooCommerce does not autoload it
        $exporter = new WC_Product_CSV_Exporter();
        $exporter->set_page(1);
        $exporter->set_limit(1000000);
        $exporter->set_filename('surplus-gy-products-' . gmdate('Y-m-d') . '.csv');

        SGY_Connect_Logger::log('outbound', 'export_csv', 'ok', 'exported product CSV');

        $exporter->generate_file(); // export() sends only what this has written
        $exporter->export();
    }
}
