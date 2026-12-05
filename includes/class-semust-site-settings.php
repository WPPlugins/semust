<?php
/**
 * Site settings Sera may switch on (Sera plan 13, part B11d; names and rules in SEMUST_Site_Rules).
 * They are kept in one option and work through WordPress's own filters, so switching one off leaves
 * nothing behind: no file is written, no other plugin's option is touched.
 */
class SEMUST_Site_Settings {

    const OPTION = 'semust_site_settings';

    public static function init() {
        add_action('send_headers', [__CLASS__, 'headers'], 99);
        add_filter('xmlrpc_methods', [__CLASS__, 'xmlrpc_methods'], 99);
        add_filter('wp_headers', [__CLASS__, 'no_pingback_header'], 99);
        add_filter('wp_sitemaps_enabled', [__CLASS__, 'core_sitemap'], 999);
        add_filter('robots_txt', [__CLASS__, 'robots'], PHP_INT_MAX, 2); // after the SEO plugins have written theirs
        add_action('template_redirect', [__CLASS__, 'serve_key'], 0);
    }

    public static function all() {
        $o = get_option(self::OPTION, []);
        return is_array($o) ? $o : [];
    }

    public static function get($name) {
        if ($name === 'llms_txt') {
            $s = get_option('semust_settings', []);
            return is_array($s) && !empty($s['llms_enabled']) ? '1' : '';
        }
        $o = self::all();
        return isset($o[$name]) ? (string) $o[$name] : '';
    }

    public static function set($name, $value) {
        if ($name === 'llms_txt') {
            $s = get_option('semust_settings', []);
            $s = is_array($s) ? $s : [];
            $s['llms_enabled'] = $value === '1';
            update_option('semust_settings', $s);
            wp_clear_scheduled_hook('semust_llms_scheduled_regenerate');
            if ($value === '1') {
                wp_schedule_event(time() + 60, 'semust_llms_interval', 'semust_llms_scheduled_regenerate');
            }
            return;
        }
        $o = self::all();
        if ($value === '') {
            unset($o[$name]);
        } else {
            $o[$name] = $value;
        }
        $o ? update_option(self::OPTION, $o, true) : delete_option(self::OPTION);
    }

    // ------------------------------------------------------------------------------- what they do

    public static function headers() {
        $want = is_admin() ? null : SEMUST_Site_Rules::headers(self::get('security_headers'));
        if (!$want || headers_sent()) {
            return;
        }
        $sent = [];
        foreach (headers_list() as $h) {
            $sent[strtolower(trim(explode(':', $h, 2)[0]))] = true;
        }
        foreach ($want as $name => $value) {
            if (!isset($sent[strtolower($name)])) {
                header($name . ': ' . $value);
            }
        }
    }

    public static function xmlrpc_methods($methods) {
        if (self::get('pingback_off') === '1' && is_array($methods)) {
            unset($methods['pingback.ping'], $methods['pingback.extensions.getPingbacks']);
        }
        return $methods;
    }

    public static function no_pingback_header($headers) {
        if (self::get('pingback_off') === '1' && is_array($headers)) {
            unset($headers['X-Pingback']);
        }
        return $headers;
    }

    public static function core_sitemap($on) {
        return $on || (self::get('core_sitemap') === '1' && (bool) get_option('blog_public'));
    }

    public static function robots($output, $public) {
        if (!$public) {
            return $output; // the owner hides the whole site: not ours to open
        }
        // All in One SEO asks for the file again while it builds it, and leaves out of its own sitemap lines
        // whatever it finds there: it must not find ours.
        if (count(array_keys((array) ($GLOBALS['wp_current_filter'] ?? []), 'robots_txt', true)) > 1) {
            return $output;
        }
        if (self::get('robots_ai') === '1') {
            $output = SEMUST_Site_Rules::open_ai($output);
        }
        $sitemap = self::get('robots_sitemap');
        return $sitemap !== '' ? SEMUST_Site_Rules::with_sitemap($output, $sitemap) : $output;
    }

    /** /{key}.txt: IndexNow asks for it to see the site agreed (plan 07). */
    public static function serve_key() {
        $key = self::get('indexnow_key');
        if ($key === '' || !isset($_SERVER['REQUEST_URI'])) {
            return;
        }
        $path = (string) wp_parse_url(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH);
        if ($path !== rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/') . '/' . $key . '.txt') {
            return;
        }
        status_header(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex');
        echo esc_html($key);
        exit;
    }

    // ------------------------------------------------------------------------------- what's there

    /** The folder the domain serves from: WordPress may live below it. */
    private static function physical($file) {
        $roots = [ABSPATH];
        if (!empty($_SERVER['DOCUMENT_ROOT'])) {
            $roots[] = trailingslashit(sanitize_text_field(wp_unslash($_SERVER['DOCUMENT_ROOT'])));
        }
        foreach ($roots as $r) {
            if (@file_exists($r . $file)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may refuse the document root
                return true;
            }
        }
        return false;
    }

    /** GET /sera/site-settings: the settings, and what a person would look at before changing them. */
    public static function report() {
        $values = [];
        foreach (SEMUST_Site_Rules::SETTINGS as $n) {
            $values[$n] = self::get($n);
        }
        $header = get_theme_file_path('header.php');
        $theme_lang = function_exists('wp_is_block_theme') && wp_is_block_theme() ? true : (is_readable($header) ? strpos((string) file_get_contents($header), 'language_attributes') !== false : null); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the theme's own file
        $sitemaps = function_exists('wp_sitemaps_get_server') ? wp_sitemaps_get_server() : null;
        return rest_ensure_response(['success' => true, 'settings' => $values, 'facts' => [
            'search_visible'  => (bool) get_option('blog_public'),
            'robots_physical' => self::physical('robots.txt'),
            'llms_physical'   => self::physical('llms.txt'),
            'plain_permalinks' => (string) get_option('permalink_structure') === '',
            'core_sitemap'    => $sitemaps && method_exists($sitemaps, 'sitemaps_enabled') ? (bool) $sitemaps->sitemaps_enabled() : false,
            'jetpack'         => class_exists('Jetpack') || defined('JETPACK__VERSION'),
            'theme_lang'      => $theme_lang, // null: can't tell
            'php'             => PHP_VERSION,
        ]]);
    }
}
