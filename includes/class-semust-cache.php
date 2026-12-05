<?php
/**
 * Page-cache purgers, as a registry (Sera plan 02 + 40: a new cache plugin is one register()
 * call, never a new route).
 *
 * WHY. After a write the backend fetches the live page within seconds and undoes the change if
 * the page doesn't show it (plan 03). A page cache that still serves the old HTML would turn every
 * good change into an automatic undo. LiteSpeed Cache alone runs on 55% of paid WordPress sites
 * (2026-11-18 census); WP Fastest Cache on 3%.
 */
class SEMUST_Cache {

    /** @var array name => ['detect' => callable, 'purge' => callable] */
    private static $purgers = null;

    public static function register($name, callable $detect, callable $purge) {
        self::boot();
        self::$purgers[$name] = ['detect' => $detect, 'purge' => $purge];
    }

    private static function boot() {
        if (self::$purgers !== null) {
            return;
        }
        self::$purgers = [];
        $fn = function ($name) {
            return function () use ($name) {
                return function_exists($name);
            };
        };
        self::$purgers['litespeed'] = [
            'detect' => function () { return defined('LSCWP_V') || has_action('litespeed_purge_post'); },
            'purge'  => function ($id) { do_action('litespeed_purge_post', $id); },
        ];
        self::$purgers['wp_rocket'] = ['detect' => $fn('rocket_clean_post'), 'purge' => function ($id) { rocket_clean_post($id); }];
        self::$purgers['w3tc'] = ['detect' => $fn('w3tc_flush_post'), 'purge' => function ($id) { w3tc_flush_post($id); }];
        self::$purgers['wp_super_cache'] = ['detect' => $fn('wp_cache_post_change'), 'purge' => function ($id) { wp_cache_post_change($id); }];
        self::$purgers['siteground'] = ['detect' => $fn('sg_cachepress_purge_cache'), 'purge' => function ($id) { sg_cachepress_purge_cache(get_permalink($id)); }];
        self::$purgers['wp_fastest_cache'] = ['detect' => $fn('wpfc_clear_post_cache_by_id'), 'purge' => function ($id) { wpfc_clear_post_cache_by_id($id); }];
    }

    /** Cache plugins found on this site, for /info. */
    public static function active() {
        self::boot();
        $out = [];
        foreach (self::$purgers as $name => $p) {
            if (call_user_func($p['detect'])) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /** Purge one post's page in WordPress's object cache and every page cache found. */
    public static function purge_post($post_id) {
        self::boot();
        $post_id = (int) $post_id;
        clean_post_cache($post_id);
        do_action('semust_post_updated', $post_id);
        foreach (self::$purgers as $p) {
            if (call_user_func($p['detect'])) {
                call_user_func($p['purge'], $post_id);
            }
        }
    }

    /**
     * Purge every page: a site-level change (an SEO plugin setting, B10a) shows on many pages, and
     * the live check samples several of them. Each cache plugin's own "purge all", where it has one.
     */
    public static function purge_site() {
        wp_cache_flush();
        do_action('semust_site_updated');
        if (defined('LSCWP_V') || has_action('litespeed_purge_all')) {
            do_action('litespeed_purge_all');
        }
        $calls = ['rocket_clean_domain' => [], 'w3tc_flush_all' => [], 'wp_cache_clear_cache' => [],
                  'sg_cachepress_purge_cache' => [], 'wpfc_clear_all_cache' => [true]];
        foreach ($calls as $fn => $args) {
            if (function_exists($fn)) {
                call_user_func_array($fn, $args);
            }
        }
    }
}
