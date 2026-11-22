<?php
if (!defined('ABSPATH')) exit;

$semust_api_key = get_option('semust_api_key', '');
// 1.8: one-click connect keeps only a hash of the key, so "configured" asks the auth class.
$semust_is_configured = SEMUST_Core::instance()->auth->is_configured();

// Mask API key for display (show only last 4 characters)
$semust_masked_key = '';
if ($semust_is_configured) {
    $semust_masked_key = str_repeat('*', 12) . SEMUST_Core::instance()->auth->key_last4();
}

// llms.txt settings
$semust_settings = get_option('semust_settings', []);
$llms_enabled = !empty($semust_settings['llms_enabled']);
$llms_post_types = $semust_settings['llms_post_types'] ?? ['post', 'page'];
$llms_exclude_categories = $semust_settings['llms_exclude_categories'] ?? [];
$llms_exclude_tags = $semust_settings['llms_exclude_tags'] ?? [];
$llms_max_entries = $semust_settings['llms_max_entries'] ?? 500;
$llms_schedule = $semust_settings['llms_schedule'] ?? 3;
$llms_last_generated = get_option('semust_llms_last_generated', '');
$llms_content = get_option('semust_llms_content', '');
$llms_log = get_option('semust_llms_log', []);
$llms_cron_status = get_option('semust_llms_cron_status', []);
$all_post_types = get_post_types(['public' => true], 'objects');
$all_categories = get_categories(['hide_empty' => false]);
$all_tags = get_tags(['hide_empty' => false, 'number' => 0]);
?>
<style>
/* Inline critical styles — bypasses WP Rocket cache */
h1.semust-page-title{font-size:0!important;line-height:0!important;height:0!important;margin:0!important;padding:0!important;visibility:hidden;overflow:hidden}
.semust-settings{max-width:700px;padding-top:8px;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}
.semust-header{display:flex;align-items:center;gap:16px;margin-bottom:20px;padding:20px 24px;background:#fff;border:1px solid #e5e5e0;border-radius:12px;box-shadow:0 1px 3px rgba(0,0,0,.04)}
.semust-header-text{flex:1;min-width:0}
.semust-settings-title{margin:0!important;padding:0!important;border:none!important;color:#17100e!important;font-size:20px!important;font-weight:600!important}
.semust-settings-subtitle{margin:4px 0 0!important;color:rgba(23,16,14,.6);font-size:14px}
.semust-logo{width:52px;height:52px;flex-shrink:0}
.semust-logo img{width:100%;height:100%;object-fit:contain;display:block}
.semust-wizard-btn{flex-shrink:0;white-space:nowrap}
/* Main tabs */
.semust-main-tabs{display:flex!important;border-bottom:2px solid #e5e5e0!important;margin-bottom:0!important;padding:0!important;background:transparent!important}
.semust-main-tabs .semust-main-tab{padding:14px 28px!important;margin:0 0 -2px 0!important;background:transparent!important;border:none!important;border-bottom:3px solid transparent!important;border-radius:0!important;box-shadow:none!important;font-size:14px!important;font-weight:600!important;color:rgba(23,16,14,.6)!important;cursor:pointer!important;transition:color .2s,border-color .2s!important;outline:none!important;line-height:1.4!important;height:auto!important}
.semust-main-tabs .semust-main-tab:hover{color:#17100e!important;background:rgba(0,0,0,.02)!important}
.semust-main-tabs .semust-main-tab.semust-main-tab--active{color:#b2562e!important;border-bottom-color:#b2562e!important;background:transparent!important}
.semust-main-tab-content{display:none}
.semust-main-tab-content.semust-main-tab-content--active{display:block}
/* Cards */
.semust-settings .semust-card{background:#fff;padding:24px;margin:20px 0;border:1px solid #e5e5e0;border-radius:12px;box-shadow:0 1px 3px rgba(0,0,0,.04)}
.semust-settings .semust-card h2{margin:0 0 16px 0!important;padding:0 0 12px 0!important;border-bottom:1px solid #e5e5e0!important;color:#17100e!important;font-size:16px!important;font-weight:600!important}
/* Status */
.semust-status{padding:12px 16px;border-radius:8px;font-weight:500;font-size:14px;display:flex;align-items:center;gap:8px}
.semust-status--connected{background:#d1fae5;color:#065f46;border:1px solid #a7f3d0}
.semust-status--connected::before{content:"\2713";font-weight:700}
.semust-status--disconnected{background:#fee2e2;color:#991b1b;border:1px solid #fecaca}
.semust-status--disconnected::before{content:"\2717";font-weight:700}
/* Form inputs */
.semust-card input[type="text"],.semust-card input[type="password"],.semust-card input[type="number"],.semust-card select,.semust-card textarea{border:1px solid #e5e5e0;border-radius:8px;padding:10px 14px;font-size:14px}
.semust-card input:focus,.semust-card select:focus,.semust-card textarea:focus{border-color:#b2562e;box-shadow:0 0 0 3px rgba(178,86,46,.1);outline:none}
/* Searchable list */
.semust-searchable-list-header{display:flex;gap:8px;align-items:center;margin-bottom:8px}
.semust-searchable-list-header .semust-search-input{flex:1;border:1px solid #e5e5e0!important;border-radius:6px!important;padding:6px 10px!important;font-size:13px!important}
.semust-searchable-list-count{font-size:12px;color:rgba(23,16,14,.6);margin-top:6px}
.semust-searchable-item.semust-hidden{display:none!important}
.semust-checkbox-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}
.semust-checkbox-grid label{display:flex;align-items:center;gap:6px;font-size:13px;color:#17100e;cursor:pointer}
.semust-checkbox-grid--scrollable{max-height:200px;overflow-y:auto;padding:8px;border:1px solid #e5e5e0;border-radius:8px}
</style>
<div class="wrap">
    <h1 class="semust-page-title"><?php esc_html_e('SEMUST SEO Plugin', 'semust'); ?></h1>

    <div class="semust-settings">

    <!-- Header with Logo -->
    <div class="semust-header">
        <div class="semust-logo">
            <img src="<?php echo esc_url(SEMUST_PLUGIN_URL . 'assets/semust-logo.svg'); ?>" alt="SEMUST" />
        </div>
        <div class="semust-header-text">
            <h2 class="semust-settings-title"><?php esc_html_e('SEMUST SEO Plugin', 'semust'); ?></h2>
            <p class="semust-settings-subtitle">
                <?php esc_html_e('Connect your WordPress site to SEMUST SEO platform', 'semust'); ?>
            </p>
        </div>
        <a href="<?php echo esc_url(admin_url('admin.php?page=semust-wizard')); ?>" class="button button-secondary semust-wizard-btn">
            <?php esc_html_e('Run Setup Wizard', 'semust'); ?>
        </a>
    </div>

    <!-- Main Tabs -->
    <div class="semust-main-tabs">
        <button type="button" class="semust-main-tab semust-main-tab--active" data-main-tab="connection">
            <?php esc_html_e('API Connection', 'semust'); ?>
        </button>
        <button type="button" class="semust-main-tab" data-main-tab="llms">
            <?php esc_html_e('llms.txt Generator', 'semust'); ?>
        </button>
    </div>

    <!-- ================================================================= -->
    <!-- TAB 1: API Connection -->
    <!-- ================================================================= -->
    <div class="semust-main-tab-content semust-main-tab-content--active" id="semust-maintab-connection">

        <?php SEMUST_Connect::render_cards(); ?>

        <!-- Connection Status -->
        <div class="semust-card">
            <h2><?php esc_html_e('Connection Status', 'semust'); ?></h2>
            <?php if ($semust_is_configured): ?>
                <div class="semust-status semust-status--connected">
                    <?php esc_html_e('Connected - Your API key is saved. Test the connection from your SEMUST dashboard.', 'semust'); ?>
                </div>
            <?php else: ?>
                <div class="semust-status semust-status--disconnected">
                    <?php esc_html_e('Not connected - Enter your SEMUST API key below', 'semust'); ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- API Configuration -->
        <div class="semust-card">
            <h2><?php esc_html_e('API Configuration', 'semust'); ?></h2>
            <form method="post" action="options.php">
                <?php
                settings_fields(SEMUST_Admin::API_GROUP);
                wp_nonce_field('semust_settings_save', 'semust_nonce');
                ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">
                            <label for="semust_api_key"><?php esc_html_e('SEMUST API Key', 'semust'); ?></label>
                        </th>
                        <td>
                            <div class="semust-api-key-group">
                                <?php
                                // Deliberately NOT pre-filled with the stored key. Rendering the
                                // secret into the page let a password manager overwrite or clear
                                // the field and silently wipe the key on save. An empty submit now
                                // means "leave unchanged"; the masked value below shows what is
                                // stored, and removal has its own explicit checkbox.
                                ?>
                                <input type="password"
                                       id="semust_api_key"
                                       name="semust_api_key"
                                       value=""
                                       class="regular-text"
                                       placeholder="<?php echo $semust_is_configured
                                           ? esc_attr__('Leave empty to keep the current key', 'semust')
                                           : 'sk_live_...'; ?>"
                                       autocomplete="off">
                                <button type="button" id="semust_toggle_key" class="button button-secondary semust-toggle-btn">
                                    <?php esc_html_e('Show', 'semust'); ?>
                                </button>
                            </div>
                            <?php if ($semust_is_configured): ?>
                                <p class="description semust-helper-text">
                                    <?php
                                    echo wp_kses(
                                        sprintf(__('Current key: %s', 'semust'), '<code>' . esc_html($semust_masked_key) . '</code>'),
                                        ['code' => []]
                                    );
                                    ?>
                                </p>
                                <p class="description">
                                    <label>
                                        <input type="checkbox" name="semust_remove_api_key" value="1">
                                        <?php esc_html_e('Remove the saved API key and disconnect this site', 'semust'); ?>
                                    </label>
                                </p>
                            <?php endif; ?>
                            <p class="description">
                                <?php
                                echo wp_kses(
                                    sprintf(
                                        __('Find your key in %1$sSEMUST%2$s: open your project, then Settings → Integrations → WordPress', 'semust'),
                                        '<a href="https://app.semust.com/projects" target="_blank">',
                                        '</a>'
                                    ),
                                    ['a' => ['href' => [], 'target' => []]]
                                );
                                ?>
                            </p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(__('Save Settings', 'semust')); ?>
            </form>
        </div>

        <!-- How it Works -->
        <div class="semust-card">
            <h2><?php esc_html_e('How it works', 'semust'); ?></h2>
            <ol>
                <li><?php esc_html_e('Copy your API key from the SEMUST dashboard', 'semust'); ?></li>
                <li><?php esc_html_e('Paste it in the field above and save', 'semust'); ?></li>
                <li><?php esc_html_e('Run an internal link analysis in SEMUST', 'semust'); ?></li>
                <li><?php esc_html_e('When you approve link suggestions, they\'ll be automatically applied to your posts', 'semust'); ?></li>
            </ol>
            <div class="semust-info">
                <p>
                    <strong><?php esc_html_e('Note:', 'semust'); ?></strong>
                    <?php esc_html_e('SEMUST only modifies posts when you explicitly approve a link suggestion. Your content remains unchanged until you take action.', 'semust'); ?>
                </p>
            </div>
        </div>

        <!-- Technical Details -->
        <div class="semust-card">
            <h2><?php esc_html_e('Technical Details', 'semust'); ?></h2>
            <p><?php esc_html_e('Your WordPress site exposes these REST API endpoints for SEMUST:', 'semust'); ?></p>
            <code>GET <?php echo esc_url(rest_url('semust/v1/post')); ?></code>
            <code>POST <?php echo esc_url(rest_url('semust/v1/update-post')); ?></code>
            <code>GET <?php echo esc_url(rest_url('semust/v1/info')); ?></code>
            <p class="semust-footer-text">
                <?php
                echo wp_kses(
                    sprintf(__('Plugin version: %s', 'semust'), '<strong>' . esc_html(SEMUST_VERSION) . '</strong>'),
                    ['strong' => []]
                );
                ?>
            </p>
        </div>

    </div><!-- end Tab 1 -->

    <!-- ================================================================= -->
    <!-- TAB 2: llms.txt Generator -->
    <!-- ================================================================= -->
    <div class="semust-main-tab-content" id="semust-maintab-llms">

        <!-- llms.txt Settings -->
        <div class="semust-card">
            <h2><?php esc_html_e('llms.txt Generator', 'semust'); ?></h2>
            <p><?php esc_html_e('Generate an llms.txt file that helps AI models understand your site content.', 'semust'); ?></p>

            <form method="post" action="options.php" id="semust-llms-form">
                <?php settings_fields(SEMUST_Admin::LLMS_GROUP); ?>
                <?php wp_nonce_field('semust_settings_save', 'semust_nonce'); ?>

                <table class="form-table">
                    <tr>
                        <th scope="row"><?php esc_html_e('Enable', 'semust'); ?></th>
                        <td>
                            <label class="semust-toggle">
                                <input type="checkbox"
                                       name="semust_settings[llms_enabled]"
                                       id="semust_llms_enabled"
                                       value="1"
                                       <?php checked($llms_enabled); ?>>
                                <span class="semust-toggle-slider"></span>
                                <?php esc_html_e('Enable llms.txt Generator', 'semust'); ?>
                            </label>
                        </td>
                    </tr>
                </table>

                <div id="semust-llms-options" style="<?php echo $llms_enabled ? '' : 'display:none;'; ?>">
                    <p class="description" style="margin-bottom: 16px;">
                        <?php esc_html_e('llms.txt is auto-generated from your homepage. llms-full.txt includes all pages from your database + crawled pages.', 'semust'); ?>
                    </p>
                    <table class="form-table">
                        <!-- Post Types (for llms-full.txt DB phase) -->
                        <tr>
                            <th scope="row"><?php esc_html_e('Include Post Types', 'semust'); ?></th>
                            <td>
                                <div class="semust-checkbox-grid">
                                    <?php foreach ($all_post_types as $type_slug => $type_obj) : ?>
                                        <label>
                                            <input type="checkbox"
                                                   name="semust_settings[llms_post_types][]"
                                                   value="<?php echo esc_attr($type_slug); ?>"
                                                   <?php checked(in_array($type_slug, $llms_post_types, true)); ?>>
                                            <?php echo esc_html($type_obj->labels->name); ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <p class="description"><?php esc_html_e('Post types to include in llms-full.txt. Homepage links are always crawled automatically.', 'semust'); ?></p>
                            </td>
                        </tr>

                        <!-- Exclude Categories (searchable) -->
                        <tr>
                            <th scope="row"><?php esc_html_e('Exclude Categories', 'semust'); ?></th>
                            <td>
                                <?php if (!empty($all_categories) && !is_wp_error($all_categories)) : ?>
                                    <div class="semust-searchable-list" data-type="categories">
                                        <div class="semust-searchable-list-header">
                                            <input type="text" class="semust-search-input" placeholder="<?php esc_attr_e('Search categories...', 'semust'); ?>" />
                                            <button type="button" class="button button-small semust-select-all"><?php esc_html_e('Select All', 'semust'); ?></button>
                                            <button type="button" class="button button-small semust-deselect-all"><?php esc_html_e('Deselect All', 'semust'); ?></button>
                                        </div>
                                        <div class="semust-checkbox-grid semust-checkbox-grid--scrollable">
                                            <?php foreach ($all_categories as $cat) : ?>
                                                <label class="semust-searchable-item" data-name="<?php echo esc_attr(mb_strtolower($cat->name)); ?>">
                                                    <input type="checkbox"
                                                           name="semust_settings[llms_exclude_categories][]"
                                                           value="<?php echo esc_attr($cat->term_id); ?>"
                                                           <?php checked(in_array($cat->term_id, $llms_exclude_categories, true)); ?>>
                                                    <?php echo esc_html($cat->name); ?>
                                                    <span class="semust-count">(<?php echo esc_html($cat->count); ?>)</span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                        <p class="semust-searchable-list-count">
                                            <?php echo esc_html(sprintf(__('%d categories', 'semust'), count($all_categories))); ?>
                                        </p>
                                    </div>
                                <?php else : ?>
                                    <p class="description"><?php esc_html_e('No categories found.', 'semust'); ?></p>
                                <?php endif; ?>
                            </td>
                        </tr>

                        <!-- Exclude Tags (searchable) -->
                        <tr>
                            <th scope="row"><?php esc_html_e('Exclude Tags', 'semust'); ?></th>
                            <td>
                                <?php if (!empty($all_tags) && !is_wp_error($all_tags)) : ?>
                                    <div class="semust-searchable-list" data-type="tags">
                                        <div class="semust-searchable-list-header">
                                            <input type="text" class="semust-search-input" placeholder="<?php esc_attr_e('Search tags...', 'semust'); ?>" />
                                            <button type="button" class="button button-small semust-select-all"><?php esc_html_e('Select All', 'semust'); ?></button>
                                            <button type="button" class="button button-small semust-deselect-all"><?php esc_html_e('Deselect All', 'semust'); ?></button>
                                        </div>
                                        <div class="semust-checkbox-grid semust-checkbox-grid--scrollable">
                                            <?php foreach ($all_tags as $tag) : ?>
                                                <label class="semust-searchable-item" data-name="<?php echo esc_attr(mb_strtolower($tag->name)); ?>">
                                                    <input type="checkbox"
                                                           name="semust_settings[llms_exclude_tags][]"
                                                           value="<?php echo esc_attr($tag->term_id); ?>"
                                                           <?php checked(in_array($tag->term_id, $llms_exclude_tags, true)); ?>>
                                                    <?php echo esc_html($tag->name); ?>
                                                    <span class="semust-count">(<?php echo esc_html($tag->count); ?>)</span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                        <p class="semust-searchable-list-count">
                                            <?php echo esc_html(sprintf(__('%d tags', 'semust'), count($all_tags))); ?>
                                        </p>
                                    </div>
                                <?php else : ?>
                                    <p class="description"><?php esc_html_e('No tags found.', 'semust'); ?></p>
                                <?php endif; ?>
                            </td>
                        </tr>

                        <!-- Max Entries -->
                        <tr>
                            <th scope="row">
                                <label for="semust_llms_max_entries"><?php esc_html_e('Maximum Entries', 'semust'); ?></label>
                            </th>
                            <td>
                                <input type="number"
                                       name="semust_settings[llms_max_entries]"
                                       id="semust_llms_max_entries"
                                       value="<?php echo esc_attr($llms_max_entries); ?>"
                                       min="10" max="5000" step="10" class="small-text">
                                <p class="description"><?php esc_html_e('Per post type. Default: 500', 'semust'); ?></p>
                            </td>
                        </tr>

                        <!-- Schedule -->
                        <tr>
                            <th scope="row">
                                <label for="semust_llms_schedule"><?php esc_html_e('Auto-Update Schedule', 'semust'); ?></label>
                            </th>
                            <td>
                                <select name="semust_settings[llms_schedule]" id="semust_llms_schedule">
                                    <option value="1" <?php selected($llms_schedule, 1); ?>><?php esc_html_e('Every day', 'semust'); ?></option>
                                    <option value="3" <?php selected($llms_schedule, 3); ?>><?php esc_html_e('Every 3 days', 'semust'); ?></option>
                                    <option value="7" <?php selected($llms_schedule, 7); ?>><?php esc_html_e('Every week', 'semust'); ?></option>
                                </select>
                            </td>
                        </tr>
                    </table>
                </div>

                <?php submit_button(__('Save llms.txt Settings', 'semust')); ?>
            </form>
        </div>

        <!-- Generate llms.txt -->
        <div class="semust-card" id="semust-llms-generate-card" style="<?php echo $llms_enabled ? '' : 'display:none;'; ?>">
            <h2><?php esc_html_e('Generate llms.txt', 'semust'); ?></h2>

            <div id="semust-llms-status" class="semust-llms-status">
                <?php if ($llms_last_generated) : ?>
                    <span class="semust-status semust-status--connected">
                        <?php echo esc_html(sprintf(__('Last generated: %s (%d URLs)', 'semust'), $llms_last_generated, count($llms_log))); ?>
                    </span>
                <?php else : ?>
                    <span class="semust-status semust-status--disconnected">
                        <?php esc_html_e('Not yet generated', 'semust'); ?>
                    </span>
                <?php endif; ?>
            </div>

            <?php if (!empty($llms_cron_status)) : ?>
                <div class="semust-cron-status" style="margin-top: 8px;">
                    <?php if (($llms_cron_status['status'] ?? '') === 'error') : ?>
                        <span class="semust-status semust-status--disconnected" style="font-size: 12px;">
                            <?php echo esc_html(sprintf(__('Last auto-update failed: %s — %s', 'semust'), $llms_cron_status['time'] ?? '', $llms_cron_status['message'] ?? '')); ?>
                        </span>
                    <?php elseif (($llms_cron_status['status'] ?? '') === 'success') : ?>
                        <p class="description" style="margin: 0;">
                            <?php echo esc_html(sprintf(__('Last auto-update: %s — %s', 'semust'), $llms_cron_status['time'] ?? '', $llms_cron_status['message'] ?? '')); ?>
                        </p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <p style="margin-top: 16px;" id="semust-llms-btn-wrap">
                <button type="button" id="semust-llms-generate-btn" class="button button-primary">
                    <?php esc_html_e('Generate Now', 'semust'); ?>
                </button>
                <button type="button" id="semust-llms-cancel-btn" class="button" style="display:none; margin-left: 8px; color: #991b1b;">
                    <?php esc_html_e('Cancel', 'semust'); ?>
                </button>
                <span id="semust-llms-lock-status" style="display:none; margin-left: 12px; color: rgba(23,16,14,.6); font-size: 13px;"></span>
            </p>

            <div id="semust-llms-progress" style="display:none; margin-top: 16px;">
                <div class="semust-progress-wrap">
                    <div class="semust-progress-bar" id="semust-llms-progress-bar" style="width: 0%"></div>
                </div>
                <p class="semust-progress-text" id="semust-llms-progress-text"></p>
            </div>

            <div id="semust-llms-live-log" class="semust-live-log" style="display:none;"></div>
        </div>

        <!-- Preview & Log -->
        <div class="semust-card" id="semust-llms-preview-card" style="<?php echo ($llms_enabled && !empty($llms_content)) ? '' : 'display:none;'; ?>">
            <h2><?php esc_html_e('llms.txt Preview & Log', 'semust'); ?></h2>

            <div class="semust-tabs">
                <button type="button" class="semust-tab semust-tab--active" data-tab="preview">
                    <?php esc_html_e('Preview', 'semust'); ?>
                </button>
                <button type="button" class="semust-tab" data-tab="log">
                    <?php esc_html_e('Generation Log', 'semust'); ?>
                </button>
            </div>

            <div class="semust-tab-content" id="semust-tab-preview">
                <textarea id="semust-llms-preview" readonly rows="15" class="large-text code"><?php echo esc_textarea($llms_content); ?></textarea>
                <p style="margin-top: 8px;">
                    <?php esc_html_e('View live:', 'semust'); ?>
                    <a href="<?php echo esc_url(home_url('/llms.txt')); ?>" target="_blank">/llms.txt</a>
                    | <a href="<?php echo esc_url(home_url('/llms-full.txt')); ?>" target="_blank">/llms-full.txt</a>
                </p>
            </div>

            <div class="semust-tab-content" id="semust-tab-log" style="display:none;">
                <?php if (!empty($llms_log)) : ?>
                    <div class="semust-log-table-wrap">
                        <table class="semust-log-table widefat striped">
                            <thead>
                                <tr>
                                    <th><?php esc_html_e('Status', 'semust'); ?></th>
                                    <th><?php esc_html_e('URL', 'semust'); ?></th>
                                    <th><?php esc_html_e('Title', 'semust'); ?></th>
                                    <th><?php esc_html_e('Description', 'semust'); ?></th>
                                    <th><?php esc_html_e('Source', 'semust'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($llms_log as $log_entry) : ?>
                                    <tr>
                                        <td>
                                            <?php if (($log_entry['status'] ?? '') === 'ok') : ?>
                                                <span class="semust-log-status semust-log-status--ok">&#10003;</span>
                                            <?php else : ?>
                                                <span class="semust-log-status semust-log-status--warn">&#9888;</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="semust-log-url"><?php echo esc_html(wp_parse_url($log_entry['url'] ?? '', PHP_URL_PATH) ?: $log_entry['url']); ?></td>
                                        <td><?php echo esc_html(mb_substr($log_entry['title'] ?? '', 0, 40)); ?></td>
                                        <td class="semust-log-desc"><?php echo esc_html(mb_substr($log_entry['description'] ?? '', 0, 60)); ?></td>
                                        <td>
                                            <?php $desc_src = $log_entry['desc_source'] ?? 'none'; ?>
                                            <?php if ($desc_src !== 'none') : ?>
                                                <span class="semust-source-badge"><?php echo esc_html($desc_src); ?></span>
                                            <?php else : ?>
                                                <span class="semust-source-badge semust-source-badge--none">&mdash;</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="semust-log-summary">
                        <?php
                        $total_log = count($llms_log);
                        $with_desc = count(array_filter($llms_log, function($e) { return ($e['status'] ?? '') === 'ok'; }));
                        echo esc_html(sprintf(__('Total: %1$d URLs | %2$d with descriptions | %3$d without', 'semust'), $total_log, $with_desc, $total_log - $with_desc));
                        ?>
                    </p>
                <?php else : ?>
                    <p class="description"><?php esc_html_e('No generation log available. Generate llms.txt first.', 'semust'); ?></p>
                <?php endif; ?>
            </div>
        </div>

    </div><!-- end Tab 2 -->

    </div><!-- .semust-settings -->
</div><!-- .wrap -->

<script>
(function(){
    var ajaxUrl = '<?php echo esc_url(admin_url('admin-ajax.php')); ?>';
    var nonce = '<?php echo wp_create_nonce('semust_llms_nonce'); ?>';

    /* ===== Main tabs ===== */
    var mainTabs = document.querySelectorAll('.semust-main-tab');
    var mainContents = document.querySelectorAll('.semust-main-tab-content');

    function switchTab(tabName) {
        mainTabs.forEach(function(t) { t.classList.remove('semust-main-tab--active'); });
        mainContents.forEach(function(c) { c.classList.remove('semust-main-tab-content--active'); });
        var btn = document.querySelector('[data-main-tab="' + tabName + '"]');
        var panel = document.getElementById('semust-maintab-' + tabName);
        if (btn) btn.classList.add('semust-main-tab--active');
        if (panel) panel.classList.add('semust-main-tab-content--active');
        try { history.replaceState(null, '', '?page=semust&tab=' + tabName); } catch(e) {}
    }

    mainTabs.forEach(function(tab) {
        tab.addEventListener('click', function(e) { e.preventDefault(); switchTab(this.getAttribute('data-main-tab')); });
    });

    var params = new URLSearchParams(window.location.search);
    var activeTab = params.get('tab');
    if (activeTab && document.getElementById('semust-maintab-' + activeTab)) switchTab(activeTab);

    /* ===== llms.txt toggle ===== */
    var llmsToggle = document.getElementById('semust_llms_enabled');
    var llmsOpts = document.getElementById('semust-llms-options');
    var llmsGenCard = document.getElementById('semust-llms-generate-card');
    if (llmsToggle && llmsOpts) {
        llmsToggle.addEventListener('change', function() {
            llmsOpts.style.display = this.checked ? '' : 'none';
            if (llmsGenCard) llmsGenCard.style.display = this.checked ? '' : 'none';
        });
    }

    /* ===== Searchable lists ===== */
    document.querySelectorAll('.semust-searchable-list').forEach(function(list) {
        var input = list.querySelector('.semust-search-input');
        var items = list.querySelectorAll('.semust-searchable-item');
        var countEl = list.querySelector('.semust-searchable-list-count');
        var total = items.length;

        if (input) {
            input.addEventListener('input', function() {
                var q = this.value.toLowerCase().trim(), vis = 0;
                items.forEach(function(item) {
                    var match = !q || (item.getAttribute('data-name') || '').indexOf(q) !== -1;
                    item.classList.toggle('semust-hidden', !match);
                    if (match) vis++;
                });
                if (countEl) countEl.textContent = q ? (vis + ' / ' + total) : (total + ' items');
            });
        }
        var selAll = list.querySelector('.semust-select-all');
        var deselAll = list.querySelector('.semust-deselect-all');
        if (selAll) selAll.addEventListener('click', function() {
            items.forEach(function(i) { if (!i.classList.contains('semust-hidden')) { var c = i.querySelector('input[type="checkbox"]'); if (c) c.checked = true; } });
        });
        if (deselAll) deselAll.addEventListener('click', function() {
            items.forEach(function(i) { if (!i.classList.contains('semust-hidden')) { var c = i.querySelector('input[type="checkbox"]'); if (c) c.checked = false; } });
        });
    });

    /* ===== Preview/Log sub-tabs ===== */
    document.querySelectorAll('.semust-tab').forEach(function(tab) {
        tab.addEventListener('click', function() {
            var target = this.getAttribute('data-tab');
            document.querySelectorAll('.semust-tab').forEach(function(t) { t.classList.remove('semust-tab--active'); });
            document.querySelectorAll('.semust-tab-content').forEach(function(c) { c.style.display = 'none'; });
            this.classList.add('semust-tab--active');
            var panel = document.getElementById('semust-tab-' + target);
            if (panel) panel.style.display = '';
        });
    });

    /* ===== AJAX helper ===== */
    function post(action, data) {
        var fd = new FormData();
        fd.append('action', action);
        fd.append('nonce', nonce);
        if (data) { for (var k in data) { if (data.hasOwnProperty(k)) fd.append(k, data[k]); } }

        var ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
        var tid = ctrl ? setTimeout(function() { ctrl.abort(); }, 60000) : null;
        var opts = { method: 'POST', credentials: 'same-origin', body: fd };
        if (ctrl) opts.signal = ctrl.signal;

        return fetch(ajaxUrl, opts).then(function(r) {
            if (tid) clearTimeout(tid);
            var ct = r.headers.get('content-type') || '';
            if (!ct.includes('application/json')) throw new Error('Server error (non-JSON response). Check PHP error logs.');
            return r.json();
        }).then(function(j) {
            if (j && j.success) return j.data;
            throw new Error(j && j.data && j.data.message ? j.data.message : 'Unknown error');
        }).catch(function(err) {
            if (tid) clearTimeout(tid);
            if (err && err.name === 'AbortError') throw new Error('Request timed out. Try reducing max entries or check server performance.');
            throw err;
        });
    }

    /* ===== Generation: Generate / Cancel / Status ===== */
    var genBtn = document.getElementById('semust-llms-generate-btn');
    var cancelBtn = document.getElementById('semust-llms-cancel-btn');
    var lockStatus = document.getElementById('semust-llms-lock-status');
    var progressWrap = document.getElementById('semust-llms-progress');
    var progressBar = document.getElementById('semust-llms-progress-bar');
    var progressText = document.getElementById('semust-llms-progress-text');
    var liveLog = document.getElementById('semust-llms-live-log');
    var previewCard = document.getElementById('semust-llms-preview-card');
    var isGenerating = false;

    window.addEventListener('beforeunload', function(e) { if (isGenerating) { e.preventDefault(); e.returnValue = ''; } });

    /* Check lock status on page load */
    if (genBtn) {
        post('semust_llms_status', {}).then(function(data) {
            if (data.generating) {
                lockStatus.textContent = 'Generation in progress...';
                lockStatus.style.display = '';
                cancelBtn.style.display = '';
            }
        }).catch(function() {});
    }

    /* Cancel button */
    if (cancelBtn) {
        cancelBtn.addEventListener('click', function() {
            cancelBtn.disabled = true;
            post('semust_llms_cancel', {}).then(function() {
                isGenerating = false;
                genBtn.disabled = false;
                genBtn.textContent = 'Generate Now';
                cancelBtn.style.display = 'none';
                cancelBtn.disabled = false;
                lockStatus.style.display = 'none';
                if (progressWrap) progressWrap.style.display = 'none';
                if (liveLog) liveLog.style.display = 'none';
                addLog('info', 'Generation cancelled.');
            }).catch(function() { cancelBtn.disabled = false; });
        });
    }

    /* Generate button */
    if (genBtn) {
        genBtn.addEventListener('click', function() {
            if (isGenerating) return;
            startGeneration();
        });
    }

    function startGeneration() {
        isGenerating = true;
        genBtn.disabled = true;
        genBtn.textContent = 'Discovering URLs...';
        cancelBtn.style.display = '';
        lockStatus.style.display = 'none';
        if (progressWrap) { progressWrap.style.display = ''; progressBar.style.width = '0%'; }
        if (liveLog) { liveLog.style.display = ''; liveLog.innerHTML = ''; }
        if (progressText) progressText.textContent = 'Discovering URLs...';

        post('semust_llms_discover', {}).then(function(data) {
            addLog('info', data.message);
            if (data.total === 0) { finish('No URLs found.'); return; }
            return processBatches(0, data.total, data.batch_size || 20);
        }).then(function() {
            if (!isGenerating) return;
            if (progressText) progressText.textContent = 'Finalizing...';
            genBtn.textContent = 'Finalizing...';
            return post('semust_llms_finalize', {});
        }).then(function(data) {
            if (!data || !isGenerating) return;
            if (progressBar) progressBar.style.width = '100%';
            addLog('ok', 'Done! ' + data.stats.total + ' URLs, ' + data.stats.with_description + ' with descriptions.');

            var preview = document.getElementById('semust-llms-preview');
            if (preview) preview.value = data.content;
            if (previewCard) previewCard.style.display = '';

            var statusDiv = document.getElementById('semust-llms-status');
            if (statusDiv) {
                statusDiv.innerHTML = '<span class="semust-status semust-status--connected">' +
                    esc('Last generated: ' + data.generated_at + ' (' + data.stats.total + ' URLs)') + '</span>';
            }
            finish('Done!');
        }).catch(function(err) {
            var msg = err && err.message ? err.message : String(err);
            addLog('warn', 'Error: ' + msg);
            if (progressText) progressText.textContent = 'Failed: ' + msg;

            // Auto-clear lock on timeout so user can retry immediately
            post('semust_llms_cancel', {}).catch(function() {});
            finish(null);
        });
    }

    function processBatches(offset, total, batchSize) {
        if (offset >= total || !isGenerating) return Promise.resolve();
        genBtn.textContent = 'Processing... (' + offset + '/' + total + ')';

        return post('semust_llms_process_batch', { offset: offset, batch_size: batchSize }).then(function(data) {
            var pct = Math.min(Math.round((data.processed / total) * 100), 99);
            if (progressBar) progressBar.style.width = pct + '%';
            if (progressText) progressText.textContent = data.processed + ' / ' + total + ' (' + pct + '%)';

            if (data.log) {
                data.log.forEach(function(entry) {
                    var s = entry.status === 'ok' ? 'ok' : 'warn';
                    var path = entry.url; try { path = new URL(entry.url).pathname; } catch(e) {}
                    var m = path;
                    if (entry.description) m += ' \u2014 "' + entry.description + '"';
                    if (entry.desc_source && entry.desc_source !== 'none') m += ' (' + entry.desc_source + ')';
                    else if (s === 'warn') m += ' \u2014 No description';
                    addLog(s, m);
                });
            }
            if (data.done) return Promise.resolve();
            return processBatches(data.offset, total, batchSize);
        });
    }

    function finish(msg) {
        isGenerating = false;
        genBtn.disabled = false;
        genBtn.textContent = 'Generate Now';
        cancelBtn.style.display = 'none';
        lockStatus.style.display = 'none';
        if (msg && progressText) progressText.textContent = msg;
    }

    function addLog(status, message) {
        if (!liveLog) return;
        var div = document.createElement('div');
        div.style.cssText = 'padding:2px 8px;border-left:3px solid ' +
            (status === 'ok' ? '#10b981' : status === 'warn' ? '#f59e0b' : '#60a5fa') +
            ';color:#e0e0e0;font-size:12px;font-family:monospace;word-break:break-all;margin:1px 0;';
        var icon = status === 'ok' ? '\u2713 ' : status === 'warn' ? '\u26A0 ' : '\u2139 ';
        div.textContent = icon + message;
        liveLog.appendChild(div);
        liveLog.scrollTop = liveLog.scrollHeight;
    }

    function esc(s) { var d = document.createElement('div'); d.appendChild(document.createTextNode(s)); return d.innerHTML; }
})();
</script>
