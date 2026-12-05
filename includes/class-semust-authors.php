<?php
/**
 * The site's authors, as readers meet them (Sera plan 25 E-E-A-T, part B13a): who writes here, what
 * their public profile says and where their SEO plugin keeps the links to their profiles elsewhere.
 * Rules are SEMUST_Author_Rules; the writes are SEMUST_Field_Author_Profile.
 *
 * Only people with published posts, and only what their public author page already shows: no e-mail,
 * no login name, no role leaves the site.
 */
class SEMUST_Authors {

    const MAX = 50;

    /** The meta our own Article node reads its author's profiles from, where there is no SEO plugin. */
    const META = 'semust_profiles';

    public static function store() {
        return SEMUST_Author_Rules::store(SEMUST_SEO_Plugins::primary());
    }

    /** An author a reader can meet: the user exists and has a published post. */
    public static function user($id) {
        $u = (int) $id > 0 ? get_userdata((int) $id) : false;
        return $u && (int) count_user_posts($u->ID, 'post', true) > 0 ? $u : null;
    }

    /** @return array meta key => ['exists' => bool, 'value' => string] */
    public static function state($user_id, array $keys) {
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = ['exists' => metadata_exists('user', $user_id, $k), 'value' => (string) get_user_meta($user_id, $k, true)];
        }
        return $out;
    }

    /** @param array $state what state() returned */
    public static function value($key, $store, array $state) {
        if ($key === 'bio') {
            return $state['description']['value'];
        }
        return SEMUST_Author_Rules::read($store, array_map(function ($s) { return $s['value']; }, $state));
    }

    public static function keys($key, $store) {
        return $key === 'bio' ? ['description'] : SEMUST_Author_Rules::keys($store);
    }

    public static function put($user_id, $key, $exists, $value) {
        $exists ? update_user_meta($user_id, $key, wp_slash($value)) : delete_user_meta($user_id, $key);
        clean_user_cache($user_id);
    }

    /** The newest post a reader can open, for the live check. */
    public static function newest($user_id) {
        $ids = get_posts(['author' => $user_id, 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 3, 'fields' => 'ids', 'has_password' => false]);
        return $ids;
    }

    /** GET /sera/authors, the ones who write the most first. */
    public static function report() {
        $users = get_users(['has_published_posts' => ['post'], 'number' => self::MAX, 'orderby' => 'post_count', 'order' => 'DESC']);
        $site = (string) get_bloginfo('name');
        $store = self::store();
        $out = [];
        foreach ($users as $u) {
            $name = trim(html_entity_decode((string) $u->display_name, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $bio = self::state($u->ID, ['description']);
            $posts = [];
            foreach (self::newest($u->ID) as $id) {
                $posts[] = ['url' => (string) get_permalink($id), 'title' => trim(html_entity_decode(wp_strip_all_tags(get_the_title($id)), ENT_QUOTES | ENT_HTML5, 'UTF-8'))];
            }
            $out[] = [
                'id'       => (int) $u->ID,
                'name'     => strpos($name, '@') === false ? $name : '', // an e-mail as the display name stays on the site
                'generic'  => SEMUST_Schema_Build::generic_name($name, $site),
                'url'      => (string) get_author_posts_url($u->ID),
                'posts'    => (int) count_user_posts($u->ID, 'post', true),
                'newest'   => $posts,
                'bio'      => $bio['description']['value'],
                'profiles' => $store === null ? '' : self::value('profiles', $store, self::state($u->ID, SEMUST_Author_Rules::keys($store))),
                'website'  => (string) $u->user_url,
            ];
        }
        return rest_ensure_response(['success' => true, 'authors' => $out, 'profiles' => [
            'store'    => $store, // null: the SEO plugin keeps them where Sera can't write
            'networks' => $store === 'yoast' ? array_merge(...array_values(SEMUST_Author_Rules::YOAST)) : null, // null: any address
        ]]);
    }
}
