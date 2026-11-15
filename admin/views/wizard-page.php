<?php
if (!defined('ABSPATH')) exit;

$all_post_types = get_post_types(['public' => true], 'objects');
$site_description = get_bloginfo('description');
?>
<div class="wrap">
    <div class="semust-wizard">
        <!-- Step Indicator -->
        <div class="semust-wizard-steps">
            <div class="semust-wizard-step active" data-step="1">1</div>
            <div class="semust-wizard-step-line" id="wizard-line-1"></div>
            <div class="semust-wizard-step" data-step="2">2</div>
            <div class="semust-wizard-step-line" id="wizard-line-2"></div>
            <div class="semust-wizard-step" data-step="3">3</div>
        </div>

        <!-- Step 1: Connect -->
        <div class="semust-wizard-panel" id="wizard-step-1">
            <div class="semust-wizard-header">
                <div class="semust-wizard-logo">
                    <img src="<?php echo esc_url(SEMUST_PLUGIN_URL . 'assets/semust-logo.svg'); ?>" alt="SEMUST" />
                </div>
                <h1><?php esc_html_e('Welcome to SEMUST', 'semust'); ?></h1>
                <p><?php esc_html_e('Connect your WordPress site to SEMUST in just a few steps.', 'semust'); ?></p>
            </div>

            <div class="semust-wizard-body">
                <label for="wizard-api-key" class="semust-wizard-label">
                    <?php esc_html_e('Your API Key', 'semust'); ?>
                </label>
                <div class="semust-wizard-input-group">
                    <input type="text"
                           id="wizard-api-key"
                           class="regular-text"
                           placeholder="sk_live_..."
                           autocomplete="off" />
                    <button type="button" id="wizard-verify-btn" class="button button-secondary">
                        <?php esc_html_e('Verify Connection', 'semust'); ?>
                    </button>
                </div>
                <div id="wizard-verify-result"></div>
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
            </div>

            <div class="semust-wizard-footer">
                <?php
                // Skipping must never lose a key the user already typed. JS saves
                // it first when the field is filled but not yet verified; without
                // JS this stays a plain link and simply navigates away.
                ?>
                <a href="<?php echo esc_url(admin_url('options-general.php?page=semust')); ?>"
                   id="wizard-skip-btn" class="button">
                    <?php esc_html_e('Skip Setup', 'semust'); ?>
                </a>
                <button type="button" id="wizard-next-1" class="button button-primary" disabled>
                    <?php esc_html_e('Next', 'semust'); ?> &rarr;
                </button>
            </div>
        </div>

        <!-- Step 2: Configure llms.txt -->
        <div class="semust-wizard-panel" id="wizard-step-2" style="display:none;">
            <div class="semust-wizard-header">
                <h2><?php esc_html_e('Configure llms.txt for AI', 'semust'); ?></h2>
                <p><?php esc_html_e('Help AI models understand your site content.', 'semust'); ?></p>
            </div>

            <!-- llms.txt existence check result -->
            <div id="wizard-llms-check-result" style="display:none; margin-bottom: 16px;"></div>

            <div class="semust-wizard-body">
                <table class="form-table semust-wizard-form">
                    <!-- Post Types -->
                    <tr>
                        <th scope="row"><?php esc_html_e('Include Post Types', 'semust'); ?></th>
                        <td>
                            <div class="semust-checkbox-grid">
                                <?php foreach ($all_post_types as $type_slug => $type_obj) : ?>
                                    <label>
                                        <input type="checkbox"
                                               class="wizard-post-type"
                                               value="<?php echo esc_attr($type_slug); ?>"
                                               <?php checked(in_array($type_slug, ['post', 'page'], true)); ?> />
                                        <?php echo esc_html($type_obj->labels->name); ?>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </td>
                    </tr>

                    <!-- Site Description -->
                    <tr>
                        <th scope="row">
                            <label for="wizard-site-description"><?php esc_html_e('Site Description', 'semust'); ?></label>
                        </th>
                        <td>
                            <textarea id="wizard-site-description"
                                      rows="2"
                                      class="large-text"
                                      maxlength="500"
                                      placeholder="<?php echo esc_attr($site_description); ?>"
                            ></textarea>
                            <p class="description"><?php esc_html_e('Leave empty to use your site tagline.', 'semust'); ?></p>
                        </td>
                    </tr>

                    <!-- Schedule -->
                    <tr>
                        <th scope="row">
                            <label for="wizard-schedule"><?php esc_html_e('Auto-Update Schedule', 'semust'); ?></label>
                        </th>
                        <td>
                            <select id="wizard-schedule">
                                <option value="1"><?php esc_html_e('Every day', 'semust'); ?></option>
                                <option value="3" selected><?php esc_html_e('Every 3 days', 'semust'); ?></option>
                                <option value="7"><?php esc_html_e('Every week', 'semust'); ?></option>
                            </select>
                        </td>
                    </tr>

                    <!-- Sitemap -->
                    <tr>
                        <th scope="row"><?php esc_html_e('Sitemap Discovery', 'semust'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" id="wizard-sitemap" checked />
                                <?php esc_html_e('Also discover URLs from sitemap.xml', 'semust'); ?>
                            </label>
                        </td>
                    </tr>
                </table>
            </div>

            <div class="semust-wizard-footer">
                <button type="button" class="button wizard-back-btn" data-back="1">
                    &larr; <?php esc_html_e('Back', 'semust'); ?>
                </button>
                <button type="button" id="wizard-next-2" class="button button-primary">
                    <?php esc_html_e('Save & Continue', 'semust'); ?> &rarr;
                </button>
            </div>
        </div>

        <!-- Step 3: Success -->
        <div class="semust-wizard-panel" id="wizard-step-3" style="display:none;">
            <div class="semust-wizard-header" style="text-align: center;">
                <div class="semust-wizard-success-icon">&#10003;</div>
                <h2><?php esc_html_e("You're all set!", 'semust'); ?></h2>
                <p><?php esc_html_e('Your site is connected and llms.txt is configured.', 'semust'); ?></p>
            </div>

            <div class="semust-wizard-summary" id="wizard-summary">
                <div>&#10003; <?php esc_html_e('API key saved', 'semust'); ?></div>
                <div>&#10003; <?php esc_html_e('llms.txt enabled', 'semust'); ?></div>
                <div id="wizard-summary-schedule">&#10003; <?php echo esc_html(sprintf(__('Auto-update every %d days', 'semust'), 3)); ?></div>
            </div>

            <div style="text-align: center; margin-top: 24px;">
                <button type="button" id="wizard-generate-btn" class="button button-primary button-hero">
                    <?php esc_html_e('Generate llms.txt Now', 'semust'); ?>
                </button>
            </div>

            <!-- Reuse existing progress UI -->
            <div id="semust-llms-progress" style="display:none; margin-top: 16px;">
                <div class="semust-progress-wrap">
                    <div class="semust-progress-bar" id="semust-llms-progress-bar" style="width: 0%"></div>
                </div>
                <p class="semust-progress-text" id="semust-llms-progress-text"></p>
            </div>
            <div id="semust-llms-live-log" class="semust-live-log" style="display:none;"></div>

            <div class="semust-wizard-links">
                <a href="<?php echo esc_url(admin_url('options-general.php?page=semust')); ?>">
                    <?php esc_html_e('View Full Settings', 'semust'); ?>
                </a>
                <a href="<?php echo esc_url(home_url('/llms.txt')); ?>" target="_blank">
                    <?php esc_html_e('View /llms.txt', 'semust'); ?>
                </a>
            </div>
        </div>
    </div>
</div>
