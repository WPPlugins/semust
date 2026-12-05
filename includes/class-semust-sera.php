<?php
/**
 * Sera mode on this site (Sera plan 02 "Sera mode", part B2): the switch, the Sera key, the
 * daily cap and the permission callbacks of semust/v1/sera/*. The rules are SEMUST_Sera_Gate.
 *
 * The switch is turned on ONLY by enable_by_site_admin(), called from wp-admin form handlers
 * after their nonce and manage_options checks. No REST route turns it on: Semust can only turn
 * it off (/sera/disable), and a new Sera key always turns it off. SeraModeSourceTest scans the
 * source to keep it that way.
 */
class SEMUST_Sera {

    const MODE      = 'semust_sera_mode';
    const KEY_HASH  = 'semust_sera_key_hash';
    const KEY_LAST4 = 'semust_sera_key_last4';
    const CAP       = 'semust_sera_daily_cap';
    const TODAY     = 'semust_sera_today';
    const HEADER    = 'X-SEMUST-Sera-Key';

    public static function enabled() {
        return get_option(self::MODE, 'off') === 'on';
    }

    public static function has_key() {
        return (string) get_option(self::KEY_HASH, '') !== '';
    }

    /** The site's own cap (10-200), or Semust's when it is smaller (plan 28 §5). */
    public static function daily_cap() {
        return SEMUST_Sera_Permissions::cap(self::site_cap(), SEMUST_Sera_Access::get());
    }

    public static function site_cap() {
        return SEMUST_Sera_Gate::clamp_cap(get_option(self::CAP, SEMUST_Sera_Gate::DEFAULT_CAP));
    }

    /**
     * The site-local day: the cap starts again at the site's midnight, not UTC's. wp_date() is
     * WordPress 5.3+ and the plugin still runs on 5.0 (where /info calls this too).
     */
    public static function today() {
        return function_exists('wp_date') ? wp_date('Y-m-d') : date_i18n('Y-m-d');
    }

    public static function today_count() {
        return SEMUST_Sera_Gate::count_today(get_option(self::TODAY, []), self::today());
    }

    public static function info() {
        return [
            'has_key'     => self::has_key(),
            'enabled'     => self::enabled(),
            'daily_cap'   => self::daily_cap(),
            'site_cap'    => self::site_cap(),
            'today_count' => self::today_count(),
            'permissions' => SEMUST_Sera_Access::info(),
        ];
    }

    /** The only way Sera mode turns on: a site admin in wp-admin (callers check the nonce). */
    public static function enable_by_site_admin() {
        if (!is_admin() || !current_user_can('manage_options') || !self::has_key()) {
            return false;
        }
        update_option(self::MODE, 'on');
        return true;
    }

    public static function disable() {
        update_option(self::MODE, 'off');
    }

    /**
     * Store a new Sera key (only its hash) and turn the switch off: someone holding the app key
     * can't swap in their own Sera key and keep writing; the worst they can do is stop Sera.
     */
    public static function set_key($key) {
        update_option(self::KEY_HASH, SEMUST_Sera_Gate::hash_key($key), false);
        update_option(self::KEY_LAST4, SEMUST_Connect_State::last4($key), false);
        update_option(self::MODE, 'off');
    }

    public static function over_cap() {
        return SEMUST_Sera_Gate::over_cap(get_option(self::TODAY, []), self::today(), self::daily_cap());
    }

    public static function count_write() {
        update_option(self::TODAY, SEMUST_Sera_Gate::bump(get_option(self::TODAY, []), self::today()), false);
    }

    public static function transport_ok() {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with a constant only
        $forwarded = isset($_SERVER['HTTP_X_FORWARDED_PROTO']) ? (string) wp_unslash($_SERVER['HTTP_X_FORWARDED_PROTO']) : '';
        return SEMUST_Sera_Gate::transport_ok(is_ssl(), (string) wp_parse_url(home_url(), PHP_URL_HOST), $forwarded);
    }

    // --------------------------------------------------------------------- permission callbacks

    /** Sera's routes: HTTPS → Sera key → switch on → rate limit. */
    public static function permission($request) {
        $key = (string) $request->get_header(self::HEADER);
        $deny = SEMUST_Sera_Gate::check(self::transport_ok(), SEMUST_Sera_Gate::key_ok($key, get_option(self::KEY_HASH, '')), self::enabled());
        return $deny ? self::error($deny['code'], $deny['status']) : self::rate($key);
    }

    /** /sera/disable: the Sera key or the app key, whatever the switch says. Stopping must always work. */
    public static function permission_disable($request) {
        if (!self::transport_ok()) {
            return self::error('https_required', 403);
        }
        $key = (string) $request->get_header(self::HEADER);
        if ($key !== '') {
            return SEMUST_Sera_Gate::key_ok($key, get_option(self::KEY_HASH, '')) ? self::rate($key) : self::error('sera_key_invalid', 401);
        }
        return SEMUST_Core::instance()->auth->verify_request($request);
    }

    /** /sera/key: the backend (app key) delivers a new Sera key, over HTTPS. */
    public static function permission_key($request) {
        return self::transport_ok() ? SEMUST_Core::instance()->auth->verify_request($request) : self::error('https_required', 403);
    }

    private static function rate($key) {
        $transient = 'semust_rate_limit_' . md5($key);
        $hit = SEMUST_Rate_Window::hit(get_transient($transient), time());
        if (!$hit['allowed']) {
            return self::error('rate_limit', 429);
        }
        set_transient($transient, $hit['state'], $hit['ttl']);
        return true;
    }

    // ----------------------------------------------------------------------------- REST handlers

    public static function rest_disable($request) {
        self::disable();
        return rest_ensure_response(['success' => true, 'sera_mode' => self::info()]);
    }

    public static function rest_key($request) {
        $params = $request->get_json_params();
        $key = is_array($params) && isset($params['key']) ? (string) $params['key'] : '';
        if (!SEMUST_Connect_State::valid_sera_key($key)) {
            return self::error('invalid_key', 400);
        }
        self::set_key($key);
        return rest_ensure_response(['success' => true, 'sera_mode' => self::info()]);
    }

    public static function error($code, $status) {
        $messages = [
            'https_required'   => __('HTTPS is required for API requests', 'semust'),
            'sera_key_invalid' => __('Invalid Sera key.', 'semust'),
            'sera_mode_off'    => __('Sera mode is off on this site. A site admin turns it on in wp-admin → SEMUST.', 'semust'),
            'sera_daily_cap'   => __('Sera reached today\'s change limit on this site.', 'semust'),
            'rate_limit'       => __('Rate limit exceeded. Maximum 100 requests per minute.', 'semust'),
            'invalid_key'      => __('The key has the wrong format.', 'semust'),
        ];
        return new WP_Error('semust_' . $code, isset($messages[$code]) ? $messages[$code] : $code, ['status' => $status]);
    }
}
