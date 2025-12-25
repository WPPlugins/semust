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
     * Get post data by ID
     */
    public function get_post_data($post_id) {
        $post = get_post($post_id);

        if (!$post || $post->post_status !== 'publish') {
            return null;
        }

        return [
            'post_id' => $post_id,
            'title' => $post->post_title,
            'content' => $post->post_content,
            'url' => get_permalink($post_id),
            'modified' => $post->post_modified,
            'type' => $post->post_type
        ];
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
