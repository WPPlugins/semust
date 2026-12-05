<?php
/**
 * Redirects for addresses that are gone (Sera plan 13, part B11b).
 *
 * WHERE A RULE LIVES, the durable place first: the Redirection plugin's own table, Rank Math's when
 * its Redirections module is on (the site owner then sees and edits it where they keep the others),
 * else Semust's own list, which works while this plugin is active.
 *
 * Semust's own rules are served only when WordPress found nothing for the address (a 404). A page
 * made there later always wins, and a rule can never take a working page away.
 */
class SEMUST_Redirects {

    const OPTION = 'semust_redirects';

    public static function init() {
        add_action('template_redirect', [__CLASS__, 'serve'], 0); // before WordPress's own guess at 10
    }

    /** @return array path => ['to' => address, 'change_id' => …, 'at' => …] */
    public static function rules() {
        $r = get_option(self::OPTION, []);
        return is_array($r) ? $r : [];
    }

    public static function serve() {
        if (!is_404() || is_admin() || !isset($_SERVER['REQUEST_URI'])) {
            return;
        }
        $uri = esc_url_raw(wp_unslash($_SERVER['REQUEST_URI']));
        $from = SEMUST_Redirect_Rules::path($uri);
        $rules = $from === null ? [] : self::rules();
        $to = $rules ? SEMUST_Redirect_Rules::follow($rules, $from) : null;
        if ($to === null || !SEMUST_Resolver::is_own_site($to)) {
            return;
        }
        $query = (string) wp_parse_url($uri, PHP_URL_QUERY);
        wp_safe_redirect(SEMUST_Redirect_Rules::with_query($to, $query), 301, 'Semust');
        exit;
    }

    // ------------------------------------------------------------------------------------ stores

    /** "redirection" | "rank_math" | "semust" */
    public static function store() {
        if (class_exists('Red_Item') && method_exists('Red_Item', 'create') && self::table('redirection_items') && self::redirection_group()) {
            return 'redirection';
        }
        if (class_exists('RankMath\\Helper') && class_exists('RankMath\\Redirections\\Redirection')
            && \RankMath\Helper::is_module_active('redirections') && self::table('rank_math_redirections')) {
            return 'rank_math';
        }
        return 'semust';
    }

    private static function table($name) {
        global $wpdb;
        $t = $wpdb->prefix . $name;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- is the other plugin's table there (its setup finished)?
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($t))) === $t ? $t : null;
    }

    /** The first enabled group of Redirection's WordPress module. */
    private static function redirection_group() {
        $t = self::table('redirection_groups');
        if (!$t) {
            return 0;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Redirection's own table
        return (int) $wpdb->get_var("SELECT id FROM {$t} WHERE module_id = 1 AND status = 'enabled' ORDER BY id LIMIT 1");
    }

    /** @return array ['to' => address|'', 'id' => rule id|null] the rule this site has for a source */
    public static function get($from, $store = null) {
        $store = $store ?: self::store();
        if ($store === 'redirection') {
            global $wpdb;
            $t = self::table('redirection_items');
            $row = null;
            if ($t) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Redirection's own table
                $row = $wpdb->get_row($wpdb->prepare("SELECT id, action_data FROM {$t} WHERE match_url = %s AND regex = 0 AND status = 'enabled' AND action_type = 'url' ORDER BY id LIMIT 1", $from), ARRAY_A);
            }
            $data = $row ? maybe_unserialize($row['action_data']) : '';
            $to = is_array($data) ? (isset($data['url']) ? $data['url'] : '') : $data;
            return ['to' => $row ? self::absolute((string) $to) : '', 'id' => $row ? (int) $row['id'] : null];
        }
        if ($store === 'rank_math') {
            foreach (self::rank_math_rows($from) as $row) {
                return ['to' => self::absolute((string) $row['url_to']), 'id' => (int) $row['id']];
            }
            return ['to' => '', 'id' => null];
        }
        $rules = self::rules();
        return ['to' => isset($rules[$from]['to']) ? (string) $rules[$from]['to'] : '', 'id' => null];
    }

    /** Rank Math's active rules with this exact source (its patterns have no slashes at the ends). */
    private static function rank_math_rows($from) {
        global $wpdb;
        $t = self::table('rank_math_redirections');
        if (!$t) {
            return [];
        }
        $want = self::rank_math_pattern($from);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Rank Math's own table
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, sources, url_to FROM {$t} WHERE status = 'active' AND sources LIKE %s ORDER BY id DESC LIMIT 50", '%' . $wpdb->esc_like($want) . '%'), ARRAY_A);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $sources = maybe_unserialize($row['sources']);
            foreach (is_array($sources) ? $sources : [] as $s) {
                if (isset($s['pattern'], $s['comparison']) && $s['comparison'] === 'exact' && SEMUST_Redirect_Rules::path('/' . trim($s['pattern'], '/')) === '/' . $want) {
                    $out[] = $row;
                    break;
                }
            }
        }
        return $out;
    }

    /** @return array|null ['store', 'id'] of the rule made, null when the store refused it */
    public static function create($from, $to, $change_id) {
        $store = self::store();
        if ($store === 'redirection') {
            // Its default matches the query exactly: a link with ?utm_source=… or ?fbclid=… would stay a
            // 404 (found in the lab, p3). "pass" ignores the query to match and takes it along.
            $item = \Red_Item::create(['url' => $from, 'match_data' => ['source' => ['flag_query' => 'pass', 'flag_case' => true, 'flag_trailing' => true, 'flag_regex' => false]], 'action_data' => ['url' => $to], 'regex' => false, 'group_id' => self::redirection_group(),
                                       'match_type' => 'url', 'action_type' => 'url', 'action_code' => 301, 'title' => 'Semust Sera']);
            return is_object($item) && !is_wp_error($item) && method_exists($item, 'get_id') ? ['store' => $store, 'id' => (int) $item->get_id()] : null;
        }
        if ($store === 'rank_math') {
            try {
                $r = \RankMath\Redirections\Redirection::from(['sources' => [['ignore' => '', 'pattern' => self::rank_math_pattern($from), 'comparison' => 'exact']],
                                                               'url_to' => $to, 'header_code' => '301', 'status' => 'active']);
                $r->set_nocache(true);
                $id = (int) $r->save();
                return $id > 0 ? ['store' => $store, 'id' => $id] : null;
            } catch (\Throwable $e) {
                return null;
            }
        }
        $rules = self::rules();
        if (!isset($rules[$from]) && count($rules) >= SEMUST_Redirect_Rules::MAX_RULES) {
            return null;
        }
        $rules[$from] = ['to' => $to, 'change_id' => (string) $change_id, 'at' => gmdate('c')];
        update_option(self::OPTION, $rules, false);
        return ['store' => 'semust', 'id' => null];
    }

    /** Take back the rule create() made, in the store it made it in. */
    public static function remove($from, array $made) {
        if ($made['store'] === 'redirection') {
            $item = class_exists('Red_Item') ? \Red_Item::get_by_id((int) $made['id']) : null;
            if ($item) {
                $item->delete();
            }
            return;
        }
        if ($made['store'] === 'rank_math') {
            if (class_exists('RankMath\\Redirections\\DB')) {
                \RankMath\Redirections\DB::delete([(int) $made['id']]);
            }
            return;
        }
        $rules = self::rules();
        unset($rules[$from]);
        $rules ? update_option(self::OPTION, $rules, false) : delete_option(self::OPTION);
    }

    private static function absolute($to) {
        return $to === '' || preg_match('~^https?://~i', $to) ? $to : self::url_of('/' . ltrim($to, '/'));
    }

    /** A path from the domain's root as an address: WordPress may live in a folder (home_url() would add it twice). */
    private static function url_of($path) {
        $h = wp_parse_url(home_url('/'));
        return $h['scheme'] . '://' . $h['host'] . (isset($h['port']) ? ':' . $h['port'] : '') . $path;
    }

    /** A source as Rank Math keeps it: without WordPress's own folder and the slashes at the ends. */
    private static function rank_math_pattern($from) {
        $home = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($home !== '' && strpos($from, strtolower($home) . '/') === 0) {
            $from = substr($from, strlen($home));
        }
        return trim($from, '/');
    }

    // -------------------------------------------------------------------------------- what's there

    /** The published page at a source itself, if any: an address that works takes no rule. */
    public static function live_at($from) {
        $obj = SEMUST_Resolver::resolve(['url' => self::url_of($from)]);
        if (is_wp_error($obj) || $obj['status'] !== 'publish') {
            return null;
        }
        return SEMUST_Redirect_Rules::path($obj['url']) === $from ? $obj : null;
    }

    /**
     * GET /sera/redirects?from=…: the rule a source has, where a new one would live, what is at the
     * address, and the pages of this site that look most like it (Sera picks; it never guesses alone).
     */
    public static function report($request) {
        $out = ['success' => true, 'store' => self::store()];
        $raw = (string) $request->get_param('from');
        if ($raw === '') {
            $out['rules'] = [];
            foreach (array_slice(self::rules(), 0, 500, true) as $from => $r) {
                $out['rules'][] = ['from' => $from, 'to' => isset($r['to']) ? $r['to'] : '', 'at' => isset($r['at']) ? $r['at'] : ''];
            }
            return rest_ensure_response($out);
        }
        $from = SEMUST_Redirect_Rules::path($raw);
        if (SEMUST_Redirect_Rules::bad_source($from) !== null) {
            return new WP_Error('semust_invalid_source', 'from must be a page address of this site', ['status' => 400]);
        }
        $rule = self::get($from);
        $out += ['from' => $from, 'value' => $rule['to'], 'live' => self::live_at($from) !== null, 'suggestions' => self::suggest($from)];
        return rest_ensure_response($out);
    }

    /** Published posts whose slug has the most of these words' beginnings, at most 8. */
    private static function by_slug_words(array $words, array $types) {
        global $wpdb;
        usort($words, function ($a, $b) { return strlen($b) - strlen($a); });
        $likes = [];
        foreach (array_slice($words, 0, 4) as $w) {
            $w = sanitize_title($w);
            if ($w !== '') {
                $likes[] = '%' . $wpdb->esc_like(strlen($w) > 6 ? substr($w, 0, 6) : $w) . '%';
            }
        }
        if (!$likes || !$types) {
            return [];
        }
        $score = implode(' + ', array_fill(0, count($likes), '(post_name LIKE %s)'));
        $in = implode(',', array_fill(0, count($types), '%s'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders -- placeholders only, one per word and type
        return array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in}) AND ({$score}) > 0 ORDER BY ({$score}) DESC, ID DESC LIMIT 8", array_merge($types, $likes, $likes))));
    }

    /** Up to 12 published pages found with the old address's words, its old slug, and its folder. */
    private static function suggest($from) {
        $types = array_values(array_diff(get_post_types(['public' => true], 'names'), ['attachment']));
        $found = [];
        $add = function ($url, $title, $how) use (&$found) {
            if (is_string($url) && $url !== '' && !isset($found[$url]) && count($found) < 12) {
                $found[$url] = ['url' => $url, 'title' => html_entity_decode(wp_strip_all_tags((string) $title), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'how' => $how];
            }
        };
        $parts = array_values(array_filter(explode('/', $from), 'strlen'));
        $slug = $parts ? sanitize_title(preg_replace('/\.(html?|php|aspx?)$/i', '', (string) end($parts))) : '';
        $posts = function (array $args, $how) use ($add, $types) {
            foreach (get_posts(array_merge(['post_type' => $types, 'post_status' => 'publish', 'numberposts' => 8, 'suppress_filters' => false], $args)) as $p) {
                $add(get_permalink($p), $p->post_title, $how);
            }
        };
        if ($slug !== '') {
            $posts(['meta_key' => '_wp_old_slug', 'meta_value' => $slug], 'old_slug');
            $posts(['name' => $slug], 'same_slug');
        }
        $words = SEMUST_Redirect_Rules::words($from);
        if ($words) {
            // Slugs first: they are plain letters like the old address ("kidem"), where a search in the
            // titles misses "Kıdem" (MySQL takes ı and i for two letters).
            foreach (self::by_slug_words($words, $types) as $id) {
                $add(get_permalink($id), get_the_title($id), 'words');
            }
            $posts(['s' => implode(' ', $words)], 'words');
            usort($words, function ($a, $b) { return strlen($b) - strlen($a); });
            if (count($words) > 2 && count($found) < 6) {
                $posts(['s' => implode(' ', array_slice($words, 0, 2))], 'words');
            }
            if (count($found) < 6) {
                $posts(['s' => $words[0]], 'word');
            }
        }
        for ($i = count($parts) - 1; $i > 0; $i--) { // the folder above: a product's category, a service's page
            $obj = SEMUST_Resolver::resolve(['url' => self::url_of('/' . implode('/', array_slice($parts, 0, $i)) . '/')]);
            if (!is_wp_error($obj) && $obj['status'] === 'publish') {
                $add($obj['url'], $obj['type'] === 'post' ? get_the_title($obj['id']) : ($obj['type'] === 'term' ? get_term_field('name', $obj['id'], $obj['taxonomy']) : ''), 'parent');
                break;
            }
        }
        return array_values($found);
    }
}
