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
        // 1.8.1 (Sera B9b): a top-level "Semust" menu replaces Settings → SEMUST; the old address
        // redirects (SEMUST_Sera_Panel::redirect_old_page).
        SEMUST_Sera_Panel::add_menu();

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

    /** Option groups. Kept as constants so the views cannot drift from here. */
    const API_GROUP = 'semust_api_group';
    const LLMS_GROUP = 'semust_llms_group';

    public function register_settings() {
        // Each form gets its OWN option group. WordPress writes every option
        // registered in a submitted group — passing null for the ones the form
        // did not contain — so while both options shared one group, saving
        // either form silently reset the other one. Separate groups remove that
        // whole class of bug at the source.
        register_setting(self::API_GROUP, 'semust_api_key', [
            'type' => 'string',
            'sanitize_callback' => [$this, 'sanitize_api_key'],
            'default' => ''
        ]);

        register_setting(self::LLMS_GROUP, 'semust_settings', [
            'type' => 'array',
            'sanitize_callback' => [$this, 'sanitize_llms_settings'],
        ]);
    }

    /**
     * Sanitize llms.txt settings
     */
    public function sanitize_llms_settings($input) {
        $current = get_option('semust_settings', []);
        if (!is_array($current)) {
            $current = [];
        }

        $mode = SEMUST_Settings_Resolver::write_mode(
            $this->submitted_option_group(),
            self::LLMS_GROUP,
            isset($_POST['semust_settings'])
        );

        // Programmatic update_option() — the wizard writes a fully-built array
        // here. Same trap as the API key: form rules would discard it.
        if ($mode === SEMUST_Settings_Resolver::WRITE_PROGRAMMATIC) {
            return is_array($input) ? $input : $current;
        }

        // Another form's submit. Without this, saving the API form reset every
        // llms.txt option and cleared the scheduled regeneration.
        if ($mode === SEMUST_Settings_Resolver::WRITE_FOREIGN_FORM) {
            return $current;
        }

        if (!isset($_POST['semust_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['semust_nonce'])), 'semust_settings_save')) {
            add_settings_error('semust_settings', 'invalid_nonce', __('Security check failed. Please try again.', 'semust'), 'error');
            return $current;
        }

        $public_types = array_keys(get_post_types(['public' => true], 'names'));
        $sanitized = SEMUST_Settings_Resolver::resolve_llms_settings($input, $current, $public_types);

        if (SEMUST_Settings_Resolver::schedule_changed($current, $sanitized)) {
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
    /**
     * Read $_POST['option_page'] — settings_fields() writes it, options.php reads it.
     * Empty for anything that is not a Settings API form submission.
     */
    private function submitted_option_group() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing only; each branch does its own nonce check
        return isset($_POST['option_page']) ? sanitize_text_field(wp_unslash($_POST['option_page'])) : '';
    }

    public function sanitize_api_key($value) {
        $stored = get_option('semust_api_key', '');

        $mode = SEMUST_Settings_Resolver::write_mode(
            $this->submitted_option_group(),
            self::API_GROUP,
            isset($_POST['semust_api_key'])
        );

        // A plain update_option() call — e.g. the wizard saving a verified key
        // over AJAX. WordPress routes those through this callback too, so the
        // form rules below must not apply or the value gets thrown away.
        if ($mode === SEMUST_Settings_Resolver::WRITE_PROGRAMMATIC) {
            return sanitize_text_field($value);
        }

        // Some other settings form was submitted — never touch the key.
        if ($mode === SEMUST_Settings_Resolver::WRITE_FOREIGN_FORM) {
            return $stored;
        }

        // Verify nonce for CSRF protection
        if ( ! isset( $_POST['semust_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['semust_nonce'] ) ), 'semust_settings_save' ) ) {
            add_settings_error(
                'semust_api_key',
                'invalid_nonce',
                __('Security check failed. Please try again.', 'semust'),
                'error'
            );
            return $stored;
        }

        // An empty field means "unchanged", never "delete". The input is a
        // password field, so a password manager clearing it must not silently
        // disconnect the site. Removal requires the explicit checkbox.
        $remove = !empty($_POST['semust_remove_api_key']);
        $resolved = SEMUST_Settings_Resolver::resolve_api_key(sanitize_text_field($value), $stored, $remove);

        // The key itself is kept only as a hash (SEMUST_Auth), so "remove" clears that, not this option.
        $auth = SEMUST_Core::instance()->auth;
        if ($remove && $resolved === '' && $auth->is_configured()) {
            $auth->forget_key();
            add_settings_error(
                'semust_api_key',
                'key_removed',
                __('API key removed. This site is no longer connected to SEMUST.', 'semust'),
                'updated'
            );
        }

        return $resolved;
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

        wp_enqueue_style('semust-sera', SEMUST_PLUGIN_URL . 'admin/css/sera.css', [], SEMUST_VERSION);
        wp_enqueue_script('semust-sera', SEMUST_PLUGIN_URL . 'admin/js/sera.js', [], SEMUST_VERSION, true);
        wp_localize_script('semust-sera', 'semustSera', [
            'ajaxUrl'         => admin_url('admin-ajax.php'),
            'confirmExplicit' => __('Approve this change on %s? It changes how search engines treat the page.', 'semust'),
            'confirmUndoAll'  => __('Undo all of Sera\'s changes on this site?', 'semust'),
            'undoProgress'    => __('%1$d undone, %2$d skipped, %3$d left', 'semust'),
            'undoFailed'      => __('Stopped; submit again to continue.', 'semust'),
        ]);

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

        // Persist immediately. The wizard's "Skip Setup" button is a plain link
        // that runs no code, and the only other save sits behind step 2, so a
        // user who verified and then skipped used to lose the key entirely.
        // Saving here makes skipping harmless by construction.
        update_option('semust_api_key', $api_key);

        // This endpoint only checks the format — it does not contact SEMUST, so
        // it must not claim the connection was verified. The real connection
        // test lives in the SEMUST dashboard, which calls /info on this site.
        wp_send_json_success([
            'valid'   => true,
            'saved'   => true,
            'message' => __('API key saved.', 'semust'),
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

        if (!SEMUST_Core::instance()->auth->is_configured()) {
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
