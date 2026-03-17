<?php
/**
 * Authentication handler
 */
class SEMUST_Auth {
    const HEADER_KEY = 'X-SEMUST-Key';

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

        $stored_key = $this->get_api_key();

        if (empty($stored_key)) {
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

        if (!$this->validate_key($provided_key, $stored_key)) {
            return new WP_Error(
                'semust_invalid_key',
                __('Invalid API key', 'semust'),
                ['status' => 401]
            );
        }

        // Rate limiting check
        $key_hash = md5($provided_key);
        $transient_key = 'semust_rate_limit_' . $key_hash;
        $requests = get_transient($transient_key);

        if ($requests === false) {
            $requests = 0;
        }

        // Limit: 100 requests per minute
        if ($requests >= 100) {
            return new WP_Error(
                'semust_rate_limit',
                __('Rate limit exceeded. Maximum 100 requests per minute.', 'semust'),
                ['status' => 429]
            );
        }

        // Increment request counter
        set_transient($transient_key, $requests + 1, 60);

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
     * Validate API key (timing-safe)
     */
    private function validate_key($provided, $stored) {
        return hash_equals($stored, $provided);
    }

    /**
     * Check if plugin is configured
     */
    public function is_configured() {
        return !empty($this->get_api_key());
    }
}
