<?php
/**
 * Where each SEO plugin keeps a page's canonical and its index setting: pure data and rules, unit
 * tested without WordPress (Sera plan 13, part B11a).
 *
 * canonical     "" = the page's own address, else an address on this site.
 * robots_index  "index" / "noindex" = the page's own setting, "" = it has none and follows the
 *               plugin's default. SEOPress and Slim SEO only have a "noindex" switch: there a page
 *               without it reads "index", and "index" can't overrule a default that says noindex.
 *
 * Only the index word moves. Rank Math keeps nofollow, noarchive and the rest in the same list and
 * AIOSEO in the same row; those stay as they are. Undo puts the old keys back exactly (the state
 * SEMUST_SEO_Plugins::raw_read took), not a value made from these rules.
 */
class SEMUST_Indexing_Map {

    const FIELDS = ['canonical', 'robots_index'];

    const KEYS = [
        'rank_math'         => ['canonical' => ['rank_math_canonical_url'], 'robots_index' => ['rank_math_robots']],
        'yoast'             => ['canonical' => ['_yoast_wpseo_canonical'], 'robots_index' => ['_yoast_wpseo_meta-robots-noindex']],
        'aioseo'            => ['canonical' => ['canonical_url'], 'robots_index' => ['robots_default', 'robots_noindex']],
        'seopress'          => ['canonical' => ['_seopress_robots_canonical'], 'robots_index' => ['_seopress_robots_index']],
        'the_seo_framework' => ['canonical' => ['_genesis_canonical_uri'], 'robots_index' => ['_genesis_noindex']],
        'slim_seo'          => ['canonical' => ['slim_seo.canonical'], 'robots_index' => ['slim_seo.noindex']],
        'smartcrawl'        => ['canonical' => ['_wds_canonical']],
        'none'              => ['canonical' => ['_semust_canonical'], 'robots_index' => ['_semust_robots']],
    ];

    /** Plugins whose page setting has no "index anyway". */
    const NO_INDEX_WORD = ['seopress', 'slim_seo'];

    /** AIOSEO's other robots switches of a page (0/1 columns): with one set, the page has its own robots. */
    const AIOSEO_ROBOTS = ['robots_noarchive', 'robots_nosnippet', 'robots_noimageindex', 'robots_noodp', 'robots_notranslate', 'robots_nofollow'];

    /** @return string[]|null post meta keys ("meta.sub" = a sub-key), or aioseo_posts columns */
    public static function keys($plugin, $field) {
        return isset(self::KEYS[$plugin][$field]) ? self::KEYS[$plugin][$field] : null;
    }

    /** @param array $raw key => stored value, null when absent */
    public static function value($plugin, $field, array $raw) {
        $keys = self::keys($plugin, $field);
        $v = $keys && isset($raw[$keys[0]]) ? $raw[$keys[0]] : null;
        if ($field === 'canonical') {
            return is_scalar($v) ? trim((string) $v) : '';
        }
        switch ($plugin) {
            case 'rank_math':
                $words = self::words($v);
                return !$words ? '' : (in_array('noindex', $words, true) ? 'noindex' : 'index');
            case 'yoast':
                return (string) $v === '1' ? 'noindex' : ((string) $v === '2' ? 'index' : '');
            case 'aioseo':
                if ($v === null || (int) $v === 1) {
                    return '';
                }
                return !empty($raw['robots_noindex']) ? 'noindex' : 'index';
            case 'seopress':
                return $v === 'yes' ? 'noindex' : 'index';
            case 'the_seo_framework':
                return (int) $v === 1 ? 'noindex' : ((int) $v === -1 ? 'index' : '');
            case 'slim_seo':
                return !empty($v) ? 'noindex' : 'index';
        }
        return in_array($v, ['index', 'noindex'], true) ? $v : '';
    }

    /** @return array key => value to store, null = delete the key */
    public static function store($plugin, $field, $value, array $raw) {
        $key = self::keys($plugin, $field)[0];
        if ($field === 'canonical') {
            return [$key => $value === '' ? null : $value];
        }
        switch ($plugin) {
            case 'rank_math':
                $words = array_values(array_diff(self::words(isset($raw[$key]) ? $raw[$key] : null), ['index', 'noindex']));
                if ($value !== '') {
                    array_unshift($words, $value);
                }
                return [$key => $words ? $words : null];
            case 'yoast':
                return [$key => $value === '' ? null : ($value === 'noindex' ? '1' : '2')];
            case 'aioseo':
                return ['robots_default' => $value === '' && !self::aioseo_own($raw) ? 1 : 0, 'robots_noindex' => $value === 'noindex' ? 1 : 0];
            case 'seopress':
                return [$key => $value === 'noindex' ? 'yes' : null];
            case 'the_seo_framework':
                return [$key => $value === '' ? null : ($value === 'noindex' ? '1' : '-1')];
            case 'slim_seo':
                return [$key => $value === 'noindex' ? 1 : null];
        }
        return [$key => $value === '' ? null : $value];
    }

    /** Can "index" overrule a default that says noindex on this plugin? */
    public static function can_force_index($plugin) {
        return self::keys($plugin, 'robots_index') !== null && !in_array($plugin, self::NO_INDEX_WORD, true);
    }

    /** @return string|null why a canonical can't be written, null when it can */
    public static function bad_canonical($url, array $own) {
        if ($url === '') {
            return null;
        }
        if (strlen($url) > 2048 || preg_match('/[\s<>"\'#]/', $url)) {
            return 'invalid_value';
        }
        if (!SEMUST_Value_Rules::same_site($url, $own)) {
            return 'canonical_off_site';
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        return preg_match('~/(wp-admin|wp-login\.php|wp-json)(/|$)~i', $path) ? 'invalid_value' : null;
    }

    private static function aioseo_own(array $raw) {
        foreach (self::AIOSEO_ROBOTS as $c) {
            if (!empty($raw[$c])) {
                return true;
            }
        }
        return false;
    }

    private static function words($v) {
        $out = [];
        foreach (is_array($v) ? $v : [] as $w) {
            if (is_string($w) && $w !== '') {
                $out[] = $w;
            }
        }
        return $out;
    }
}
