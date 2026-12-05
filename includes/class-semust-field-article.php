<?php
/**
 * article (Sera plan 11, part B13b): an article of Sera's content calendar, published on its day.
 * ref {key, item, content, excerpt, slug, seo_title, meta_description, focus_keyword, categories, tags, author};
 * the value is the title ("" = not on the site). Before its day nothing is on the site: no scheduled
 * post for WP-Cron to miss, and cancelling needs no undo.
 *
 * Undo takes the post off the site and keeps it as a draft, whatever was edited since: nobody's work
 * is deleted. The post remembers its calendar item, so the same article never appears twice.
 *
 * Sera only, group "articles". The journal keeps the item, never the content.
 */
class SEMUST_Field_Article extends SEMUST_Field {

    const META = '_semust_sera_article';

    public function level() {
        return 'site';
    }

    public function validate($value, array $ref) {
        $ok = SEMUST_Article_Rules::validate($value, $ref);
        return $ok === true ? true : $this->error($ok, 'This is not an article Semust can publish.', 400);
    }

    /** The post of a calendar item, whatever its status; null when there is none. */
    public static function post($item) {
        $ids = get_posts(['post_type' => 'post', 'post_status' => ['publish', 'draft', 'pending', 'private', 'future', 'trash'], 'numberposts' => 1, 'fields' => 'ids',
                          'meta_key' => self::META, 'meta_value' => (string) $item, 'orderby' => 'ID', 'order' => 'DESC']); // phpcs:ignore WordPress.DB.SlowDBQuery -- once per article
        return $ids ? get_post((int) $ids[0]) : null;
    }

    private static function title($post) {
        return trim(html_entity_decode((string) $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function read(array $obj, array $ref) {
        $item = SEMUST_Article_Rules::item($ref);
        if ($item === 0) {
            return $this->error('invalid_ref', 'ref.item is required.', 400);
        }
        $p = self::post($item);
        return ['value' => $p && $p->post_status === 'publish' ? self::title($p) : '', 'state' => ['item' => $item, 'post' => $p ? (int) $p->ID : 0, 'status' => $p ? $p->post_status : '']];
    }

    public function write(array $obj, array $ref, $value, array $read) {
        $s = $read['state'];
        if ($value === '') {
            return $this->error('invalid_value', 'Undo takes an article off the site.', 400);
        }
        if ($s['status'] === 'trash') {
            return $this->error('article_trashed', 'The article was moved to the trash on this site.', 409);
        }
        if ($s['post'] > 0 && $s['status'] !== 'draft') {
            return $this->error('article_taken', 'The article\'s post is already here and is not a draft.', 409);
        }
        $content = SEMUST_Article_Rules::content((string) $ref['content'], self::block_editor());
        if ($content === '') {
            return $this->error('invalid_ref', 'The article\'s content can\'t be read.', 400);
        }
        $data = [
            'post_type' => 'post', 'post_status' => 'draft', 'post_title' => $value, 'post_content' => $content,
            'post_excerpt' => mb_substr($this->text($ref, 'excerpt'), 0, SEMUST_Article_Rules::MAX_EXCERPT, 'UTF-8'),
            'post_name' => sanitize_title($this->text($ref, 'slug')), 'post_author' => self::author(isset($ref['author']) ? (int) $ref['author'] : 0),
        ];
        if ($s['post'] > 0) {
            $data['ID'] = $s['post'];
        }
        $id = wp_insert_post(wp_slash($data), true);
        if (is_wp_error($id)) {
            return $this->error('write_failed', $id->get_error_message(), 500);
        }
        update_post_meta($id, self::META, (string) $s['item']);
        self::terms($id, $ref);
        // The SEO fields before the post goes live: the first visitor, and the first crawler, sees them.
        foreach (['seo_title', 'meta_description'] as $f) {
            $v = $this->text($ref, $f);
            $r = $v === '' ? null : SEMUST_SEO_Plugins::read($id, $f);
            if ($r !== null && !is_wp_error($r)) {
                SEMUST_SEO_Plugins::write($id, $f, $v, $r);
            }
        }
        $focus = SEMUST_Fields::get('focus_keyword');
        $kw = $this->text($ref, 'focus_keyword');
        if ($kw !== '' && $focus && $focus->supported()) {
            $o = SEMUST_Resolver::post_object($id);
            $r = is_wp_error($o) ? $o : $focus->read($o, []);
            if (!is_wp_error($r)) {
                $focus->write($o, [], $kw, $r);
            }
        }
        $done = wp_update_post(wp_slash(['ID' => $id, 'post_status' => 'publish', 'edit_date' => true, 'post_date' => current_time('mysql'), 'post_date_gmt' => current_time('mysql', true)]), true);
        SEMUST_SEO_Plugins::after_write($id);
        clean_post_cache($id);
        $p = get_post($id);
        if (is_wp_error($done) || !$p || $p->post_status !== 'publish' || self::title($p) !== $value || trim(wp_strip_all_tags($p->post_content)) === '') {
            wp_update_post(['ID' => $id, 'post_status' => 'draft']);
            return new WP_Error('semust_write_refused', __('The change was refused by a safety check and nothing was written.', 'semust'),
                ['status' => 409, 'reason' => 'readback_mismatch']);
        }
        return ['after' => $value, 'restore' => ['post' => (int) $id], 'ref' => ['key' => isset($ref['key']) ? (string) $ref['key'] : '', 'item' => $s['item']]];
    }

    public function current(array $obj, array $entry) {
        $p = get_post((int) $entry['restore']['post']);
        return $p && $p->post_status === 'publish' ? $entry['after'] : '';
    }

    public function restore(array $obj, array $entry) {
        $id = wp_update_post(['ID' => (int) $entry['restore']['post'], 'post_status' => 'draft'], true);
        return is_wp_error($id) ? $this->error('write_failed', $id->get_error_message(), 500) : true;
    }

    /** The article itself, as a reader opens it. */
    public function checks(array $entry) {
        $id = (int) $entry['restore']['post'];
        $r = SEMUST_SEO_Plugins::rendered($id);
        $c = ['url' => (string) get_permalink($id)];
        $slug = (string) get_post_field('post_name', $id);
        if ($slug !== '' && strpos($slug, '%') === false && strpos($c['url'], $slug) !== false) {
            $c['contains'] = $slug; // the page names its own address; a cached 404 of it is read again, not taken for a broken page
        }
        if (!empty($r['seo_title'])) {
            $c['title'] = $r['seo_title'];
        }
        return [$c];
    }

    /**
     * Hello Elementor prints a post's excerpt as a second <meta name="description"> next to the SEO
     * plugin's (found on the lab's p10). Sera's articles have both, so there the theme stays silent.
     */
    public static function theme_description($print) {
        return $print && is_singular('post') && get_post_meta(get_queried_object_id(), self::META, true) !== '' ? false : $print;
    }

    // ------------------------------------------------------------------------------- the site's side

    public static function block_editor() {
        if (!function_exists('use_block_editor_for_post_type')) {
            $f = ABSPATH . 'wp-admin/includes/post.php';
            if (is_readable($f)) {
                require_once $f;
            }
        }
        return function_exists('use_block_editor_for_post_type') ? (bool) use_block_editor_for_post_type('post') : version_compare(get_bloginfo('version'), '5.0', '>=');
    }

    /** The author asked for when they may write posts, else whoever wrote the newest post, else the first administrator. */
    public static function author($id) {
        if ($id > 0 && get_userdata($id) && user_can($id, 'edit_posts')) {
            return $id;
        }
        $p = get_posts(['post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 1]);
        if ($p && get_userdata((int) $p[0]->post_author)) {
            return (int) $p[0]->post_author;
        }
        $admins = get_users(['role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID']);
        return $admins ? (int) $admins[0] : 0;
    }

    /** Only categories and tags the site already has: a calendar must not grow archives nobody asked for. */
    private static function terms($id, array $ref) {
        $cats = [];
        foreach (isset($ref['categories']) && is_array($ref['categories']) ? $ref['categories'] : [] as $c) {
            if ((int) $c > 0 && term_exists((int) $c, 'category')) {
                $cats[] = (int) $c;
            }
        }
        wp_set_post_categories($id, array_slice(array_unique($cats ?: [(int) get_option('default_category')]), 0, 3));
        $tags = [];
        foreach (isset($ref['tags']) && is_array($ref['tags']) ? $ref['tags'] : [] as $t) {
            $term = is_string($t) ? get_term_by('name', $t, 'post_tag') : false;
            if ($term) {
                $tags[] = (int) $term->term_id;
            }
        }
        if ($tags) {
            wp_set_post_terms($id, array_slice(array_unique($tags), 0, 5), 'post_tag');
        }
    }

    private function text(array $ref, $key) {
        $v = isset($ref[$key]) && is_string($ref[$key]) ? $ref[$key] : '';
        return trim(preg_replace('/\s+/u', ' ', strip_tags($v)));
    }

    /** GET /sera/publishing[?item=…]: how articles appear here, and one article's post. */
    public static function report($request) {
        $author = self::author(0);
        $u = $author ? get_userdata($author) : false;
        $cats = [];
        $terms = get_terms(['taxonomy' => 'category', 'hide_empty' => false, 'number' => 100, 'orderby' => 'count', 'order' => 'DESC']);
        foreach (is_array($terms) ? $terms : [] as $t) {
            $cats[] = ['id' => (int) $t->term_id, 'name' => html_entity_decode($t->name, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'count' => (int) $t->count];
        }
        $out = ['success' => true, 'block_editor' => self::block_editor(), 'default_category' => (int) get_option('default_category'), 'categories' => $cats,
                'author' => $u ? ['id' => (int) $u->ID, 'name' => strpos($u->display_name, '@') === false ? $u->display_name : '',
                                  'generic' => SEMUST_Schema_Build::generic_name($u->display_name, get_bloginfo('name'))] : null,
                'article' => null];
        $item = (int) $request->get_param('item');
        $p = $item > 0 ? self::post($item) : null;
        if ($p) {
            $out['article'] = ['item' => $item, 'post_id' => (int) $p->ID, 'url' => (string) get_permalink($p), 'status' => $p->post_status, 'title' => self::title($p),
                               'edit_url' => admin_url('post.php?post=' . (int) $p->ID . '&action=edit')];
        }
        return rest_ensure_response($out);
    }
}
