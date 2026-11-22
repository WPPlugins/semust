<?php
/**
 * One-click connect's state rules: pure, unit tested without WordPress (Sera plan 02, part B2).
 *
 * WHY. On 2026-11-18 only 15 of 160 paid WordPress sites had the plugin connected: copying a key
 * from Semust into wp-admin loses people. "Semust hesabımla bağlan" sends the admin to the app with
 * a random state; the backend then calls /connect/complete with that state and the keys. The plugin
 * still makes no outbound call. The state is the only credential of /connect/complete, so it is
 * 32 random bytes, kept here only as a hash, valid for 15 minutes, used once, and dropped after
 * MAX_FAILURES wrong guesses.
 */
class SEMUST_Connect_State {

    const TTL          = 900;
    const MAX_FAILURES = 5;

    public static function pending($state, $user_id, $now) {
        return ['hash' => hash('sha256', (string) $state), 'user' => (int) $user_id, 'created' => (int) $now, 'failures' => 0];
    }

    /**
     * @param mixed $pending What the transient held (false when there is none).
     * @return array ['ok' => true] | ['ok' => false, 'code', 'status', 'pending' => array|null (what to keep; null = delete)]
     */
    public static function check($pending, $provided, $now) {
        if (!is_array($pending) || !isset($pending['hash'], $pending['created']) || $now - (int) $pending['created'] > self::TTL) {
            return ['ok' => false, 'code' => 'no_pending_connect', 'status' => 404, 'pending' => null];
        }
        if (!is_string($provided) || !preg_match('/^[0-9a-f]{64}$/', $provided) || !hash_equals($pending['hash'], hash('sha256', $provided))) {
            $pending['failures'] = (int) (isset($pending['failures']) ? $pending['failures'] : 0) + 1;
            return ['ok' => false, 'code' => 'connect_state_invalid', 'status' => 403,
                    'pending' => $pending['failures'] >= self::MAX_FAILURES ? null : $pending];
        }
        return ['ok' => true];
    }

    /** Per-project app keys are random; 32+ URL-safe characters. */
    public static function valid_app_key($key) {
        return is_string($key) && preg_match('/^[A-Za-z0-9_\-]{32,128}$/', $key) === 1;
    }

    /** Sera keys carry the sera_ prefix, so one can never be mistaken for the other in a log. */
    public static function valid_sera_key($key) {
        return is_string($key) && preg_match('/^sera_[A-Za-z0-9_\-]{27,123}$/', $key) === 1;
    }

    public static function last4($key) {
        return substr((string) $key, -4);
    }
}
