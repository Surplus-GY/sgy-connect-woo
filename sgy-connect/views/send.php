<?php
/** Match categories, then send the shop's products. */
defined('ABSPATH') || exit;
$schema = SGY_Connect_Schema::get(true);
$theirs = SGY_Connect_Schema::categories();
$matched = SGY_Connect_Schema::saved_mappings();
$ours = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false]);
$ours = is_wp_error($ours) ? [] : $ours;
$names = array_column($theirs, 'title', 'id');
$job = SGY_Connect_Sender::job();
$report = (array) get_option(SGY_Connect_Sender::REPORT, []);
// "Tools › Drills": a name alone can belong to several groups.
$label = function (array $c) use ($names) { return (! empty($c['parent_id']) && isset($names[$c['parent_id']]) ? $names[$c['parent_id']] . ' › ' : '') . $c['title']; };
$options = array_combine(array_column($theirs, 'id'), array_map($label, $theirs)) ?: [];
asort($options);
?>
<?php if (! $options) : ?>
    <div class="notice notice-error inline"><p><?php esc_html_e('The Surplus-GY categories could not be read. Reload the page in a minute.', 'sgy-connect'); ?></p></div>
<?php else : ?>
<section class="sgy-card">
    <h2><?php esc_html_e('1. Match your categories', 'sgy-connect'); ?></h2>
    <p><?php esc_html_e('A product in a category you have not matched waits until it has one.', 'sgy-connect'); ?></p>
    <table class="sgy-table" id="sgy-mappings">
        <thead><tr><th scope="col"><?php esc_html_e('In your shop', 'sgy-connect'); ?></th><th scope="col"><?php esc_html_e('On Surplus-GY', 'sgy-connect'); ?></th></tr></thead>
        <tbody>
        <?php foreach ($ours as $term) : if (! $term->count && ! isset($matched[$term->slug])) { continue; } ?>
            <tr>
                <td><label for="sgy-m-<?php echo (int) $term->term_id; ?>"><?php echo esc_html($term->name); ?></label> <small><?php echo esc_html(sprintf(_n('%d product', '%d products', $term->count, 'sgy-connect'), $term->count)); ?></small></td>
                <td><select id="sgy-m-<?php echo (int) $term->term_id; ?>" data-slug="<?php echo esc_attr($term->slug); ?>">
                    <option value=""><?php esc_html_e('Not matched', 'sgy-connect'); ?></option>
                    <?php foreach ($options as $id => $title) : ?>
                        <option value="<?php echo (int) $id; ?>"<?php selected((int) ($matched[$term->slug] ?? 0), (int) $id); ?>><?php echo esc_html($title); ?></option>
                    <?php endforeach; ?>
                </select></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p><button type="button" class="button" data-sgy="mappings"><?php esc_html_e('Save matches', 'sgy-connect'); ?></button> <span class="sgy-said" role="status"></span></p>
</section>

<section class="sgy-card" id="sgy-send" data-job="<?php echo esc_attr(wp_json_encode($job)); ?>">
    <h2><?php esc_html_e('2. Send your products', 'sgy-connect'); ?></h2>
    <p><?php
        $missing = array_diff(['brand', 'country_of_manufacture', 'product_condition', 'is_pharma'], array_keys(SGY_Connect_Settings::defaults()));
        echo $missing
            ? wp_kses_post(sprintf(__('Surplus-GY also asks for the brand, where a product is made, its condition and whether it is a medicine. <a href="%s">Answer once for every product</a>, and change it on the ones that differ.', 'sgy-connect'), esc_url(SGY_Connect_Admin::url('settings') . '#sgy-answers')))
            : esc_html__('It runs in the background, so you can leave the page.', 'sgy-connect'); ?></p>
    <p>
        <button type="button" class="button button-primary" id="sgy-send-start"><?php echo $job['status'] === 'idle' ? esc_html__('Send your products', 'sgy-connect') : esc_html__('Send again', 'sgy-connect'); ?></button>
        <button type="button" class="button" id="sgy-send-resume" hidden><?php esc_html_e('Carry on', 'sgy-connect'); ?></button>
        <button type="button" class="button" id="sgy-send-stop" hidden><?php esc_html_e('Stop', 'sgy-connect'); ?></button>
    </p>
    <div class="sgy-progress" hidden><progress max="1" value="0"></progress></div>
    <p class="sgy-said" role="status"></p>
</section>

<?php if ($report) : ?>
<section class="sgy-card">
    <h2><?php esc_html_e('Left out, failed or worth a look', 'sgy-connect'); ?></h2>
    <table class="sgy-table">
        <thead><tr><th scope="col"><?php esc_html_e('Product', 'sgy-connect'); ?></th><th scope="col"><?php esc_html_e('What happened', 'sgy-connect'); ?></th></tr></thead>
        <tbody>
        <?php foreach ($report as $line) : ?>
            <tr><td><?php
                $link = get_edit_post_link($line['id']);
                echo $link ? '<a href="' . esc_url($link) . '">' . esc_html(SGY_Connect_Link::title($line['id'])) . '</a>' : esc_html('#' . $line['id']);
            ?></td><td><?php if ($line['kind'] === 'failed') : ?><span class="sgy-tag sgy-bad"><?php esc_html_e('Failed', 'sgy-connect'); ?></span> <?php endif; echo esc_html($line['message']); ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>
<?php endif; endif; ?>
<p class="sgy-foot"><a href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=' . SGY_Connect_Exporter::ACTION), SGY_Connect_Exporter::ACTION)); ?>"><?php esc_html_e('Download your products as a CSV file', 'sgy-connect'); ?></a></p>
