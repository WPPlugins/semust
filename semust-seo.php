<?php
/**
 * Plugin Name: SEMUST
 * Description: Connect your WordPress site to SEMUST SEO platform
 * Version: 1.3.1
 * Author: SEMUST
 * Author URI: https://semust.com/hakkimizda
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: semust
 * Domain Path: /languages
 * Requires at least: 5.0
 * Requires PHP: 7.4
 * Tested up to: 6.9
 *
 * Changelog:
 * 1.3.1 - Added featured image in post data, authors endpoint, author selection on publish
 * 1.3.0 - Added fetch post by ID, support for draft/pending/private posts
 * 1.2.0 - Added media library management, featured image support, and WordPress post management
 * 1.0.1 - Previous version
 * 1.0.0 - Initial release
 */

if (!defined('ABSPATH')) exit;

define('SEMUST_VERSION', '1.3.1');
define('SEMUST_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('SEMUST_PLUGIN_URL', plugin_dir_url(__FILE__));

// Autoload classes
spl_autoload_register(function ($class) {
    $prefix = 'SEMUST_';
    if (strpos($class, $prefix) !== 0) return;

    $class_name = str_replace($prefix, '', $class);
    $file = SEMUST_PLUGIN_DIR . 'includes/class-semust-' . strtolower($class_name) . '.php';

    if (file_exists($file)) {
        require_once $file;
    }
});

// Initialize plugin
function semust_init() {
    SEMUST_Core::instance();
}
add_action('plugins_loaded', 'semust_init');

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
        'log_requests' => false
    ]);
});

// Deactivation hook
register_deactivation_hook(__FILE__, function() {
    // Cleanup if needed
});
