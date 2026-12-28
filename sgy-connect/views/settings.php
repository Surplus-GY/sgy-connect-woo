<?php
/** The connection, and the answers for every product. */
defined('ABSPATH') || exit;
$defaults = SGY_Connect_Settings::defaults();
$name = SGY_Connect_Settings::DEFAULTS;
$answer = function ($key) use ($defaults) { return isset($defaults[$key]) ? (string) $defaults[$key] : ''; };
$inGuyana = WC()->countries->get_base_country() === 'GY' && wc_tax_enabled();
?>
<section class="sgy-card">
    <?php if ($connected) : ?>
        <h2><?php esc_html_e('Connection', 'sgy-connect'); ?></h2>
        <p><span class="sgy-tag sgy-good"><?php esc_html_e('Connected', 'sgy-connect'); ?></span> <?php SGY_Connect_Connection::is_direct()
            ? esc_html_e('Sales on Surplus-GY reach this shop as they happen.', 'sgy-connect')
            : esc_html_e('Surplus-GY cannot reach this website directly, so the shop asks for sales every five minutes.', 'sgy-connect'); ?></p>
        <p><button type="button" class="button" data-sgy="reconnect"><?php esc_html_e('Test the connection', 'sgy-connect'); ?></button>
        <button type="button" class="button sgy-danger" data-sgy="disconnect" data-ask="disconnect"><?php esc_html_e('Disconnect', 'sgy-connect'); ?></button> <span class="sgy-said" role="status"></span></p>
        <details><summary><?php esc_html_e('Use another key', 'sgy-connect'); ?></summary>
    <?php else : ?>
        <h2><?php esc_html_e('Connect your shop to Surplus-GY', 'sgy-connect'); ?></h2>
        <ol class="sgy-steps">
            <li><?php echo wp_kses_post(sprintf(__('On your <a href="%s" target="_blank" rel="noopener">Surplus-GY seller dashboard</a>, open Connected stores and create a WooCommerce connection.', 'sgy-connect'), 'https://surplusgy.com/vendor/connected-stores')); ?></li>
            <li><?php esc_html_e('Copy the Key ID and the Secret into the boxes below.', 'sgy-connect'); ?></li>
        </ol>
    <?php endif; ?>
    <form id="sgy-connect-form" autocomplete="off">
        <p><label for="sgy-key"><?php esc_html_e('Key ID', 'sgy-connect'); ?></label><input type="text" id="sgy-key" name="key" class="regular-text code" value="<?php echo esc_attr((string) get_option('sgy_connect_key_id', '')); ?>" required spellcheck="false"></p>
        <p><label for="sgy-secret"><?php esc_html_e('Secret', 'sgy-connect'); ?></label><input type="password" id="sgy-secret" name="secret" class="regular-text code"<?php echo $connected ? '' : ' required'; ?> autocomplete="new-password" placeholder="<?php echo $connected ? esc_attr__('Unchanged', 'sgy-connect') : ''; ?>"></p>
        <p><button type="submit" class="button button-primary"><?php esc_html_e('Connect', 'sgy-connect'); ?></button> <span class="sgy-said" role="status"></span></p>
    </form>
    <?php if ($connected) : ?></details><?php endif; ?>
    <p class="sgy-small"><?php echo wp_kses_post(sprintf(
        /* translators: 1: Seller Agreement address 2: Privacy Policy address */
        __('While connected, this website sends surplusgy.com its own address and, for the products you list, their name, description, pictures, price, stock, codes, weight, size and category. Nothing about your customers or their orders is sent. <a href="%1$s" target="_blank" rel="noopener">Seller Agreement</a>, <a href="%2$s" target="_blank" rel="noopener">Privacy Policy</a>', 'sgy-connect'),
        'https://surplusgy.com/page/seller-agreement', 'https://surplusgy.com/page/privacy-policy'
    )); ?></p>
</section>

<?php if ($connected) : ?>
<form method="post" action="options.php" class="sgy-card" id="sgy-answers">
    <?php settings_fields('sgy_connect_answers'); settings_errors('general'); ?>
    <h2><?php esc_html_e('Answers for every product', 'sgy-connect'); ?></h2>
    <p><?php esc_html_e('Used for any product that has no answer of its own.', 'sgy-connect'); ?></p>
    <p><label for="sgy-brand"><?php esc_html_e('Brand', 'sgy-connect'); ?></label><input type="text" id="sgy-brand" class="regular-text" name="<?php echo esc_attr($name); ?>[brand]" value="<?php echo esc_attr($answer('brand')); ?>"></p>
    <p><label for="sgy-country"><?php esc_html_e('Country it is made in', 'sgy-connect'); ?></label><select id="sgy-country" name="<?php echo esc_attr($name); ?>[country_of_manufacture]"><option value=""><?php esc_html_e('Answer on each product', 'sgy-connect'); ?></option>
        <?php foreach (WC()->countries->get_countries() as $code => $country) : ?><option value="<?php echo esc_attr($code); ?>"<?php selected($answer('country_of_manufacture'), $code); ?>><?php echo esc_html($country); ?></option><?php endforeach; ?></select></p>
    <p><label for="sgy-condition"><?php esc_html_e('Condition', 'sgy-connect'); ?></label><select id="sgy-condition" name="<?php echo esc_attr($name); ?>[product_condition]">
        <?php foreach (['' => __('Answer on each product', 'sgy-connect'), '1' => __('New', 'sgy-connect'), '2' => __('Used', 'sgy-connect'), '3' => __('Refurbished', 'sgy-connect')] as $value => $label) : ?><option value="<?php echo esc_attr($value); ?>"<?php selected($answer('product_condition'), (string) $value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></p>
    <p><label for="sgy-pharma"><?php esc_html_e('Are they medicines?', 'sgy-connect'); ?></label><select id="sgy-pharma" name="<?php echo esc_attr($name); ?>[is_pharma]">
        <?php foreach (['' => __('Answer on each product', 'sgy-connect'), 'no' => __('No', 'sgy-connect'), 'yes' => __('Yes', 'sgy-connect')] as $value => $label) : ?><option value="<?php echo esc_attr($value); ?>"<?php selected($answer('is_pharma'), $value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></p>
    <?php if ($inGuyana) : ?>
        <p><label><?php esc_html_e('VAT', 'sgy-connect'); ?></label><span><?php esc_html_e('Taken from your WooCommerce tax settings.', 'sgy-connect'); ?></span></p>
    <?php else : ?>
        <p><label for="sgy-vat"><?php esc_html_e('Guyana VAT', 'sgy-connect'); ?></label><select id="sgy-vat" name="<?php echo esc_attr($name); ?>[is_vat_inclusive]">
            <?php foreach (['' => __('Answer on each product', 'sgy-connect'), '2' => __('My prices have no VAT in them', 'sgy-connect'), '1' => __('My prices include VAT', 'sgy-connect')] as $value => $label) : ?><option value="<?php echo esc_attr($value); ?>"<?php selected($answer('is_vat_inclusive'), (string) $value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select>
        <span class="sgy-vat-rate"><label class="screen-reader-text" for="sgy-vat-rate"><?php esc_html_e('VAT rate', 'sgy-connect'); ?></label><input type="number" id="sgy-vat-rate" min="1" max="100" step="0.01" class="small-text" name="<?php echo esc_attr($name); ?>[vat_percentage]" value="<?php echo esc_attr($answer('vat_percentage')); ?>"> %</span></p>
    <?php endif; ?>
    <p class="sgy-tick"><input type="checkbox" id="sgy-auto" name="<?php echo esc_attr(SGY_Connect_Settings::AUTO_SEND); ?>" value="yes"<?php checked(get_option(SGY_Connect_Settings::AUTO_SEND, 'yes'), 'yes'); ?>> <label for="sgy-auto"><?php esc_html_e('Send products I publish from now on to Surplus-GY', 'sgy-connect'); ?></label></p>
    <p><button type="submit" class="button button-primary"><?php esc_html_e('Save answers', 'sgy-connect'); ?></button></p>
</form>
<?php endif;
