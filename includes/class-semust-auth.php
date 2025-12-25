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

        // Set current user to admin after successful API key auth
        // This is needed for current_user_can() checks in update operations
        $admins = get_users(['role' => 'administrator', 'number' => 1]);
        if (!empty($admins)) {
            wp_set_current_user($admins[0]->ID);
        }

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
