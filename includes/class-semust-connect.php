<?php
/**
 * One-click connect, plugin side (Sera plan 02 "Semust hesabımla bağlan", part B2), and the
 * minimal Sera box on the settings page (the full panel is part B9).
 *
 * 1. wp-admin → SEMUST → "Semust hesabımla bağlan" (manage_options + nonce): a 32-byte state is
 *    kept 15 minutes (hashed) and the browser goes to app.semust.com with site, state and return.
 * 2. The backend calls POST /connect/complete {state, app_key, sera_key?}. The plugin still makes
 *    no outbound call. Only sha256 hashes of the keys are stored (+ the last 4 characters); the
 *    old copy-pasted key stops working.
 * 3. Back in wp-admin the admin sees "Bağlandı ✓" and one form: "Sera bu sitede değişiklik
 *    yapabilsin" (shown when a Sera key arrived) and "Semust eklentisini otomatik güncelle"
 *    (ticked by default; hidden when the site disables plugin auto-updates).
 * The copy-paste key field stays for hosts the backend can't reach.
 */
class SEMUST_Connect {

    const PENDING = 'semust_connect_pending';
    const CONSENT = 'semust_connect_consent';

    public static function init() {
        add_action('admin_post_semust_connect_start', [__CLASS__, 'start']);
        add_action('admin_post_semust_connect_finish', [__CLASS__, 'finish']);
        add_action('admin_post_semust_sera_settings', [__CLASS__, 'sera_settings']);
    }

    public static function register_routes() {
        register_rest_route('semust/v1', '/connect/complete', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [__CLASS__, 'complete'],
            // The state in the body is this route's credential, checked in complete().
            'permission_callback' => '__return_true',
        ]);
    }

    public static function app_url() {
        $base = defined('SEMUST_APP_URL') ? rtrim((string) SEMUST_APP_URL, '/') : 'https://app.semust.com';
        return $base . '/connect/wordpress';
    }

    public static function settings_url($args = []) {
        return add_query_arg($args, admin_url('admin.php?page=semust'));
    }

    // -------------------------------------------------------------------------- 1. start (wp-admin)

    public static function start() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'semust'), 403);
        }
        check_admin_referer('semust_connect_start');
        $state = bin2hex(random_bytes(32));
        set_transient(self::PENDING, SEMUST_Connect_State::pending($state, get_current_user_id(), time()), SEMUST_Connect_State::TTL);

        $url = add_query_arg([
            'site'   => rawurlencode(home_url()),
            'state'  => $state,
            'return' => rawurlencode(self::settings_url(['connected' => '1'])),
        ], self::app_url());
        $host = wp_parse_url(self::app_url(), PHP_URL_HOST);
        add_filter('allowed_redirect_hosts', function ($hosts) use ($host) {
            $hosts[] = $host;
            return $hosts;
        });
        wp_safe_redirect($url);
        exit;
    }

    // ------------------------------------------------------------------------ 2. complete (REST)

    public static function complete($request) {
        if (!SEMUST_Sera::transport_ok()) {
            return SEMUST_Sera::error('https_required', 403);
        }
        $b = $request->get_json_params();
        $b = is_array($b) ? $b : [];
        $pending = get_transient(self::PENDING);
        $check = SEMUST_Connect_State::check($pending, isset($b['state']) ? (string) $b['state'] : '', time());
        if (!$check['ok']) {
            if ($check['pending'] === null) {
                delete_transient(self::PENDING);
            } else {
                $left = SEMUST_Connect_State::TTL - (time() - (int) $check['pending']['created']);
                set_transient(self::PENDING, $check['pending'], max(1, $left));
            }
            return new WP_Error('semust_' . $check['code'],
                $check['code'] === 'no_pending_connect' ? __('No connection is waiting on this site. Start it again in wp-admin.', 'semust')
                                                         : __('The connection state does not match.', 'semust'),
                ['status' => $check['status']]);
        }

        $app = isset($b['app_key']) ? (string) $b['app_key'] : '';
        $sera = isset($b['sera_key']) ? (string) $b['sera_key'] : '';
        if (!SEMUST_Connect_State::valid_app_key($app) || ($sera !== '' && (!SEMUST_Connect_State::valid_sera_key($sera) || hash_equals($app, $sera)))) {
            return new WP_Error('semust_invalid_key', __('The key has the wrong format.', 'semust'), ['status' => 400]);
        }

        delete_transient(self::PENDING); // single use
        update_option('semust_api_key_hash', hash('sha256', $app), false);
        update_option('semust_api_key_last4', SEMUST_Connect_State::last4($app), false);
        delete_option('semust_api_key'); // the copy-pasted key stops working
        if ($sera !== '') {
            SEMUST_Sera::set_key($sera);
        }
        update_option(self::CONSENT, ['has_sera' => $sera !== '', 'at' => time(), 'user' => (int) $pending['user']], false);
        update_option('semust_wizard_completed', true);

        return rest_ensure_response(['success' => true, 'plugin_version' => SEMUST_VERSION, 'sera_mode' => SEMUST_Sera::info()]);
    }

    // ------------------------------------------------------------------------ 3. finish (wp-admin)

    public static function finish() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'semust'), 403);
        }
        check_admin_referer('semust_connect_finish');
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked by check_admin_referer above
        if (!empty($_POST['semust_sera_mode']) && SEMUST_Sera::enable_by_site_admin()) {
            SEMUST_Sera_Access::apply_consent_preset('');
        }
        if (!empty($_POST['semust_auto_update']) && self::auto_updates_allowed()) {
            self::enable_auto_update();
        }
        // phpcs:enable
        delete_option(self::CONSENT);
        wp_safe_redirect(self::settings_url(['saved' => '1']));
        exit;
    }

    /** The Sera box on the settings page: switch, daily cap, stop. */
    public static function sera_settings() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'semust'), 403);
        }
        check_admin_referer('semust_sera_settings');
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked by check_admin_referer above
        if (isset($_POST['semust_sera_daily_cap'])) {
            update_option(SEMUST_Sera::CAP, SEMUST_Sera_Gate::clamp_cap(absint($_POST['semust_sera_daily_cap'])));
        }
        if (!empty($_POST['semust_sera_mode']) && empty($_POST['semust_sera_stop'])) {
            $was_on = SEMUST_Sera::enabled();
            if (SEMUST_Sera::enable_by_site_admin() && !$was_on) {
                // The first switch-on applies the preset the admin picked (plan 28 §6).
                $preset = isset($_POST['semust_sera_preset']) ? sanitize_key(wp_unslash($_POST['semust_sera_preset'])) : '';
                SEMUST_Sera_Access::apply_consent_preset($preset);
            }
        } else {
            SEMUST_Sera::disable();
        }
        // The Sera overview's "Sera'ya izin ver" posts here too and wants to come back (B9b).
        $back = !empty($_POST['_semust_back']) ? esc_url_raw(wp_unslash($_POST['_semust_back'])) : '';
        // phpcs:enable
        wp_safe_redirect($back !== '' && strpos($back, admin_url()) === 0 ? add_query_arg(['saved' => '1'], $back) : self::settings_url(['saved' => '1']));
        exit;
    }

    public static function auto_updates_allowed() {
        return function_exists('wp_is_auto_update_enabled_for_type') && wp_is_auto_update_enabled_for_type('plugin');
    }

    /** Exactly what the "Enable auto-updates" link on the Plugins screen does. */
    private static function enable_auto_update() {
        $base = plugin_basename(SEMUST_PLUGIN_FILE);
        $list = (array) get_site_option('auto_update_plugins', []);
        if (!in_array($base, $list, true)) {
            $list[] = $base;
            update_site_option('auto_update_plugins', $list);
        }
    }

    // --------------------------------------------------------------------------- settings cards

    /** Connect button, the post-connect consent form, and the Sera box. Printed by settings-page.php. */
    public static function render_cards() {
        $auth = SEMUST_Core::instance()->auth;
        $consent = get_option(self::CONSENT);
        ?>
        <div class="semust-card" id="semust-connect-card">
            <h2><?php esc_html_e('Connect with your SEMUST account', 'semust'); ?></h2>
            <?php if (is_array($consent)) : ?>
                <div class="semust-status semust-status--connected"><?php esc_html_e('Connected ✓', 'semust'); ?></div>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="semust-connect-finish" style="margin-top:16px">
                    <input type="hidden" name="action" value="semust_connect_finish" />
                    <?php wp_nonce_field('semust_connect_finish'); ?>
                    <?php if (!empty($consent['has_sera']) && SEMUST_Sera::has_key()) : ?>
                        <p><label><input type="checkbox" name="semust_sera_mode" value="1" />
                            <strong><?php esc_html_e('Allow Sera to make changes on this site', 'semust'); ?></strong></label></p>
                        <p class="description"><?php esc_html_e('Titles and meta descriptions, Open Graph, image alt text, headings and internal links, each one recorded and undoable here. Sera never touches theme or PHP files, users, plugins or external links.', 'semust'); ?></p>
                    <?php endif; ?>
                    <?php if (self::auto_updates_allowed()) : ?>
                        <p><label><input type="checkbox" name="semust_auto_update" value="1" checked="checked" />
                            <?php esc_html_e('Update the SEMUST plugin automatically', 'semust'); ?></label></p>
                    <?php else : ?>
                        <p class="description"><?php esc_html_e('Plugin auto-updates are turned off on this site, so SEMUST updates stay manual.', 'semust'); ?></p>
                    <?php endif; ?>
                    <p><button type="submit" class="button button-primary"><?php esc_html_e('Save', 'semust'); ?></button></p>
                </form>
            <?php else : ?>
                <p><?php esc_html_e('Log in to SEMUST and pick the project: the key is set up for you, no copying.', 'semust'); ?></p>
                <p><a id="semust-connect-start" class="button button-primary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=semust_connect_start'), 'semust_connect_start')); ?>">
                    <?php echo esc_html($auth->is_configured() ? __('Reconnect with my SEMUST account', 'semust') : __('Connect with my SEMUST account', 'semust')); ?></a></p>
            <?php endif; ?>
        </div>
        <?php if (SEMUST_Sera::has_key()) : $info = SEMUST_Sera::info(); ?>
        <div class="semust-card" id="semust-sera-card">
            <h2><?php esc_html_e('Sera', 'semust'); ?></h2>
            <div class="semust-status <?php echo $info['enabled'] ? 'semust-status--connected' : 'semust-status--disconnected'; ?>">
                <?php echo esc_html($info['enabled'] ? __('Sera can make changes on this site.', 'semust') : __('Sera mode is off: Sera makes no changes on this site.', 'semust')); ?>
            </div>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="semust-sera-settings" style="margin-top:16px">
                <input type="hidden" name="action" value="semust_sera_settings" />
                <?php wp_nonce_field('semust_sera_settings'); ?>
                <p><label><input type="checkbox" name="semust_sera_mode" value="1" <?php checked($info['enabled']); ?> />
                    <?php esc_html_e('Allow Sera to make changes on this site', 'semust'); ?></label></p>
                <p><label><?php esc_html_e('Daily change limit', 'semust'); ?>
                    <input type="number" name="semust_sera_daily_cap" min="<?php echo (int) SEMUST_Sera_Gate::MIN_CAP; ?>" max="<?php echo (int) SEMUST_Sera_Gate::MAX_CAP; ?>" value="<?php echo (int) $info['daily_cap']; ?>" style="width:90px" /></label>
                    <span class="description"><?php echo esc_html(sprintf(__('Today: %d changes', 'semust'), $info['today_count'])); ?></span></p>
                <?php if (!$info['enabled']) : ?>
                <fieldset class="semust-sera-presets"><legend><strong><?php esc_html_e('How freely may Sera work here?', 'semust'); ?></strong></legend>
                    <p><label><input type="radio" name="semust_sera_preset" value="temkinli" />
                        <?php esc_html_e('Cautious: every change needs my approval in WordPress', 'semust'); ?></label></p>
                    <p><label><input type="radio" name="semust_sera_preset" value="dengeli" checked="checked" />
                        <?php esc_html_e('Balanced (recommended): alt text, Open Graph and internal links on their own; titles, metas and headings after approval; canonical, noindex and redirects off', 'semust'); ?></label></p>
                    <p class="description"><?php esc_html_e('You can change every group later under Sera permissions.', 'semust'); ?></p>
                </fieldset>
                <?php endif; ?>
                <p class="description"><?php echo esc_html(sprintf(__('Sera key: …%s', 'semust'), (string) get_option(SEMUST_Sera::KEY_LAST4, ''))); ?></p>
                <p><button type="submit" class="button button-primary"><?php esc_html_e('Save', 'semust'); ?></button>
                   <?php if ($info['enabled']) : ?>
                   <button type="submit" name="semust_sera_stop" value="1" class="button"><?php esc_html_e('Stop Sera', 'semust'); ?></button>
                   <?php endif; ?></p>
            </form>
        </div>
        <?php endif;
    }
}
