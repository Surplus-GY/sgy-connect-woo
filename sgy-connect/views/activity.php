<?php
/** What went over and what came back. The reference is the one Surplus-GY keeps for the same event. */
defined('ABSPATH') || exit;
$tones = ['ok' => 'good', 'warning' => 'warn', 'skipped' => 'none', 'error' => 'bad'];
$words = ['ok' => __('Done', 'sgy-connect'), 'warning' => __('Look', 'sgy-connect'), 'skipped' => __('Nothing to do', 'sgy-connect'), 'error' => __('Failed', 'sgy-connect')];
$logs = SGY_Connect_Logger::recent(200);
?>
<section class="sgy-card">
    <h2><?php esc_html_e('Last 30 days', 'sgy-connect'); ?></h2>
    <?php if (! $logs) : ?>
        <p><?php esc_html_e('Nothing has been sent or received yet.', 'sgy-connect'); ?></p>
    <?php else : ?>
    <table class="sgy-table">
        <thead><tr><th scope="col"><?php esc_html_e('When', 'sgy-connect'); ?></th><th scope="col"><?php esc_html_e('Direction', 'sgy-connect'); ?></th><th scope="col"><?php esc_html_e('Result', 'sgy-connect'); ?></th><th scope="col"><?php esc_html_e('What happened', 'sgy-connect'); ?></th><th scope="col"><?php esc_html_e('Reference', 'sgy-connect'); ?></th></tr></thead>
        <tbody>
        <?php foreach ($logs as $log) : ?>
            <tr>
                <td><?php echo esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), strtotime($log->created_at . ' UTC'))); ?></td>
                <td><?php $log->direction === 'inbound' ? esc_html_e('Received', 'sgy-connect') : esc_html_e('Sent', 'sgy-connect'); ?></td>
                <td><span class="sgy-tag sgy-<?php echo esc_attr($tones[$log->result] ?? 'none'); ?>"><?php echo esc_html($words[$log->result] ?? $log->result); ?></span></td>
                <td><?php echo esc_html($log->message); ?></td>
                <td><code class="sgy-ref"><?php echo esc_html($log->correlation_id); ?></code></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</section>
