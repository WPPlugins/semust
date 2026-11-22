<?php
/**
 * Sera mode's rules: pure, unit tested without WordPress (Sera plan 02 "Sera mode", part B2).
 *
 * WHY. Today one app key opens every plugin route. If Sera's automatic writes opened with that
 * same key, any leak of it (a database dump, a backend bug, a hacked site) would hand over Sera's
 * write power on every connected site. Sera writes need a separate key that the plugin keeps only
 * as a sha256 hash, and a switch that only the site admin can turn on in wp-admin.
 *
 * Order of the checks on Sera routes: transport → Sera key → switch. The daily cap is checked by
 * writes only, so undo always works.
 */
class SEMUST_Sera_Gate {

    const DEFAULT_CAP = 50;
    const MIN_CAP     = 10;
    const MAX_CAP     = 200;

    /**
     * Is the request on HTTPS? $forwarded_proto is X-Forwarded-Proto: sites behind Cloudflare's
     * flexible SSL or a proxy see plain HTTP at PHP while the public URL (the only one the backend
     * calls) is HTTPS. The header can be forged, but the check only guards against the caller
     * sending the key in clear text, and the caller is the one choosing the URL.
     * localhost / 127.0.0.1 is the WordPress lab: no public site can have that host.
     */
    public static function transport_ok($is_ssl, $home_host, $forwarded_proto) {
        if ($is_ssl) {
            return true;
        }
        $proto = strtolower(trim(explode(',', (string) $forwarded_proto)[0]));
        if ($proto === 'https') {
            return true;
        }
        return in_array(strtolower((string) $home_host), ['localhost', '127.0.0.1'], true);
    }

    /** The key is random (32 bytes), so a plain sha256 is enough, as for MCP keys. */
    public static function hash_key($key) {
        return hash('sha256', (string) $key);
    }

    public static function key_ok($provided, $stored_hash) {
        return is_string($provided) && $provided !== '' && is_string($stored_hash) && $stored_hash !== ''
            && hash_equals($stored_hash, self::hash_key($provided));
    }

    /**
     * @return array|null null when the request may pass, else ['code' => …, 'status' => …]
     */
    public static function check($transport_ok, $key_ok, $mode_on) {
        if (!$transport_ok) {
            return ['code' => 'https_required', 'status' => 403];
        }
        if (!$key_ok) {
            return ['code' => 'sera_key_invalid', 'status' => 401];
        }
        if (!$mode_on) {
            return ['code' => 'sera_mode_off', 'status' => 403];
        }
        return null;
    }

    public static function clamp_cap($value) {
        $value = (int) $value;
        if ($value <= 0) {
            return self::DEFAULT_CAP;
        }
        return max(self::MIN_CAP, min(self::MAX_CAP, $value));
    }

    /** Writes counted today; the counter starts again on a new site-local day. */
    public static function count_today($state, $today) {
        return is_array($state) && isset($state['date'], $state['count']) && $state['date'] === $today ? (int) $state['count'] : 0;
    }

    public static function over_cap($state, $today, $cap) {
        return self::count_today($state, $today) >= (int) $cap;
    }

    public static function bump($state, $today) {
        return ['date' => (string) $today, 'count' => self::count_today($state, $today) + 1];
    }
}
