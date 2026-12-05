<?php
/**
 * REST API endpoints
 */
class SEMUST_Api {
    const NAMESPACE = 'semust/v1';

    private $auth;
    private $posts;
    private $media;
    private $headings;
    private $links;

    public function __construct(SEMUST_Auth $auth, SEMUST_Posts $posts, SEMUST_Media $media, ?SEMUST_Headings $headings = null, ?SEMUST_Links $links = null) {
        $this->auth = $auth;
        $this->posts = $posts;
        $this->media = $media;
        $this->headings = $headings instanceof SEMUST_Headings ? $headings : new SEMUST_Headings($posts);
        $this->links = $links instanceof SEMUST_Links ? $links : new SEMUST_Links($posts);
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

        // POST /heading-locate - Find a heading in page content (read only)
        //
        // Registered even on unsupported installs on purpose: an unregistered
        // route would 404, which cannot be told apart from "plugin too old".
        // The handler returns a typed 501 instead, naming what to upgrade.
        register_rest_route(self::NAMESPACE, '/heading-locate', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this->headings, 'locate'],
            'permission_callback' => [$this->auth, 'verify_request'],
            'args' => $this->heading_locate_args()
        ]);

        // POST /heading-apply - Change one heading level
        register_rest_route(self::NAMESPACE, '/heading-apply', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this->headings, 'apply'],
            'permission_callback' => [$this->auth, 'verify_request'],
            'args' => $this->heading_apply_args()
        ]);

        // POST /link-locate, /link-apply, /link-undo - one internal link per call.
        //
        // Replace the old "rewrite post_content via /update-post" flow, which
        // never showed on Elementor pages. Registered unconditionally, like the
        // heading routes, so "plugin too old" (404) stays distinguishable from
        // "WordPress too old" (501).
        register_rest_route(self::NAMESPACE, '/link-locate', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this->links, 'locate'],
            'permission_callback' => [$this->auth, 'verify_request'],
            'args' => $this->link_args()
        ]);
        register_rest_route(self::NAMESPACE, '/link-apply', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this->links, 'apply'],
            'permission_callback' => [$this->auth, 'verify_request'],
            'args' => $this->link_args()
        ]);
        register_rest_route(self::NAMESPACE, '/link-undo', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this->links, 'undo'],
            'permission_callback' => [$this->auth, 'verify_request'],
            'args' => $this->link_undo_args()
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

        // POST /webhooks - Register webhook
        register_rest_route(self::NAMESPACE, '/webhooks', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this, 'register_webhook'],
            'permission_callback' => [$this->auth, 'verify_request'],
            'args' => [
                'callback_url' => [
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'esc_url_raw',
                    'description' => __('URL to receive webhook events', 'semust')
                ],
                'events' => [
                    'required' => false,
                    'type' => 'array',
                    'default' => ['post_created', 'post_updated', 'post_deleted'],
                    'description' => __('Events to subscribe to', 'semust')
                ]
            ]
        ]);

        // DELETE /webhooks - Remove webhook
        register_rest_route(self::NAMESPACE, '/webhooks', [
            'methods' => WP_REST_Server::DELETABLE,
            'callback' => [$this, 'remove_webhook'],
            'permission_callback' => [$this->auth, 'verify_request'],
            'args' => [
                'callback_url' => [
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'esc_url_raw',
                    'description' => __('Webhook URL to remove', 'semust')
                ]
            ]
        ]);

        // GET /webhooks - List registered webhooks
        register_rest_route(self::NAMESPACE, '/webhooks', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => [$this, 'list_webhooks'],
            'permission_callback' => [$this->auth, 'verify_request']
        ]);

        // GET /tags - List tags
        register_rest_route(self::NAMESPACE, '/tags', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => [$this, 'get_tags'],
            'permission_callback' => [$this->auth, 'verify_request'],
            'args' => [
                'per_page' => [
                    'required' => false,
                    'type' => 'integer',
                    'default' => 100,
                    'sanitize_callback' => 'absint',
                    'description' => __('Number of tags to return', 'semust')
                ],
                'hide_empty' => [
                    'required' => false,
                    'type' => 'boolean',
                    'default' => false,
                    'description' => __('Whether to hide empty tags', 'semust')
                ]
            ]
        ]);

        // GET /authors - List authors who can edit posts
        register_rest_route(self::NAMESPACE, '/authors', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => [$this, 'list_authors'],
            'permission_callback' => [$this->auth, 'verify_request'],
        ]);

        // GET /categories - List categories
        register_rest_route(self::NAMESPACE, '/categories', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => [$this, 'get_categories'],
            'permission_callback' => [$this->auth, 'verify_request'],
            'args' => [
                'per_page' => [
                    'required' => false,
                    'type' => 'integer',
                    'default' => 100,
                    'sanitize_callback' => 'absint',
                    'description' => __('Number of categories to return', 'semust')
                ],
                'hide_empty' => [
                    'required' => false,
                    'type' => 'boolean',
                    'default' => false,
                    'description' => __('Whether to hide empty categories', 'semust')
                ]
            ]
        ]);
    }

    /**
     * GET /post - Get post by URL or post ID
     */
    public function get_post($request) {
        $post_id = $request->get_param('post_id');
        $url = $request->get_param('url');

        if (!$post_id && !$url) {
            return new WP_Error(
                'semust_missing_param',
                __('Either "url" or "post_id" parameter is required', 'semust'),
                ['status' => 400]
            );
        }

        if ($post_id) {
            $post = $this->posts->find_by_id($post_id);
        } else {
            $post = $this->posts->find_by_url($url);
        }

        if (!$post) {
            // Check if post exists with an unsupported status
            if ($post_id) {
                $raw = get_post(absint($post_id));
                if ($raw) {
                    return new WP_Error(
                        'semust_post_status_excluded',
                        sprintf('Post found but status "%s" is not supported', $raw->post_status),
                        ['status' => 404, 'post_status' => $raw->post_status]
                    );
                }
            }
            $identifier = $post_id ? "ID: $post_id" : $url;
            return new WP_Error(
                'semust_post_not_found',
                /* translators: %s: post identifier */
                sprintf(__('Post not found: %s', 'semust'), $identifier),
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
                'title'           => isset($meta['title']) ? sanitize_text_field($meta['title']) : '',
                'excerpt'         => isset($meta['excerpt']) ? sanitize_text_field($meta['excerpt']) : '',
                'slug'            => isset($meta['slug']) ? sanitize_title($meta['slug']) : '',
                'featured_media'  => isset($meta['featured_media']) ? intval($meta['featured_media']) : null,
                'categories'      => isset($meta['categories']) && is_array($meta['categories']) ? array_map('absint', $meta['categories']) : null,
                'tags'            => isset($meta['tags']) && is_array($meta['tags']) ? array_map('absint', $meta['tags']) : null,
                'status'          => isset($meta['status']) ? sanitize_text_field($meta['status']) : null,
                'date'            => isset($meta['date']) ? sanitize_text_field($meta['date']) : null,
                'seo_title'       => isset($meta['seo_title']) ? sanitize_text_field($meta['seo_title']) : null,
                'seo_description' => isset($meta['seo_description']) ? sanitize_text_field($meta['seo_description']) : null,
                // Both were sent by the backend and dropped here before 1.8, so the author choice
                // and the featured image's alt were ignored.
                'author_id'          => isset($meta['author_id']) ? absint($meta['author_id']) : null,
                'featured_media_alt' => isset($meta['featured_media_alt']) ? sanitize_text_field($meta['featured_media_alt']) : null,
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
        $post_status = 'draft';
        $allowed_statuses = ['publish', 'draft', 'pending', 'future'];

        if (!empty($meta['status']) && in_array($meta['status'], $allowed_statuses, true)) {
            $post_status = $meta['status'];
        }

        $post_data = [
            'post_content' => $content,
            'post_status'  => $post_status,
            'post_type'    => 'post',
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
            // Scheduled publishing
            if (!empty($meta['date']) && $post_status === 'future') {
                $post_data['post_date'] = $meta['date'];
                $post_data['post_date_gmt'] = get_gmt_from_date($meta['date']);
            }
            // Author
            if (!empty($meta['author_id']) && absint($meta['author_id']) > 0) {
                $post_data['post_author'] = absint($meta['author_id']);
            }
        }

        $post_id = wp_insert_post($post_data, true);

        if (is_wp_error($post_id)) {
            return new WP_Error(
                'semust_create_failed',
                $post_id->get_error_message(),
                ['status' => 500]
            );
        }

        // Apply taxonomy and extras
        $seo_plugin = $this->apply_post_extras($post_id, $meta);
        SEMUST_SEO_Plugins::after_write($post_id);

        $response = [
            'success' => true,
            'post_id' => $post_id,
            'action'  => 'created',
            'url'     => get_permalink($post_id),
            'featured_media' => $this->media->get_featured_image($post_id),
            'message' => __('Post created successfully', 'semust')
        ];

        if ($seo_plugin !== null) {
            $response['seo_plugin'] = $seo_plugin;
        }

        return rest_ensure_response($response);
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

        $post_data = [
            'ID' => $post['post_id'],
        ];

        // Only update content if provided (allows meta-only updates)
        if (!empty($content)) {
            $post_data['post_content'] = $content;
        }

        $allowed_statuses = ['publish', 'draft', 'pending', 'future'];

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
            if (!empty($meta['status']) && in_array($meta['status'], $allowed_statuses, true)) {
                $post_data['post_status'] = $meta['status'];
            }
            if (!empty($meta['date']) && !empty($meta['status']) && $meta['status'] === 'future') {
                $post_data['post_date'] = $meta['date'];
                $post_data['post_date_gmt'] = get_gmt_from_date($meta['date']);
            }
            // Author
            if (!empty($meta['author_id']) && absint($meta['author_id']) > 0) {
                $post_data['post_author'] = absint($meta['author_id']);
            }
        }

        // 1.8: keep what the post was (a revision of the content, the fields, the SEO meta) so
        // the update can be undone with /change-undo.
        $captured = SEMUST_Field_Post_Update::capture($post['post_id']);

        // SEO meta BEFORE wp_update_post: its save_post rebuilds Yoast's indexable, which Yoast
        // serves instead of post meta. Written after it (1.7), the page kept the old title.
        $seo_plugin = $this->apply_seo_meta($post['post_id'], $meta);

        $result = wp_update_post($post_data, true);

        if (is_wp_error($result)) {
            return new WP_Error(
                'semust_update_failed',
                $result->get_error_message(),
                ['status' => 500]
            );
        }

        // Apply taxonomy and extras
        $this->apply_post_extras($post['post_id'], $meta, false);
        SEMUST_SEO_Plugins::after_write($post['post_id']);

        // Clear cache
        SEMUST_Cache::purge_post($post['post_id']);

        $change_id = null;
        $after = SEMUST_Field_Post_Update::snapshot($post['post_id']);
        if (!SEMUST_Change_Journal::same($captured['value'], $after)) {
            $change_id = wp_generate_uuid4();
            SEMUST_Changes::journal_add($post['post_id'], SEMUST_Change_Journal::entry(
                $change_id, 'post_update', [], $captured['value'], $after, $captured['restore'], 'app', gmdate('c')));
        }

        $response = [
            'success' => true,
            'change_id' => $change_id,
            'post_id' => $post['post_id'],
            'action' => 'updated',
            'url' => get_permalink($post['post_id']),
            'featured_media' => $this->media->get_featured_image($post['post_id']),
            'message' => __('Post updated successfully', 'semust')
        ];

        if ($seo_plugin !== null) {
            $response['seo_plugin'] = $seo_plugin;
        }

        return rest_ensure_response($response);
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
                'locale' => get_locale(),
                'elementor_active' => defined('ELEMENTOR_VERSION'),
                'elementor_version' => defined('ELEMENTOR_VERSION') ? ELEMENTOR_VERSION : null,
                // Feature gate. The backend checks capabilities rather than
                // parsing version strings, so the rules can change in one place.
                // Read at call time, never from a connect-time snapshot (Oct 2026: a stale
                // copy locked 38 of 49 sites out of the heading fix).
                'capabilities' => array_merge(SEMUST_Headings::capabilities(), SEMUST_Links::capabilities(),
                                              ['change_journal', 'one_click_connect', 'sera_permissions', 'sera_panel', 'seo_config', 'link_fields', 'content_section', 'content_answer', 'indexing_fields', 'redirects', 'json_ld', 'site_settings', 'sera_edits', 'link_insert', 'author_profiles', 'articles']),
                // 1.8: what /change-apply can write here, and what the app key may write.
                'fields'              => SEMUST_Fields::supported(),
                'app_fields'          => SEMUST_Fields::APP_FIELDS,
                // Every active SEO plugin (1.7 stopped at the first), the one written to, and
                // whether it prints at all (Rank Math prints nothing until registration).
                'seo_plugins'         => SEMUST_SEO_Plugins::active(),
                'seo_plugin'          => SEMUST_SEO_Plugins::primary(),
                'seo_plugin_frontend' => SEMUST_SEO_Plugins::frontend(),
                'seo_plugin_conflict' => SEMUST_SEO_Plugins::conflict(),
                // 1.8.2 (Sera B10a): Rank Math's modules; the settings themselves are /seo-config.
                'seo_modules'         => SEMUST_SEO_Config::modules(),
                // 1.9 (Sera B11b): where a redirect Sera makes would live (redirection | rank_math | semust).
                'redirect_store'      => SEMUST_Redirects::store(),
                'caches'              => SEMUST_Cache::active(),
                'sera_mode'           => SEMUST_Sera::info(),
                // 1.8.1 (Sera B9a): what the permission screens in the app pick from.
                'post_types'          => SEMUST_Sera_Access::post_types(),
                'categories'          => self::term_names('category'),
                'tags'                => self::term_names('post_tag'),
            ]
        ]);
    }

    /** Up to 200 terms of a taxonomy as [{id, name}]. */
    private static function term_names($taxonomy) {
        $terms = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false, 'number' => 200, 'orderby' => 'count', 'order' => 'DESC']);
        $out = [];
        foreach (is_wp_error($terms) ? [] : $terms as $t) {
            $out[] = ['id' => (int) $t->term_id, 'name' => $t->name];
        }
        return $out;
    }

    /**
     * GET /list-posts - List posts with search support
     */
    public function list_posts($request) {
        $search = $request->get_param('search');
        $per_page = $request->get_param('per_page') ?: 50;
        $page = $request->get_param('page') ?: 1;
        $category = $request->get_param('category');
        $tag = $request->get_param('tag');
        $status = $request->get_param('status');

        // 1.8: any public post type (pages, products), default posts as before.
        $post_type = sanitize_key((string) $request->get_param('post_type'));
        if ($post_type === '' || !in_array($post_type, get_post_types(['public' => true], 'names'), true)) {
            $post_type = 'post';
        }

        $args = [
            'post_type'      => $post_type,
            'post_status'    => ['publish', 'draft', 'pending', 'private'],
            'posts_per_page' => $per_page,
            'paged'          => $page,
            'orderby'        => 'modified',
            'order'          => 'DESC',
        ];

        if (!empty($search)) {
            $args['s'] = sanitize_text_field($search);
        }

        // Filter by category
        if (!empty($category)) {
            $args['cat'] = absint($category);
        }

        // Filter by tag
        if (!empty($tag)) {
            $args['tag_id'] = absint($tag);
        }

        // Filter by status
        if (!empty($status)) {
            $allowed = ['publish', 'draft', 'pending', 'private', 'future'];
            if (in_array($status, $allowed, true)) {
                $args['post_status'] = $status;
            }
        }

        $query = new \WP_Query($args);
        $posts = [];

        foreach ($query->posts as $post) {
            $posts[] = [
                'id'       => $post->ID,
                'title'    => $post->post_title,
                'url'      => get_permalink($post->ID),
                'status'   => $post->post_status,
                'modified' => $post->post_modified,
            ];
        }

        return rest_ensure_response([
            'success' => true,
            'posts'   => $posts,
            'total'   => $query->found_posts,
            'pages'   => $query->max_num_pages,
        ]);
    }

    /**
     * Arguments for GET /post
     */
    /**
     * Apply categories, tags, featured image, and SEO meta to a post
     */
    private function apply_post_extras($post_id, $meta, $with_seo = true) {
        if (empty($meta)) return null;

        // Categories
        if (!empty($meta['categories']) && is_array($meta['categories'])) {
            wp_set_post_categories($post_id, $meta['categories']);
        }

        // Tags
        if (!empty($meta['tags']) && is_array($meta['tags'])) {
            wp_set_post_tags($post_id, $meta['tags']);
        }

        // Featured image
        if (isset($meta['featured_media'])) {
            if ($meta['featured_media'] === 0 || $meta['featured_media'] === null) {
                $this->media->remove_featured_image($post_id);
            } else {
                $featured_result = $this->media->set_featured_image($post_id, intval($meta['featured_media']));
                if (is_wp_error($featured_result)) {
                    error_log('SEMUST: Failed to set featured image: ' . $featured_result->get_error_message());
                } elseif (!empty($meta['featured_media_alt'])) {
                    // Only when the image has no alt yet: an alt is printed on every page that uses
                    // the image, so a set one is never overwritten.
                    $aid = intval($meta['featured_media']);
                    if ((string) get_post_meta($aid, '_wp_attachment_image_alt', true) === '') {
                        update_post_meta($aid, '_wp_attachment_image_alt', wp_slash($meta['featured_media_alt']));
                    }
                }
            }
        }

        return $with_seo ? $this->apply_seo_meta($post_id, $meta) : null;
    }

    /** SEO metadata. Returns the plugin name, '' if no plugin found, null when none was sent. */
    private function apply_seo_meta($post_id, $meta) {
        if (empty($meta) || (empty($meta['seo_title']) && empty($meta['seo_description']))) {
            return null;
        }
        return $this->posts->set_seo_meta($post_id, $meta['seo_title'] ?? '', $meta['seo_description'] ?? '');
    }

    /**
     * Args for /heading-locate.
     *
     * Note there is no array form and no batch parameter anywhere: one heading
     * per call is a product constraint, enforced at the API surface.
     */
    private function heading_locate_args() {
        return [
            'url' => [
                'required' => true,
                'type' => 'string',
                'sanitize_callback' => 'esc_url_raw',
                'description' => __('URL of the page containing the heading', 'semust')
            ],
            'text' => [
                'required' => true,
                'type' => 'string',
                'description' => __('Rendered text of the heading', 'semust')
            ],
            'current_level' => [
                'required' => true,
                'type' => 'integer',
                'sanitize_callback' => 'absint',
                'description' => __('Current heading level (1-6)', 'semust')
            ]
        ];
    }

    /** Args for /heading-apply — locate args plus the approved descriptor. */
    private function heading_apply_args() {
        return array_merge($this->heading_locate_args(), [
            'new_level' => [
                'required' => true,
                'type' => 'integer',
                'sanitize_callback' => 'absint',
                'description' => __('Target heading level (1-6)', 'semust')
            ],
            'source' => [
                'required' => false,
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'description' => __('Descriptor source returned by heading-locate', 'semust')
            ],
            'element_id' => [
                'required' => false,
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'description' => __('Elementor element id returned by heading-locate', 'semust')
            ],
            'field' => [
                'required' => false,
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'description' => __('Settings field returned by heading-locate', 'semust')
            ]
        ]);
    }

    /** Args for /link-locate and /link-apply. One link per call; there is no batch form. */
    private function link_args() {
        return [
            'url' => [
                'required' => true,
                'type' => 'string',
                'sanitize_callback' => 'esc_url_raw',
                'description' => __('URL of the page that gets the link', 'semust')
            ],
            'target_url' => [
                'required' => true,
                'type' => 'string',
                'sanitize_callback' => 'esc_url_raw',
                'description' => __('Page on this site the link points to', 'semust')
            ],
            'paragraph_text' => [
                'required' => true,
                'type' => 'string',
                'description' => __('Rendered text of the paragraph that holds the anchor', 'semust')
            ],
            'anchor_text' => [
                'required' => true,
                'type' => 'string',
                'description' => __('Text to turn into the link', 'semust')
            ],
            'source' => [
                'required' => false,
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'description' => __('Descriptor source returned by link-locate', 'semust')
            ]
        ];
    }

    /** Args for /link-undo. */
    private function link_undo_args() {
        return [
            'url' => [
                'required' => true,
                'type' => 'string',
                'sanitize_callback' => 'esc_url_raw',
                'description' => __('URL of the page that has the link', 'semust')
            ],
            'target_url' => [
                'required' => false,
                'type' => 'string',
                'sanitize_callback' => 'esc_url_raw',
                'description' => __('Target of the link to remove (newest SEMUST link to it)', 'semust')
            ],
            'change_id' => [
                'required' => false,
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'description' => __('change_id returned by link-apply', 'semust')
            ]
        ];
    }

    private function get_post_args() {
        return [
            'url' => [
                'required' => false,
                'type' => 'string',
                'sanitize_callback' => 'esc_url_raw',
                'description' => __('Post URL to fetch', 'semust')
            ],
            'post_id' => [
                'required' => false,
                'type' => 'integer',
                'sanitize_callback' => 'absint',
                'description' => __('Post ID to fetch', 'semust')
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
            ],
            'category' => [
                'required' => false,
                'type' => 'integer',
                'sanitize_callback' => 'absint',
                'description' => __('Filter by category ID', 'semust')
            ],
            'tag' => [
                'required' => false,
                'type' => 'integer',
                'sanitize_callback' => 'absint',
                'description' => __('Filter by tag ID', 'semust')
            ],
            'status' => [
                'required' => false,
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'description' => __('Filter by post status', 'semust')
            ],
            'post_type' => [
                'required' => false,
                'type' => 'string',
                'default' => 'post',
                'description' => __('Public post type to list (post, page, product…)', 'semust')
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
     * GET /tags - List WordPress tags
     */
    public function get_tags($request) {
        $per_page = $request->get_param('per_page') ?: 100;
        $hide_empty = (bool) $request->get_param('hide_empty');

        $tags = get_tags([
            'number'     => $per_page,
            'hide_empty' => $hide_empty,
            'orderby'    => 'name',
            'order'      => 'ASC',
        ]);

        if (is_wp_error($tags)) {
            $tags = [];
        }

        $result = array_map(function ($tag) {
            return [
                'id'    => $tag->term_id,
                'name'  => $tag->name,
                'slug'  => $tag->slug,
                'count' => $tag->count,
            ];
        }, $tags ?: []);

        return rest_ensure_response([
            'success' => true,
            'tags'    => array_values($result),
        ]);
    }

    /**
     * POST /webhooks - Register a webhook
     */
    public function register_webhook($request) {
        $callback_url = $request->get_param('callback_url');
        $events = $request->get_param('events') ?: ['post_created', 'post_updated', 'post_deleted'];

        // Validate events
        $allowed_events = ['post_created', 'post_updated', 'post_deleted'];
        $events = array_intersect($events, $allowed_events);

        $webhooks = get_option('semust_webhooks', []);

        // Remove existing webhook with same URL (update)
        $webhooks = array_filter($webhooks, function ($wh) use ($callback_url) {
            return $wh['callback_url'] !== $callback_url;
        });

        $webhooks[] = [
            'callback_url' => $callback_url,
            'events'       => array_values($events),
            'created_at'   => current_time('mysql', true),
        ];

        update_option('semust_webhooks', array_values($webhooks));

        return rest_ensure_response([
            'success' => true,
            'message' => __('Webhook registered successfully', 'semust'),
            'webhook' => end($webhooks),
        ]);
    }

    /**
     * DELETE /webhooks - Remove a webhook
     */
    public function remove_webhook($request) {
        $callback_url = $request->get_param('callback_url');
        $webhooks = get_option('semust_webhooks', []);

        $webhooks = array_filter($webhooks, function ($wh) use ($callback_url) {
            return $wh['callback_url'] !== $callback_url;
        });

        update_option('semust_webhooks', array_values($webhooks));

        return rest_ensure_response([
            'success' => true,
            'message' => __('Webhook removed successfully', 'semust'),
        ]);
    }

    /**
     * GET /webhooks - List registered webhooks
     */
    public function list_webhooks($request) {
        $webhooks = get_option('semust_webhooks', []);

        return rest_ensure_response([
            'success'  => true,
            'webhooks' => $webhooks,
        ]);
    }

    /**
     * GET /categories - List WordPress categories
     */
    public function get_categories($request) {
        $per_page = $request->get_param('per_page') ?: 100;
        $hide_empty = (bool) $request->get_param('hide_empty');

        $categories = get_categories([
            'number'     => $per_page,
            'hide_empty' => $hide_empty,
            'orderby'    => 'name',
            'order'      => 'ASC',
        ]);

        $result = array_map(function ($cat) {
            return [
                'id'     => $cat->term_id,
                'name'   => $cat->name,
                'slug'   => $cat->slug,
                'parent' => $cat->parent,
                'count'  => $cat->count,
            ];
        }, $categories);

        return rest_ensure_response([
            'success'    => true,
            'categories' => array_values($result),
        ]);
    }

    /**
     * GET /authors - List WordPress users who can edit posts
     */
    public function list_authors($request) {
        $users = get_users([
            'capability' => ['edit_posts'],
            'orderby'    => 'display_name',
            'order'      => 'ASC',
        ]);

        $authors = [];
        foreach ($users as $user) {
            $authors[] = [
                'id'           => (int) $user->ID,
                'display_name' => $user->display_name,
                'email'        => $user->user_email,
                'login'        => $user->user_login,
                'avatar'       => get_avatar_url($user->ID, ['size' => 48]),
            ];
        }

        return rest_ensure_response([
            'success' => true,
            'authors' => $authors,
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
