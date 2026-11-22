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
            $thumb = (int) get_post_thumbnail_id($id);
            $fields['featured_image'] = $thumb ? ['attachment_id' => $thumb, 'src' => (string) wp_get_attachment_url($thumb),
                                                  'alt' => (string) get_post_meta($thumb, '_wp_attachment_image_alt', true)] : null;
            $fields['images'] = SEMUST_Field_Image_Alt::images($id);
            $source = self::source_html($id);
            $fields['headings'] = self::headings($source);
            $fields['links_count'] = preg_match_all('/<a\s[^>]*href\s*=/i', $source);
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
        $obj = SEMUST_Resolver::resolve(isset($b['target']) && is_array($b['target']) ? $b['target'] : []);
        if (is_wp_error($obj)) {
            return $obj;
        }
        if ($obj['type'] !== 'post') {
            return self::err('target_unsupported', 422, 'Only posts, pages and products can be changed for now.');
        }
        if ($field->scope() === 'seo' && SEMUST_SEO_Plugins::conflict()) {
            return self::err('seo_plugin_conflict', 409, 'Two SEO plugins are active and both print a title; resolve that first.',
                ['seo_plugins' => SEMUST_SEO_Plugins::slugs()]);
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
        $entry = SEMUST_Change_Journal::entry($change_id, $name, $ref, $read['value'], $written['after'], $written['restore'], $ns, gmdate('c'));
        self::journal_add($id, $entry);
        if ($ns === 'sera') {
            SEMUST_Sera::count_write();
        }
        SEMUST_Cache::purge_post($id);
        return rest_ensure_response(self::applied_response($entry, $obj, $field, false));
    }

    private static function applied_response(array $entry, array $obj, SEMUST_Field $field, $replayed) {
        return [
            'success'   => true,
            'replayed'  => $replayed,
            'change_id' => $entry['change_id'],
            'field'     => $entry['field'],
            'before'    => $entry['before'],
            'after'     => $entry['after'],
            'object'    => $obj,
            'rendered'  => $field->scope() === 'seo' ? SEMUST_SEO_Plugins::rendered($obj['id']) : null,
        ];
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
        $field = SEMUST_Fields::get($entry['field']);
        $obj = SEMUST_Resolver::post_object($post_id);
        if (!$field || is_wp_error($obj)) {
            return $field ? $obj : self::err('unknown_field', 400, 'Unknown field');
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
        $entry = SEMUST_Change_Journal::mark_undone($entry, $ns, gmdate('c'));
        self::journal_replace($post_id, $entry);
        SEMUST_Cache::purge_post($post_id);
        return rest_ensure_response([
            'success'   => true,
            'change_id' => $change_id,
            'field'     => $entry['field'],
            'restored'  => $entry['before'],
            'object'    => $obj,
            'rendered'  => $field->scope() === 'seo' ? SEMUST_SEO_Plugins::rendered($post_id) : null,
        ]);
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

    public static function journal($post_id) {
        $log = get_post_meta((int) $post_id, self::META, true);
        return is_array($log) ? $log : [];
    }

    public static function journal_add($post_id, array $entry) {
        update_post_meta((int) $post_id, self::META, wp_slash(SEMUST_Change_Journal::add(self::journal($post_id), $entry)));
    }

    public static function journal_replace($post_id, array $entry) {
        update_post_meta((int) $post_id, self::META, wp_slash(SEMUST_Change_Journal::replace(self::journal($post_id), $entry)));
    }

    /** @return array|null [post_id, entry] */
    public static function locate($change_id) {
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
    private static function source_html($post_id) {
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
        if (preg_match_all('/<h([1-6])\b[^>]*>(.*?)<\/h\1>/is', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $h) {
                $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags($h[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                $out[] = ['level' => (int) $h[1], 'text' => $text];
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
