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
     * Detect SEO plugin and read meta fields
     */
    private function get_seo_meta($post_id) {
        $result = ['title' => '', 'description' => '', 'plugin' => ''];

        // Check RankMath first (more common in Turkey)
        if (class_exists('RankMath')) {
            $result['plugin'] = 'rank_math';
            $result['title'] = get_post_meta($post_id, 'rank_math_title', true) ?: '';
            $result['description'] = get_post_meta($post_id, 'rank_math_description', true) ?: '';
            return $result;
        }

        // Check Yoast
        if (defined('WPSEO_VERSION')) {
            $result['plugin'] = 'yoast';
            $result['title'] = get_post_meta($post_id, '_yoast_wpseo_title', true) ?: '';
            $result['description'] = get_post_meta($post_id, '_yoast_wpseo_metadesc', true) ?: '';
            return $result;
        }

        // Check All in One SEO
        if (class_exists('AIOSEO\\Plugin\\AIOSEO')) {
            $result['plugin'] = 'aioseo';
            $result['title'] = get_post_meta($post_id, '_aioseo_title', true) ?: '';
            $result['description'] = get_post_meta($post_id, '_aioseo_description', true) ?: '';
            return $result;
        }

        // Check SEOPress
        if (defined('SEOPRESS_VERSION')) {
            $result['plugin'] = 'seopress';
            $result['title'] = get_post_meta($post_id, '_seopress_titles_title', true) ?: '';
            $result['description'] = get_post_meta($post_id, '_seopress_titles_desc', true) ?: '';
            return $result;
        }

        // Check The SEO Framework
        if (defined('THE_SEO_FRAMEWORK_PRESENT')) {
            $result['plugin'] = 'the_seo_framework';
            $result['title'] = get_post_meta($post_id, '_tsf_title_no_blogname', true) ?: '';
            $result['description'] = get_post_meta($post_id, '_genesis_description', true) ?: '';
            return $result;
        }

        // Check Slim SEO
        if (defined('SLIM_SEO_VER')) {
            $result['plugin'] = 'slim_seo';
            $slim_data = get_post_meta($post_id, 'slim_seo', true);
            if (is_array($slim_data)) {
                $result['title'] = isset($slim_data['title']) ? $slim_data['title'] : '';
                $result['description'] = isset($slim_data['description']) ? $slim_data['description'] : '';
            }
            return $result;
        }

        // Check SmartCrawl
        if (class_exists('SmartCrawl\\SmartCrawl')) {
            $result['plugin'] = 'smartcrawl';
            $result['title'] = get_post_meta($post_id, '_wds_title', true) ?: '';
            $result['description'] = get_post_meta($post_id, '_wds_metadesc', true) ?: '';
            return $result;
        }

        return $result;
    }

    /**
     * Write SEO meta fields to detected plugin
     */
    public function set_seo_meta($post_id, $seo_title, $seo_description) {
        if (class_exists('RankMath')) {
            if ($seo_title) update_post_meta($post_id, 'rank_math_title', sanitize_text_field($seo_title));
            if ($seo_description) update_post_meta($post_id, 'rank_math_description', sanitize_text_field($seo_description));
            return 'rank_math';
        }

        if (defined('WPSEO_VERSION')) {
            if ($seo_title) update_post_meta($post_id, '_yoast_wpseo_title', sanitize_text_field($seo_title));
            if ($seo_description) update_post_meta($post_id, '_yoast_wpseo_metadesc', sanitize_text_field($seo_description));
            return 'yoast';
        }

        if (class_exists('AIOSEO\\Plugin\\AIOSEO')) {
            if ($seo_title) update_post_meta($post_id, '_aioseo_title', sanitize_text_field($seo_title));
            if ($seo_description) update_post_meta($post_id, '_aioseo_description', sanitize_text_field($seo_description));
            return 'aioseo';
        }

        if (defined('SEOPRESS_VERSION')) {
            if ($seo_title) update_post_meta($post_id, '_seopress_titles_title', sanitize_text_field($seo_title));
            if ($seo_description) update_post_meta($post_id, '_seopress_titles_desc', sanitize_text_field($seo_description));
            return 'seopress';
        }

        if (defined('THE_SEO_FRAMEWORK_PRESENT')) {
            if ($seo_title) update_post_meta($post_id, '_tsf_title_no_blogname', sanitize_text_field($seo_title));
            if ($seo_description) update_post_meta($post_id, '_genesis_description', sanitize_text_field($seo_description));
            return 'the_seo_framework';
        }

        if (defined('SLIM_SEO_VER')) {
            $slim_data = get_post_meta($post_id, 'slim_seo', true);
            if (!is_array($slim_data)) $slim_data = [];
            if ($seo_title) $slim_data['title'] = sanitize_text_field($seo_title);
            if ($seo_description) $slim_data['description'] = sanitize_text_field($seo_description);
            update_post_meta($post_id, 'slim_seo', $slim_data);
            return 'slim_seo';
        }

        if (class_exists('SmartCrawl\\SmartCrawl')) {
            if ($seo_title) update_post_meta($post_id, '_wds_title', sanitize_text_field($seo_title));
            if ($seo_description) update_post_meta($post_id, '_wds_metadesc', sanitize_text_field($seo_description));
            return 'smartcrawl';
        }

        return '';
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
