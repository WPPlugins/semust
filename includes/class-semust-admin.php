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
    }

    public function add_menu() {
        add_options_page(
            __('SEMUST SEO Plugin', 'semust'),
            __('SEMUST', 'semust'),
            'manage_options',
            'semust',
            [$this, 'render_page']
        );
    }

    public function register_settings() {
        register_setting('semust_settings', 'semust_api_key', [
            'type' => 'string',
            'sanitize_callback' => [$this, 'sanitize_api_key'],
            'default' => ''
        ]);
    }

    /**
     * Sanitize API key with nonce verification
     */
    public function sanitize_api_key($value) {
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
        if (strpos($hook, 'semust') === false) return;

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
            'showText' => __('Show', 'semust'),
            'hideText' => __('Hide', 'semust'),
        ]);
    }

    public function render_page() {
        include SEMUST_PLUGIN_DIR . 'admin/views/settings-page.php';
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
