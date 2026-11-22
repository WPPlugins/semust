<?php
/**
 * URL → the WordPress object behind it (Sera plan 02, part B2).
 *
 * Posts, pages, any public custom post type (Woo products included), the front page and the posts
 * page, and term archives. Unlike SEMUST_Posts::find_by_url it caches nothing: a stale url → id
 * cache would aim a write at the wrong page after a slug change.
 */
class SEMUST_Resolver {

    const STATUSES = ['publish', 'future', 'draft', 'pending', 'private'];

    /**
     * @param array $target ['url' => …] or ['post_id' => …]
     * @return array|WP_Error ['type' => 'post'|'term'|'home', 'id', 'post_type'|'taxonomy', 'status', 'modified', 'url']
     */
    public static function resolve(array $target) {
        if (!empty($target['post_id'])) {
            return self::post_object((int) $target['post_id']);
        }
        $url = isset($target['url']) ? esc_url_raw((string) $target['url']) : '';
        if ($url === '') {
            return new WP_Error('semust_missing_target', __('target.url or target.post_id is required', 'semust'), ['status' => 400]);
        }
        if (!self::is_own_site($url)) {
            return new WP_Error('semust_external_target', __('The target must be a page on this site.', 'semust'), ['status' => 400]);
        }

        $path = trim((string) wp_parse_url($url, PHP_URL_PATH), '/');
        $home_path = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($home_path !== '' && strpos($path, $home_path) === 0) {
            $path = trim(substr($path, strlen($home_path)), '/');
        }

        if ($path === '' && !wp_parse_url($url, PHP_URL_QUERY)) {
            if (get_option('show_on_front') === 'page' && (int) get_option('page_on_front') > 0) {
                return self::post_object((int) get_option('page_on_front'));
            }
            return ['type' => 'home', 'id' => 0, 'url' => home_url('/'), 'status' => 'publish', 'modified' => null];
        }

        $id = url_to_postid($url);
        if (!$id && $path !== '') {
            $types = array_values(get_post_types(['public' => true], 'names'));
            $page = get_page_by_path($path, OBJECT, $types);
            if ($page) {
                $id = (int) $page->ID;
            } else {
                $found = get_posts(['name' => basename($path), 'post_type' => $types, 'post_status' => self::STATUSES,
                                    'numberposts' => 2, 'fields' => 'ids', 'suppress_filters' => true]);
                $id = count($found) === 1 ? (int) $found[0] : 0; // two posts with that slug: refuse to guess
            }
        }
        if ($id) {
            return self::post_object($id);
        }

        $term = self::term_from_path($path, $url);
        if ($term) {
            return $term;
        }
        return new WP_Error('semust_post_not_found', __('No post found for this URL', 'semust'), ['status' => 404]);
    }

    public static function post_object($id) {
        $post = get_post((int) $id);
        if (!$post || !in_array($post->post_status, self::STATUSES, true) || $post->post_type === 'revision') {
            return new WP_Error('semust_post_not_found', __('No post found for this URL', 'semust'), ['status' => 404]);
        }
        return [
            'type'      => 'post',
            'id'        => (int) $post->ID,
            'post_type' => $post->post_type,
            'status'    => $post->post_status,
            'modified'  => $post->post_modified_gmt,
            'url'       => get_permalink($post),
        ];
    }

    /** A category, tag or other public term archive whose link is this URL. */
    private static function term_from_path($path, $url) {
        if ($path === '') {
            return null;
        }
        $slug = basename($path);
        $want = untrailingslashit((string) wp_parse_url($url, PHP_URL_PATH));
        foreach (get_taxonomies(['public' => true], 'names') as $tax) {
            $term = get_term_by('slug', $slug, $tax);
            if (!$term || is_wp_error($term)) {
                continue;
            }
            $link = get_term_link($term);
            if (!is_wp_error($link) && untrailingslashit((string) wp_parse_url($link, PHP_URL_PATH)) === $want) {
                return ['type' => 'term', 'id' => (int) $term->term_id, 'taxonomy' => $tax, 'status' => 'publish',
                        'modified' => null, 'url' => $link];
            }
        }
        return null;
    }

    public static function is_own_site($url) {
        $strip = function ($h) {
            return strtolower(preg_replace('/^www\./i', '', (string) $h));
        };
        $host = wp_parse_url($url, PHP_URL_HOST);
        $home = wp_parse_url(home_url(), PHP_URL_HOST);
        return $host && $home && $strip($host) === $strip($home);
    }
}
