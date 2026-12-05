<?php
/**
 * The site ceiling ∩ Semust's working style for Sera's writes (Sera plan 28 §1-§8, part B9a):
 * pure rules, unit tested without WordPress. The WordPress side (options, post meta, forms) is
 * SEMUST_Sera_Access.
 *
 * WHY TWO PARTS. The site admin sets the ceiling here in wp-admin (`admin`); the Semust app sets
 * how Sera works (`remote`), mirrored by Sera through /sera/permissions/sync, which replaces only
 * `remote`. A write must pass both, so Semust can tighten and loosen its own part but never go
 * above what the site admin allows, and a Sera bug that ignores the user's settings is still
 * stopped here.
 *
 * Order of the checks (permanent refusals first, so the reason Sera records is the lasting one):
 * group → scope → lock → freeze → WordPress approval. The daily cap stays SEMUST_Sera_Gate's.
 * Undo is never checked: a freeze stops writes, not undos.
 */
class SEMUST_Sera_Permissions {

    const V = 1;

    /** Site-writing groups and their ceiling defaults (plan 28 §2, "Dengeli"). */
    const CEILING_DEFAULTS = [
        'titles_meta'         => 'allow',
        'social_meta'         => 'allow',
        'image_alt'           => 'allow',
        'headings'            => 'allow',
        'internal_links'      => 'allow',
        'link_fixes'          => 'allow',
        'content_edit'        => 'allow',
        'articles'            => 'allow',
        'eeat_profiles'       => 'allow',
        'seo_plugin_fields'   => 'allow',
        'seo_plugin_settings' => 'off',
        'schema'              => 'allow',
        'indexing'            => 'off',
        'redirects'           => 'off',
        'site_settings'       => 'allow',
    ];

    /**
     * Which group a Sera field belongs to. Sera keeps the same map (services/sera
     * internal/permissions, held equal by a test that reads this file). A field missing here is
     * refused: a new field must be given a group before Sera can write it.
     */
    const FIELD_GROUPS = [
        'seo_title'        => 'titles_meta',
        'meta_description' => 'titles_meta',
        'post_title'       => 'titles_meta',
        'og_title'         => 'social_meta',
        'og_description'   => 'social_meta',
        'og_image'         => 'social_meta',
        'image_alt'        => 'image_alt',
        'heading_level'    => 'headings',
        'heading_text'     => 'headings',
        'post_update'      => 'articles',
        'focus_keyword'    => 'seo_plugin_fields',
        'cornerstone'      => 'seo_plugin_fields',
        'seo_setting'      => 'seo_plugin_settings',
        'link_href'        => 'link_fixes',
        'link_nofollow'    => 'link_fixes',
        'link_text'        => 'link_fixes',
        'link_aria_label'  => 'link_fixes',
        'content_section'  => 'content_edit',
        'content_answer'   => 'content_edit',
        'canonical'        => 'indexing',
        'robots_index'     => 'indexing',
        'redirect'         => 'redirects',
        'json_ld'          => 'schema',
        'site_setting'     => 'site_settings',
        'link_insert'      => 'internal_links',
        'author_profile'   => 'eeat_profiles',
        'article'          => 'articles',
    ];

    const CEILINGS = ['off', 'allow', 'wp_approval'];
    const STYLES   = ['auto', 'approve', 'off'];
    const PRESETS  = ['temkinli', 'dengeli', 'ozel'];

    const MAX_PATTERNS = 50;
    const MAX_LOCKED   = 500;
    const MAX_FREEZES  = 20;
    const MAX_REASON   = 120;

    // ------------------------------------------------------------------------------- presets

    /** The ceiling a preset stands for. Temkinli: everything needs the site admin's approval in wp-admin. */
    public static function ceiling_preset($name) {
        $groups = self::CEILING_DEFAULTS;
        if ($name === 'temkinli') {
            foreach ($groups as $g => $v) {
                $groups[$g] = $v === 'off' ? 'off' : 'wp_approval';
            }
        }
        return $groups;
    }

    /** dengeli / temkinli when the groups equal that preset, else ozel. */
    public static function derive_preset(array $groups) {
        foreach (['dengeli', 'temkinli'] as $p) {
            if ($groups == self::ceiling_preset($p)) {
                return $p;
            }
        }
        return 'ozel';
    }

    /** A fresh ceiling (no admin part stored yet): the preset's groups, every post type, no rules. */
    public static function default_admin($preset = 'dengeli') {
        $preset = $preset === 'temkinli' ? 'temkinli' : 'dengeli';
        return ['v' => self::V, 'preset' => $preset, 'groups' => self::ceiling_preset($preset), 'post_types' => null,
                'categories' => ['include' => [], 'exclude' => []], 'urls' => ['include' => [], 'exclude' => []], 'freezes' => []];
    }

    // ---------------------------------------------------------------------------- normalising

    /** The admin part, every value checked; missing keys keep $current's. */
    public static function normalize_admin(array $in, array $current) {
        $cur = array_merge(self::default_admin(), $current);
        // A group added after the site admin saved (seo_plugin_fields, B10a) takes the saved preset's
        // value: a Temkinli site keeps "approval in WordPress" for it, not Dengeli's "allow".
        $base = self::ceiling_preset(isset($cur['preset']) && $cur['preset'] === 'temkinli' ? 'temkinli' : 'dengeli');
        $groups = is_array($cur['groups']) ? array_merge($base, $cur['groups']) : $base;
        if (isset($in['groups']) && is_array($in['groups'])) {
            foreach ($in['groups'] as $g => $v) {
                if (isset(self::CEILING_DEFAULTS[$g]) && in_array($v, self::CEILINGS, true)) {
                    $groups[$g] = $v;
                }
            }
        }
        $groups = array_intersect_key($groups, self::CEILING_DEFAULTS);
        $out = [
            'v'          => self::V,
            'groups'     => $groups,
            'post_types' => array_key_exists('post_types', $in) ? self::names($in['post_types']) : $cur['post_types'],
            'categories' => isset($in['categories']) ? self::id_lists($in['categories']) : self::id_lists($cur['categories']),
            'urls'       => isset($in['urls']) ? self::pattern_lists($in['urls']) : self::pattern_lists($cur['urls']),
            'freezes'    => isset($in['freezes']) ? self::freezes($in['freezes']) : self::freezes($cur['freezes']),
        ];
        $out['preset'] = self::derive_preset($groups);
        return $out;
    }

    /** The remote part Sera syncs, or null when it is not a valid one (nothing is half-stored). */
    public static function normalize_remote($in) {
        if (!is_array($in) || !isset($in['groups']) || !is_array($in['groups'])) {
            return null;
        }
        $groups = [];
        foreach ($in['groups'] as $g => $v) {
            if (!isset(self::CEILING_DEFAULTS[$g]) || !in_array($v, self::STYLES, true)) {
                return null;
            }
            $groups[$g] = $v;
        }
        $locked = [];
        foreach (isset($in['locked']) && is_array($in['locked']) ? $in['locked'] : [] as $u) {
            $p = self::path_of($u);
            if ($p !== null) {
                $locked[$p] = true;
            }
        }
        $cap = isset($in['daily_cap']) ? (int) $in['daily_cap'] : 0;
        return [
            'v'         => self::V,
            'preset'    => isset($in['preset']) && is_string($in['preset']) ? substr(preg_replace('/[^a-z_]/', '', $in['preset']), 0, 20) : '',
            'groups'    => $groups,
            'urls'      => self::pattern_lists(isset($in['urls']) ? $in['urls'] : []),
            'locked'    => array_slice(array_keys($locked), 0, self::MAX_LOCKED),
            'freezes'   => self::freezes(isset($in['freezes']) ? $in['freezes'] : []),
            'daily_cap' => $cap > 0 ? $cap : 0,
        ];
    }

    private static function names($v) {
        if ($v === null) {
            return null;
        }
        $out = [];
        foreach (is_array($v) ? $v : [] as $n) {
            if (is_string($n) && preg_match('/^[a-z0-9_-]{1,40}$/', $n)) {
                $out[$n] = true;
            }
        }
        return array_keys($out);
    }

    private static function id_lists($v) {
        $out = ['include' => [], 'exclude' => []];
        foreach (['include', 'exclude'] as $k) {
            foreach (is_array($v) && isset($v[$k]) && is_array($v[$k]) ? $v[$k] : [] as $id) {
                if ((int) $id > 0) {
                    $out[$k][(int) $id] = true;
                }
            }
            $out[$k] = array_slice(array_keys($out[$k]), 0, 200);
        }
        return $out;
    }

    private static function pattern_lists($v) {
        $out = ['include' => [], 'exclude' => []];
        foreach (['include', 'exclude'] as $k) {
            $list = is_array($v) && isset($v[$k]) ? $v[$k] : [];
            if (is_string($list)) {
                $list = preg_split('/[\r\n]+/', $list);
            }
            foreach (is_array($list) ? $list : [] as $p) {
                $p = self::pattern($p);
                if ($p !== null) {
                    $out[$k][$p] = true;
                }
            }
            $out[$k] = array_slice(array_keys($out[$k]), 0, self::MAX_PATTERNS);
        }
        return $out;
    }

    /** A URL rule: a path that starts with "/", "*" for any run of characters; a full URL keeps its path. */
    public static function pattern($p) {
        $p = trim((string) $p);
        if ($p === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $p)) {
            $p = (string) parse_url($p, PHP_URL_PATH);
        }
        $p = '/' . ltrim($p, '/');
        if (strlen($p) > 200 || preg_match('/[\s<>"\']/', $p)) {
            return null;
        }
        return $p;
    }

    private static function freezes($v) {
        $out = [];
        foreach (is_array($v) ? $v : [] as $f) {
            if (!is_array($f) || !self::is_date(isset($f['from']) ? $f['from'] : '') || !self::is_date(isset($f['to']) ? $f['to'] : '')) {
                continue;
            }
            if ($f['to'] < $f['from']) {
                continue;
            }
            $reason = isset($f['reason']) ? trim(preg_replace('/\s+/', ' ', strip_tags((string) $f['reason']))) : '';
            $out[] = ['from' => $f['from'], 'to' => $f['to'], 'reason' => function_exists('mb_substr') ? mb_substr($reason, 0, self::MAX_REASON) : substr($reason, 0, self::MAX_REASON)];
        }
        return array_slice($out, 0, self::MAX_FREEZES);
    }

    public static function is_date($d) {
        return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
    }

    // --------------------------------------------------------------------------------- checks

    /** A URL's path without the trailing slash ("/" for the home page), or null. */
    public static function path_of($url) {
        if (!is_string($url) || $url === '') {
            return null;
        }
        $path = preg_match('#^https?://#i', $url) ? parse_url($url, PHP_URL_PATH) : $url;
        $path = '/' . trim((string) $path, '/');
        return strlen($path) > 300 ? null : strtolower($path);
    }

    /** Does the path match the rule? "*" is any run of characters; a rule without "*" matches that page and below it. */
    public static function matches($pattern, $path) {
        $path = rtrim(strtolower((string) $path), '/');
        $pattern = rtrim(strtolower((string) $pattern), '/');
        if (strpos($pattern, '*') === false) {
            // "/" (here "") is the whole site; "/blog" is /blog and everything below it.
            return $pattern === '' || $path === $pattern || strpos($path . '/', $pattern . '/') === 0;
        }
        $re = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '/?$#';
        return (bool) preg_match($re, $path) || (bool) preg_match($re, $path . '/');
    }

    private static function any_match(array $patterns, $path) {
        foreach ($patterns as $p) {
            if (self::matches($p, $path)) {
                return true;
            }
        }
        return false;
    }

    /** The freeze that covers $today (Y-m-d in the site's timezone), or null. */
    public static function frozen(array $freezes, $today) {
        foreach ($freezes as $f) {
            if (is_array($f) && isset($f['from'], $f['to']) && $f['from'] <= $today && $today <= $f['to']) {
                return $f;
            }
        }
        return null;
    }

    /**
     * May Sera write this field on this target now?
     *
     * @param array  $perm     ['admin' => …, 'remote' => …] as stored (either may be missing)
     * @param string $field
     * @param array  $target   ['post_type', 'categories' => int[], 'path', 'locked' => bool (the
     *                         admin's post meta), 'always_excluded' => bool]
     * @param string $today    Y-m-d, the site's date
     * @param bool   $approved this change_id was approved in wp-admin (B9b)
     * @return array|null null when it may, else ['code', 'status', 'reason']
     */
    public static function check(array $perm, $field, array $target, $today, $approved) {
        $admin = isset($perm['admin']) && is_array($perm['admin']) ? self::normalize_admin([], $perm['admin']) : self::default_admin();
        $remote = isset($perm['remote']) && is_array($perm['remote']) ? $perm['remote'] : [];
        $deny = function ($code, $status, $reason) {
            return ['code' => $code, 'status' => $status, 'reason' => $reason];
        };

        $group = isset(self::FIELD_GROUPS[$field]) ? self::FIELD_GROUPS[$field] : null;
        if ($group === null) {
            return $deny('permission_denied', 403, 'no_group');
        }
        $ceiling = isset($admin['groups'][$group]) ? $admin['groups'][$group] : 'off';
        if ($ceiling === 'off') {
            return $deny('permission_denied', 403, 'site_admin');
        }
        if (isset($remote['groups'][$group]) && $remote['groups'][$group] === 'off') {
            return $deny('permission_denied', 403, 'semust');
        }

        // A setting of the whole site (B10a) has no page: the page rules below don't apply to it,
        // the group, the freezes and the WordPress approval do.
        $site = !empty($target['site']);
        if (!$site) {
            $page = self::page_rules($admin, $remote, $target, $deny);
            if ($page) {
                return $page;
            }
        }

        if (self::frozen($admin['freezes'], $today)) {
            return $deny('freeze_active', 403, 'site_admin');
        }
        if (self::frozen(isset($remote['freezes']) && is_array($remote['freezes']) ? $remote['freezes'] : [], $today)) {
            return $deny('freeze_active', 403, 'semust');
        }

        if ($ceiling === 'wp_approval' && !$approved) {
            return $deny('needs_wp_approval', 403, 'site_admin');
        }
        return null;
    }

    /** The rules about a page: always excluded, post type, category, URL rules, locks. */
    private static function page_rules(array $admin, array $remote, array $target, $deny) {
        if (!empty($target['always_excluded'])) {
            return $deny('permission_denied', 403, 'always_excluded');
        }
        $type = isset($target['post_type']) ? (string) $target['post_type'] : '';
        if (is_array($admin['post_types']) && !in_array($type, $admin['post_types'], true)) {
            return $deny('permission_denied', 403, 'post_type');
        }
        $cats = isset($target['categories']) && is_array($target['categories']) ? array_map('intval', $target['categories']) : [];
        if ($admin['categories']['exclude'] && array_intersect($cats, $admin['categories']['exclude'])) {
            return $deny('permission_denied', 403, 'category');
        }
        if ($admin['categories']['include'] && !array_intersect($cats, $admin['categories']['include'])) {
            return $deny('permission_denied', 403, 'category');
        }
        $path = isset($target['path']) ? (string) $target['path'] : '/';
        $remote_urls = isset($remote['urls']) && is_array($remote['urls']) ? self::pattern_lists($remote['urls']) : ['include' => [], 'exclude' => []];
        foreach (['site_admin' => $admin['urls'], 'semust' => $remote_urls] as $who => $urls) {
            if (self::any_match($urls['exclude'], $path) || ($urls['include'] && !self::any_match($urls['include'], $path))) {
                return $deny('permission_denied', 403, 'url_rule_' . $who);
            }
        }

        if (!empty($target['locked'])) {
            return $deny('page_locked', 403, 'site_admin');
        }
        $locked = isset($remote['locked']) && is_array($remote['locked']) ? $remote['locked'] : [];
        if (in_array(self::path_of($path), array_map([__CLASS__, 'path_of'], $locked), true)) {
            return $deny('page_locked', 403, 'semust');
        }
        return null;
    }

    /** Today's cap: the site's own (10-200) and, when Semust set one, the smaller of the two. */
    public static function cap($site_cap, array $perm) {
        $remote = isset($perm['remote']['daily_cap']) ? (int) $perm['remote']['daily_cap'] : 0;
        return $remote > 0 ? min((int) $site_cap, max(1, $remote)) : (int) $site_cap;
    }

    /** A short history line for Geçmiş: which groups moved, and the other parts that changed. */
    public static function diff_summary(array $before, array $after) {
        $out = [];
        $bg = isset($before['groups']) && is_array($before['groups']) ? $before['groups'] : [];
        $ag = isset($after['groups']) && is_array($after['groups']) ? $after['groups'] : [];
        foreach ($ag as $g => $v) {
            $was = isset($bg[$g]) ? $bg[$g] : '-';
            if ($was !== $v) {
                $out[] = $g . ': ' . $was . ' → ' . $v;
            }
        }
        foreach (['post_types', 'categories', 'urls', 'locked', 'freezes', 'daily_cap'] as $k) {
            $b = isset($before[$k]) ? $before[$k] : null;
            $a = isset($after[$k]) ? $after[$k] : null;
            if ($a != $b) {
                $out[] = $k;
            }
        }
        return $out ? implode(', ', $out) : 'no change';
    }
}
