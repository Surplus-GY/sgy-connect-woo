<?php
/** This website's address is not the one that was connected. Shown on every admin screen until somebody says what it is. */
defined('ABSPATH') || exit;
$ask = wp_create_nonce('sgy_connect');
?>
<div class="notice notice-warning" id="sgy-copy">
    <p><strong><?php esc_html_e('Is this website a copy of your shop?', 'sgy-connect'); ?></strong>
    <?php echo esc_html(sprintf(
        /* translators: 1: the connected address 2: this address */
        __('Surplus-GY is connected to %1$s, and this is %2$s. Nothing is sent or received from here until you say which it is.', 'sgy-connect'),
        SGY_Connect_Connection::connected_site(), SGY_Connect_Connection::site()
    )); ?></p>
    <p><button type="button" class="button" data-act="copy"><?php esc_html_e('It is a copy: disconnect it', 'sgy-connect'); ?></button>
    <button type="button" class="button" data-act="moved"><?php esc_html_e('My shop moved here', 'sgy-connect'); ?></button></p>
    <script>
    document.getElementById('sgy-copy').addEventListener('click', function (e) {
        var act = e.target.getAttribute('data-act');
        if (!act) { return; }
        e.target.disabled = true;
        fetch(<?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'sgy_connect_' + act, nonce: <?php echo wp_json_encode($ask); ?> }) })
            .then(function () { location.reload(); }, function () { e.target.disabled = false; });
    });
    </script>
</div>
