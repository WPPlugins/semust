<?php
/**
 * wp-admin → Semust → İzinler (plan 27 §3, plan 28): the site's ceiling (B9a's forms, moved here
 * from the old settings tab), the daily cap and Geçmiş.
 */
if (!defined('ABSPATH')) {
    exit;
}
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
$semust_saved = isset($_GET['saved']);
?>
<div class="wrap semust-admin" id="semust-sera-permissions-page">
    <div class="semust-head"><h1><?php esc_html_e('Permissions', 'semust'); ?></h1></div>
    <div aria-live="polite">
    <?php if ($semust_saved) : ?>
        <div class="notice notice-success"><p><?php esc_html_e('Saved. Sera follows it from its next change.', 'semust'); ?></p></div>
    <?php endif; ?>
    </div>
    <div class="semust-box">
        <h2><?php esc_html_e('Daily change limit', 'semust'); ?></h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="semust-sera-cap">
            <input type="hidden" name="action" value="semust_sera_cap" />
            <?php wp_nonce_field('semust_sera_cap'); ?>
            <p><input type="number" name="daily_cap" min="<?php echo (int) SEMUST_Sera_Gate::MIN_CAP; ?>" max="<?php echo (int) SEMUST_Sera_Gate::MAX_CAP; ?>" value="<?php echo (int) SEMUST_Sera::site_cap(); ?>" style="width:90px" aria-label="<?php esc_attr_e('Daily change limit', 'semust'); ?>" />
                <button type="submit" class="button"><?php esc_html_e('Save', 'semust'); ?></button>
                <span class="semust-muted"><?php echo esc_html(sprintf(__('Today: %1$d changes. The limit in effect: %2$d (the smaller of this and SEMUST\'s).', 'semust'), SEMUST_Sera::today_count(), SEMUST_Sera::daily_cap())); ?></span></p>
        </form>
    </div>
    <?php SEMUST_Sera_Access::render_tab(); ?>
</div>
