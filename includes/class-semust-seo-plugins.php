<?php
/**
 * The site's SEO plugins: which are active, where they keep a page's title, description and OG
 * fields, and what the page will really print (Sera plan 02 + 25 §1, part B2). Key maps are pure
 * data in SEMUST_SEO_Keys; this class does the WordPress I/O.
 *
 * WHY "rendered". Rank Math and Yoast titles are templates ("%title% %sep% %sitename%") and a theme
 * may add "| Marka". The backend's live check compares the page with what the plugin will really
 * print, so /resolve and /change-apply return it, made by the SEO plugin's own variable replacement.
 * null means "can't render here": the backend then learns the prefix and suffix from the page.
 *
 * WHY every active plugin. 1.7 stopped at the first plugin it found, so a site running Yoast and
 * Rank Math after a migration looked fine while printing two titles. Both are listed now and
 * SEO-field writes are refused on such a site (409 seo_plugin_conflict).
 */
class SEMUST_SEO_Plugins {

    /** Post meta: our write created this page's aioseo_posts row (SEMUST_SEO_Keys::aioseo_settings of it). */
    const AIOSEO_ROW = '_semust_aioseo_row';

    /** Hooks for the no-SEO-plugin fallback. Prints nothing unless Semust meta exists on the page. */
    public static function init() {
        add_filter('pre_get_document_title', [__CLASS__, 'fallback_title'], 20);
        add_action('wp_head', [__CLASS__, 'fallback_head'], 1);
        add_filter('get_canonical_url', [__CLASS__, 'fallback_canonical'], 20, 2);
        add_filter('wp_robots', [__CLASS__, 'fallback_robots'], 20);
    }

    /** @return array[] [['slug' => …, 'version' => …], …] in SEMUST_SEO_Keys::ORDER */
    public static function active() {
        $found = [
            'rank_math'         => class_exists('RankMath') ? (defined('RANK_MATH_VERSION') ? RANK_MATH_VERSION : '') : null,
            'yoast'             => defined('WPSEO_VERSION') ? WPSEO_VERSION : null,
            'aioseo'            => (function_exists('aioseo') || class_exists('AIOSEO\\Plugin\\AIOSEO')) ? (defined('AIOSEO_VERSION') ? AIOSEO_VERSION : '') : null,
            'seopress'          => defined('SEOPRESS_VERSION') ? SEOPRESS_VERSION : null,
            'the_seo_framework' => (defined('THE_SEO_FRAMEWORK_PRESENT') || defined('THE_SEO_FRAMEWORK_VERSION')) ? (defined('THE_SEO_FRAMEWORK_VERSION') ? THE_SEO_FRAMEWORK_VERSION : '') : null,
            'slim_seo'          => defined('SLIM_SEO_VER') ? SLIM_SEO_VER : null,
            'smartcrawl'        => (class_exists('SmartCrawl\\SmartCrawl') || defined('SMARTCRAWL_VERSION')) ? (defined('SMARTCRAWL_VERSION') ? SMARTCRAWL_VERSION : '') : null,
        ];
        $out = [];
        foreach (SEMUST_SEO_Keys::ORDER as $slug) {
            if ($found[$slug] !== null) {
                $row = ['slug' => $slug, 'version' => $found[$slug] !== '' ? (string) $found[$slug] : null];
                if ($slug === 'yoast') {
                    $row['premium'] = defined('WPSEO_PREMIUM_VERSION');
                }
                $out[] = $row;
            }
        }
        return $out;
    }

    public static function slugs() {
        return array_map(function ($p) { return $p['slug']; }, self::active());
    }

    public static function primary() {
        return SEMUST_SEO_Keys::primary(self::slugs());
    }

    public static function conflict() {
        return SEMUST_SEO_Keys::conflict(self::slugs());
    }

    /**
     * Is the SEO plugin actually printing on the front end? Found in the lab (2026-11-19): Rank Math
     * prints no title, meta or sitemap until the site is connected to a Rank Math account or its
     * wizard's registration step is skipped. Every title write there would fail its live check, so
     * Sera shows "Rank Math kurulumunu tamamla" instead. null when no SEO plugin is active.
     */
    public static function frontend() {
        $primary = self::primary();
        if ($primary === 'none') {
            return null;
        }
        if ($primary === 'rank_math' && class_exists('RankMath\\Helper') && method_exists('RankMath\\Helper', 'is_invalid_registration')) {
            return !\RankMath\Helper::is_invalid_registration();
        }
        return true;
    }

    // ------------------------------------------------------------------ read / write / restore

    /** @return array|WP_Error ['value' => mixed|null, 'state' => array, 'plugin' => string] */
    public static function read($post_id, $field, $plugin = null) {
        $plugin = $plugin ?: self::primary();
        if (!SEMUST_SEO_Keys::supports($plugin, $field)) {
            return self::unsupported($plugin, $field);
        }
        if ($plugin === 'aioseo') {
            $col = SEMUST_SEO_Keys::AIOSEO[$field];
            $row = self::aioseo_row($post_id);
            $state = ['row' => $row !== null, 'cols' => [$col => $row ? $row[$col] : null]];
            if ($field === 'og_image') {
                $state['cols']['og_image_type'] = $row ? $row['og_image_type'] : null;
            }
            return ['value' => $row ? $row[$col] : null, 'state' => $state, 'plugin' => $plugin];
        }
        $keys = SEMUST_SEO_Keys::meta_keys($plugin, $field);
        $state = [];
        foreach ($keys as $key) {
            $state[$key] = self::meta_get($post_id, $key);
        }
        return ['value' => $state[$keys[0]]['value'], 'state' => $state, 'plugin' => $plugin];
    }

    /** @return array|WP_Error ['after' => string, 'plugin' => string] */
    public static function write($post_id, $field, $value, array $read) {
        $plugin = $read['plugin'];
        $value  = self::clean($field, $value);

        if ($plugin === 'aioseo') {
            $cols = [SEMUST_SEO_Keys::AIOSEO[$field] => $value];
            if ($field === 'og_image') {
                $cols['og_image_type'] = 'custom_image';
            }
            $ok = self::aioseo_save($post_id, $cols);
            $row = self::aioseo_row($post_id);
            if (!$ok || !$row || (string) $row[SEMUST_SEO_Keys::AIOSEO[$field]] !== $value) {
                self::restore($post_id, $field, $read['state'], $plugin);
                return self::refused('readback_mismatch');
            }
            if (empty($read['state']['row'])) {
                update_post_meta($post_id, self::AIOSEO_ROW, SEMUST_SEO_Keys::aioseo_settings($row)); // our write made this row
            }
            return ['after' => $value, 'plugin' => $plugin];
        }

        $keys = SEMUST_SEO_Keys::meta_keys($plugin, $field);
        $set = [$keys[0] => $value];
        if (isset($keys[1])) {
            // The attachment id beside an og_image URL; none when the URL isn't in the media library.
            $aid = $field === 'og_image' && $value !== '' ? (int) attachment_url_to_postid($value) : 0;
            $set[$keys[1]] = $aid > 0 ? (string) $aid : null;
        }
        foreach ($set as $key => $v) {
            $v === null ? self::meta_delete($post_id, $key) : self::meta_set($post_id, $key, $v);
        }
        $back = self::meta_get($post_id, $keys[0]);
        if (!$back['exists'] || (string) $back['value'] !== $value) {
            self::restore($post_id, $field, $read['state'], $plugin);
            return self::refused('readback_mismatch');
        }
        self::after_write($post_id, $plugin);
        return ['after' => $value, 'plugin' => $plugin];
    }

    /**
     * The stored values of some keys (post meta, or aioseo_posts columns) as restore() takes them:
     * the fields whose value is made from several keys (SEMUST_Field_Indexing) read and write
     * through these three.
     */
    public static function raw_read($post_id, $plugin, array $keys) {
        if ($plugin === 'aioseo') {
            $row = self::aioseo_row($post_id);
            $cols = [];
            foreach ($keys as $c) {
                $cols[$c] = $row && array_key_exists($c, $row) ? $row[$c] : null;
            }
            return ['row' => $row !== null, 'cols' => $cols];
        }
        $state = [];
        foreach ($keys as $key) {
            $state[$key] = self::meta_get($post_id, $key);
        }
        return $state;
    }

    /** key => value (null = absent) of a raw_read state. */
    public static function raw_values($plugin, array $state) {
        if ($plugin === 'aioseo') {
            return $state['cols'];
        }
        return array_map(function ($s) { return $s['value']; }, $state);
    }

    /** @param array $set key => value, null = delete the key; $state is what raw_read gave before */
    public static function raw_write($post_id, $plugin, array $set, array $state) {
        if ($plugin === 'aioseo') {
            $ok = self::aioseo_save($post_id, $set);
            $row = self::aioseo_row($post_id);
            if ($ok && $row && empty($state['row'])) {
                update_post_meta($post_id, self::AIOSEO_ROW, SEMUST_SEO_Keys::aioseo_settings($row)); // our write made this row
            }
            return $ok && $row !== null;
        }
        foreach ($set as $key => $v) {
            $v === null ? self::meta_delete($post_id, $key) : self::meta_set($post_id, $key, $v);
        }
        self::after_write($post_id, $plugin);
        return true;
    }

    /** Put every key back exactly: an absent key is deleted again, not left empty. */
    public static function restore($post_id, $field, array $state, $plugin) {
        if ($plugin === 'aioseo') {
            // Only our own columns: the row also holds the page's other AIOSEO settings, our other
            // fields and what the owner set since. Until 1.8.5 the undo of the field that had
            // created the row deleted it whole (found by the lab on p4, 2026-12-03).
            if (!empty($state['row'])) {
                self::aioseo_save($post_id, $state['cols']);
            } elseif (self::aioseo_row($post_id) !== null) {
                self::aioseo_save($post_id, SEMUST_SEO_Keys::aioseo_empty($state['cols']));
            }
            self::aioseo_drop_row($post_id);
            return true;
        }
        foreach ($state as $key => $s) {
            if (empty($s['exists'])) {
                self::meta_delete($post_id, $key, !empty($s['parent']));
            } else {
                self::meta_set($post_id, $key, $s['value']);
            }
        }
        self::after_write($post_id, $plugin);
        return true;
    }

    /** The value now, as the plugin that was written holds it (for undo's changed_since check). */
    public static function current($post_id, $field, $plugin) {
        $read = self::read($post_id, $field, $plugin);
        return is_wp_error($read) ? $read : $read['value'];
    }

    // ------------------------------------------------------------------------------- rendered

    /**
     * What the page prints for each head field, as plain text, or null where it can't be told.
     * The live check normalises both sides (entities, whitespace, typographic quotes).
     */
    public static function rendered($post_id) {
        $out = array_fill_keys(SEMUST_SEO_Keys::FIELDS, null);
        $post = get_post($post_id);
        if (!$post) {
            return $out;
        }
        try {
            switch (self::primary()) {
                case 'yoast':
                    if (function_exists('YoastSEO')) {
                        $meta = YoastSEO()->meta->for_post($post_id);
                        if ($meta) {
                            $out['seo_title'] = $meta->title;
                            $out['meta_description'] = $meta->description;
                            $out['og_title'] = $meta->open_graph_title;
                            $out['og_description'] = $meta->open_graph_description;
                            $images = $meta->open_graph_images;
                            if (is_array($images) && $images) {
                                $first = reset($images);
                                $out['og_image'] = is_array($first) && isset($first['url']) ? $first['url'] : null;
                            }
                        }
                    }
                    break;
                case 'rank_math':
                    if (class_exists('RankMath\\Helper')) {
                        self::rank_math_vars();
                        $title = self::rank_math_template($post, 'rank_math_title', 'title');
                        $desc  = self::rank_math_template($post, 'rank_math_description', 'description');
                        $out['seo_title'] = $title;
                        $out['meta_description'] = $desc;
                        $fb_title = get_post_meta($post_id, 'rank_math_facebook_title', true);
                        $fb_desc  = get_post_meta($post_id, 'rank_math_facebook_description', true);
                        $out['og_title'] = $fb_title !== '' ? \RankMath\Helper::replace_vars($fb_title, $post) : $title;
                        $out['og_description'] = $fb_desc !== '' ? \RankMath\Helper::replace_vars($fb_desc, $post) : $desc;
                    }
                    break;
                case 'aioseo':
                    if (function_exists('aioseo')) {
                        $out['seo_title'] = aioseo()->meta->title->getPostTitle($post);
                        $out['meta_description'] = aioseo()->meta->description->getPostDescription($post);
                    }
                    break;
                case 'none':
                    $custom = get_post_meta($post_id, '_semust_seo_title', true);
                    $out['seo_title'] = $custom !== '' ? $custom : self::document_title($post);
                    $desc = get_post_meta($post_id, '_semust_meta_description', true);
                    $out['meta_description'] = $desc !== '' ? $desc : null;
                    foreach (['og_title', 'og_description', 'og_image'] as $f) {
                        $v = get_post_meta($post_id, '_semust_' . $f, true);
                        $out[$f] = $v !== '' ? $v : null;
                    }
                    break;
            }
        } catch (\Throwable $e) {
            // A plugin API that changed shape must not break the write; the backend falls back.
            return array_fill_keys(SEMUST_SEO_Keys::FIELDS, null);
        }
        foreach ($out as $k => $v) {
            $out[$k] = is_string($v) ? trim(html_entity_decode(wp_strip_all_tags($v), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : null;
        }
        return $out;
    }

    /**
     * Rank Math registers its %title% / %sep% / %sitename% variables on the front end's `wp`
     * action only; a REST request (/resolve, /change-apply) never reaches it, so replace_vars left
     * every variable blank and "rendered" was empty on Rank Math sites (found in the B10a lab, p10:
     * the title-template check had no sampled page to read). Set them up once, as `wp` would.
     */
    private static function rank_math_vars() {
        if (!function_exists('rank_math')) {
            return;
        }
        try {
            $vars = rank_math()->variables;
            if (is_object($vars) && method_exists($vars, 'setup')) {
                $vars->setup(); // a no-op once set up
            }
        } catch (\Throwable $e) {
            // An older Rank Math without the manager: rendered stays empty, the live check falls back.
        }
    }

    private static function rank_math_template($post, $meta_key, $kind) {
        $tpl = get_post_meta($post->ID, $meta_key, true);
        if ($tpl === '') {
            $tpl = (string) \RankMath\Helper::get_settings('titles.pt_' . $post->post_type . '_' . $kind);
        }
        return $tpl === '' ? null : \RankMath\Helper::replace_vars($tpl, $post);
    }

    /** What wp_get_document_title() prints for a singular page, for sites with no SEO plugin. */
    private static function document_title($post) {
        $front = (int) get_option('page_on_front') === (int) $post->ID && get_option('show_on_front') === 'page';
        $parts = $front
            ? ['title' => get_bloginfo('name', 'display'), 'tagline' => get_bloginfo('description', 'display')]
            : ['title' => apply_filters('single_post_title', $post->post_title, $post), 'site' => get_bloginfo('name', 'display')];
        $parts = apply_filters('document_title_parts', $parts);
        $sep = apply_filters('document_title_separator', '-');
        $title = implode(" $sep ", array_filter($parts));
        return capital_P_dangit(convert_chars(wptexturize($title)));
    }

    // ----------------------------------------------------------- no-SEO-plugin fallback output

    public static function fallback_title($title) {
        if (!is_singular() || self::primary() !== 'none') {
            return $title;
        }
        $custom = get_post_meta(get_queried_object_id(), '_semust_seo_title', true);
        return is_string($custom) && $custom !== '' ? esc_html($custom) : $title;
    }

    public static function fallback_head() {
        if (!is_singular() || self::primary() !== 'none') {
            return;
        }
        $id = get_queried_object_id();
        // B11a: a theme that took WordPress's own canonical tag away still prints the one set here.
        $canonical = get_post_meta($id, '_semust_canonical', true);
        if (is_string($canonical) && $canonical !== '' && !has_action('wp_head', 'rel_canonical')) {
            echo '<link rel="canonical" href="' . esc_url($canonical) . '" />' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped
        }
        $tags = [
            ['name', 'description', '_semust_meta_description'],
            ['property', 'og:title', '_semust_og_title'],
            ['property', 'og:description', '_semust_og_description'],
            ['property', 'og:image', '_semust_og_image'],
        ];
        foreach ($tags as $t) {
            $v = get_post_meta($id, $t[2], true);
            if (is_string($v) && $v !== '') {
                $content = $t[1] === 'og:image' ? esc_url($v) : esc_attr($v);
                echo '<meta ' . $t[0] . '="' . esc_attr($t[1]) . '" content="' . $content . '" />' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above
            }
        }
    }

    /** B11a: the page's canonical on a site with no SEO plugin, through WordPress's own <link rel="canonical">. */
    public static function fallback_canonical($url, $post) {
        $v = $post && self::primary() === 'none' ? get_post_meta($post->ID, '_semust_canonical', true) : '';
        return is_string($v) && $v !== '' ? $v : $url;
    }

    /**
     * B11a: the page's index word on a site with no SEO plugin, through WordPress's own robots tag
     * (5.7+). "index" takes away a noindex another filter set on this page, never the site's own
     * switch (Ayarlar → Okuma).
     */
    public static function fallback_robots($robots) {
        if (!is_singular() || self::primary() !== 'none') {
            return $robots;
        }
        $v = get_post_meta(get_queried_object_id(), '_semust_robots', true);
        if ($v === 'noindex') {
            $robots['noindex'] = true;
        } elseif ($v === 'index' && get_option('blog_public')) {
            unset($robots['noindex']);
        }
        return $robots;
    }

    // ---------------------------------------------------------------------------- internals

    private static function clean($field, $value) {
        $value = is_scalar($value) ? (string) $value : '';
        return $field === 'og_image' ? esc_url_raw($value) : sanitize_text_field($value);
    }

    /** @return array ['exists' => bool, 'value' => mixed|null, 'parent' => bool (sub-keys only)] */
    private static function meta_get($post_id, $key) {
        list($meta, $sub) = SEMUST_SEO_Keys::split($key);
        $exists = metadata_exists('post', $post_id, $meta);
        if ($sub === null) {
            return ['exists' => $exists, 'value' => $exists ? get_post_meta($post_id, $meta, true) : null];
        }
        $arr = $exists ? get_post_meta($post_id, $meta, true) : null;
        $has = is_array($arr) && array_key_exists($sub, $arr);
        return ['exists' => $has, 'value' => $has ? $arr[$sub] : null, 'parent' => $exists];
    }

    private static function meta_set($post_id, $key, $value) {
        list($meta, $sub) = SEMUST_SEO_Keys::split($key);
        if ($sub !== null) {
            $arr = get_post_meta($post_id, $meta, true);
            $arr = is_array($arr) ? $arr : [];
            $arr[$sub] = $value;
            $value = $arr;
        }
        update_post_meta($post_id, $meta, wp_slash($value));
    }

    private static function meta_delete($post_id, $key, $keep_parent = false) {
        list($meta, $sub) = SEMUST_SEO_Keys::split($key);
        if ($sub === null) {
            delete_post_meta($post_id, $meta);
            return;
        }
        $arr = get_post_meta($post_id, $meta, true);
        if (!is_array($arr)) {
            return;
        }
        unset($arr[$sub]);
        if (!$arr && !$keep_parent) {
            delete_post_meta($post_id, $meta);
        } else {
            update_post_meta($post_id, $meta, wp_slash($arr));
        }
    }

    /**
     * Yoast serves its indexable table, not post meta: without a rebuild the page keeps the old
     * title until the post is saved again (the 1.7 /update-post bug, plan 02).
     */
    public static function after_write($post_id, $plugin = null) {
        $plugin = $plugin ?: self::primary();
        if ($plugin !== 'yoast' || !function_exists('YoastSEO')) {
            return;
        }
        try {
            $classes = YoastSEO()->classes;
            $repo = $classes->get('Yoast\\WP\\SEO\\Repositories\\Indexable_Repository');
            $builder = $classes->get('Yoast\\WP\\SEO\\Builders\\Indexable_Builder');
            $indexable = $repo->find_by_id_and_type((int) $post_id, 'post', false);
            $builder->build_for_id_and_type((int) $post_id, 'post', $indexable);
        } catch (\Throwable $e) {
            // Older Yoast: the indexable refreshes on the next save; the live check will tell.
        }
    }

    private static function aioseo_table() {
        global $wpdb;
        return $wpdb->prefix . 'aioseo_posts';
    }

    private static function aioseo_row($post_id) {
        global $wpdb;
        $table = self::aioseo_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- AIOSEO's own table; read back after the model saved
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE post_id = %d", (int) $post_id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    /**
     * The last of our fields was undone: a row our write had created goes too, as long as it holds
     * nothing but what it was created with. Otherwise it is the owner's, and stays.
     */
    private static function aioseo_drop_row($post_id) {
        $made = (string) get_post_meta($post_id, self::AIOSEO_ROW, true);
        $row  = $made === '' ? null : self::aioseo_row($post_id);
        if ($made === '' || ($row && !SEMUST_SEO_Keys::aioseo_blank($row) && SEMUST_SEO_Keys::aioseo_settings($row) === $made)) {
            return; // not ours, or another of our fields is still in it
        }
        if ($row && SEMUST_SEO_Keys::aioseo_settings($row) === $made) {
            global $wpdb;
            $wpdb->delete(self::aioseo_table(), ['post_id' => (int) $post_id], ['%d']);
        }
        delete_post_meta($post_id, self::AIOSEO_ROW);
    }

    /** Through AIOSEO's own model, so its caches and timestamps stay right. */
    private static function aioseo_save($post_id, array $cols) {
        if (!class_exists('AIOSEO\\Plugin\\Common\\Models\\Post')) {
            return false;
        }
        try {
            $model = \AIOSEO\Plugin\Common\Models\Post::getPost((int) $post_id);
            if (!$model->exists()) {
                $model->post_id = (int) $post_id;
            }
            foreach ($cols as $col => $v) {
                $model->{$col} = $v;
            }
            $model->save();
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function unsupported($plugin, $field) {
        return new WP_Error('semust_field_unsupported',
            sprintf('%s cannot be written on this site (SEO plugin: %s).', $field, $plugin),
            ['status' => 422, 'plugin' => $plugin, 'field' => $field]);
    }

    private static function refused($reason) {
        return new WP_Error('semust_write_refused', __('The change was refused by a safety check and nothing was written.', 'semust'),
            ['status' => 409, 'reason' => $reason]);
    }
}
