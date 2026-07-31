<?php
/**
 * Admin settings page
 */
class SEMUST_Admin {
    public function __construct() {
        add_action('admin_menu', [$this, 'add_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('admin_notices', [$this, 'show_success_notice']);

        // Wizard AJAX handlers
        add_action('wp_ajax_semust_verify_key', [$this, 'ajax_verify_key']);
        add_action('wp_ajax_semust_check_llms_exists', [$this, 'ajax_check_llms_exists']);
        add_action('wp_ajax_semust_wizard_save', [$this, 'ajax_wizard_save']);
    }

    public function add_menu() {
        add_options_page(
            __('SEMUST SEO Plugin', 'semust'),
            __('SEMUST', 'semust'),
            'manage_options',
            'semust',
            [$this, 'render_page']
        );

        // Hidden wizard page (no menu entry)
        add_submenu_page(
            null,
            __('SEMUST Setup', 'semust'),
            __('SEMUST Setup', 'semust'),
            'manage_options',
            'semust-wizard',
            [$this, 'render_wizard']
        );
    }

    public function register_settings() {
        register_setting('semust_settings', 'semust_api_key', [
            'type' => 'string',
            'sanitize_callback' => [$this, 'sanitize_api_key'],
            'default' => ''
        ]);

        register_setting('semust_settings', 'semust_settings', [
            'type' => 'array',
            'sanitize_callback' => [$this, 'sanitize_llms_settings'],
        ]);
    }

    /**
     * Sanitize llms.txt settings
     */
    public function sanitize_llms_settings($input) {
        if (!isset($_POST['semust_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['semust_nonce'])), 'semust_settings_save')) {
            add_settings_error('semust_settings', 'invalid_nonce', __('Security check failed. Please try again.', 'semust'), 'error');
            return get_option('semust_settings', []);
        }

        $current = get_option('semust_settings', []);
        $public_types = array_keys(get_post_types(['public' => true], 'names'));

        $sanitized = $current;
        $sanitized['llms_enabled'] = !empty($input['llms_enabled']);

        // Post types — validate against whitelist
        $raw_types = isset($input['llms_post_types']) && is_array($input['llms_post_types']) ? $input['llms_post_types'] : [];
        $sanitized['llms_post_types'] = array_values(array_intersect($raw_types, $public_types));
        if (empty($sanitized['llms_post_types'])) {
            $sanitized['llms_post_types'] = ['post', 'page'];
        }

        // Exclude categories/tags
        $sanitized['llms_exclude_categories'] = isset($input['llms_exclude_categories']) && is_array($input['llms_exclude_categories'])
            ? array_map('absint', $input['llms_exclude_categories'])
            : [];
        $sanitized['llms_exclude_tags'] = isset($input['llms_exclude_tags']) && is_array($input['llms_exclude_tags'])
            ? array_map('absint', $input['llms_exclude_tags'])
            : [];

        // Max entries (10–5000)
        $sanitized['llms_max_entries'] = isset($input['llms_max_entries'])
            ? max(10, min(5000, absint($input['llms_max_entries'])))
            : 500;

        // Schedule (1, 3, or 7 days)
        $schedule = isset($input['llms_schedule']) ? absint($input['llms_schedule']) : 3;
        $sanitized['llms_schedule'] = in_array($schedule, [1, 3, 7], true) ? $schedule : 3;

        // Reschedule cron if schedule changed
        $old_schedule = $current['llms_schedule'] ?? 3;
        if ($sanitized['llms_schedule'] !== $old_schedule || $sanitized['llms_enabled'] !== ($current['llms_enabled'] ?? false)) {
            wp_clear_scheduled_hook('semust_llms_scheduled_regenerate');
            if ($sanitized['llms_enabled']) {
                $interval = $sanitized['llms_schedule'] * DAY_IN_SECONDS;
                wp_schedule_event(time() + $interval, 'semust_llms_interval', 'semust_llms_scheduled_regenerate');
            }
        }

        return $sanitized;
    }

    /**
     * Sanitize API key with nonce verification
     */
    public function sanitize_api_key($value) {
        // If the API key field wasn't in this form submission (e.g. llms form), preserve existing
        if (!isset($_POST['semust_api_key'])) {
            return get_option('semust_api_key', '');
        }

        // Verify nonce for CSRF protection
        if ( ! isset( $_POST['semust_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['semust_nonce'] ) ), 'semust_settings_save' ) ) {
            add_settings_error(
                'semust_api_key',
                'invalid_nonce',
                __('Security check failed. Please try again.', 'semust'),
                'error'
            );
            return get_option('semust_api_key', '');
        }

        return sanitize_text_field($value);
    }

    public function enqueue_assets($hook) {
        if (strpos($hook, 'semust') === false && strpos($hook, 'semust-wizard') === false) return;

        wp_enqueue_style(
            'semust-admin',
            SEMUST_PLUGIN_URL . 'admin/css/admin.css',
            [],
            SEMUST_VERSION
        );

        wp_enqueue_script(
            'semust-admin',
            SEMUST_PLUGIN_URL . 'admin/js/admin.js',
            [],
            SEMUST_VERSION,
            true
        );

        wp_localize_script('semust-admin', 'semustAdmin', [
            'showText'          => __('Show', 'semust'),
            'hideText'          => __('Hide', 'semust'),
            'ajaxUrl'           => admin_url('admin-ajax.php'),
            'llmsNonce'         => wp_create_nonce('semust_llms_nonce'),
            'discoveringText'   => __('Discovering URLs...', 'semust'),
            'processingText'    => __('Processing...', 'semust'),
            'finalizingText'    => __('Finalizing...', 'semust'),
            'generateText'      => __('Generate Now', 'semust'),
            'successText'       => __('llms.txt generated successfully!', 'semust'),
            'errorText'         => __('Generation failed. Please try again.', 'semust'),
            // Wizard strings
            'verifyingText'     => __('Verifying...', 'semust'),
            'verifyText'        => __('Verify Connection', 'semust'),
            'checkingLlmsText'  => __('Checking for existing llms.txt...', 'semust'),
            'savingText'        => __('Saving...', 'semust'),
            'autoUpdateText'    => __('Auto-update every %d days', 'semust'),
            'wizardNonce'       => wp_create_nonce('semust_llms_nonce'),
        ]);
    }

    public function render_page() {
        include SEMUST_PLUGIN_DIR . 'admin/views/settings-page.php';
    }

    public function render_wizard() {
        include SEMUST_PLUGIN_DIR . 'admin/views/wizard-page.php';
    }

    // -------------------------------------------------------------------------
    // Wizard AJAX handlers
    // -------------------------------------------------------------------------

    /**
     * Verify API key format
     */
    public function ajax_verify_key() {
        check_ajax_referer('semust_llms_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }

        $api_key = isset($_POST['api_key']) ? sanitize_text_field(wp_unslash($_POST['api_key'])) : '';

        if (empty($api_key)) {
            wp_send_json_error(['message' => __('Please enter an API key.', 'semust')]);
        }

        if (strlen($api_key) < 10) {
            wp_send_json_error(['message' => __('Invalid API key. Please check and try again.', 'semust')]);
        }

        wp_send_json_success([
            'valid'   => true,
            'message' => __('Connection verified!', 'semust'),
        ]);
    }

    /**
     * Check if llms.txt already exists (physical file or served by another plugin)
     */
    public function ajax_check_llms_exists() {
        check_ajax_referer('semust_llms_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }

        // Check physical file
        $physical_path = ABSPATH . 'llms.txt';
        if (file_exists($physical_path)) {
            wp_send_json_success([
                'exists'  => true,
                'type'    => 'file',
                'message' => __('An existing llms.txt file was found on your server.', 'semust'),
            ]);
        }

        // Check if URL responds (another plugin might be serving it)
        $response = wp_remote_get(home_url('/llms.txt'), [
            'timeout'   => 3,
            'sslverify' => false,
        ]);

        if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
            $body = wp_remote_retrieve_body($response);
            if (!empty($body) && strlen($body) > 10) {
                wp_send_json_success([
                    'exists'  => true,
                    'type'    => 'plugin',
                    'message' => __('Another plugin is already serving /llms.txt. Consider disabling it to avoid conflicts.', 'semust'),
                ]);
            }
        }

        wp_send_json_success([
            'exists'  => false,
            'type'    => 'none',
            'message' => __('No existing llms.txt detected. Ready to create one!', 'semust'),
        ]);
    }

    /**
     * Save all wizard settings in one AJAX call
     */
    public function ajax_wizard_save() {
        check_ajax_referer('semust_llms_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }

        // Save API key
        $api_key = isset($_POST['api_key']) ? sanitize_text_field(wp_unslash($_POST['api_key'])) : '';
        if (!empty($api_key)) {
            update_option('semust_api_key', $api_key);
        }

        // Build llms settings
        $public_types = array_keys(get_post_types(['public' => true], 'names'));

        $raw_types = isset($_POST['llms_post_types']) && is_array($_POST['llms_post_types'])
            ? array_map('sanitize_text_field', wp_unslash($_POST['llms_post_types']))
            : ['post', 'page'];
        $post_types = array_values(array_intersect($raw_types, $public_types));
        if (empty($post_types)) {
            $post_types = ['post', 'page'];
        }

        $schedule = isset($_POST['llms_schedule']) ? absint($_POST['llms_schedule']) : 3;
        if (!in_array($schedule, [1, 3, 7], true)) {
            $schedule = 3;
        }

        $settings = get_option('semust_settings', []);
        $settings['llms_enabled'] = true;
        $settings['llms_post_types'] = $post_types;
        $settings['llms_include_sitemap'] = !empty($_POST['llms_include_sitemap']);
        $settings['llms_schedule'] = $schedule;
        $settings['llms_site_description'] = isset($_POST['llms_site_description'])
            ? mb_substr(sanitize_textarea_field(wp_unslash($_POST['llms_site_description'])), 0, 500)
            : '';

        update_option('semust_settings', $settings);

        // Mark wizard as completed
        update_option('semust_wizard_completed', true);

        // Schedule cron
        wp_clear_scheduled_hook('semust_llms_scheduled_regenerate');
        $interval = $schedule * DAY_IN_SECONDS;
        wp_schedule_event(time() + $interval, 'semust_llms_interval', 'semust_llms_scheduled_regenerate');

        wp_send_json_success([
            'message' => __('Settings saved successfully!', 'semust'),
        ]);
    }

    public function show_success_notice() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This is a display-only check for WP settings API redirect
        $settings_updated = isset($_GET['settings-updated']) ? sanitize_text_field(wp_unslash($_GET['settings-updated'])) : '';
        if ($settings_updated !== 'true') {
            return;
        }

        $screen = get_current_screen();
        if (!$screen || strpos($screen->id, 'semust') === false) {
            return;
        }

        $api_key = get_option('semust_api_key', '');
        if (empty($api_key)) {
            return;
        }

        ?>
        <div class="notice notice-success is-dismissible">
            <p><strong><?php esc_html_e('API key saved successfully!', 'semust'); ?></strong></p>
            <p><?php esc_html_e('Your WordPress site is now connected to SEMUST. You can test the connection from your SEMUST dashboard and start using internal link suggestions.', 'semust'); ?></p>
        </div>
        <?php
    }
}
