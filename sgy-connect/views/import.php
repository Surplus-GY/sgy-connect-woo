<?php
/** What the seller sells on Surplus-GY, to bring into this shop. The list is drawn by admin.js. */
defined('ABSPATH') || exit;
?>
<section class="sgy-card" id="sgy-import" data-job="<?php echo esc_attr(wp_json_encode(SGY_Connect_Bulk::job())); ?>">
    <h2><?php esc_html_e('Bring in what you sell on Surplus-GY', 'sgy-connect'); ?></h2>
    <p><?php esc_html_e('A product with the same stock code as one in your shop is matched to it, not added twice.', 'sgy-connect'); ?></p>
    <p>
        <button type="button" class="button button-primary" id="sgy-all-start"><?php esc_html_e('Bring in everything', 'sgy-connect'); ?></button>
        <button type="button" class="button" id="sgy-chosen" disabled><?php esc_html_e('Bring in the chosen ones', 'sgy-connect'); ?></button>
        <button type="button" class="button" id="sgy-all-stop" hidden><?php esc_html_e('Stop', 'sgy-connect'); ?></button>
    </p>
    <div class="sgy-progress" hidden><progress max="1" value="0"></progress></div>
    <p class="sgy-said" role="status"></p>
    <ul class="sgy-list" id="sgy-notes"></ul>
</section>

<form class="sgy-filters" id="sgy-filters">
    <label class="screen-reader-text" for="sgy-search"><?php esc_html_e('Search', 'sgy-connect'); ?></label>
    <input type="search" id="sgy-search" name="search" placeholder="<?php esc_attr_e('Search by name or stock code', 'sgy-connect'); ?>">
    <label class="screen-reader-text" for="sgy-category"><?php esc_html_e('Category', 'sgy-connect'); ?></label>
    <select id="sgy-category" name="category"><option value="0"><?php esc_html_e('All categories', 'sgy-connect'); ?></option></select>
    <label class="screen-reader-text" for="sgy-sort"><?php esc_html_e('Order', 'sgy-connect'); ?></label>
    <select id="sgy-sort" name="sort">
        <option value="newest"><?php esc_html_e('Newest first', 'sgy-connect'); ?></option>
        <option value="title_asc"><?php esc_html_e('Name, A to Z', 'sgy-connect'); ?></option>
        <option value="price_asc"><?php esc_html_e('Lowest price first', 'sgy-connect'); ?></option>
        <option value="price_desc"><?php esc_html_e('Highest price first', 'sgy-connect'); ?></option>
        <option value="stock_desc"><?php esc_html_e('Most in stock', 'sgy-connect'); ?></option>
    </select>
    <button type="submit" class="button"><?php esc_html_e('Search', 'sgy-connect'); ?></button>
</form>
<div class="sgy-grid" id="sgy-grid" aria-live="polite" aria-busy="true"></div>
<nav class="sgy-pager" id="sgy-pager" aria-label="<?php esc_attr_e('Pages', 'sgy-connect'); ?>"></nav>
