<?php
/**
 * REST API endpoints
 */
class SEMUST_Api {
    const NAMESPACE = 'semust/v1';

    private $auth;
    private $posts;

    public function __construct(SEMUST_Auth $auth, SEMUST_Posts $posts) {
        $this->auth = $auth;
        $this->posts = $posts;
    }

    /**
     * Register all routes
     */
    public function register_routes() {
        // GET /post - Get post by URL
        register_rest_route(self::NAMESPACE, '/post', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => [$this, 'get_post'],
            'permission_callback' => [$this->auth, 'verify_request'],
            'args' => $this->get_post_args()
        ]);

        // POST /update-post - Update post content
        register_rest_route(self::NAMESPACE, '/update-post', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this, 'update_post'],
            'permission_callback' => [$this->auth, 'verify_request'],
            'args' => $this->update_post_args()
        ]);

        // GET /info - Site information
        register_rest_route(self::NAMESPACE, '/info', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => [$this, 'get_info'],
            'permission_callback' => [$this->auth, 'verify_request']
        ]);
    }

    /**
     * GET /post - Get post by URL
     */
    public function get_post($request) {
        $url = $request->get_param('url');
        $post = $this->posts->find_by_url($url);

        if (!$post) {
            return new WP_Error(
                'semust_post_not_found',
                /* translators: %s: post URL */
                sprintf(__('Post not found: %s', 'semust'), $url),
                ['status' => 404]
            );
        }

        return rest_ensure_response([
            'success' => true,
            'data' => $post
        ]);
    }

    /**
     * POST /update-post - Update post content
     */
    public function update_post($request) {
        $url = $request->get_param('url');
        $content = $request->get_param('content');

        // Sanitize content with wp_kses_post to allow safe HTML
        $content = wp_kses_post($content);

        $post = $this->posts->find_by_url($url);

        if (!$post) {
            return new WP_Error(
                'semust_post_not_found',
                /* translators: %s: post URL */
                sprintf(__('Post not found: %s', 'semust'), $url),
                ['status' => 404]
            );
        }

        // Verify user has permission to edit this post
        if (!current_user_can('edit_post', $post['post_id'])) {
            return new WP_Error(
                'semust_forbidden',
                __('You do not have permission to edit this post', 'semust'),
                ['status' => 403]
            );
        }

        $result = $this->posts->update_content($post['post_id'], $content);

        if (is_wp_error($result)) {
            return new WP_Error(
                'semust_update_failed',
                $result->get_error_message(),
                ['status' => 500]
            );
        }

        return rest_ensure_response([
            'success' => true,
            'post_id' => $post['post_id'],
            'message' => __('Post updated successfully', 'semust')
        ]);
    }

    /**
     * GET /info - Site information
     */
    public function get_info($request) {
        return rest_ensure_response([
            'success' => true,
            'data' => [
                'site_url' => get_site_url(),
                'site_name' => get_bloginfo('name'),
                'plugin_version' => SEMUST_VERSION,
                'wordpress_version' => get_bloginfo('version'),
                'php_version' => phpversion(),
                'timezone' => wp_timezone_string(),
                'locale' => get_locale()
            ]
        ]);
    }

    /**
     * Arguments for GET /post
     */
    private function get_post_args() {
        return [
            'url' => [
                'required' => true,
                'type' => 'string',
                'sanitize_callback' => 'esc_url_raw',
                'description' => __('Post URL to fetch', 'semust')
            ]
        ];
    }

    /**
     * Arguments for POST /update-post
     */
    private function update_post_args() {
        return [
            'url' => [
                'required' => true,
                'type' => 'string',
                'sanitize_callback' => 'esc_url_raw',
                'description' => __('Post URL to update', 'semust')
            ],
            'content' => [
                'required' => true,
                'type' => 'string',
                'description' => __('New post content', 'semust')
            ]
        ];
    }
}
