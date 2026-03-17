<?php
/**
 * REST API endpoints
 */
class SEMUST_Api {
    const NAMESPACE = 'semust/v1';

    private $auth;
    private $posts;
    private $media;

    public function __construct(SEMUST_Auth $auth, SEMUST_Posts $posts, SEMUST_Media $media) {
        $this->auth = $auth;
        $this->posts = $posts;
        $this->media = $media;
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

        // GET /list-posts - List posts
        register_rest_route(self::NAMESPACE, '/list-posts', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => [$this, 'list_posts'],
            'permission_callback' => [$this->auth, 'verify_request'],
            'args' => $this->list_posts_args()
        ]);

        // GET /media-library - Get media library items
        register_rest_route(self::NAMESPACE, '/media-library', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => [$this, 'get_media_library'],
            'permission_callback' => [$this->auth, 'verify_request'],
            'args' => $this->media_library_args()
        ]);

        // POST /upload-media - Upload media file
        register_rest_route(self::NAMESPACE, '/upload-media', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this, 'upload_media'],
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
     * POST /update-post - Update post content or create new post
     */
    public function update_post($request) {
        $url = $request->get_param('url');
        $content = $request->get_param('content');
        $meta = $request->get_param('meta');
        $action = $request->get_param('action');

        // Default action is update
        if (empty($action)) {
            $action = 'update';
        }

        // Validate URL parameter for update action
        if ($action === 'update' && empty($url)) {
            return new WP_Error(
                'semust_missing_url',
                __('URL parameter is required when action is "update"', 'semust'),
                ['status' => 400]
            );
        }

        // Sanitize content with wp_kses_post to allow safe HTML
        $content = wp_kses_post($content);

        // Sanitize metadata if provided
        $sanitized_meta = null;
        if (!empty($meta) && is_array($meta)) {
            $sanitized_meta = [
                'title' => isset($meta['title']) ? sanitize_text_field($meta['title']) : '',
                'excerpt' => isset($meta['excerpt']) ? sanitize_text_field($meta['excerpt']) : '',
                'slug' => isset($meta['slug']) ? sanitize_title($meta['slug']) : '',
                'featured_media' => isset($meta['featured_media']) ? intval($meta['featured_media']) : null
            ];
        }

        // Handle create action
        if ($action === 'create') {
            return $this->create_new_post($content, $sanitized_meta);
        }

        // Handle update action (existing logic)
        return $this->update_existing_post($url, $content, $sanitized_meta);
    }

    /**
     * Create new post with content and metadata
     */
    private function create_new_post($content, $meta) {
        $post_data = [
            'post_content' => $content,
            'post_status' => 'draft', // Create as draft for safety
            'post_type' => 'post',
        ];

        // Add metadata if provided
        if (!empty($meta)) {
            if (!empty($meta['title'])) {
                $post_data['post_title'] = $meta['title'];
            }
            if (!empty($meta['excerpt'])) {
                $post_data['post_excerpt'] = $meta['excerpt'];
            }
            if (!empty($meta['slug'])) {
                $post_data['post_name'] = $meta['slug'];
            }
        }

        // Insert the post
        $post_id = wp_insert_post($post_data, true);

        if (is_wp_error($post_id)) {
            return new WP_Error(
                'semust_create_failed',
                $post_id->get_error_message(),
                ['status' => 500]
            );
        }

        // Handle featured image if provided
        if (!empty($meta['featured_media'])) {
            $featured_result = $this->media->set_featured_image($post_id, intval($meta['featured_media']));
            if (is_wp_error($featured_result)) {
                // Log warning but don't fail the post creation
                error_log('SEMUST: Failed to set featured image: ' . $featured_result->get_error_message());
            }
        }

        return rest_ensure_response([
            'success' => true,
            'post_id' => $post_id,
            'action' => 'created',
            'url' => get_permalink($post_id),
            'featured_media' => $this->media->get_featured_image($post_id),
            'message' => __('Post created successfully', 'semust')
        ]);
    }

    /**
     * Update existing post with content and metadata
     */
    private function update_existing_post($url, $content, $meta) {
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

        $post_data = [
            'ID' => $post['post_id'],
            'post_content' => $content,
        ];

        // Update metadata if provided
        if (!empty($meta)) {
            if (!empty($meta['title'])) {
                $post_data['post_title'] = $meta['title'];
            }
            if (!empty($meta['excerpt'])) {
                $post_data['post_excerpt'] = $meta['excerpt'];
            }
            if (!empty($meta['slug'])) {
                $post_data['post_name'] = $meta['slug'];
            }
        }

        $result = wp_update_post($post_data, true);

        if (is_wp_error($result)) {
            return new WP_Error(
                'semust_update_failed',
                $result->get_error_message(),
                ['status' => 500]
            );
        }

        // Handle featured image if provided
        if (isset($meta['featured_media'])) {
            if ($meta['featured_media'] === 0 || $meta['featured_media'] === null) {
                // Remove featured image
                $this->media->remove_featured_image($post['post_id']);
            } else {
                // Set featured image
                $featured_result = $this->media->set_featured_image($post['post_id'], intval($meta['featured_media']));
                if (is_wp_error($featured_result)) {
                    error_log('SEMUST: Failed to set featured image: ' . $featured_result->get_error_message());
                }
            }
        }

        // Clear cache
        clean_post_cache($post['post_id']);

        return rest_ensure_response([
            'success' => true,
            'post_id' => $post['post_id'],
            'action' => 'updated',
            'url' => get_permalink($post['post_id']),
            'featured_media' => $this->media->get_featured_image($post['post_id']),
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
     * GET /list-posts - List posts with search support
     */
    public function list_posts($request) {
        $search = $request->get_param('search');
        $per_page = $request->get_param('per_page') ?: 50;
        $page = $request->get_param('page') ?: 1;

        $args = [
            'post_type' => 'post',
            'post_status' => ['publish', 'draft', 'pending', 'private'],
            'posts_per_page' => $per_page,
            'paged' => $page,
            'orderby' => 'modified',
            'order' => 'DESC',
        ];

        // Add search if provided
        if (!empty($search)) {
            $args['s'] = sanitize_text_field($search);
        }

        $query = new \WP_Query($args);
        $posts = [];

        foreach ($query->posts as $post) {
            $posts[] = [
                'id' => $post->ID,
                'title' => $post->post_title,
                'url' => get_permalink($post->ID),
                'status' => $post->post_status,
                'modified' => $post->post_modified,
            ];
        }

        return rest_ensure_response([
            'success' => true,
            'posts' => $posts,
            'total' => $query->found_posts,
            'pages' => $query->max_num_pages,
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
                'required' => false,
                'type' => 'string',
                'sanitize_callback' => 'esc_url_raw',
                'description' => __('Post URL to update (required for action=update)', 'semust')
            ],
            'content' => [
                'required' => true,
                'type' => 'string',
                'description' => __('Post content', 'semust')
            ],
            'meta' => [
                'required' => false,
                'type' => 'object',
                'description' => __('Post metadata (title, excerpt, slug, featured_media)', 'semust')
            ],
            'action' => [
                'required' => false,
                'type' => 'string',
                'default' => 'update',
                'enum' => ['create', 'update'],
                'description' => __('Action to perform: create or update', 'semust')
            ]
        ];
    }

    /**
     * Arguments for GET /list-posts
     */
    private function list_posts_args() {
        return [
            'search' => [
                'required' => false,
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'description' => __('Search posts by title', 'semust')
            ],
            'per_page' => [
                'required' => false,
                'type' => 'integer',
                'default' => 50,
                'description' => __('Number of posts per page', 'semust')
            ],
            'page' => [
                'required' => false,
                'type' => 'integer',
                'default' => 1,
                'description' => __('Page number', 'semust')
            ]
        ];
    }

    /**
     * GET /media-library - Get media library items
     */
    public function get_media_library($request) {
        $args = [
            'search' => $request->get_param('search'),
            'per_page' => $request->get_param('per_page') ?: 50,
            'page' => $request->get_param('page') ?: 1
        ];

        $result = $this->media->get_media_library($args);

        return rest_ensure_response([
            'success' => true,
            'data' => $result
        ]);
    }

    /**
     * POST /upload-media - Upload media file
     */
    public function upload_media($request) {
        // Get uploaded files
        $files = $request->get_file_params();

        if (empty($files['file'])) {
            return new WP_Error(
                'semust_no_file',
                __('No file uploaded', 'semust'),
                ['status' => 400]
            );
        }

        // Upload the file
        $result = $this->media->upload_media($files['file']);

        if (is_wp_error($result)) {
            return $result;
        }

        return rest_ensure_response([
            'success' => true,
            'data' => $result,
            'message' => __('Media uploaded successfully', 'semust')
        ]);
    }

    /**
     * Arguments for GET /media-library
     */
    private function media_library_args() {
        return [
            'search' => [
                'required' => false,
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'description' => __('Search media by title', 'semust')
            ],
            'per_page' => [
                'required' => false,
                'type' => 'integer',
                'default' => 50,
                'minimum' => 1,
                'maximum' => 100,
                'description' => __('Number of items per page', 'semust')
            ],
            'page' => [
                'required' => false,
                'type' => 'integer',
                'default' => 1,
                'minimum' => 1,
                'description' => __('Page number', 'semust')
            ]
        ];
    }
}
