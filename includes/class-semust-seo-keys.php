<?php
/**
 * Where each SEO plugin keeps a page's title, description and Open Graph fields: pure data,
 * unit tested without WordPress (Sera plan 02 "class-semust-seo-fields", plan 25 §1, part B2).
 *
 * A key "meta.sub" is a sub-key of an array post meta (Slim SEO keeps everything in one array).
 * The first key of a field holds its value; a second key is derived (the attachment id of an
 * og_image URL). AIOSEO 4 keeps its fields in its own table (aioseo_posts), not post meta, so it
 * maps to columns. "none" is the fallback when no SEO plugin is active: Semust's own meta, printed
 * by SEMUST_SEO_Plugins (plugin-served, the only page change that leaves with the plugin).
 *
 * Fixed here: 1.5.1 wrote The SEO Framework's title into `_tsf_title_no_blogname`, which is TSF's
 * "remove the site name" checkbox. TSF keeps the title in `_genesis_title`.
 */
class SEMUST_SEO_Keys {

    /** Detection order, also the order of the "primary" plugin (Rank Math first: most common in Turkey). */
    const ORDER = ['rank_math', 'yoast', 'aioseo', 'seopress', 'the_seo_framework', 'slim_seo', 'smartcrawl'];

    const FIELDS = ['seo_title', 'meta_description', 'og_title', 'og_description', 'og_image'];

    const META = [
        'rank_math' => [
            'seo_title'        => ['rank_math_title'],
            'meta_description' => ['rank_math_description'],
            'og_title'         => ['rank_math_facebook_title'],
            'og_description'   => ['rank_math_facebook_description'],
            'og_image'         => ['rank_math_facebook_image', 'rank_math_facebook_image_id'],
        ],
        'yoast' => [
            'seo_title'        => ['_yoast_wpseo_title'],
            'meta_description' => ['_yoast_wpseo_metadesc'],
            'og_title'         => ['_yoast_wpseo_opengraph-title'],
            'og_description'   => ['_yoast_wpseo_opengraph-description'],
            'og_image'         => ['_yoast_wpseo_opengraph-image', '_yoast_wpseo_opengraph-image-id'],
        ],
        'seopress' => [
            'seo_title'        => ['_seopress_titles_title'],
            'meta_description' => ['_seopress_titles_desc'],
            'og_title'         => ['_seopress_social_fb_title'],
            'og_description'   => ['_seopress_social_fb_desc'],
            'og_image'         => ['_seopress_social_fb_img'],
        ],
        'the_seo_framework' => [
            'seo_title'        => ['_genesis_title'],
            'meta_description' => ['_genesis_description'],
            'og_title'         => ['_open_graph_title'],
            'og_description'   => ['_open_graph_description'],
            'og_image'         => ['_social_image_url', '_social_image_id'],
        ],
        'slim_seo' => [
            'seo_title'        => ['slim_seo.title'],
            'meta_description' => ['slim_seo.description'],
            'og_image'         => ['slim_seo.facebook_image'],
        ],
        'smartcrawl' => [
            'seo_title'        => ['_wds_title'],
            'meta_description' => ['_wds_metadesc'],
        ],
        'none' => [
            'seo_title'        => ['_semust_seo_title'],
            'meta_description' => ['_semust_meta_description'],
            'og_title'         => ['_semust_og_title'],
            'og_description'   => ['_semust_og_description'],
            'og_image'         => ['_semust_og_image'],
        ],
    ];

    /** AIOSEO 4: columns of {prefix}aioseo_posts. og_image also needs og_image_type = custom_image. */
    const AIOSEO = [
        'seo_title'        => 'title',
        'meta_description' => 'description',
        'og_title'         => 'og_title',
        'og_description'   => 'og_description',
        'og_image'         => 'og_image_custom_url',
    ];

    /** The plugin whose fields are written: the first active one in ORDER, or "none". */
    public static function primary(array $active) {
        foreach (self::ORDER as $slug) {
            if (in_array($slug, $active, true)) {
                return $slug;
            }
        }
        return 'none';
    }

    /** Two SEO plugins print two titles: SEO-field writes are refused (409 seo_plugin_conflict, plan 25 §1). */
    public static function conflict(array $active) {
        return count(array_intersect(self::ORDER, $active)) > 1;
    }

    /** @return string[]|null Meta keys for this field, or null when the plugin has no such field. */
    public static function meta_keys($plugin, $field) {
        return isset(self::META[$plugin][$field]) ? self::META[$plugin][$field] : null;
    }

    public static function supports($plugin, $field) {
        return $plugin === 'aioseo' ? isset(self::AIOSEO[$field]) : self::meta_keys($plugin, $field) !== null;
    }

    /** "slim_seo.title" → ['slim_seo', 'title']; "rank_math_title" → ['rank_math_title', null]. */
    public static function split($key) {
        $dot = strpos($key, '.');
        return $dot === false ? [$key, null] : [substr($key, 0, $dot), substr($key, $dot + 1)];
    }
}
