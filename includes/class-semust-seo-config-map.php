<?php
/**
 * The SEO plugin's own settings, normalised (Sera plan 25 §1, §3, part B10a): pure data and rules,
 * unit tested without WordPress. The WordPress I/O is SEMUST_SEO_Config.
 *
 * WHY A WHITELIST. Sera tunes Yoast and Rank Math the way a consultant would (title templates,
 * archive indexing, sitemaps, the knowledge graph, breadcrumbs, social defaults), never through raw
 * option names from a model: every name Sera can send is listed here, with its type, and maps to
 * the plugin's keys in one adapter per plugin. Anything else is refused.
 *
 * WHY PINNED VERSIONS. The keys were verified in the B10a spike against Yoast 28.9 and Rank Math
 * 1.0.283 (the lab's p3/p5 and p10). A version outside the pinned range is read-only
 * (seo_config_read_only): a renamed key would otherwise be written where the plugin no longer
 * looks, and the live check would be the first to notice.
 *
 * Values on the wire are strings: text as is, booleans "1" / "0" (never PHP bools, which the
 * journal would turn into "1" / ""), enums one of their listed choices.
 */
class SEMUST_SEO_Config_Map {

    const V = 1;

    /** Plugins with an adapter, and the versions it was verified on: [min, max) by version_compare. */
    const ADAPTERS = [
        'yoast'     => ['20.0', '30.0'],
        'rank_math' => ['1.0.200', '1.1'],
    ];

    /**
     * Normalised settings. {pt} is a public post type, {tax} a public taxonomy (both [a-z0-9_-]).
     * writable false: reported, never written (Sera reads them to judge the others).
     */
    const SETTINGS = [
        'title_template.{pt}'      => ['type' => 'text', 'max' => 200, 'writable' => true],
        'title_template.tax.{tax}' => ['type' => 'text', 'max' => 200, 'writable' => true],
        'separator'                => ['type' => 'text', 'max' => 10,  'writable' => false],
        'index.date'               => ['type' => 'bool', 'writable' => true],
        'index.author'             => ['type' => 'bool', 'writable' => true],
        'index.tax.{tax}'          => ['type' => 'bool', 'writable' => true],
        'attachment.redirect'      => ['type' => 'bool', 'writable' => true],
        'sitemap.enabled'          => ['type' => 'bool', 'writable' => true],
        'sitemap.include_images'   => ['type' => 'bool', 'writable' => true],
        'knowledge_graph.type'     => ['type' => 'enum', 'choices' => ['company', 'person'], 'writable' => false],
        'knowledge_graph.name'     => ['type' => 'text', 'max' => 200, 'writable' => true],
        'knowledge_graph.logo'     => ['type' => 'url',  'max' => 2000, 'writable' => true],
        'breadcrumbs.enabled'      => ['type' => 'bool', 'writable' => true],
        'social.default_og_image'  => ['type' => 'url',  'max' => 2000, 'writable' => true],
        'social.twitter_card'      => ['type' => 'enum', 'choices' => ['summary', 'summary_large_image'], 'writable' => true],
        'social.profiles'          => ['type' => 'urls', 'max' => 3000, 'writable' => true], // B13a: the organisation's sameAs, one a line, sorted
    ];

    /**
     * Yoast: keys of WPSEO_Options (it knows which option holds each: wpseo, wpseo_titles,
     * wpseo_social). invert: Yoast stores "noindex", the normalised name says "index".
     * also: companion keys written beside the value (the logo's attachment id; its cached
     * meta reset so Yoast rebuilds it from the id).
     */
    const YOAST = [
        'title_template.{pt}'      => ['key' => 'title-{pt}'],
        'title_template.tax.{tax}' => ['key' => 'title-tax-{tax}'],
        'separator'                => ['key' => 'separator'],
        'index.date'               => ['key' => 'noindex-archive-wpseo', 'invert' => true],
        'index.author'             => ['key' => 'noindex-author-wpseo', 'invert' => true],
        'index.tax.{tax}'          => ['key' => 'noindex-tax-{tax}', 'invert' => true],
        'attachment.redirect'      => ['key' => 'disable-attachment'],
        'sitemap.enabled'          => ['key' => 'enable_xml_sitemap', 'rewrite' => true],
        'knowledge_graph.type'     => ['key' => 'company_or_person'],
        'knowledge_graph.name'     => ['key' => 'company_name'],
        'knowledge_graph.logo'     => ['key' => 'company_logo', 'id' => 'company_logo_id', 'meta' => 'company_logo_meta'],
        'breadcrumbs.enabled'      => ['key' => 'breadcrumbs-enable'],
        'social.default_og_image'  => ['key' => 'og_default_image', 'id' => 'og_default_image_id'],
        'social.twitter_card'      => ['key' => 'twitter_card_type'],
        'social.profiles'          => ['key' => 'other_social_urls', 'facebook' => 'facebook_site', 'twitter' => 'twitter_site'],
    ];

    /**
     * Rank Math: group.key of its options rank-math-options-{group} (booleans "on" / "off").
     * robots: an array of directives ("noindex", "index", "nofollow"…); switch: the "custom
     * robots" toggle that makes Rank Math read it instead of the global robots. module: one of
     * rank_math_modules.
     */
    const RANK_MATH = [
        'title_template.{pt}'      => ['key' => 'titles.pt_{pt}_title'],
        'title_template.tax.{tax}' => ['key' => 'titles.tax_{tax}_title'],
        'separator'                => ['key' => 'titles.title_separator'],
        'index.date'               => ['robots' => 'titles.date_archive_robots'],
        'index.author'             => ['robots' => 'titles.author_robots', 'switch' => 'titles.author_custom_robots'],
        'index.tax.{tax}'          => ['robots' => 'titles.tax_{tax}_robots', 'switch' => 'titles.tax_{tax}_custom_robots'],
        'attachment.redirect'      => ['key' => 'general.attachment_redirect_urls'],
        'sitemap.enabled'          => ['module' => 'sitemap', 'rewrite' => true],
        'sitemap.include_images'   => ['key' => 'sitemap.include_images'],
        'knowledge_graph.type'     => ['key' => 'titles.knowledgegraph_type'],
        'knowledge_graph.name'     => ['key' => 'titles.knowledgegraph_name'],
        'knowledge_graph.logo'     => ['key' => 'titles.knowledgegraph_logo', 'id' => 'titles.knowledgegraph_logo_id'],
        'breadcrumbs.enabled'      => ['key' => 'general.breadcrumbs'],
        'social.default_og_image'  => ['key' => 'titles.open_graph_image', 'id' => 'titles.open_graph_image_id'],
        'social.twitter_card'      => ['key' => 'titles.twitter_card_type'],
        'social.profiles'          => ['key' => 'titles.social_additional_profiles', 'facebook' => 'titles.social_url_facebook', 'twitter' => 'titles.twitter_author_names'],
    ];

    /** Yoast keeps its separator as a key; the page prints the character. */
    const YOAST_SEPARATORS = [
        'sc-dash' => '-', 'sc-ndash' => '–', 'sc-mdash' => '—', 'sc-colon' => ':', 'sc-middot' => '·',
        'sc-bull' => '•', 'sc-star' => '*', 'sc-smstar' => '⋆', 'sc-pipe' => '|', 'sc-tilde' => '~',
        'sc-laquo' => '«', 'sc-raquo' => '»', 'sc-lt' => '>', 'sc-gt' => '<',
    ];

    /** Rank Math modules reported in /info and /seo-config (read only). */
    const RANK_MATH_MODULES = ['sitemap', 'redirections', '404-monitor', 'local-seo', 'woocommerce', 'rich-snippet',
                               'link-counter', 'image-seo', 'instant-indexing', 'analytics', 'seo-analysis', 'role-manager'];

    // ------------------------------------------------------------------------------- names

    /**
     * The pattern a normalised name matches and its placeholder values, or null when it is not
     * whitelisted. "title_template.post" → ['title_template.{pt}', ['pt' => 'post']].
     *
     * @return array|null [pattern, vars]
     */
    public static function match($name) {
        if (!is_string($name) || $name === '' || strlen($name) > 120) {
            return null;
        }
        if (isset(self::SETTINGS[$name])) {
            return [$name, []];
        }
        if (preg_match('/^title_template\.tax\.([a-z0-9_-]{1,32})$/', $name, $m)) {
            return ['title_template.tax.{tax}', ['tax' => $m[1]]];
        }
        if (preg_match('/^index\.tax\.([a-z0-9_-]{1,32})$/', $name, $m)) {
            return ['index.tax.{tax}', ['tax' => $m[1]]];
        }
        if (preg_match('/^title_template\.([a-z0-9_-]{1,20})$/', $name, $m) && $m[1] !== 'tax') {
            return ['title_template.{pt}', ['pt' => $m[1]]];
        }
        return null;
    }

    /** The setting's spec (type, max, choices, writable), or null. */
    public static function spec($name) {
        $m = self::match($name);
        return $m === null ? null : self::SETTINGS[$m[0]];
    }

    /** The plugin's mapping for a normalised name, placeholders filled in; null when the plugin has none. */
    public static function adapter($plugin, $name) {
        $m = self::match($name);
        if ($m === null) {
            return null;
        }
        $map = $plugin === 'yoast' ? self::YOAST : ($plugin === 'rank_math' ? self::RANK_MATH : []);
        if (!isset($map[$m[0]])) {
            return null;
        }
        $out = [];
        foreach ($map[$m[0]] as $k => $v) {
            $out[$k] = is_string($v) ? strtr($v, ['{pt}' => isset($m[1]['pt']) ? $m[1]['pt'] : '',
                                                   '{tax}' => isset($m[1]['tax']) ? $m[1]['tax'] : '']) : $v;
        }
        return $out;
    }

    // ----------------------------------------------------------------------------- versions

    /** Is there an adapter for this plugin at this version? An unknown version is read-only. */
    public static function writable_version($plugin, $version) {
        if (!isset(self::ADAPTERS[$plugin]) || !is_string($version) || $version === '') {
            return false;
        }
        list($min, $max) = self::ADAPTERS[$plugin];
        return version_compare($version, $min, '>=') && version_compare($version, $max, '<');
    }

    // ------------------------------------------------------------------------------- values

    /**
     * Is $value a valid wire value for the setting? @return true|string the refusal code
     */
    public static function validate($name, $value) {
        $spec = self::spec($name);
        if ($spec === null) {
            return 'setting_unknown';
        }
        if (empty($spec['writable'])) {
            return 'setting_read_only';
        }
        if (!is_string($value)) {
            return 'invalid_value';
        }
        switch ($spec['type']) {
            case 'bool':
                return $value === '1' || $value === '0' ? true : 'invalid_value';
            case 'enum':
                return in_array($value, $spec['choices'], true) ? true : 'invalid_value';
            case 'url':
                if ($value !== '' && !preg_match('#^https?://[^\s<>"]+$#i', $value)) {
                    return 'invalid_value';
                }
                return strlen($value) <= $spec['max'] ? true : 'value_too_long';
            case 'urls':
                $ok = SEMUST_Author_Rules::validate('profiles', $value);
                return $ok === true && strlen($value) > $spec['max'] ? 'value_too_long' : $ok;
            default: // text
                if (preg_match('/[<>]/', $value)) {
                    return 'invalid_value'; // a template is text and variables, never markup
                }
                return mb_strlen($value, 'UTF-8') <= $spec['max'] ? true : 'value_too_long';
        }
    }

    /**
     * The organisation's profiles as SEMUST_Author_Rules counts them: one Facebook field, one X handle
     * and a list for the rest, whatever the plugin calls them (both have exactly these three).
     *
     * @param string|array $list an array (Yoast) or lines (Rank Math)
     */
    public static function profile_fields($facebook, $twitter, $list) {
        $lines = is_array($list) ? $list : preg_split('/\s+/', (string) $list);
        return ['facebook' => (string) $facebook, 'twitter' => (string) $twitter,
                'additional_profile_urls' => implode(' ', array_filter(array_map('trim', array_filter($lines, 'is_string')), 'strlen'))];
    }

    /** A plugin's stored boolean ("on", "off", true, "1", 1, "") as the wire value "1" / "0". */
    public static function bool_out($raw, $invert = false) {
        $on = $raw === true || $raw === 1 || $raw === '1' || $raw === 'on' || $raw === 'true';
        return ($on xor $invert) ? '1' : '0';
    }

    /** The wire value "1" / "0" as the plugin stores it. */
    public static function bool_in($plugin, $value, $invert = false) {
        // Parenthesised: xor binds looser than =, so "$on = a xor b" would drop the inversion.
        $on = (($value === '1') xor $invert);
        return $plugin === 'rank_math' ? ($on ? 'on' : 'off') : $on;
    }

    /** Rank Math robots directives → indexed? ("noindex" present → no). */
    public static function robots_index($robots) {
        return !(is_array($robots) && in_array('noindex', $robots, true));
    }

    /** The directives with index / noindex set, the others (nofollow, noarchive…) kept. */
    public static function robots_with($robots, $index) {
        $out = [];
        foreach (is_array($robots) ? $robots : [] as $d) {
            if (is_string($d) && $d !== 'index' && $d !== 'noindex') {
                $out[] = $d;
            }
        }
        array_unshift($out, $index ? 'index' : 'noindex');
        return $out;
    }

    /** Yoast's separator key as the character the page prints ("sc-dash" → "-"). */
    public static function yoast_separator($key) {
        return isset(self::YOAST_SEPARATORS[$key]) ? self::YOAST_SEPARATORS[$key] : (string) $key;
    }

    /** "group.key" → ['group', 'key'] (Rank Math). */
    public static function split($path) {
        $dot = strpos($path, '.');
        return $dot === false ? ['', $path] : [substr($path, 0, $dot), substr($path, $dot + 1)];
    }

    // -------------------------------------------------------------------- the page fields

    /** focus_keyword and cornerstone: where each plugin keeps them (plan 25 §2). */
    const PAGE_FIELDS = [
        'focus_keyword' => ['yoast' => '_yoast_wpseo_focuskw', 'rank_math' => 'rank_math_focus_keyword'],
        'cornerstone'   => ['yoast' => '_yoast_wpseo_is_cornerstone', 'rank_math' => 'rank_math_pillar_content'],
    ];

    /** The page field's meta key on this plugin, or null. */
    public static function page_key($field, $plugin) {
        return isset(self::PAGE_FIELDS[$field][$plugin]) ? self::PAGE_FIELDS[$field][$plugin] : null;
    }

    /**
     * The focus keyword as Sera reads it: Rank Math keeps a comma list whose first entry is the
     * primary keyword; Yoast one phrase.
     */
    public static function focus_primary($plugin, $raw) {
        $raw = is_string($raw) ? $raw : '';
        if ($plugin === 'rank_math') {
            $parts = explode(',', $raw);
            return trim($parts[0]);
        }
        return trim($raw);
    }

    /**
     * The stored focus keyword after Sera sets the primary one. Rank Math's secondary keywords are
     * the user's (or another tool's) and stay, minus a duplicate of the new primary.
     */
    public static function focus_store($plugin, $raw, $primary) {
        $primary = trim((string) $primary);
        if ($plugin !== 'rank_math') {
            return $primary;
        }
        $rest = [];
        $parts = explode(',', is_string($raw) ? $raw : '');
        array_shift($parts);
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p !== '' && mb_strtolower($p, 'UTF-8') !== mb_strtolower($primary, 'UTF-8')) {
                $rest[] = $p;
            }
        }
        return implode(',', array_merge($primary === '' ? [] : [$primary], $rest));
    }

    /** Cornerstone as Sera reads it: "1" or "" (Yoast stores "1", Rank Math "on"). */
    public static function cornerstone_out($raw) {
        return ($raw === '1' || $raw === 'on' || $raw === 1 || $raw === true) ? '1' : '';
    }

    /** Cornerstone as the plugin stores it. */
    public static function cornerstone_in($plugin, $value) {
        return $plugin === 'rank_math' ? 'on' : '1';
    }

    /** What every address like $link starts with: $link without its own slug; '' when that is the home page. */
    public static function base_of($link, $slug, $home) {
        $path = rtrim($link, '/');
        if ($slug === '' || strpos($link, '?') !== false || substr($path, -strlen('/' . $slug)) !== '/' . $slug) {
            return '';
        }
        $base = substr($path, 0, -strlen($slug));
        return rtrim($base, '/') === rtrim($home, '/') ? '' : $base;
    }
}
