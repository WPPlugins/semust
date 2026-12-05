<?php
/**
 * wp-admin → Semust → Onay bekleyenler (plan 27 §2-3): before → after, the reason, the page and
 * the tier; Onayla / Reddet / Ertele; bulk approval for the auto and approval tiers only. A
 * decision waits here until Sera reads it ("Sera'ya iletildi ✓").
 */
if (!defined('ABSPATH')) {
    exit;
}
$semust_panel = SEMUST_Sera_Panel::panel();
$semust_open = SEMUST_Sera_Panel::open_items();
$semust_decisions = array_reverse(SEMUST_Sera_Panel::decisions());
$semust_post = esc_url(admin_url('admin-post.php'));
$semust_tomorrow = function_exists('wp_date') ? wp_date('Y-m-d', time() + DAY_IN_SECONDS) : gmdate('Y-m-d', time() + DAY_IN_SECONDS);
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only
$semust_decided = isset($_GET['decided']) ? sanitize_key(wp_unslash($_GET['decided'])) : '';
$semust_n = isset($_GET['n']) ? absint($_GET['n']) : 0;
// phpcs:enable
$semust_messages = [
    'approve'        => __('Approved. Sera picks it up on its next visit.', 'semust'),
    'reject'         => __('Rejected. Sera will not propose this again.', 'semust'),
    'postpone'       => __('Postponed. Sera moves it to the day you picked.', 'semust'),
    'bulk'           => sprintf(__('%d approved. Sera picks them up on its next visit.', 'semust'), $semust_n),
    'confirm_needed' => __('This change needs the confirmation: tick that you checked the address it touches.', 'semust'),
    'not_found'      => __('This proposal is no longer waiting (Sera may have updated it). The list below is current.', 'semust'),
    'invalid'        => __('That did not work: pick a later day to postpone.', 'semust'),
];
$semust_results = [
    ''            => __('Decided · waiting for Sera to read it', 'semust'),
    'applied'     => __('Sent to Sera ✓', 'semust'),
    'approved'    => __('Sent to Sera ✓', 'semust'),
    'rejected'    => __('Sent to Sera ✓', 'semust'),
    'postponed'   => __('Sent to Sera ✓', 'semust'),
    'undone'      => __('Sent to Sera ✓', 'semust'),
    'superseded'  => __('Sent to Sera ✓', 'semust'),
    'stale'       => __('Sera had updated this proposal; the new version waits above', 'semust'),
    'not_waiting' => __('It was no longer waiting when Sera read it', 'semust'),
    'invalid_day' => __('Sera could not use that day; it planned the change itself', 'semust'),
    'unknown'     => __('Sent to Sera ✓', 'semust'),
];
$semust_kinds = ['approve' => __('Approved', 'semust'), 'reject' => __('Rejected', 'semust'), 'postpone' => __('Postponed', 'semust'), 'undone' => __('Undone here', 'semust'), 'edited' => __('Edited here', 'semust')];
?>
<div class="wrap semust-admin" id="semust-sera-approvals">
    <div class="semust-head">
        <h1><?php esc_html_e('Waiting for approval', 'semust'); ?></h1>
        <span class="semust-muted"><?php echo esc_html(SEMUST_Sera_Panel::freshness()['text']); ?></span>
    </div>
    <div aria-live="polite">
    <?php if ($semust_decided !== '' && isset($semust_messages[$semust_decided])) : ?>
        <div class="notice <?php echo in_array($semust_decided, ['confirm_needed', 'not_found', 'invalid'], true) ? 'notice-warning' : 'notice-success'; ?>" id="semust-sera-decided" data-decided="<?php echo esc_attr($semust_decided); ?>"><p><?php echo esc_html($semust_messages[$semust_decided]); ?></p></div>
    <?php endif; ?>
    </div>

    <?php if (!$semust_open) : ?>
        <div class="semust-box"><p class="semust-muted"><?php esc_html_e('Nothing waits for you.', 'semust'); ?></p></div>
    <?php else : ?>
        <form method="post" action="<?php echo $semust_post; ?>" id="semust-sera-bulk" class="semust-bulk">
            <input type="hidden" name="action" value="semust_sera_bulk" />
            <?php wp_nonce_field('semust_sera_bulk'); ?>
            <button type="submit" class="button"><?php esc_html_e('Approve the selected', 'semust'); ?></button>
            <span class="semust-muted"><?php esc_html_e('Changes that need an explicit approval are approved one at a time.', 'semust'); ?></span>
        </form>
        <?php foreach ($semust_open as $semust_w) : $semust_explicit = $semust_w['tier'] >= 2; ?>
        <div class="semust-box semust-proposal" data-change="<?php echo esc_attr($semust_w['change_id']); ?>" data-tier="<?php echo (int) $semust_w['tier']; ?>">
            <div class="semust-proposal-head">
                <?php if (!$semust_explicit) : ?>
                <input type="checkbox" form="semust-sera-bulk" name="items[]" value="<?php echo esc_attr($semust_w['change_id'] . '|' . $semust_w['after_hash']); ?>" aria-label="<?php esc_attr_e('Select', 'semust'); ?>" />
                <?php endif; ?>
                <span class="semust-badge semust-badge--tier<?php echo (int) $semust_w['tier']; ?>"><?php echo esc_html(SEMUST_Sera_Panel::tier_label($semust_w['tier'])); ?></span>
                <strong><?php echo esc_html(SEMUST_Sera_Panel::group_label($semust_w['group'], $semust_w['label'])); ?></strong>
                <?php if ($semust_w['url'] !== '') : ?>· <a href="<?php echo esc_url($semust_w['url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($semust_w['title'] !== '' ? $semust_w['title'] : $semust_w['url']); ?></a><?php endif; ?>
            </div>
            <div class="semust-diff">
                <div class="semust-diff-before"><span class="semust-diff-label"><?php esc_html_e('Now', 'semust'); ?></span><?php echo esc_html($semust_w['before'] !== '' ? $semust_w['before'] : '—'); ?></div>
                <div class="semust-diff-after"><span class="semust-diff-label"><?php esc_html_e('Sera proposes', 'semust'); ?></span><?php echo esc_html($semust_w['after']); ?></div>
            </div>
            <?php if ($semust_w['reason'] !== '') : ?><p class="semust-reason"><?php echo esc_html($semust_w['reason']); ?></p><?php endif; ?>
            <?php if ($semust_w['day'] !== '') : ?><p class="semust-muted"><?php echo esc_html(sprintf(__('Planned for %s once approved', 'semust'), $semust_w['day'])); ?></p><?php endif; ?>
            <form method="post" action="<?php echo $semust_post; ?>" id="semust-decide-<?php echo esc_attr($semust_w['change_id']); ?>" class="semust-decide" data-explicit="<?php echo $semust_explicit ? '1' : '0'; ?>" data-url="<?php echo esc_attr($semust_w['url']); ?>">
                <input type="hidden" name="action" value="semust_sera_decide" />
                <?php wp_nonce_field('semust_sera_decide'); ?>
                <input type="hidden" name="change_id" value="<?php echo esc_attr($semust_w['change_id']); ?>" />
                <input type="hidden" name="after_hash" value="<?php echo esc_attr($semust_w['after_hash']); ?>" />
                <?php if ($semust_explicit) : ?>
                <p class="semust-explicit"><label><input type="checkbox" name="confirm_explicit" value="1" />
                    <?php echo esc_html(sprintf(__('I checked the address this touches: %s', 'semust'), $semust_w['url'])); ?></label></p>
                <?php endif; ?>
                <p class="semust-actions">
                    <button type="submit" name="decision" value="approve" class="button button-primary"><?php esc_html_e('Approve', 'semust'); ?></button>
                    <input type="text" name="reason" maxlength="300" placeholder="<?php esc_attr_e('Why not? (optional)', 'semust'); ?>" aria-label="<?php esc_attr_e('Reason', 'semust'); ?>" />
                    <button type="submit" name="decision" value="reject" class="button"><?php esc_html_e('Reject', 'semust'); ?></button>
                    <input type="date" name="until" min="<?php echo esc_attr($semust_tomorrow); ?>" aria-label="<?php esc_attr_e('Postpone to', 'semust'); ?>" />
                    <button type="submit" name="decision" value="postpone" class="button"><?php esc_html_e('Postpone', 'semust'); ?></button>
                </p>
            </form>
        </div>
        <?php endforeach; ?>
        <?php if ($semust_panel['waiting_total'] > count($semust_panel['waiting'])) : ?>
            <p><?php echo esc_html(sprintf(__('%d more wait in SEMUST.', 'semust'), (int) $semust_panel['waiting_total'] - count($semust_panel['waiting']))); ?>
                <a href="<?php echo esc_url(SEMUST_Sera_Panel::app_url()); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('See them in SEMUST', 'semust'); ?></a></p>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($semust_decisions) : ?>
    <div class="semust-box" id="semust-sera-decisions">
        <h2><?php esc_html_e('Your decisions', 'semust'); ?></h2>
        <ul class="semust-list">
            <?php foreach (array_slice($semust_decisions, 0, 30) as $semust_d) : ?>
            <li data-decision="<?php echo esc_attr($semust_d['decision']); ?>" data-result="<?php echo esc_attr($semust_d['result'] !== '' ? $semust_d['result'] : 'pending'); ?>">
                <?php echo esc_html(isset($semust_kinds[$semust_d['decision']]) ? $semust_kinds[$semust_d['decision']] : $semust_d['decision']); ?>
                <?php if ($semust_d['until'] !== '') : ?>→ <?php echo esc_html($semust_d['until']); ?><?php endif; ?>
                · <span class="semust-muted"><?php echo esc_html(SEMUST_Sera_Panel::by_label($semust_d['by'])); ?></span>
                · <?php echo esc_html(isset($semust_results[$semust_d['result']]) ? $semust_results[$semust_d['result']] : $semust_d['result']); ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>
</div>
