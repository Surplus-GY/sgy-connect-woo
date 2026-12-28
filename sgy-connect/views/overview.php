<?php
/** Where the shop's listings stand. */
defined('ABSPATH') || exit;
$totals = SGY_Connect_Link::totals();
$check = (array) get_option('sgy_connect_check', []);
$sent = get_option(SGY_Connect_Settings::SENT_ONCE) === 'yes' || $totals['all'] > 0;
$figures = [
    'live'     => [__('On sale', 'sgy-connect'), 'good'],
    'waiting'  => [__('Waiting for approval', 'sgy-connect'), 'wait'],
    'details'  => [__('Need details', 'sgy-connect'), 'warn'],
    'rejected' => [__('Not accepted', 'sgy-connect'), 'bad'],
    'off'      => [__('Off sale', 'sgy-connect'), 'none'],
];
?>
<?php if (! $sent) : ?>
    <section class="sgy-card sgy-start">
        <h2><?php esc_html_e('Your shop is connected', 'sgy-connect'); ?></h2>
        <p><?php esc_html_e('Match your categories, then send your products. They go on sale once Surplus-GY has approved them.', 'sgy-connect'); ?></p>
        <p><a class="button button-primary button-hero" href="<?php echo esc_url(SGY_Connect_Admin::url('send')); ?>"><?php esc_html_e('Send your products', 'sgy-connect'); ?></a>
        <a class="button button-hero" href="<?php echo esc_url(SGY_Connect_Admin::url('import')); ?>"><?php esc_html_e('Bring in what you already sell there', 'sgy-connect'); ?></a></p>
    </section>
<?php else : ?>
    <ul class="sgy-figures">
        <?php foreach ($figures as $key => $figure) : ?>
            <li class="sgy-<?php echo esc_attr($totals[$key] ? $figure[1] : 'none'); ?>">
                <a href="<?php echo esc_url(admin_url('edit.php?post_type=product&sgy=' . $key)); ?>"><strong><?php echo esc_html(number_format_i18n($totals[$key])); ?></strong><span><?php echo esc_html($figure[0]); ?></span></a>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<section class="sgy-card">
    <h2><?php esc_html_e('Kept in step', 'sgy-connect'); ?></h2>
    <table class="sgy-facts">
        <tr><th scope="row"><?php esc_html_e('Changes in this shop', 'sgy-connect'); ?></th><td><?php esc_html_e('Price, sale, stock, name, description, pictures, brand, codes, weight and size go to Surplus-GY within a minute or so.', 'sgy-connect'); ?></td></tr>
        <tr><th scope="row"><?php esc_html_e('Sales on Surplus-GY', 'sgy-connect'); ?></th><td><?php SGY_Connect_Connection::is_direct() ? esc_html_e('Taken off your stock here as they happen.', 'sgy-connect') : esc_html_e('Taken off your stock here within about five minutes.', 'sgy-connect'); ?></td></tr>
        <tr><th scope="row"><?php esc_html_e('Every night', 'sgy-connect'); ?></th><td><?php
            esc_html_e('Every listing is compared with this shop.', 'sgy-connect');
            if (! empty($check['updated'])) {
                echo ' ' . esc_html(($check['status'] ?? '') === 'running'
                    /* translators: 1: products checked 2: all products */
                    ? sprintf(__('Now checking: %1$d of %2$d.', 'sgy-connect'), $check['done'], $check['total'])
                    /* translators: 1: products checked 2: date and time */
                    : sprintf(__('Last time: %1$d products, %2$s.', 'sgy-connect'), $check['done'], wp_date(get_option('date_format') . ' ' . get_option('time_format'), $check['updated'])));
            } ?></td></tr>
        <tr><th scope="row"><?php esc_html_e('New products', 'sgy-connect'); ?></th><td><?php SGY_Connect_Settings::auto_send() ? esc_html_e('Sent to Surplus-GY when you publish them.', 'sgy-connect') : esc_html_e('Sent when you press Send.', 'sgy-connect'); ?></td></tr>
    </table>
    <?php if ($totals['all']) : ?>
        <p><button type="button" class="button" data-sgy="check_all"><?php esc_html_e('Check everything now', 'sgy-connect'); ?></button> <span class="sgy-said" role="status"></span></p>
    <?php endif; ?>
</section>

<?php
$needing = get_posts(['post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => 8, 'meta_query' => [['key' => '_sgy_error', 'value' => '', 'compare' => '!=']]]);
if ($needing) : ?>
    <section class="sgy-card">
        <h2><?php esc_html_e('Could not be sent', 'sgy-connect'); ?></h2>
        <ul class="sgy-list">
            <?php foreach ($needing as $post) : ?>
                <li><a href="<?php echo esc_url(get_edit_post_link($post->ID)); ?>"><?php echo esc_html($post->post_title); ?></a> <span><?php echo esc_html(SGY_Connect_Link::get($post->ID, 'error')); ?></span></li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif;
