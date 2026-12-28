<?php
/** The top of every Surplus-GY screen. $view, $connected and $client come from SGY_Connect_Admin::render(). */
defined('ABSPATH') || exit;
$tabs = ['overview' => __('Overview', 'sgy-connect'), 'send' => __('Send', 'sgy-connect'), 'import' => __('Bring in', 'sgy-connect'), 'settings' => __('Settings', 'sgy-connect'), 'activity' => __('Activity', 'sgy-connect')];
?>
<h1 class="screen-reader-text"><?php echo esc_html__('Surplus-GY Connect', 'sgy-connect') . ': ' . esc_html($tabs[$view]); ?></h1>
<header class="sgy-top">
    <img src="<?php echo esc_url(SGY_CONNECT_URL . 'assets/surplus-logo.png'); ?>" alt="Surplus-GY" height="34">
    <?php if ($connected) : ?>
        <nav aria-label="<?php esc_attr_e('Surplus-GY screens', 'sgy-connect'); ?>">
            <?php foreach ($tabs as $name => $label) : ?>
                <a href="<?php echo esc_url(SGY_Connect_Admin::url($name)); ?>"<?php echo $name === $view ? ' aria-current="page"' : ''; ?>><?php echo esc_html($label); ?></a>
            <?php endforeach; ?>
        </nav>
        <?php if ($client->environment() === 'staging') : ?>
            <span class="sgy-tag sgy-warn"><?php esc_html_e('Test account', 'sgy-connect'); ?></span>
        <?php endif; ?>
    <?php endif; ?>
</header>
<hr class="wp-header-end">
