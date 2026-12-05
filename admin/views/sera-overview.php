<?php
/**
 * wp-admin → Semust → Sera (plan 27 §3): the status pill, Bugün / Yarın, the first waiting
 * approvals, the last changes, alerts, the weekly summary, Semust'ta aç and Sera'yı durdur.
 * Before Sera mode is on, it is the "Sera'ya izin ver" screen.
 */
if (!defined('ABSPATH')) {
    exit;
}
$semust_state = SEMUST_Sera_Panel::state();
$semust_panel = SEMUST_Sera_Panel::panel();
$semust_status = isset($semust_panel['status']) ? $semust_panel['status'] : ['today_done' => 0, 'today_planned' => 0, 'text' => ''];
$semust_open = SEMUST_Sera_Panel::open_items();
$semust_fresh = SEMUST_Sera_Panel::freshness();
$semust_recent = array_slice(SEMUST_Sera_Panel::sera_applied(), 0, 5);
$semust_post = esc_url(admin_url('admin-post.php'));
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
$semust_stopped = isset($_GET['stopped']);
?>
<div class="wrap semust-admin" id="semust-sera-overview">
    <div class="semust-head">
        <h1><?php esc_html_e('Sera', 'semust'); ?></h1>
        <span class="semust-pill semust-pill--<?php echo esc_attr($semust_state); ?>" id="semust-sera-state" data-state="<?php echo esc_attr($semust_state); ?>"><?php echo esc_html(SEMUST_Sera_Panel::state_label($semust_state)); ?></span>
        <a class="button semust-head-action" href="<?php echo esc_url(SEMUST_Sera_Panel::app_url()); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open in SEMUST', 'semust'); ?></a>
    </div>
    <p class="semust-fresh<?php echo $semust_fresh['stale'] ? ' semust-fresh--stale' : ''; ?>" id="semust-sera-fresh"><?php echo esc_html($semust_fresh['text']); ?></p>
    <?php if ($semust_stopped) : ?>
        <div class="notice notice-success" role="status"><p><?php esc_html_e('Sera is stopped. It makes no changes on this site until you allow it again.', 'semust'); ?></p></div>
    <?php endif; ?>

    <?php if ($semust_state === 'waiting_permission' || $semust_state === 'stopped') : ?>
    <div class="semust-box" id="semust-sera-consent">
        <h2><?php echo esc_html($semust_state === 'stopped' ? __('Sera is stopped on this site', 'semust') : __('Allow Sera to work on this site', 'semust')); ?></h2>
        <p><?php esc_html_e('Titles and meta descriptions, Open Graph, image alt text, headings and internal links, each one recorded and undoable here. Sera never touches theme or PHP files, users, plugins or external links.', 'semust'); ?></p>
        <form method="post" action="<?php echo $semust_post; ?>" id="semust-sera-allow">
            <input type="hidden" name="action" value="semust_sera_settings" />
            <?php wp_nonce_field('semust_sera_settings'); ?>
            <input type="hidden" name="semust_sera_mode" value="1" />
            <input type="hidden" name="_semust_back" value="<?php echo esc_attr(admin_url('admin.php?page=' . SEMUST_Sera_Panel::PAGE_OVERVIEW)); ?>" />
            <input type="hidden" name="semust_sera_daily_cap" value="<?php echo (int) SEMUST_Sera::site_cap(); ?>" />
            <?php if ($semust_state === 'waiting_permission') : ?>
            <fieldset class="semust-sera-presets"><legend><strong><?php esc_html_e('How freely may Sera work here?', 'semust'); ?></strong></legend>
                <p><label><input type="radio" name="semust_sera_preset" value="temkinli" />
                    <?php esc_html_e('Cautious: every change needs my approval in WordPress', 'semust'); ?></label></p>
                <p><label><input type="radio" name="semust_sera_preset" value="dengeli" checked="checked" />
                    <?php esc_html_e('Balanced (recommended): alt text, Open Graph and internal links on their own; titles, metas and headings after approval; canonical, noindex and redirects off', 'semust'); ?></label></p>
            </fieldset>
            <?php endif; ?>
            <p><button type="submit" class="button button-primary"><?php echo esc_html($semust_state === 'stopped' ? __('Let Sera work again', 'semust') : __('Allow Sera', 'semust')); ?></button>
                <a href="<?php echo esc_url(admin_url('admin.php?page=' . SEMUST_Sera_Panel::PAGE_PERMISSIONS)); ?>"><?php esc_html_e('See every permission', 'semust'); ?></a></p>
        </form>
    </div>
    <?php endif; ?>

    <?php if (!empty($semust_status['text'])) : ?>
        <p class="semust-status-text"><?php echo esc_html($semust_status['text']); ?></p>
    <?php endif; ?>

    <?php foreach (isset($semust_panel['alerts']) ? $semust_panel['alerts'] : [] as $semust_alert) : ?>
        <div class="semust-alert" role="alert"><?php echo esc_html($semust_alert['text']); ?>
            <?php if ($semust_alert['url'] !== '') : ?> <a href="<?php echo esc_url($semust_alert['url']); ?>"><?php echo esc_html($semust_alert['url']); ?></a><?php endif; ?></div>
    <?php endforeach; ?>

    <div class="semust-grid">
        <div class="semust-box" id="semust-sera-today">
            <h2><?php esc_html_e('Today', 'semust'); ?></h2>
            <p class="semust-big" data-done="<?php echo (int) $semust_status['today_done']; ?>" data-planned="<?php echo (int) $semust_status['today_planned']; ?>">
                <?php echo esc_html(sprintf(__('%1$d of %2$d done', 'semust'), (int) $semust_status['today_done'], (int) $semust_status['today_planned'])); ?></p>
            <?php if (!empty($semust_panel['today'])) : ?>
            <ul class="semust-list">
                <?php foreach (array_slice($semust_panel['today'], 0, 10) as $semust_item) : ?>
                <li><span class="semust-dot semust-dot--<?php echo esc_attr($semust_item['status']); ?>"></span>
                    <?php echo esc_html(SEMUST_Sera_Panel::group_label($semust_item['group'], $semust_item['label'])); ?> ·
                    <?php if ($semust_item['url'] !== '') : ?><a href="<?php echo esc_url($semust_item['url']); ?>"><?php echo esc_html($semust_item['title'] !== '' ? $semust_item['title'] : $semust_item['url']); ?></a><?php else : echo esc_html($semust_item['title']); endif; ?></li>
                <?php endforeach; ?>
            </ul>
            <?php else : ?>
                <p class="semust-muted"><?php esc_html_e('Nothing planned for today.', 'semust'); ?></p>
            <?php endif; ?>
        </div>
        <div class="semust-box" id="semust-sera-tomorrow">
            <h2><?php esc_html_e('Tomorrow', 'semust'); ?></h2>
            <?php if (!empty($semust_panel['tomorrow'])) : ?>
            <ul class="semust-list">
                <?php foreach ($semust_panel['tomorrow'] as $semust_t) : ?>
                <li><?php echo esc_html(SEMUST_Sera_Panel::group_label($semust_t['group'], $semust_t['label'])); ?>: <strong><?php echo (int) $semust_t['count']; ?></strong></li>
                <?php endforeach; ?>
            </ul>
            <?php else : ?>
                <p class="semust-muted"><?php esc_html_e('Nothing planned for tomorrow yet.', 'semust'); ?></p>
            <?php endif; ?>
        </div>
    </div>

    <div class="semust-box" id="semust-sera-waiting">
        <h2><?php echo esc_html(sprintf(__('Waiting for your approval (%d)', 'semust'), count($semust_open))); ?></h2>
        <?php if ($semust_open) : ?>
        <ul class="semust-list">
            <?php foreach (array_slice($semust_open, 0, 5) as $semust_w) : ?>
            <li><span class="semust-badge semust-badge--tier<?php echo (int) $semust_w['tier']; ?>"><?php echo esc_html(SEMUST_Sera_Panel::tier_label($semust_w['tier'])); ?></span>
                <?php echo esc_html(SEMUST_Sera_Panel::group_label($semust_w['group'], $semust_w['label'])); ?> ·
                <?php echo esc_html($semust_w['title'] !== '' ? $semust_w['title'] : $semust_w['url']); ?></li>
            <?php endforeach; ?>
        </ul>
        <p><a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=' . SEMUST_Sera_Panel::PAGE_APPROVALS)); ?>"><?php esc_html_e('Review them', 'semust'); ?></a></p>
        <?php else : ?>
            <p class="semust-muted"><?php esc_html_e('Nothing waits for you.', 'semust'); ?></p>
        <?php endif; ?>
    </div>

    <div class="semust-box" id="semust-sera-recent">
        <h2><?php esc_html_e('Sera\'s last changes', 'semust'); ?></h2>
        <?php if ($semust_recent) : ?>
        <ul class="semust-list">
            <?php foreach ($semust_recent as $semust_row) : $semust_e = $semust_row['entry']; ?>
            <li><?php echo esc_html(SEMUST_Sera_Panel::field_label($semust_e['field'])); ?> ·
                <a href="<?php echo esc_url(get_permalink($semust_row['post_id'])); ?>"><?php echo esc_html(get_the_title($semust_row['post_id'])); ?></a>
                <span class="semust-muted"><?php echo esc_html(wp_trim_words(SEMUST_Change_Journal::norm($semust_e['after']), 10)); ?></span></li>
            <?php endforeach; ?>
        </ul>
        <?php else : ?>
            <p class="semust-muted"><?php esc_html_e('Sera has not changed anything on this site yet.', 'semust'); ?></p>
        <?php endif; ?>
        <p><a href="<?php echo esc_url(admin_url('admin.php?page=' . SEMUST_Sera_Panel::PAGE_CHANGES)); ?>"><?php esc_html_e('All changes', 'semust'); ?></a></p>
    </div>

    <?php if (!empty($semust_panel['weekly'])) : ?>
    <div class="semust-box" id="semust-sera-weekly">
        <h2><?php esc_html_e('This week', 'semust'); ?></h2>
        <p><?php echo esc_html($semust_panel['weekly']['text']); ?></p>
        <?php if ($semust_panel['weekly']['app_url'] !== '') : ?>
            <p><a href="<?php echo esc_url($semust_panel['weekly']['app_url']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Read it in SEMUST', 'semust'); ?></a></p>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if (SEMUST_Sera::enabled()) : ?>
    <div class="semust-box semust-box--danger">
        <h2><?php esc_html_e('Stop Sera', 'semust'); ?></h2>
        <p><?php esc_html_e('Sera makes no more changes until you allow it again. Its changes stay; you can undo them under Changes.', 'semust'); ?></p>
        <form method="post" action="<?php echo $semust_post; ?>" id="semust-sera-stop">
            <input type="hidden" name="action" value="semust_sera_stop" />
            <?php wp_nonce_field('semust_sera_stop'); ?>
            <button type="submit" class="button semust-button-danger"><?php esc_html_e('Stop Sera', 'semust'); ?></button>
        </form>
    </div>
    <?php endif; ?>
</div>
