<?php
/**
 * Plugin Name: SEMUST
 * Description: Connect your WordPress site to SEMUST SEO platform
 * Version: 1.8.0
 * Author: SEMUST
 * Author URI: https://semust.com/hakkimizda
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: semust
 * Domain Path: /languages
 * Requires at least: 5.0
 * Requires PHP: 7.4
 * Tested up to: 7.1
 *
 * Changelog:
 * 1.8.0 - Change journal: /resolve, /change-apply, /change-undo, /changes (app and Sera namespaces) for seo_title, meta_description, og_title, og_description, og_image, image_alt, heading_level and /update-post, with expect_before, read-back, rendered values and undo that refuses a later edit (409 changed_since). One-click connect (/connect/complete), Sera mode (own key, admin-only switch, daily cap; off by default), SEO-plugin registry (AIOSEO through its own table, every active SEO plugin in /info, 409 seo_plugin_conflict), WP Fastest Cache purge, value limits (og_image own hosts, length ceilings). Fixed: The SEO Framework title written to _tsf_title_no_blogname since 1.5.1.
 * 1.7.2 - API rate limit is a real fixed 60 s window (100 requests). It used to re-arm its 60 s expiry on every request, so it only reset after a full idle minute and locked out users working through many link suggestions in a row.
 * 1.7.1 - Setup text: the key is now found in SEMUST under the project's Settings → Integrations → WordPress (new accounts get a key per project; older accounts see their existing key there too). Text only, no code change.
 * 1.7.0 - Internal links now apply to Elementor pages: new /link-locate, /link-apply, /link-undo add only <a href> around the anchor in the content that actually renders (_elementor_data on Elementor pages, post_content otherwise), with read-back verification, automatic rollback, an undo record per link, and page-cache purge. Elementor pages keep their modified date. /info reports the internal_link capability.
 * 1.6.1 - Fixed llms.txt generation failing from the setup wizard ("Cannot set properties of null"); clearer message when a generation is already running
 * 1.6.0 - Fixed wizard losing the API key on "Skip Setup"; fixed empty API field erasing the stored key; fixed API form resetting all llms.txt settings (separate option groups). Added heading level fixer (/heading-locate, /heading-apply) for content headings only, with byte-level safety gates, read-back verification and automatic rollback; /info now reports capabilities. Requires WP 6.0 for the heading fixer.
 * 1.5.1 - Fixed API key clearing when saving llms.txt settings, fixed wizard generate button, Turkish translation for auto-update text, added SEOPress/TSF/SlimSEO/SmartCrawl support
 * 1.5.0 - Meta-only updates no longer wipe post content, returns seo_plugin in update response for error handling
 * 1.4.2 - Fixed 403 permission denied on post updates via API
 * 1.4.1 - Fixed llms.txt empty content: added DB-based fallback when homepage HTTP crawl fails
 * 1.4.0 - Added llms.txt generator with enable/disable toggle, DB+sitemap URL discovery, SEO description extraction, AJAX batch processing with progress bar, auto-update schedule, persistent generation log
 * 1.3.1 - Added featured image in post data, authors endpoint, author selection on publish
 * 1.3.0 - Added fetch post by ID, support for draft/pending/private posts
 * 1.2.0 - Added media library management, featured image support, and WordPress post management
 * 1.0.1 - Previous version
 * 1.0.0 - Initial release
 */

if (!defined('ABSPATH')) exit;

define('SEMUST_VERSION', '1.8.0');
define('SEMUST_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('SEMUST_PLUGIN_URL', plugin_dir_url(__FILE__));
define('SEMUST_PLUGIN_FILE', __FILE__);

// Autoload classes
spl_autoload_register(function ($class) {
    $prefix = 'SEMUST_';
    if (strpos($class, $prefix) !== 0) return;

    // SEMUST_Heading_Locator -> includes/class-semust-heading-locator.php
    // Existing single-word classes (Core, Api, Auth, ...) are unaffected.
    $class_name = str_replace($prefix, '', $class);
    $slug = str_replace('_', '-', strtolower($class_name));
    $file = SEMUST_PLUGIN_DIR . 'includes/class-semust-' . $slug . '.php';

    if (file_exists($file)) {
        require_once $file;
    }
});

// Initialize plugin
function semust_init() {
    SEMUST_Core::instance();
}
add_action('plugins_loaded', 'semust_init');

// Add "Settings" link on the Plugins page
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function($links) {
    $settings_link = '<a href="' . esc_url(admin_url('options-general.php?page=semust')) . '">' . __('Settings', 'semust') . '</a>';
    array_unshift($links, $settings_link);
    return $links;
});

// Simple translation system
function semust_translate($text) {
    static $translations = null;

    if ($translations === null) {
        $locale = determine_locale();
        $lang_file = SEMUST_PLUGIN_DIR . 'languages/semust-' . $locale . '.php';

        if (file_exists($lang_file)) {
            $translations = include $lang_file;
        } else {
            $translations = [];
        }
    }

    return isset($translations[$text]) ? $translations[$text] : $text;
}

// Override WordPress translation for our text domain
add_filter('gettext', function($translated, $text, $domain) {
    if ($domain === 'semust') {
        return semust_translate($text);
    }
    return $translated;
}, 10, 3);

// Activation hook
register_activation_hook(__FILE__, function() {
    // Create options with defaults
    add_option('semust_api_key', '');
    add_option('semust_settings', [
        'enabled' => true,
        'log_requests' => false,
        'llms_enabled' => false,
        'llms_post_types' => ['post', 'page'],
        'llms_exclude_categories' => [],
        'llms_exclude_tags' => [],
        'llms_site_description' => '',
        'llms_max_entries' => 500,
        'llms_generate_full' => false,
        'llms_schedule' => 3,
        'llms_include_sitemap' => true,
    ]);

    // Wizard: flag for first-time setup + redirect transient
    add_option('semust_wizard_completed', false);
    set_transient('semust_activation_redirect', true, 30);
});

// Redirect to wizard on first activation
add_action('admin_init', function() {
    if (!get_transient('semust_activation_redirect')) {
        return;
    }
    delete_transient('semust_activation_redirect');

    // Don't redirect on multisite bulk activation or if wizard already done
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check
    if (isset($_GET['activate-multi']) || get_option('semust_wizard_completed')) {
        return;
    }

    wp_safe_redirect(admin_url('admin.php?page=semust-wizard'));
    exit;
});

// Deactivation hook
register_deactivation_hook(__FILE__, function() {
    wp_clear_scheduled_hook('semust_llms_scheduled_regenerate');
});
