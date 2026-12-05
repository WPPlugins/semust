<?php
/**
 * wp-admin → Semust → Bildirimler (plan 27 §3): site-side only. SEMUST users set their own in the
 * app (plan 28 §9, B15).
 */
if (!defined('ABSPATH')) {
    exit;
}
$semust_n = SEMUST_Sera_Panel::notify();
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
$semust_saved = isset($_GET['saved']);
?>
<div class="wrap semust-admin" id="semust-sera-notifications">
    <div class="semust-head"><h1><?php esc_html_e('WordPress notifications', 'semust'); ?></h1></div>
    <div aria-live="polite">
    <?php if ($semust_saved) : ?>
        <div class="notice notice-success"><p><?php esc_html_e('Saved.', 'semust'); ?></p></div>
    <?php endif; ?>
    </div>
    <div class="semust-box">
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="semust-sera-notify">
            <input type="hidden" name="action" value="semust_sera_notify" />
            <?php wp_nonce_field('semust_sera_notify'); ?>
            <p><label><input type="checkbox" name="widget" value="1" <?php checked($semust_n['widget']); ?> />
                <?php esc_html_e('"Sera today" on the Dashboard', 'semust'); ?></label></p>
            <p><label><input type="checkbox" name="notice" value="1" <?php checked($semust_n['notice']); ?> />
                <?php esc_html_e('A notice on the Dashboard after Sera\'s daily work', 'semust'); ?></label></p>
            <p><label><input type="checkbox" name="bubble" value="1" <?php checked($semust_n['bubble']); ?> />
                <?php esc_html_e('The count of waiting approvals next to the Semust menu', 'semust'); ?></label></p>
            <p class="semust-muted"><?php esc_html_e('E-mail and app notifications are set in SEMUST, per person.', 'semust'); ?></p>
            <p><button type="submit" class="button button-primary"><?php esc_html_e('Save', 'semust'); ?></button></p>
        </form>
    </div>
</div>
