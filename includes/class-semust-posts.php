<?php
/**
 * Post operations handler
 */
class SEMUST_Posts {
    /**
     * Find post by URL with caching for performance
     */
    public function find_by_url($url) {
        // Check cache first
        $cache_key = 'semust_url_' . md5($url);
        $cached_post_id = get_transient($cache_key);

        if ($cached_post_id !== false) {
            // Cache hit - return data or null if cached as not found (0)
            return $cached_post_id > 0 ? $this->get_post_data($cached_post_id) : null;
        }

        // Try WordPress built-in first
        $post_id = url_to_postid($url);

        if (!$post_id) {
            // Try by slug
            $post_id = $this->find_by_slug($url);
        }

        // Cache the result (including 0 for not found) for 1 hour
        set_transient($cache_key, $post_id ?: 0, HOUR_IN_SECONDS);

        if ($post_id) {
            return $this->get_post_data($post_id);
        }

        return null;
    }

    /**
     * Find post by ID directly
     */
    public function find_by_id($post_id) {
        $post_id = absint($post_id);
        if (!$post_id) {
            return null;
        }
        return $this->get_post_data($post_id);
    }

    /**
     * Get post data by ID
     */
    public function get_post_data($post_id) {
        $post = get_post($post_id);

        if (!$post || !in_array($post->post_status, ['publish', 'draft', 'pending', 'private', 'future', 'trash', 'inherit'], true)) {
            return null;
        }

        // Author info
        $author_name = get_the_author_meta('display_name', $post->post_author);

        // Categories
        $post_categories = wp_get_post_categories($post_id, ['fields' => 'all']);
        $categories = [];
        if (!is_wp_error($post_categories)) {
            foreach ($post_categories as $cat) {
                $categories[] = [
                    'id'   => $cat->term_id,
                    'name' => $cat->name,
                    'slug' => $cat->slug,
                ];
            }
        }

        // Tags
        $post_tags = wp_get_post_tags($post_id);
        $tags = [];
        if (!is_wp_error($post_tags) && $post_tags) {
            foreach ($post_tags as $tag) {
                $tags[] = [
                    'id'   => $tag->term_id,
                    'name' => $tag->name,
                    'slug' => $tag->slug,
                ];
            }
        }

        // SEO metadata (Yoast / RankMath)
        $seo = $this->get_seo_meta($post_id);

        // Featured image
        $featured_image_id = get_post_thumbnail_id($post_id);
        $featured_image_url = $featured_image_id ? wp_get_attachment_url($featured_image_id) : '';

        return [
            'post_id'            => $post_id,
            'title'              => $post->post_title,
            'content'            => $post->post_content,
            'excerpt'            => $post->post_excerpt,
            'slug'               => $post->post_name,
            'url'                => get_permalink($post_id),
            'modified'           => $post->post_modified,
            'status'             => $post->post_status,
            'type'               => $post->post_type,
            'author_id'          => (int) $post->post_author,
            'author_name'        => $author_name ?: '',
            'categories'         => $categories,
            'tags'               => $tags,
            'featured_image_id'  => $featured_image_id ? (int) $featured_image_id : 0,
            'featured_image_url' => $featured_image_url ?: '',
            'seo_title'          => $seo['title'],
            'seo_description'    => $seo['description'],
            'seo_plugin'         => $seo['plugin'],
        ];
    }

    /**
     * Detect the SEO plugin and read the page's title and description.
     *
     * 1.8: through SEMUST_SEO_Plugins, the same keys /change-apply writes. Before, AIOSEO 4 was
     * read from post meta it no longer uses, and The SEO Framework's title from its "remove the
     * site name" checkbox.
     */
    private function get_seo_meta($post_id) {
        $plugin = SEMUST_SEO_Plugins::primary();
        if ($plugin === 'none') {
            return ['title' => '', 'description' => '', 'plugin' => ''];
        }
        $out = ['title' => '', 'description' => '', 'plugin' => $plugin];
        foreach (['title' => 'seo_title', 'description' => 'meta_description'] as $key => $field) {
            $r = SEMUST_SEO_Plugins::read($post_id, $field);
            $out[$key] = is_wp_error($r) ? '' : SEMUST_Change_Journal::norm($r['value']);
        }
        return $out;
    }

    /**
     * Write the SEO title and description to the detected plugin. Returns its slug, or '' when
     * none is active (nothing written; the response tells the dashboard so).
     *
     * 1.8: through SEMUST_SEO_Plugins (read back, Yoast indexable refreshed, AIOSEO's own table).
     */
    public function set_seo_meta($post_id, $seo_title, $seo_description) {
        $plugin = SEMUST_SEO_Plugins::primary();
        if ($plugin === 'none') {
            return '';
        }
        foreach (['seo_title' => $seo_title, 'meta_description' => $seo_description] as $field => $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            $read = SEMUST_SEO_Plugins::read($post_id, $field);
            if (!is_wp_error($read)) {
                SEMUST_SEO_Plugins::write($post_id, $field, $value, $read);
            }
        }
        return $plugin;
    }

    /**
     * Update post content
     */
    public function update_content($post_id, $content) {
        $result = wp_update_post([
            'ID' => $post_id,
            'post_content' => $content
        ], true);

        if (is_wp_error($result)) {
            return $result;
        }

        // Clear caches
        clean_post_cache($post_id);

        // Allow cache plugins to clear
        do_action('semust_post_updated', $post_id);

        return true;
    }

    /**
     * Find post by URL slug
     */
    private function find_by_slug($url) {
        $parsed = wp_parse_url($url);
        if (!isset($parsed['path'])) {
            return 0;
        }

        $path = trim($parsed['path'], '/');
        $slug = basename($path);

        $posts = get_posts([
            'name' => $slug,
            'post_type' => ['post', 'page'],
            'post_status' => 'publish',
            'numberposts' => 1
        ]);

        return !empty($posts) ? $posts[0]->ID : 0;
    }
}
