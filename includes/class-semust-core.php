<?php
/**
 * Core plugin class - singleton pattern
 */
class SEMUST_Core {
    private static $instance = null;

    public $api;
    public $auth;
    public $posts;
    public $media;
    public $llms;
    public $headings;
    public $admin;

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->load_dependencies();
        $this->init_hooks();
    }

    private function load_dependencies() {
        $this->auth = new SEMUST_Auth();
        $this->posts = new SEMUST_Posts();
        $this->media = new SEMUST_Media();
        $this->llms = new SEMUST_Llms();
        $this->headings = new SEMUST_Headings($this->posts);
        $this->api = new SEMUST_Api($this->auth, $this->posts, $this->media, $this->headings);

        if (is_admin()) {
            $this->admin = new SEMUST_Admin();
        }
    }

    private function init_hooks() {
        add_action('rest_api_init', [$this->api, 'register_routes']);
        // 1.8: the change journal (/resolve, /change-apply, /change-undo, /changes, both
        // namespaces), Sera mode and one-click connect.
        add_action('rest_api_init', ['SEMUST_Changes', 'register_routes']);
        add_action('rest_api_init', ['SEMUST_Connect', 'register_routes']);
        add_action('rest_api_init', ['SEMUST_Sera_Access', 'register_routes']);
        add_action('rest_api_init', ['SEMUST_Sera_Panel', 'register_routes']);
        SEMUST_Connect::init();
        SEMUST_Sera_Access::init();
        SEMUST_Sera_Panel::init();
        SEMUST_SEO_Plugins::init();
        SEMUST_Site_Settings::init(); // B11d
        SEMUST_Sera_Edits::init();
        SEMUST_Schema::init(); // B11c: structured data from WordPress data
        SEMUST_Redirects::init(); // 1.9 (Sera B11b): redirects for addresses that are gone
        add_filter('hello_elementor_description_meta_tag', ['SEMUST_Field_Article', 'theme_description']);

        // Webhook hooks — fire on post changes
        add_action('save_post', [$this, 'on_post_saved'], 20, 3);
        add_action('before_delete_post', [$this, 'on_post_deleted'], 10, 1);
    }

    /**
     * Fire webhooks when a post is saved (created or updated)
     */
    public function on_post_saved($post_id, $post, $update) {
        // Skip revisions, autosaves, and non-post types
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;
        if (!in_array($post->post_type, ['post', 'page'], true)) return;

        $event = $update ? 'post_updated' : 'post_created';
        $this->fire_webhooks($event, [
            'post_id'  => $post_id,
            'title'    => $post->post_title,
            'url'      => get_permalink($post_id),
            'status'   => $post->post_status,
            'modified' => $post->post_modified,
        ]);

        // Invalidate llms.txt cache if feature is enabled
        if ($this->llms && $this->llms->is_enabled()) {
            $settings = $this->llms->get_settings();
            $llms_post_types = $settings['llms_post_types'] ?? ['post', 'page'];
            if (in_array($post->post_type, $llms_post_types, true)) {
                $this->llms->invalidate_cache();
            }
        }
    }

    /**
     * Fire webhooks when a post is deleted
     */
    public function on_post_deleted($post_id) {
        $post = get_post($post_id);
        if (!$post || !in_array($post->post_type, ['post', 'page'], true)) return;

        $this->fire_webhooks('post_deleted', [
            'post_id' => $post_id,
            'title'   => $post->post_title,
            'url'     => get_permalink($post_id),
        ]);

        // Invalidate llms.txt cache if feature is enabled
        if ($this->llms && $this->llms->is_enabled()) {
            $settings = $this->llms->get_settings();
            $llms_post_types = $settings['llms_post_types'] ?? ['post', 'page'];
            if (in_array($post->post_type, $llms_post_types, true)) {
                $this->llms->invalidate_cache();
            }
        }
    }

    /**
     * Fire registered webhooks for an event
     */
    private function fire_webhooks($event, $payload) {
        $webhooks = get_option('semust_webhooks', []);
        if (empty($webhooks) || !is_array($webhooks)) return;

        $api_key = $this->auth->webhook_secret();

        foreach ($webhooks as $webhook) {
            if (empty($webhook['callback_url'])) continue;
            if (!empty($webhook['events']) && !in_array($event, $webhook['events'], true)) continue;

            // Fire async via wp_remote_post (non-blocking)
            $body = wp_json_encode([
                'event'     => $event,
                'timestamp' => current_time('mysql', true),
                'data'      => $payload,
            ]);

            $signature = hash_hmac('sha256', $body, $api_key);

            wp_remote_post($webhook['callback_url'], [
                'timeout'   => 5,
                'blocking'  => false,
                'headers'   => [
                    'Content-Type'       => 'application/json',
                    'X-SEMUST-Signature' => $signature,
                    'X-SEMUST-Event'     => $event,
                ],
                'body' => $body,
            ]);
        }
    }

    // Prevent cloning and unserialization
    private function __clone() {}
    public function __wakeup() {
        throw new Exception("Cannot unserialize singleton");
    }
}
