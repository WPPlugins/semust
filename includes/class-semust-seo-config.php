<?php
/**
 * The SEO plugin's settings through its own API (Sera plan 25 §1, §3, part B10a): GET /seo-config
 * (a whitelisted, normalised view) and the read / write / restore behind the seo_setting field.
 * Names, keys and value rules are SEMUST_SEO_Config_Map (pure, unit tested).
 *
 * WHY THEIR OWN HELPERS. Yoast caches and validates its options (WPSEO_Options::set validates,
 * saves and clears its cache). Rank Math reads a request copy built once per request
 * (rank_math()->settings): its own set() changes only that copy, so a write merges into the stored
 * option and then sets the copy, or the page printed in this request (and the read back) would show
 * the old value. Modules go through Helper::update_modules, which also creates a module's tables.
 *
 * WHY A SITE JOURNAL. A setting is the site's, not a page's: its journal entry lives in the option
 * semust_site_changes (SEMUST_Changes, post id 0), with the plugin's exact old values for undo.
 */
class SEMUST_SEO_Config {

    /** How many published pages of a type the live check samples after a title-template change. */
    const SAMPLES = 5;

    /** The plugin whose settings Sera may read and write: the primary one, if it has an adapter. */
    public static function plugin() {
        $primary = SEMUST_SEO_Plugins::primary();
        return isset(SEMUST_SEO_Config_Map::ADAPTERS[$primary]) ? $primary : null;
    }

    public static function version($plugin) {
        foreach (SEMUST_SEO_Plugins::active() as $p) {
            if ($p['slug'] === $plugin) {
                return $p['version'];
            }
        }
        return null;
    }

    /** Can settings be written here (an adapter for this version, one SEO plugin, printing)? */
    public static function writable() {
        $plugin = self::plugin();
        return $plugin !== null && SEMUST_SEO_Config_Map::writable_version($plugin, self::version($plugin))
            && !SEMUST_SEO_Plugins::conflict() && SEMUST_SEO_Plugins::frontend() !== false;
    }

    /** Rank Math's active modules (the ones Sera reports), or null for other plugins. */
    public static function modules() {
        if (!in_array('rank_math', SEMUST_SEO_Plugins::slugs(), true)) {
            return null;
        }
        $on = get_option('rank_math_modules', []);
        $on = is_array($on) ? $on : [];
        $out = [];
        foreach (SEMUST_SEO_Config_Map::RANK_MATH_MODULES as $m) {
            $out[$m] = in_array($m, $on, true);
        }
        return $out;
    }

    // --------------------------------------------------------------------------- the report

    /** GET /seo-config: the same shape for every plugin (plan 25 §1). */
    public static function report() {
        $plugin = self::plugin();
        $out = [
            'v'        => SEMUST_SEO_Config_Map::V,
            'plugins'  => SEMUST_SEO_Plugins::active(),
            'plugin'   => SEMUST_SEO_Plugins::primary(),
            'adapter'  => $plugin,
            'version'  => $plugin ? self::version($plugin) : null,
            'conflict' => SEMUST_SEO_Plugins::conflict(),
            'frontend' => SEMUST_SEO_Plugins::frontend(),
            'writable' => self::writable(),
            'modules'  => self::modules(),
            'settings' => null,
            'site'     => self::site(),
        ];
        if ($plugin === null) {
            return $out;
        }
        $writable = $out['writable'];
        $settings = [];
        foreach (self::names() as $name) {
            $spec = SEMUST_SEO_Config_Map::spec($name);
            if (SEMUST_SEO_Config_Map::adapter($plugin, $name) === null) {
                continue;
            }
            $r = self::read($name);
            if (is_wp_error($r)) {
                continue;
            }
            $settings[$name] = ['value' => $r['value'], 'type' => $spec['type'], 'writable' => $writable && !empty($spec['writable'])];
        }
        $out['settings'] = $settings;
        return $out;
    }

    /** The normalised names that exist on this site (one per public post type and taxonomy). */
    public static function names() {
        $out = [];
        foreach (array_keys(SEMUST_SEO_Config_Map::SETTINGS) as $pattern) {
            if (strpos($pattern, '{pt}') !== false) {
                foreach (self::post_types() as $pt) {
                    $out[] = str_replace('{pt}', $pt, $pattern);
                }
            } elseif (strpos($pattern, '{tax}') !== false) {
                foreach (self::taxonomies() as $tax) {
                    $out[] = str_replace('{tax}', $tax, $pattern);
                }
            } else {
                $out[] = $pattern;
            }
        }
        return $out;
    }

    private static function post_types() {
        $types = get_post_types(['public' => true], 'names');
        unset($types['attachment']);
        return array_values(array_filter(array_map('strval', $types), function ($t) {
            return (bool) preg_match('/^[a-z0-9_-]{1,20}$/', $t);
        }));
    }

    private static function taxonomies() {
        $tax = get_taxonomies(['public' => true], 'names');
        unset($tax['post_format']);
        return array_values(array_filter(array_map('strval', $tax), function ($t) {
            return (bool) preg_match('/^[a-z0-9_-]{1,32}$/', $t);
        }));
    }

    /** What Sera needs to judge the settings: the site's own name and logo, its authors, its theme. */
    private static function site() {
        $logo_id = (int) get_theme_mod('custom_logo');
        $counts = [];
        foreach (self::post_types() as $pt) {
            $c = wp_count_posts($pt);
            $counts[$pt] = isset($c->publish) ? (int) $c->publish : 0;
        }
        $terms = [];
        foreach (self::taxonomies() as $tax) {
            $n = wp_count_terms(['taxonomy' => $tax, 'hide_empty' => true]);
            $terms[$tax] = is_wp_error($n) ? 0 : (int) $n;
        }
        $authors = get_users(['has_published_posts' => ['post'], 'fields' => 'ID', 'number' => 3]);
        return [
            'name'              => (string) get_bloginfo('name'),
            'home'              => home_url('/'),
            'logo'              => $logo_id ? (string) wp_get_attachment_image_url($logo_id, 'full') : '',
            'site_icon'         => (string) get_site_icon_url(512),
            'authors'           => is_array($authors) ? count($authors) : 0, // with published posts, at most 3
            'posts'             => $counts,
            'terms'             => $terms,
            'attachments'       => (int) (isset(wp_count_posts('attachment')->inherit) ? wp_count_posts('attachment')->inherit : 0),
            'woocommerce'       => class_exists('WooCommerce'),
            'breadcrumbs_theme' => current_theme_supports('yoast-seo-breadcrumbs') || current_theme_supports('rank-math-breadcrumbs'),
            'sitemap_url'       => home_url('/sitemap_index.xml'),
            'samples'           => self::sample_urls(),
            'tag_base'          => self::tag_base(),
        ];
    }

    /**
     * The address every tag archive starts with ("https://ornek.com/etiket/"), so Search Console's
     * clicks can be read per archive. Empty when tags have no address of their own to tell apart
     * (plain permalinks, or a plugin that puts them right under the home page).
     */
    private static function tag_base() {
        $t = get_terms(['taxonomy' => 'post_tag', 'hide_empty' => true, 'number' => 1]);
        if (!is_array($t) || !$t) {
            return '';
        }
        $link = get_term_link($t[0]);
        return is_wp_error($link) ? '' : SEMUST_SEO_Config_Map::base_of((string) $link, (string) $t[0]->slug, home_url('/'));
    }

    /** A few published pages per post type, for Sera to pick a live-check target. */
    private static function sample_urls() {
        $out = [];
        foreach (self::post_types() as $pt) {
            $ids = get_posts(['post_type' => $pt, 'post_status' => 'publish', 'numberposts' => 3, 'fields' => 'ids',
                              'orderby' => 'date', 'order' => 'DESC', 'has_password' => false]);
            $out[$pt] = array_map(function ($id) { return (string) get_permalink($id); }, $ids);
        }
        return $out;
    }

    // ------------------------------------------------------------------- read / write / restore

    /** @return array|WP_Error ['value' => string, 'state' => array, 'plugin' => string] */
    public static function read($name) {
        $plugin = self::plugin();
        $a = $plugin ? SEMUST_SEO_Config_Map::adapter($plugin, $name) : null;
        $spec = SEMUST_SEO_Config_Map::spec($name);
        if ($a === null || $spec === null) {
            return self::err('setting_unsupported', 422, sprintf('%s is not a setting Sera can read on this site.', (string) $name));
        }
        try {
            $state = $plugin === 'yoast' ? self::yoast_state($a) : self::rm_state($a);
            return ['value' => self::value_of($plugin, $a, $spec, $state), 'state' => $state, 'plugin' => $plugin];
        } catch (\Throwable $e) {
            return self::err('seo_config_error', 500, 'The SEO plugin\'s settings could not be read.');
        }
    }

    /** @return array|WP_Error ['after' => string] */
    public static function write($name, $value, array $read) {
        $plugin = $read['plugin'];
        $a = SEMUST_SEO_Config_Map::adapter($plugin, $name);
        $spec = SEMUST_SEO_Config_Map::spec($name);
        try {
            if ($plugin === 'yoast') {
                self::yoast_write($a, $spec, $value);
            } else {
                self::rm_write($a, $spec, $value, $read['state']);
            }
            if (!empty($a['rewrite'])) {
                delete_option('rewrite_rules'); // a sitemap switch needs its rewrite rules; rebuilt on the next request
            }
            $back = self::read($name);
        } catch (\Throwable $e) {
            $back = self::err('seo_config_error', 500, 'The SEO plugin refused the setting.');
        }
        if (is_wp_error($back) || $back['value'] !== (string) $value) {
            self::restore($name, $read['state'], $plugin);
            return new WP_Error('semust_write_refused', __('The change was refused by a safety check and nothing was written.', 'semust'),
                ['status' => 409, 'reason' => 'readback_mismatch']);
        }
        return ['after' => $back['value']];
    }

    /** Put the plugin's exact old values back (an absent key absent again). */
    public static function restore($name, array $state, $plugin) {
        $a = SEMUST_SEO_Config_Map::adapter($plugin, $name);
        if ($a === null) {
            return self::err('setting_unsupported', 422, 'The setting can no longer be restored on this site.');
        }
        try {
            if ($plugin === 'yoast') {
                foreach ($state as $key => $v) {
                    WPSEO_Options::set($key, $v);
                }
            } else {
                foreach ($state as $path => $s) {
                    if ($path === 'module') {
                        \RankMath\Helper::update_modules([$a['module'] => $s ? 'on' : 'off']);
                        continue;
                    }
                    self::rm_set($path, $s['exists'] ? $s['value'] : null);
                }
            }
            if (!empty($a['rewrite'])) {
                delete_option('rewrite_rules');
            }
        } catch (\Throwable $e) {
            return self::err('seo_config_error', 500, 'The SEO plugin refused the old value.');
        }
        return true;
    }

    /**
     * What the backend's live check fetches after the write (plan 25 §3): for a title template,
     * up to 5 published pages of that type without a title of their own, each with the title the
     * plugin will print; for the sitemap switched on, the sitemap index.
     */
    public static function checks($name, $value, $before = '') {
        $m = SEMUST_SEO_Config_Map::match($name);
        if ($m === null) {
            return [];
        }
        if ($m[0] === 'title_template.{pt}') {
            $own = SEMUST_SEO_Keys::meta_keys(SEMUST_SEO_Plugins::primary(), 'seo_title');
            $ids = get_posts(['post_type' => $m[1]['pt'], 'post_status' => 'publish', 'numberposts' => 20, 'fields' => 'ids',
                              'orderby' => 'date', 'order' => 'DESC', 'has_password' => false]);
            $out = [];
            foreach ($ids as $id) {
                if ($own && (string) get_post_meta($id, $own[0], true) !== '') {
                    continue; // its own title: the template doesn't show there
                }
                $rendered = SEMUST_SEO_Plugins::rendered($id);
                if (!empty($rendered['seo_title'])) {
                    $out[] = ['url' => (string) get_permalink($id), 'title' => $rendered['seo_title']];
                }
                if (count($out) >= self::SAMPLES) {
                    break;
                }
            }
            return $out;
        }
        if ($name === 'sitemap.enabled' && $value === '1') {
            return [['url' => home_url('/sitemap_index.xml'), 'contains' => '<sitemap']];
        }
        if ($name === 'social.profiles' && array_diff(SEMUST_Author_Rules::split($value), SEMUST_Author_Rules::split($before))) {
            return [['url' => home_url('/'), 'contains' => SEMUST_Author_Rules::trace($value, $before)]];
        }
        return [];
    }

    /** The fields social.profiles adds to, as [key or path => new raw value]. @return array */
    private static function profile_writes(array $a, array $have, $list_is_array, $value) {
        $set = SEMUST_Author_Rules::plan('rank_math', $have, $value);
        if (!is_array($set)) {
            throw new \RuntimeException($set); // refused: nothing written
        }
        $out = [];
        foreach ($set as $k => $v) {
            if ($k === 'additional_profile_urls') {
                $list = preg_split('/\s+/', $v);
                $out[$a['key']] = $list_is_array ? $list : implode("\n", $list);
            } else {
                $out[$a[$k]] = $v;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------------------- Yoast

    private static function yoast_keys(array $a) {
        return array_values(array_filter([$a['key'], isset($a['id']) ? $a['id'] : null, isset($a['meta']) ? $a['meta'] : null,
                                          isset($a['facebook']) ? $a['facebook'] : null, isset($a['twitter']) ? $a['twitter'] : null]));
    }

    private static function yoast_state(array $a) {
        if (!class_exists('WPSEO_Options')) {
            throw new \RuntimeException('no WPSEO_Options');
        }
        $state = [];
        foreach (self::yoast_keys($a) as $k) {
            $state[$k] = WPSEO_Options::get($k);
        }
        return $state;
    }

    private static function yoast_write(array $a, array $spec, $value) {
        if ($spec['type'] === 'bool') {
            WPSEO_Options::set($a['key'], SEMUST_SEO_Config_Map::bool_in('yoast', $value, !empty($a['invert'])));
            return;
        }
        if ($spec['type'] === 'urls') {
            $have = SEMUST_SEO_Config_Map::profile_fields(WPSEO_Options::get($a['facebook']), WPSEO_Options::get($a['twitter']), WPSEO_Options::get($a['key']));
            foreach (self::profile_writes($a, $have, true, $value) as $k => $v) {
                WPSEO_Options::set($k, $v);
            }
            return;
        }
        WPSEO_Options::set($a['key'], $value);
        if (isset($a['id'])) {
            $aid = $value !== '' ? (int) attachment_url_to_postid($value) : 0;
            WPSEO_Options::set($a['id'], $aid > 0 ? $aid : '');
        }
    }

    // --------------------------------------------------------------------------- Rank Math

    private static function rm_state(array $a) {
        if (!class_exists('RankMath\\Helper')) {
            throw new \RuntimeException('no Rank Math');
        }
        if (isset($a['module'])) {
            $on = get_option('rank_math_modules', []);
            return ['module' => is_array($on) && in_array($a['module'], $on, true)];
        }
        $state = [];
        foreach (['key', 'id', 'robots', 'switch', 'facebook', 'twitter'] as $part) {
            if (isset($a[$part])) {
                $state[$a[$part]] = self::rm_get($a[$part]);
            }
        }
        if (isset($a['switch'])) {
            $state['titles.robots_global'] = self::rm_get('titles.robots_global'); // read, never written
        }
        return $state;
    }

    private static function value_of($plugin, array $a, array $spec, array $state) {
        if ($plugin === 'yoast') {
            $raw = $state[$a['key']];
            if ($spec['type'] === 'bool') {
                return SEMUST_SEO_Config_Map::bool_out($raw, !empty($a['invert']));
            }
            if ($spec['type'] === 'urls') {
                return SEMUST_Author_Rules::read('rank_math', SEMUST_SEO_Config_Map::profile_fields($state[$a['facebook']], $state[$a['twitter']], $raw));
            }
            return $a['key'] === 'separator' ? SEMUST_SEO_Config_Map::yoast_separator($raw) : (string) $raw;
        }
        if (isset($a['module'])) {
            return $state['module'] ? '1' : '0';
        }
        if (isset($a['robots'])) {
            $robots = $state[$a['robots']]['value'];
            if (isset($a['switch']) && SEMUST_SEO_Config_Map::bool_out($state[$a['switch']]['value']) !== '1') {
                $robots = $state['titles.robots_global']['value']; // no custom robots: the global ones apply
            }
            return SEMUST_SEO_Config_Map::robots_index($robots) ? '1' : '0';
        }
        $raw = $state[$a['key']]['value'];
        if ($spec['type'] === 'urls') {
            return SEMUST_Author_Rules::read('rank_math', SEMUST_SEO_Config_Map::profile_fields($state[$a['facebook']]['value'], $state[$a['twitter']]['value'], $raw));
        }
        return $spec['type'] === 'bool' ? SEMUST_SEO_Config_Map::bool_out($raw) : (is_scalar($raw) ? (string) $raw : '');
    }

    private static function rm_write(array $a, array $spec, $value, array $state) {
        if (isset($a['module'])) {
            \RankMath\Helper::update_modules([$a['module'] => $value === '1' ? 'on' : 'off']);
            return;
        }
        if (isset($a['robots'])) {
            $current = $state[$a['robots']]['value'];
            if (isset($a['switch'])) {
                if (SEMUST_SEO_Config_Map::bool_out($state[$a['switch']]['value']) !== '1') {
                    $current = $state['titles.robots_global']['value'];
                }
                self::rm_set($a['switch'], 'on');
            }
            self::rm_set($a['robots'], SEMUST_SEO_Config_Map::robots_with($current, $value === '1'));
            return;
        }
        if ($spec['type'] === 'urls') {
            $have = SEMUST_SEO_Config_Map::profile_fields($state[$a['facebook']]['value'], $state[$a['twitter']]['value'], $state[$a['key']]['value']);
            foreach (self::profile_writes($a, $have, false, $value) as $path => $v) {
                self::rm_set($path, $v);
            }
            return;
        }
        self::rm_set($a['key'], $spec['type'] === 'bool' ? SEMUST_SEO_Config_Map::bool_in('rank_math', $value) : $value);
        if (isset($a['id'])) {
            $aid = $value !== '' ? (int) attachment_url_to_postid($value) : 0;
            self::rm_set($a['id'], $aid > 0 ? $aid : '');
        }
    }

    /** @return array ['exists' => bool, 'value' => mixed] the raw stored value */
    private static function rm_get($path) {
        list($group, $key) = SEMUST_SEO_Config_Map::split($path);
        $opt = get_option('rank-math-options-' . $group, []);
        $has = is_array($opt) && array_key_exists($key, $opt);
        return ['exists' => $has, 'value' => $has ? $opt[$key] : null];
    }

    /** Merge into the stored option, then into this request's copy. null removes the key. */
    private static function rm_set($path, $value) {
        list($group, $key) = SEMUST_SEO_Config_Map::split($path);
        $name = 'rank-math-options-' . $group;
        $opt = get_option($name, []);
        $opt = is_array($opt) ? $opt : [];
        if ($value === null) {
            unset($opt[$key]);
        } else {
            $opt[$key] = $value;
        }
        update_option($name, $opt);
        if (function_exists('rank_math') && isset(rank_math()->settings) && method_exists(rank_math()->settings, 'set')) {
            $copy = $value;
            if (is_string($value) && method_exists('RankMath\\Helper', 'normalize_data')) {
                $copy = \RankMath\Helper::normalize_data($value);
            }
            rank_math()->settings->set($group, $key, $copy);
        }
    }

    private static function err($code, $status, $message) {
        return new WP_Error('semust_' . $code, $message, ['status' => $status]);
    }
}
