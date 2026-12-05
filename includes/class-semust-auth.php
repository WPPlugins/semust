<?php
/**
 * Authentication handler
 */
class SEMUST_Auth {
    const HEADER_KEY = 'X-SEMUST-Key';

    /**
     * The app key is kept only as its sha256 (semust_api_key_hash) and last 4 characters, so a
     * database dump of the site leaks nothing usable. One-click connect has done so since 1.8; since
     * 1.9 a copy-pasted key is hashed the moment it is saved, and one an older version left in plain
     * text is hashed on the first request after the update. The keys are random (swp_…), so a plain
     * sha256 is enough, as for the Sera key. Exactly one key works at a time.
     */
    public function __construct() {
        add_action('add_option_semust_api_key', [$this, 'on_plain_key_saved'], 10, 2);
        add_action('update_option_semust_api_key', [$this, 'on_plain_key_saved'], 10, 2);
        $this->on_plain_key_saved('', get_option('semust_api_key', ''));
    }

    public function on_plain_key_saved($a, $value) {
        if (is_string($value) && $value !== '') {
            update_option('semust_api_key_hash', hash('sha256', $value), false);
            update_option('semust_api_key_last4', substr($value, -4), false);
            delete_option('semust_api_key');
        }
    }

    /** Disconnect: whichever way the key was kept. */
    public function forget_key() {
        foreach (['semust_api_key', 'semust_api_key_hash', 'semust_api_key_last4'] as $o) {
            delete_option($o);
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

    /** Timing-safe. */
    private function validate_key($provided) {
        $hash = (string) get_option('semust_api_key_hash', '');
        return $hash !== '' && hash_equals($hash, hash('sha256', (string) $provided));
    }

    /**
     * Check if plugin is configured
     */
    public function is_configured() {
        return (string) get_option('semust_api_key_hash', '') !== '';
    }

    /** "…abcd" for display. */
    public function key_last4() {
        return (string) get_option('semust_api_key_last4', '');
    }

    /**
     * The HMAC secret of outgoing webhooks: the key's sha256 (the receiver hashes the key it holds).
     * Nothing in the backend registers webhooks; Sera pulls instead (SEMUST_Sera_Edits).
     */
    public function webhook_secret() {
        return (string) get_option('semust_api_key_hash', '');
    }
}
