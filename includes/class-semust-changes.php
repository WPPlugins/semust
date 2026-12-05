<?php
/**
 * /resolve, /change-apply, /change-undo, /changes (Sera plan 02, part B2).
 *
 * One implementation, registered twice: under semust/v1 with the app key and the app's field
 * allowlist, and under semust/v1/sera with the Sera key, the site admin's switch and every field.
 * One change per call; there is no batch parameter (the product rule since 1.6).
 *
 * The journal lives in post meta _semust_changes (newest first, 50 per post), rules in
 * SEMUST_Change_Journal. Undo looks the change_id up across posts, so the backend only needs to
 * keep the id.
 */
class SEMUST_Changes {

    const META = '_semust_changes';

    /** The site journal (an option, not autoloaded): changes to settings of the whole site. */
    const SITE_META = 'semust_site_changes';

    public static function register_routes() {
        $app = [SEMUST_Core::instance()->auth, 'verify_request'];
        $sera = ['SEMUST_Sera', 'permission'];
        foreach ([['', 'app', $app], ['/sera', 'sera', $sera]] as $route) {
            list($prefix, $ns, $permission) = $route;
            register_rest_route('semust/v1', $prefix . '/resolve', [
                'methods' => WP_REST_Server::CREATABLE, 'permission_callback' => $permission,
                'callback' => function ($r) use ($ns) { return SEMUST_Changes::resolve($r, $ns); },
            ]);
            register_rest_route('semust/v1', $prefix . '/change-apply', [
                'methods' => WP_REST_Server::CREATABLE, 'permission_callback' => $permission,
                'callback' => function ($r) use ($ns) { return SEMUST_Changes::apply($r, $ns); },
            ]);
            register_rest_route('semust/v1', $prefix . '/change-undo', [
                'methods' => WP_REST_Server::CREATABLE, 'permission_callback' => $permission,
                'callback' => function ($r) use ($ns) { return SEMUST_Changes::undo($r, $ns); },
            ]);
            register_rest_route('semust/v1', $prefix . '/changes', [
                'methods' => WP_REST_Server::READABLE, 'permission_callback' => $permission,
                'callback' => function ($r) use ($ns) { return SEMUST_Changes::changes($r, $ns); },
            ]);
        }
        // B10a: the SEO plugin's settings, normalised and whitelisted (read only; writes are seo_setting).
        foreach ([['', $app], ['/sera', $sera]] as $route) {
            register_rest_route('semust/v1', $route[0] . '/seo-config', [
                'methods' => WP_REST_Server::READABLE, 'permission_callback' => $route[1],
                'callback' => function () { return rest_ensure_response(array_merge(['success' => true], SEMUST_SEO_Config::report())); },
            ]);
        }
        // B11b: the rule an address has, and the pages that look like it (read only; writes are the field "redirect").
        register_rest_route('semust/v1', '/sera/redirects', [
            'methods' => WP_REST_Server::READABLE, 'permission_callback' => $sera, 'callback' => ['SEMUST_Redirects', 'report'],
        ]);
        // B11d: the site settings Sera may switch, and the facts behind them.
        register_rest_route('semust/v1', '/sera/site-settings', [
            'methods' => WP_REST_Server::READABLE, 'permission_callback' => $sera, 'callback' => ['SEMUST_Site_Settings', 'report'],
        ]);
        // B13: who writes on the site, and how its articles appear (read only; writes are author_profile and article).
        register_rest_route('semust/v1', '/sera/authors', [
            'methods' => WP_REST_Server::READABLE, 'permission_callback' => $sera, 'callback' => ['SEMUST_Authors', 'report'],
        ]);
        register_rest_route('semust/v1', '/sera/publishing', [
            'methods' => WP_REST_Server::READABLE, 'permission_callback' => $sera, 'callback' => ['SEMUST_Field_Article', 'report'],
        ]);
        register_rest_route('semust/v1', '/sera/disable', [
            'methods' => WP_REST_Server::CREATABLE, 'permission_callback' => ['SEMUST_Sera', 'permission_disable'],
            'callback' => ['SEMUST_Sera', 'rest_disable'],
        ]);
        register_rest_route('semust/v1', '/sera/key', [
            'methods' => WP_REST_Server::CREATABLE, 'permission_callback' => ['SEMUST_Sera', 'permission_key'],
            'callback' => ['SEMUST_Sera', 'rest_key'],
        ]);
    }

    // -------------------------------------------------------------------------------- resolve

    public static function resolve($request, $ns) {
        $b = self::body($request);
        $obj = SEMUST_Resolver::resolve(['url' => isset($b['url']) ? $b['url'] : '', 'post_id' => isset($b['post_id']) ? $b['post_id'] : 0]);
        if (is_wp_error($obj)) {
            return $obj;
        }
        $out = [
            'success'             => true,
            'object'              => $obj,
            'seo_plugin'          => SEMUST_SEO_Plugins::primary(),
            'seo_plugin_frontend' => SEMUST_SEO_Plugins::frontend(),
            // B11a: the site's own switch ("Arama motorlarının bu siteyi indekslemesini engelle"): no
            // page field helps against it. And can "index" on a page overrule the SEO plugin's default?
            'search_visible'      => (bool) get_option('blog_public'),
            'can_force_index'     => SEMUST_Indexing_Map::can_force_index(SEMUST_SEO_Plugins::primary()),
            'fields'              => null,
            'rendered'            => null,
        ];
        if ($obj['type'] === 'post') {
            $id = $obj['id'];
            $fields = [];
            foreach (SEMUST_SEO_Keys::FIELDS as $f) {
                $r = SEMUST_SEO_Plugins::read($id, $f);
                $fields[$f] = is_wp_error($r) ? null : SEMUST_Change_Journal::norm($r['value']);
            }
            // B10a: the SEO plugin's own page fields, where the plugin has them (Yoast, Rank Math).
            // B11a: its canonical and index setting.
            foreach (array_merge(['focus_keyword', 'cornerstone'], SEMUST_Indexing_Map::FIELDS) as $f) {
                $fo = SEMUST_Fields::get($f);
                if ($fo && $fo->supported()) {
                    $r = $fo->read($obj, []);
                    $fields[$f] = is_wp_error($r) ? null : $r['value'];
                }
            }
            // B11c: the structured data Semust adds, and what the page could carry.
            $fields['json_ld'] = implode(',', SEMUST_Schema::types($id));
            $fields['schema'] = SEMUST_Schema::info($id);
            $thumb = (int) get_post_thumbnail_id($id);
            $fields['featured_image'] = $thumb ? ['attachment_id' => $thumb, 'src' => (string) wp_get_attachment_url($thumb),
                                                  'alt' => (string) get_post_meta($thumb, '_wp_attachment_image_alt', true)] : null;
            $fields['images'] = SEMUST_Field_Image_Alt::images($id);
            $source = self::source_html($id);
            $fields['headings'] = self::headings($source);
            $fields['links_count'] = preg_match_all('/<a\s[^>]*href\s*=/i', $source);
            $fields['links'] = SEMUST_Field_Link::links($id); // B10b: what the link fields can reach
            // B10c: a page builder's content takes no content_section ("" = plain post content).
            $fields['builder'] = SEMUST_Content_Section::builder(get_post_field('post_content', $id, 'raw'),
                SEMUST_Content_Writer::elementor_tree($id) !== null);
            $out['fields'] = $fields;
            $out['rendered'] = SEMUST_SEO_Plugins::rendered($id);
        }
        return rest_ensure_response($out);
    }

    // ---------------------------------------------------------------------------------- apply

    public static function apply($request, $ns) {
        $b = self::body($request);
        $change_id = isset($b['change_id']) ? (string) $b['change_id'] : '';
        if (!SEMUST_Change_Journal::valid_id($change_id)) {
            return self::err('invalid_change_id', 400, 'change_id is required: 1-64 letters, digits, _ . : -');
        }
        $name = isset($b['field']) ? (string) $b['field'] : '';
        $field = SEMUST_Fields::get($name);
        if (!$field || !$field->applicable()) {
            return self::err('unknown_field', 400, sprintf('Unknown field: %s', $name));
        }
        if (!SEMUST_Fields::can_apply($ns, $name)) {
            return self::err('field_not_allowed', 403, sprintf('%s can only be changed by Sera, with Sera mode on.', $name));
        }
        if (!array_key_exists('value', $b) || !array_key_exists('expect_before', $b)) {
            return self::err('missing_params', 400, 'value and expect_before are required');
        }
        $ref = isset($b['ref']) && is_array($b['ref']) ? $b['ref'] : [];
        $valid = $field->validate($b['value'], $ref);
        if (is_wp_error($valid)) {
            return $valid;
        }
        if ($field->level() === 'site') {
            $obj = self::site_object(); // a setting of the whole site: the target is the site, the journal the site's
        } else {
            $obj = SEMUST_Resolver::resolve(isset($b['target']) && is_array($b['target']) ? $b['target'] : []);
            if (is_wp_error($obj)) {
                return $obj;
            }
            if ($obj['type'] !== 'post') {
                return self::err('target_unsupported', 422, 'Only posts, pages and products can be changed for now.');
            }
        }
        if ($field->scope() === 'seo' && SEMUST_SEO_Plugins::conflict()) {
            return self::err('seo_plugin_conflict', 409, 'Two SEO plugins are active and both print a title; resolve that first.',
                ['seo_plugins' => SEMUST_SEO_Plugins::slugs()]);
        }
        // The site ceiling ∩ Semust's working style (plan 28, B9a). Undo is never checked here.
        if ($ns === 'sera') {
            $denied = SEMUST_Sera_Access::check($name, $obj, $change_id, $b['value']);
            if ($denied) {
                return $denied;
            }
        }
        if ($ns === 'sera' && SEMUST_Sera::over_cap()) {
            return SEMUST_Sera::error('sera_daily_cap', 429);
        }

        $read = $field->read($obj, $ref);
        if (is_wp_error($read)) {
            return $read;
        }
        $id = $obj['id'];
        $decision = SEMUST_Change_Journal::apply_decision(self::journal($id), $change_id, $name, $b['value'], $read['value'], $b['expect_before']);
        if (!empty($decision['replay'])) {
            return rest_ensure_response(self::applied_response($decision['replay'], $obj, $field, true));
        }
        if (!empty($decision['unchanged'])) {
            return rest_ensure_response(['success' => true, 'unchanged' => true, 'change_id' => $change_id, 'field' => $name,
                                         'before' => $read['value'], 'after' => $read['value'], 'object' => $obj]);
        }
        if (!$decision['ok']) {
            $data = $decision['code'] === 'stale_before' ? ['current' => SEMUST_Change_Journal::norm($read['value'])] : [];
            return self::err($decision['code'], $decision['status'], self::message($decision['code']), $data);
        }

        $written = $field->write($obj, $ref, $b['value'], $read);
        if (is_wp_error($written)) {
            return $written;
        }
        // A field may keep less than it was sent: an article's ref holds its whole text (B13b).
        $entry = SEMUST_Change_Journal::entry($change_id, $name, isset($written['ref']) ? $written['ref'] : $ref, $read['value'], $written['after'], $written['restore'], $ns, gmdate('c'));
        self::journal_add($id, $entry);
        if ($ns === 'sera') {
            SEMUST_Sera::count_write();
        }
        self::purge($id, $field);
        return rest_ensure_response(self::applied_response($entry, $obj, $field, false));
    }

    private static function applied_response(array $entry, array $obj, SEMUST_Field $field, $replayed) {
        $site = $field->level() === 'site';
        $out = [
            'success'   => true,
            'replayed'  => $replayed,
            'change_id' => $entry['change_id'],
            'field'     => $entry['field'],
            'before'    => $entry['before'],
            'after'     => $entry['after'],
            'object'    => $obj,
            'rendered'  => $field->scope() === 'seo' && !$site ? SEMUST_SEO_Plugins::rendered($obj['id']) : null,
        ];
        if ($site) {
            $out['checks'] = $field->checks($entry); // the pages the live check reads
        }
        return $out;
    }

    /** The whole site as a change target (site-level fields). */
    public static function site_object() {
        return ['type' => 'site', 'id' => 0, 'url' => home_url('/'), 'status' => 'publish', 'modified' => null];
    }

    private static function purge($post_id, SEMUST_Field $field) {
        if ($field->level() === 'site') {
            SEMUST_Cache::purge_site();
        } else {
            SEMUST_Cache::purge_post($post_id);
        }
    }

    // ----------------------------------------------------------------------------------- undo

    public static function undo($request, $ns) {
        $b = self::body($request);
        $change_id = isset($b['change_id']) ? (string) $b['change_id'] : '';
        if (!SEMUST_Change_Journal::valid_id($change_id)) {
            return self::err('invalid_change_id', 400, 'change_id is required');
        }
        $found = self::locate($change_id);
        if ($found === null) {
            return self::err('change_not_found', 404, self::message('change_not_found'));
        }
        list($post_id, $entry) = $found;
        if (!SEMUST_Fields::can_undo($ns, $entry['field']) || (isset($entry['by']) ? $entry['by'] : '') !== $ns) {
            return self::err('field_not_allowed', 403, 'This change was made by another client and can only be undone there.');
        }
        $done = self::undo_entry($post_id, $entry, $ns);
        if (is_wp_error($done)) {
            return $done;
        }
        return rest_ensure_response(array_merge(['success' => true], $done));
    }

    /**
     * Undo one journal entry: shared by the REST route (the client that made it) and wp-admin
     * (the site admin, any entry: Değişiklikler, the editor panel, "tümünü geri al"; plan 27).
     * The same rule everywhere: only while the field still holds what was written.
     *
     * @return array|WP_Error
     */
    public static function undo_entry($post_id, array $entry, $by) {
        $field = SEMUST_Fields::get($entry['field']);
        if (!$field) {
            return self::err('unknown_field', 400, 'Unknown field');
        }
        $obj = (int) $post_id === 0 && $field->level() === 'site' ? self::site_object() : SEMUST_Resolver::post_object($post_id);
        if (is_wp_error($obj)) {
            return $obj;
        }

        $current = $field->current($obj, $entry);
        if (is_wp_error($current)) {
            return $current;
        }
        $decision = SEMUST_Change_Journal::undo_decision($entry, $current);
        if (!$decision['ok']) {
            return self::err($decision['code'], $decision['status'], self::message($decision['code']));
        }
        $restored = $field->restore($obj, $entry);
        if (is_wp_error($restored)) {
            return $restored;
        }
        $entry = SEMUST_Change_Journal::mark_undone($entry, $by, gmdate('c'));
        self::journal_replace($post_id, $entry);
        self::purge($post_id, $field);
        return [
            'change_id' => $entry['change_id'],
            'field'     => $entry['field'],
            'restored'  => $entry['before'],
            'object'    => $obj,
            'rendered'  => $field->scope() === 'seo' && $field->level() !== 'site' ? SEMUST_SEO_Plugins::rendered($post_id) : null,
        ];
    }

    /**
     * Every journal entry on the site, newest first: wp-admin → Semust → Değişiklikler (plan 27).
     * The journals are post meta; the newest posts with one are read, at most $posts of them.
     *
     * @return array [['post_id' => int, 'entry' => array], …]
     */
    public static function all_entries($posts = 300) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the posts that have a journal at all
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY meta_id DESC LIMIT %d", self::META, (int) $posts));
        $out = [];
        foreach (self::journal(0) as $e) { // the site journal: settings of the whole site (B10a)
            if (is_array($e) && isset($e['change_id'])) {
                $out[] = ['post_id' => 0, 'entry' => $e];
            }
        }
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            foreach (self::journal($id) as $e) {
                if (is_array($e) && isset($e['change_id'])) {
                    $out[] = ['post_id' => $id, 'entry' => $e];
                }
            }
        }
        usort($out, function ($a, $b) {
            $ta = isset($a['entry']['at']) ? (string) $a['entry']['at'] : '';
            $tb = isset($b['entry']['at']) ? (string) $b['entry']['at'] : '';
            return strcmp($tb, $ta);
        });
        return $out;
    }

    // -------------------------------------------------------------------------------- changes

    public static function changes($request, $ns) {
        $target = ['url' => (string) $request->get_param('url'), 'post_id' => (int) $request->get_param('post_id')];
        $obj = SEMUST_Resolver::resolve($target);
        if (is_wp_error($obj)) {
            return $obj;
        }
        if ($obj['type'] !== 'post') {
            return rest_ensure_response(['success' => true, 'object' => $obj, 'changes' => []]);
        }
        $log = SEMUST_Change_Journal::since(self::journal($obj['id']), (string) $request->get_param('since'));
        // The restore data is the plugin's own (it can hold a whole old content): not for the wire.
        $log = array_map(function ($e) {
            unset($e['restore']);
            return $e;
        }, $log);
        return rest_ensure_response(['success' => true, 'object' => $obj, 'changes' => $log]);
    }

    // -------------------------------------------------------------------------------- journal

    /** Post id 0 is the site journal: the option SITE_META (settings of the whole site, B10a). */
    public static function journal($post_id) {
        $log = (int) $post_id === 0 ? get_option(self::SITE_META, []) : get_post_meta((int) $post_id, self::META, true);
        return is_array($log) ? $log : [];
    }

    public static function journal_add($post_id, array $entry) {
        self::journal_save($post_id, SEMUST_Change_Journal::add(self::journal($post_id), $entry,
            (int) $post_id === 0 ? SEMUST_Change_Journal::SITE_LIMIT : SEMUST_Change_Journal::LIMIT));
    }

    public static function journal_replace($post_id, array $entry) {
        self::journal_save($post_id, SEMUST_Change_Journal::replace(self::journal($post_id), $entry));
    }

    private static function journal_save($post_id, array $log) {
        if ((int) $post_id === 0) {
            update_option(self::SITE_META, $log, false);
            return;
        }
        update_post_meta((int) $post_id, self::META, wp_slash($log));
    }

    /** @return array|null [post_id, entry] (0 for the site journal) */
    public static function locate($change_id) {
        $site = SEMUST_Change_Journal::find(self::journal(0), $change_id);
        if ($site !== null) {
            return [0, $site];
        }
        global $wpdb;
        $like = '%' . $wpdb->esc_like('"' . $change_id . '"') . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- finding which post's journal holds the id
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s LIMIT 10", self::META, $like));
        foreach ($ids as $id) {
            $entry = SEMUST_Change_Journal::find(self::journal((int) $id), $change_id);
            if ($entry !== null) {
                return [(int) $id, $entry];
            }
        }
        return null;
    }

    // ------------------------------------------------------------------------------ internals

    private static function body($request) {
        $p = $request->get_json_params();
        return is_array($p) ? $p : (array) $request->get_body_params();
    }

    /** The HTML that renders the page: post_content, or the HTML of its Elementor widgets. */
    public static function source_html($post_id) {
        $tree = SEMUST_Content_Writer::elementor_tree($post_id);
        if ($tree === null) {
            $post = get_post($post_id);
            return $post ? (string) $post->post_content : '';
        }
        $html = '';
        SEMUST_Heading_Locator::walk($tree, function ($el) use (&$html) {
            $s = isset($el['settings']) && is_array($el['settings']) ? $el['settings'] : [];
            if (isset($el['widgetType']) && $el['widgetType'] === 'heading' && isset($s['title']) && is_string($s['title'])) {
                $tag = isset($s['header_size']) && preg_match('/^h[1-6]$/', $s['header_size']) ? $s['header_size'] : 'h2';
                $html .= "<{$tag}>" . $s['title'] . "</{$tag}>\n";
            }
            foreach (['editor', 'html'] as $f) {
                if (isset($s[$f]) && is_string($s[$f])) {
                    $html .= $s[$f] . "\n";
                }
            }
        });
        return $html;
    }

    private static function headings($html) {
        $out = [];
        if (preg_match_all('/<h([1-6])\b[^>]*>(.*?)<\/h\1>/is', $html, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($m as $h) {
                $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags($h[2][0]), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                // B10d: what the heading starts with, so Sera sees its content_answer is there.
                $next = SEMUST_Content_Section::next_text(substr($html, $h[0][1] + strlen($h[0][0])));
                $out[] = ['level' => (int) $h[1][0], 'text' => $text, 'next' => mb_substr($next, 0, 600, 'UTF-8')];
            }
        }
        return $out;
    }

    private static function message($code) {
        $m = [
            'stale_before'        => __('The field is not what the request expected; nothing was written.', 'semust'),
            'duplicate_change_id' => __('This change_id was already used for a different change.', 'semust'),
            'change_not_found'    => __('No change with this change_id was found on this site.', 'semust'),
            'already_undone'      => __('This change was already undone.', 'semust'),
            'changed_since'       => __('The field was changed since; the newer value was kept.', 'semust'),
        ];
        return isset($m[$code]) ? $m[$code] : $code;
    }

    private static function err($code, $status, $message, array $data = []) {
        return new WP_Error('semust_' . $code, $message, array_merge(['status' => $status], $data));
    }
}
