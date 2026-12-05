<?php
/**
 * Where a page's structured data comes from and where it prints (Sera plan 13, part B11c).
 *
 * The types live in post meta _semust_schema ("Article,BreadcrumbList"). When the page is served,
 * SEMUST_Schema_Build makes the nodes from WordPress, and they go into the SEO plugin's own graph
 * when it prints one (Yoast, Rank Math, All in One SEO, The SEO Framework, Slim SEO), so a page
 * never has the same thing twice. What no graph took is printed in <head>.
 */
class SEMUST_Schema {

    const META = '_semust_schema';

    /** @var bool this request's nodes went into another plugin's graph */
    private static $placed = false;

    public static function init() {
        foreach (['wpseo_schema_graph', 'rank_math/json_ld', 'aioseo_schema_output', 'the_seo_framework_schema_graph_data', 'slim_seo_schema_graph'] as $hook) {
            add_filter($hook, [__CLASS__, 'into_graph'], 99);
        }
        add_action('wp_head', [__CLASS__, 'print_rest'], 100); // after every SEO plugin's head
    }

    public static function types($post_id) {
        $t = SEMUST_Schema_Build::parse((string) get_post_meta((int) $post_id, self::META, true));
        return $t === null ? [] : $t;
    }

    private static function current_nodes() {
        if (!is_singular() || is_feed()) {
            return [];
        }
        $id = get_queried_object_id();
        $types = self::types($id);
        return $types ? SEMUST_Schema_Build::nodes($types, self::data($id, $types)) : [];
    }

    public static function into_graph($graph) {
        if (!is_array($graph) || !$graph) {
            return $graph; // the plugin prints none here: print_rest will
        }
        try {
            $nodes = self::current_nodes();
            if ($nodes) {
                $list = array_values($graph) === $graph;
                $graph = SEMUST_Schema_Build::merge($graph, $nodes);
                self::$placed = true;
                return $list ? array_values($graph) : $graph;
            }
        } catch (\Throwable $e) {
            // Another plugin's graph in a shape we don't know must print as it was.
        }
        return $graph;
    }

    public static function print_rest() {
        if (self::$placed) {
            return;
        }
        $nodes = self::current_nodes();
        if ($nodes) {
            echo SEMUST_Schema_Build::script($nodes); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with < and > escaped
        }
    }

    // ------------------------------------------------------------------------------------- the data

    /** What a page's nodes are made of. */
    public static function data($post_id, array $types = SEMUST_Schema_Build::TYPES) {
        $post = get_post($post_id);
        $url = (string) get_permalink($post);
        $logo = (int) get_theme_mod('custom_logo');
        $thumb = (int) get_post_thumbnail_id($post);
        $author = get_userdata((int) $post->post_author);
        $plain = function ($s) {
            return trim(html_entity_decode(wp_strip_all_tags((string) $s), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        };
        $d = [
            'url'       => $url,
            'title'     => $plain(get_the_title($post)),
            'lang'      => get_bloginfo('language'),
            'published' => (string) get_post_time('c', false, $post),
            'modified'  => (string) get_post_modified_time('c', false, $post),
            'author'    => ['name' => $author ? $plain($author->display_name) : '', 'url' => $author ? (string) get_author_posts_url($author->ID) : '',
                            // B13a: where no SEO plugin keeps a person's profiles, Semust does.
                            'same_as' => $author ? SEMUST_Author_Rules::split(SEMUST_Author_Rules::read('semust', [SEMUST_Authors::META => (string) get_user_meta($author->ID, SEMUST_Authors::META, true)])) : []],
            'image'     => $thumb ? (string) wp_get_attachment_image_url($thumb, 'full') : '',
            'site'      => ['name' => $plain(get_bloginfo('name')), 'url' => home_url('/'),
                            'logo' => $logo ? (string) wp_get_attachment_image_url($logo, 'full') : (string) get_site_icon_url(512)],
            'crumbs'    => in_array('BreadcrumbList', $types, true) ? self::crumbs($post, $plain) : [],
            'faq'       => in_array('FAQPage', $types, true) ? SEMUST_Schema_Build::faq(SEMUST_Changes::source_html($post_id)) : [],
            'product'   => [],
        ];
        if ($post->post_type === 'product' && in_array('Product', $types, true) && function_exists('wc_get_product')) {
            $p = wc_get_product($post_id);
            if ($p) {
                $d['product'] = ['description' => $plain($p->get_short_description() ?: $p->get_description()), 'sku' => (string) $p->get_sku(),
                                 'price' => (string) $p->get_price(), 'currency' => get_woocommerce_currency(), 'in_stock' => $p->is_in_stock()];
            }
        }
        return $d;
    }

    /** Home → the page's folder → the page: its main category (the SEO plugin's choice first) or its parents. */
    private static function crumbs($post, $plain) {
        $out = [[$plain(get_bloginfo('name')), home_url('/')]];
        if (is_post_type_hierarchical($post->post_type)) {
            foreach (array_reverse(get_post_ancestors($post)) as $a) {
                $out[] = [$plain(get_the_title($a)), (string) get_permalink($a)];
            }
        } else {
            $tax = $post->post_type === 'product' ? 'product_cat' : 'category';
            $terms = get_the_terms($post, $tax);
            if (is_array($terms) && $terms) {
                $main = 0;
                foreach (['_yoast_wpseo_primary_' . $tax, 'rank_math_primary_' . $tax] as $key) {
                    $main = $main ?: (int) get_post_meta($post->ID, $key, true);
                }
                $term = $terms[0];
                foreach ($terms as $t) {
                    $term = (int) $t->term_id === $main ? $t : $term;
                }
                foreach (array_reverse(get_ancestors($term->term_id, $tax, 'taxonomy')) as $a) {
                    $at = get_term($a, $tax);
                    if ($at && !is_wp_error($at)) {
                        $out[] = [$plain($at->name), (string) get_term_link($at)];
                    }
                }
                $out[] = [$plain($term->name), (string) get_term_link($term)];
            }
        }
        $out[] = [$plain(get_the_title($post)), (string) get_permalink($post)];
        return $out;
    }

    /** What /resolve says, so Sera asks only for what the page can carry. */
    public static function info($post_id) {
        $post = get_post($post_id);
        $d = self::data($post_id, ['FAQPage']);
        return ['faq' => count($d['faq']), 'author' => $d['author']['name'], 'author_generic' => SEMUST_Schema_Build::generic_name($d['author']['name'], $d['site']['name']),
                'post_type' => $post->post_type, 'front' => (int) get_option('page_on_front') === (int) $post_id && get_option('show_on_front') === 'page',
                'woo' => function_exists('wc_get_product')];
    }
}
