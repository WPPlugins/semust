<?php
/**
 * wp-admin → Semust → Değişiklikler (plan 27 §3, plan 02 §6): the site's own change journal,
 * which works without SEMUST. Filters by group, date and status; Geri al per row; "Sera'nın tüm
 * değişikliklerini geri al" ten at a time, skipping fields edited since.
 */
if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- filters and result display only
$semust_f_group = isset($_GET['group']) ? sanitize_key(wp_unslash($_GET['group'])) : '';
$semust_f_status = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '';
$semust_f_from = isset($_GET['from']) ? sanitize_text_field(wp_unslash($_GET['from'])) : '';
$semust_undone = isset($_GET['undone']) ? sanitize_key(wp_unslash($_GET['undone'])) : '';
$semust_undo_all = isset($_GET['undo_all']) ? absint($_GET['undo_all']) : null;
$semust_undo_n = isset($_GET['n']) ? absint($_GET['n']) : 0;
$semust_undo_skipped = isset($_GET['skipped']) ? absint($_GET['skipped']) : 0;
// phpcs:enable
$semust_groups = SEMUST_Sera_Permissions::FIELD_GROUPS;
$semust_rows = array_values(array_filter(SEMUST_Changes::all_entries(), function ($row) use ($semust_f_group, $semust_f_status, $semust_f_from, $semust_groups) {
    $e = $row['entry'];
    $status = isset($e['status']) ? $e['status'] : 'applied';
    $group = isset($semust_groups[$e['field']]) ? $semust_groups[$e['field']] : '';
    return ($semust_f_group === '' || $group === $semust_f_group)
        && ($semust_f_status === '' || $status === $semust_f_status)
        && ($semust_f_from === '' || strcmp(substr((string) $e['at'], 0, 10), $semust_f_from) >= 0);
}));
$semust_sera_left = count(SEMUST_Sera_Panel::sera_applied());
$semust_post = esc_url(admin_url('admin-post.php'));
$semust_undo_msgs = [
    'ok'               => __('Undone. The old value is back.', 'semust'),
    'changed_since'    => __('Not undone: the field was edited since, and the newer value was kept.', 'semust'),
    'already_undone'   => __('This change was already undone.', 'semust'),
    'change_not_found' => __('This change is no longer in the journal.', 'semust'),
];
?>
<div class="wrap semust-admin" id="semust-sera-changes">
    <div class="semust-head"><h1><?php esc_html_e('Changes', 'semust'); ?></h1></div>
    <p class="semust-muted"><?php esc_html_e('Every change SEMUST and Sera made on this site, kept by this site. Undo works even when SEMUST is unreachable.', 'semust'); ?></p>
    <div aria-live="polite">
    <?php if ($semust_undone !== '') : ?>
        <div class="notice <?php echo $semust_undone === 'ok' ? 'notice-success' : 'notice-warning'; ?>" id="semust-sera-undone" data-undone="<?php echo esc_attr($semust_undone); ?>"><p><?php echo esc_html(isset($semust_undo_msgs[$semust_undone]) ? $semust_undo_msgs[$semust_undone] : $semust_undone); ?></p></div>
    <?php endif; ?>
    <?php if ($semust_undo_all !== null) : ?>
        <div class="notice notice-info" id="semust-sera-undo-all-result" data-remaining="<?php echo (int) $semust_undo_all; ?>"><p>
            <?php echo esc_html(sprintf(__('%1$d undone, %2$d skipped because the field was edited since, %3$d left.', 'semust'), $semust_undo_n, $semust_undo_skipped, $semust_undo_all)); ?></p></div>
    <?php endif; ?>
    </div>

    <?php if (SEMUST_Sera::has_key()) : ?>
    <div class="semust-box semust-box--danger">
        <h2><?php esc_html_e('Undo all of Sera\'s changes', 'semust'); ?></h2>
        <p><?php echo esc_html(sprintf(__('%d of Sera\'s changes are on the site now. Undo restores the old values, newest first, and skips fields someone edited since.', 'semust'), $semust_sera_left)); ?></p>
        <form method="post" action="<?php echo $semust_post; ?>" id="semust-sera-undo-all" data-nonce="<?php echo esc_attr(wp_create_nonce('semust_sera_undo_all')); ?>">
            <input type="hidden" name="action" value="semust_sera_undo_all" />
            <?php wp_nonce_field('semust_sera_undo_all'); ?>
            <button type="submit" class="button semust-button-danger" <?php disabled($semust_sera_left, 0); ?>>
                <?php echo esc_html($semust_undo_all ? __('Continue undoing', 'semust') : __('Undo all of Sera\'s changes', 'semust')); ?></button>
            <span class="semust-progress" aria-live="polite"></span>
        </form>
    </div>
    <?php endif; ?>

    <form method="get" class="semust-filters">
        <input type="hidden" name="page" value="<?php echo esc_attr(SEMUST_Sera_Panel::PAGE_CHANGES); ?>" />
        <select name="group" aria-label="<?php esc_attr_e('Group', 'semust'); ?>">
            <option value=""><?php esc_html_e('All groups', 'semust'); ?></option>
            <?php foreach (array_unique(array_values($semust_groups)) as $semust_g) : ?>
                <option value="<?php echo esc_attr($semust_g); ?>" <?php selected($semust_f_group, $semust_g); ?>><?php echo esc_html(SEMUST_Sera_Panel::group_label($semust_g)); ?></option>
            <?php endforeach; ?>
        </select>
        <select name="status" aria-label="<?php esc_attr_e('Status', 'semust'); ?>">
            <option value=""><?php esc_html_e('Any status', 'semust'); ?></option>
            <option value="applied" <?php selected($semust_f_status, 'applied'); ?>><?php esc_html_e('On the site', 'semust'); ?></option>
            <option value="undone" <?php selected($semust_f_status, 'undone'); ?>><?php esc_html_e('Undone', 'semust'); ?></option>
        </select>
        <input type="date" name="from" value="<?php echo esc_attr($semust_f_from); ?>" aria-label="<?php esc_attr_e('Since', 'semust'); ?>" />
        <button type="submit" class="button"><?php esc_html_e('Filter', 'semust'); ?></button>
    </form>

    <table class="widefat striped semust-table" id="semust-sera-changes-table">
        <thead><tr>
            <th><?php esc_html_e('When', 'semust'); ?></th><th><?php esc_html_e('Page', 'semust'); ?></th><th><?php esc_html_e('What', 'semust'); ?></th>
            <th><?php esc_html_e('Before → after', 'semust'); ?></th><th><?php esc_html_e('By', 'semust'); ?></th><th></th>
        </tr></thead>
        <tbody>
        <?php if (!$semust_rows) : ?>
            <tr><td colspan="6" class="semust-muted"><?php esc_html_e('No changes yet.', 'semust'); ?></td></tr>
        <?php endif; ?>
        <?php foreach (array_slice($semust_rows, 0, 100) as $semust_row) : $semust_e = $semust_row['entry']; $semust_st = isset($semust_e['status']) ? $semust_e['status'] : 'applied'; ?>
            <tr data-change="<?php echo esc_attr($semust_e['change_id']); ?>" data-status="<?php echo esc_attr($semust_st); ?>" data-by="<?php echo esc_attr($semust_e['by']); ?>">
                <td><?php echo esc_html(get_date_from_gmt(gmdate('Y-m-d H:i:s', (int) strtotime($semust_e['at'])), 'Y-m-d H:i')); ?></td>
                <?php if ((int) $semust_row['post_id'] === 0) : // a setting of the whole site (B10a) ?>
                <td><?php esc_html_e('Whole site', 'semust'); ?></td>
                <td><?php echo esc_html(SEMUST_Sera_Panel::field_label($semust_e['field'])); ?><br /><span class="semust-muted"><?php echo esc_html(SEMUST_Sera_Panel::site_target($semust_e)); ?></span></td>
                <?php else : ?>
                <td><a href="<?php echo esc_url(get_permalink($semust_row['post_id'])); ?>"><?php echo esc_html(get_the_title($semust_row['post_id'])); ?></a></td>
                <td><?php echo esc_html(SEMUST_Sera_Panel::field_label($semust_e['field'])); ?><?php if (strpos($semust_e['field'], 'link_') === 0 && !empty($semust_e['ref']['href'])) : ?><br /><span class="semust-muted"><?php echo esc_html(wp_trim_words($semust_e['ref']['href'], 8)); ?></span><?php endif; ?></td>
                <?php endif; ?>
                <td class="semust-cell-diff"><span class="semust-diff-before"><?php echo esc_html(wp_trim_words(SEMUST_Sera_Panel::value_label($semust_e, $semust_e['before']), 14)); ?></span>
                    → <span class="semust-diff-after"><?php echo esc_html(wp_trim_words(SEMUST_Sera_Panel::value_label($semust_e, $semust_e['after']), 14)); ?></span></td>
                <td><?php echo esc_html(SEMUST_Sera_Panel::by_label($semust_e['by'])); ?>
                    <?php if ($semust_st === 'undone') : ?><br /><span class="semust-muted"><?php echo esc_html(sprintf(__('undone by %s', 'semust'), SEMUST_Sera_Panel::by_label(isset($semust_e['undone_by']) ? $semust_e['undone_by'] : ''))); ?></span><?php endif; ?></td>
                <td><?php if ($semust_st === 'applied') : ?>
                    <form method="post" action="<?php echo $semust_post; ?>" id="semust-undo-<?php echo esc_attr($semust_e['change_id']); ?>" class="semust-undo-one">
                        <input type="hidden" name="action" value="semust_sera_undo" />
                        <?php wp_nonce_field('semust_sera_undo'); ?>
                        <input type="hidden" name="change_id" value="<?php echo esc_attr($semust_e['change_id']); ?>" />
                        <button type="submit" class="button-link"><?php esc_html_e('Undo', 'semust'); ?></button>
                    </form>
                <?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
