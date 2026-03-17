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
        $this->api = new SEMUST_Api($this->auth, $this->posts, $this->media);

        if (is_admin()) {
            $this->admin = new SEMUST_Admin();
        }
    }

    private function init_hooks() {
        add_action('rest_api_init', [$this->api, 'register_routes']);
    }

    // Prevent cloning and unserialization
    private function __clone() {}
    public function __wakeup() {
        throw new Exception("Cannot unserialize singleton");
    }
}
