<?php
/**
 * Authentication handler
 */
class SEMUST_Auth {
    const HEADER_KEY = 'X-SEMUST-Key';

    /**
     * Two ways a site holds its app key (1.8):
     *  - the copy-pasted key, plain in semust_api_key (as since 1.0);
     *  - one-click connect: only sha256 in semust_api_key_hash + the last 4 characters, so a
     *    database dump of the site leaks nothing usable.
     * Saving a new copy-pasted key drops the connect hash, so exactly one key works at a time.
     */
    public function __construct() {
        add_action('add_option_semust_api_key', [$this, 'on_plain_key_saved'], 10, 2);
        add_action('update_option_semust_api_key', [$this, 'on_plain_key_saved'], 10, 2);
    }

    public function on_plain_key_saved($a, $value) {
        if (is_string($value) && $value !== '') {
            delete_option('semust_api_key_hash');
            delete_option('semust_api_key_last4');
        }
    }

    /**
     * Verify API key from request
     */
    public function verify_request($request) {
        // Enforce HTTPS in production
        if (!is_ssl() && !defined('WP_DEBUG')) {
            return new WP_Error(
                'semust_https_required',
                __('HTTPS is required for API requests', 'semust'),
                ['status' => 403]
            );
        }

        if (!$this->is_configured()) {
            return new WP_Error(
                'semust_not_configured',
                __('SEMUST API key not configured', 'semust'),
                ['status' => 403]
            );
        }

        $provided_key = $request->get_header(self::HEADER_KEY);

        if (empty($provided_key)) {
            return new WP_Error(
                'semust_missing_key',
                __('API key required', 'semust'),
                ['status' => 401]
            );
        }

        if (!$this->validate_key($provided_key)) {
            return new WP_Error(
                'semust_invalid_key',
                __('Invalid API key', 'semust'),
                ['status' => 401]
            );
        }

        // Rate limiting: 100 requests per fixed 60 s window per key (see SEMUST_Rate_Window
        // for why the window must not be re-armed on every request).
        $transient_key = 'semust_rate_limit_' . md5($provided_key);
        $hit = SEMUST_Rate_Window::hit(get_transient($transient_key), time());
        if (!$hit['allowed']) {
            return new WP_Error(
                'semust_rate_limit',
                __('Rate limit exceeded. Maximum 100 requests per minute.', 'semust'),
                ['status' => 429]
            );
        }
        set_transient($transient_key, $hit['state'], $hit['ttl']);

        // API key authentication successful
        // Note: We don't set current user to avoid privilege escalation
        // API key represents site-level authorization
        return true;
    }

    /**
     * Get stored API key
     */
    public function get_api_key() {
        return get_option('semust_api_key', '');
    }

    /**
     * Validate API key (timing-safe): the plain copy-pasted key, or the hash one-click connect left.
     */
    private function validate_key($provided) {
        $plain = (string) get_option('semust_api_key', '');
        if ($plain !== '' && hash_equals($plain, (string) $provided)) {
            return true;
        }
        $hash = (string) get_option('semust_api_key_hash', '');
        return $hash !== '' && hash_equals($hash, hash('sha256', (string) $provided));
    }

    /**
     * Check if plugin is configured
     */
    public function is_configured() {
        return $this->get_api_key() !== '' || (string) get_option('semust_api_key_hash', '') !== '';
    }

    /** "…abcd" for display, whichever way the key is held. */
    public function key_last4() {
        $plain = $this->get_api_key();
        return $plain !== '' ? substr($plain, -4) : (string) get_option('semust_api_key_last4', '');
    }

    /**
     * The HMAC secret of outgoing webhooks: the plain key, or its sha256 when only that is kept
     * (the receiver hashes the key it holds). Nothing in the backend registers webhooks today.
     */
    public function webhook_secret() {
        $plain = $this->get_api_key();
        return $plain !== '' ? $plain : (string) get_option('semust_api_key_hash', '');
    }
}
