<?php
/**
 * The WordPress side of Sera's permissions (Sera plan 28, part B9a): where the site ceiling and
 * Semust's working style are stored, the "Sera izinleri" tab on Settings → SEMUST, the route Sera
 * syncs its part through, and the check every Sera write passes. The rules are
 * SEMUST_Sera_Permissions (pure, PHPUnit).
 *
 * Option semust_sera_permissions = {admin, remote, admin_at, remote_at}:
 * - admin is written ONLY by the forms here (manage_options + nonce);
 * - remote is written ONLY by POST /sera/permissions/sync (the Sera key), which replaces nothing else.
 * Locks set by the site admin are post meta _semust_sera_locked. Geçmiş is
 * semust_sera_permissions_log (last 100).
 */
class SEMUST_Sera_Access {

    const OPTION    = 'semust_sera_permissions';
    const LOG       = 'semust_sera_permissions_log';
    const LOCK_META = '_semust_sera_locked';
    /** The panel's decisions (B9b, SEMUST_Sera_Decisions): Onayla / Reddet / Ertele and local undos. */
    const DECISIONS = 'semust_sera_decisions';
    const LOG_MAX   = 100;

    public static function init() {
        add_action('admin_post_semust_sera_permissions', [__CLASS__, 'save_groups_form']);
        add_action('admin_post_semust_sera_scope', [__CLASS__, 'save_scope_form']);
        add_action('admin_post_semust_sera_lock', [__CLASS__, 'lock_form']);
        add_action('admin_post_semust_sera_freeze', [__CLASS__, 'freeze_form']);
    }

    public static function register_routes() {
        register_rest_route('semust/v1', '/sera/permissions/sync', [
            'methods' => WP_REST_Server::CREATABLE, 'permission_callback' => [__CLASS__, 'permission_sync'],
            'callback' => [__CLASS__, 'rest_sync'],
        ]);
    }

    // -------------------------------------------------------------------------------- storage

    public static function get() {
        $v = get_option(self::OPTION, []);
        return is_array($v) ? $v : [];
    }

    /** The ceiling, normalised; Dengeli when the site admin never set one. */
    public static function admin() {
        $p = self::get();
        return isset($p['admin']) && is_array($p['admin']) ? SEMUST_Sera_Permissions::normalize_admin([], $p['admin'])
            : SEMUST_Sera_Permissions::default_admin();
    }

    public static function remote() {
        $p = self::get();
        return isset($p['remote']) && is_array($p['remote']) ? $p['remote'] : [];
    }

    public static function has_admin() {
        $p = self::get();
        return isset($p['admin']) && is_array($p['admin']);
    }

    public static function save_admin(array $admin, $by) {
        $p = self::get();
        $before = isset($p['admin']) && is_array($p['admin']) ? $p['admin'] : [];
        $p['admin'] = $admin;
        $p['admin_at'] = gmdate('c');
        update_option(self::OPTION, $p, false);
        self::log($by, 'admin', SEMUST_Sera_Permissions::diff_summary($before, $admin));
    }

    /** Sera syncs every night too: the same part again writes nothing (no row, no history line). */
    public static function save_remote(array $remote) {
        $p = self::get();
        $before = isset($p['remote']) && is_array($p['remote']) ? $p['remote'] : [];
        if ($before === $remote) {
            return;
        }
        $p['remote'] = $remote;
        $p['remote_at'] = gmdate('c');
        update_option(self::OPTION, $p, false);
        self::log('semust', 'remote', SEMUST_Sera_Permissions::diff_summary($before, $remote));
    }

    public static function log($by, $part, $what) {
        $log = get_option(self::LOG, []);
        $log = is_array($log) ? $log : [];
        array_unshift($log, ['at' => gmdate('c'), 'by' => (string) $by, 'part' => $part, 'what' => (string) $what]);
        update_option(self::LOG, array_slice($log, 0, self::LOG_MAX), false);
    }

    public static function history($n = 20) {
        $log = get_option(self::LOG, []);
        return array_slice(is_array($log) ? $log : [], 0, $n);
    }

    public static function site_admin() {
        $u = wp_get_current_user();
        return 'site_admin:' . ($u && $u->exists() ? $u->user_login : 'unknown');
    }

    // -------------------------------------------------------------------------------- the check

    /** Pages Sera never writes, whatever the settings: Woo cart/checkout/account, privacy, terms, protected or unpublished posts. */
    public static function always_excluded($post_id) {
        $post = get_post((int) $post_id);
        if (!$post || $post->post_status !== 'publish' || $post->post_password !== '') {
            return true;
        }
        $ids = [];
        foreach (['wp_page_for_privacy_policy', 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id',
                  'woocommerce_myaccount_page_id', 'woocommerce_terms_page_id'] as $opt) {
            $id = (int) get_option($opt, 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return in_array((int) $post->ID, $ids, true);
    }

    public static function target(array $obj) {
        if (isset($obj['type']) && $obj['type'] === 'site') {
            return ['site' => true, 'path' => '/']; // a setting of the whole site (B10a): no page rules apply
        }
        $id = isset($obj['id']) ? (int) $obj['id'] : 0;
        $url = isset($obj['url']) ? (string) $obj['url'] : get_permalink($id);
        return [
            'post_type'       => isset($obj['post_type']) ? (string) $obj['post_type'] : (string) get_post_type($id),
            'categories'      => $id ? wp_get_post_categories($id) : [],
            'path'            => (string) SEMUST_Sera_Permissions::path_of((string) $url),
            'locked'          => $id && get_post_meta($id, self::LOCK_META, true) === '1',
            'always_excluded' => !$id || self::always_excluded($id),
        ];
    }

    /** A site admin's Onayla in wp-admin on exactly this change and this text (B9b). */
    public static function locally_approved($change_id, $value) {
        $list = get_option(self::DECISIONS, []);
        return SEMUST_Sera_Decisions::approved(is_array($list) ? $list : [], (string) $change_id, SEMUST_Sera_Decisions::after_hash($value));
    }

    /** @return WP_Error|null */
    public static function check($field, array $obj, $change_id, $value = null) {
        $deny = SEMUST_Sera_Permissions::check(self::get(), $field, self::target($obj), SEMUST_Sera::today(), self::locally_approved($change_id, $value));
        if (!$deny) {
            return null;
        }
        $messages = [
            'permission_denied' => __('The site\'s Sera permissions don\'t allow this change.', 'semust'),
            'page_locked'       => __('This page is locked for Sera.', 'semust'),
            'freeze_active'     => __('Sera changes are frozen on this site right now.', 'semust'),
            'needs_wp_approval' => __('This change needs a site admin\'s approval in WordPress first.', 'semust'),
        ];
        return new WP_Error('semust_' . $deny['code'], $messages[$deny['code']], ['status' => $deny['status'], 'reason' => $deny['reason']]);
    }

    /** What /info reports (sera_mode.permissions): the ceiling, a fingerprint of Semust's part, the locked pages. */
    public static function info() {
        $p = self::get();
        $locked = [];
        foreach (self::locked_posts(50) as $l) {
            $locked[] = $l['url'];
        }
        return [
            'v'           => SEMUST_Sera_Permissions::V,
            'admin'       => self::admin(),
            'admin_set'   => self::has_admin(),
            'admin_at'    => isset($p['admin_at']) ? $p['admin_at'] : null,
            'remote_hash' => isset($p['remote']) ? md5((string) wp_json_encode($p['remote'])) : null,
            'remote_at'   => isset($p['remote_at']) ? $p['remote_at'] : null,
            'locked'      => $locked,
        ];
    }

    public static function locked_posts($limit = 200) {
        $ids = get_posts(['post_type' => 'any', 'post_status' => 'any', 'numberposts' => (int) $limit, 'fields' => 'ids',
                          'meta_key' => self::LOCK_META, 'meta_value' => '1', 'orderby' => 'ID', 'order' => 'ASC']);
        $out = [];
        foreach ($ids as $id) {
            $out[] = ['id' => (int) $id, 'title' => get_the_title($id), 'url' => (string) get_permalink($id)];
        }
        return $out;
    }

    // ------------------------------------------------------------------------- the sync route

    /** Sera's key over HTTPS, whatever the switch says: a narrowing from Semust must always arrive. */
    public static function permission_sync($request) {
        if (!SEMUST_Sera::transport_ok()) {
            return SEMUST_Sera::error('https_required', 403);
        }
        $key = (string) $request->get_header(SEMUST_Sera::HEADER);
        if (!SEMUST_Sera_Gate::key_ok($key, get_option(SEMUST_Sera::KEY_HASH, ''))) {
            return SEMUST_Sera::error('sera_key_invalid', 401);
        }
        return true;
    }

    public static function rest_sync($request) {
        $raw = $request->get_body();
        if (strlen((string) $raw) > 64 * 1024) {
            return new WP_Error('semust_payload_too_large', __('The permissions payload is too large.', 'semust'), ['status' => 413]);
        }
        $remote = SEMUST_Sera_Permissions::normalize_remote($request->get_json_params());
        if ($remote === null) {
            return new WP_Error('semust_invalid_permissions', __('The permissions payload is not valid.', 'semust'), ['status' => 400]);
        }
        self::save_remote($remote);
        return rest_ensure_response(['success' => true, 'permissions' => self::info()]);
    }

    // ---------------------------------------------------------------------------- the consent

    /** The first switch-on applies the preset the site admin picked; an existing ceiling stays unless a preset is picked. */
    public static function apply_consent_preset($preset) {
        if (!current_user_can('manage_options')) {
            return;
        }
        if (in_array($preset, ['temkinli', 'dengeli'], true)) {
            self::save_admin(SEMUST_Sera_Permissions::normalize_admin(['groups' => SEMUST_Sera_Permissions::ceiling_preset($preset)], self::admin()), self::site_admin());
        } elseif (!self::has_admin()) {
            self::save_admin(SEMUST_Sera_Permissions::default_admin(), self::site_admin());
        }
    }

    // ---------------------------------------------------------------------------------- forms

    public static function guard($action) {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to change Sera\'s permissions.', 'semust'), 403);
        }
        check_admin_referer($action);
    }

    /** Back to wp-admin → Semust → İzinler (B9b moved the tab there). */
    private static function back() {
        wp_safe_redirect(admin_url('admin.php?page=' . SEMUST_Sera_Panel::PAGE_PERMISSIONS . '&saved=1'));
        exit;
    }

    /** Preset + groups. Picking another preset sets its groups; editing a group makes it Özel. */
    public static function save_groups_form() {
        self::guard('semust_sera_permissions');
        $cur = self::admin();
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- checked against the preset list
        $preset = isset($_POST['preset']) ? sanitize_key(wp_unslash($_POST['preset'])) : '';
        $groups = [];
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each value is checked against CEILINGS
        $posted = isset($_POST['group']) && is_array($_POST['group']) ? wp_unslash($_POST['group']) : [];
        foreach ($posted as $g => $v) {
            $groups[sanitize_key($g)] = sanitize_key($v);
        }
        if (in_array($preset, ['temkinli', 'dengeli'], true) && $preset !== $cur['preset']) {
            $groups = SEMUST_Sera_Permissions::ceiling_preset($preset);
        }
        self::save_admin(SEMUST_Sera_Permissions::normalize_admin(['groups' => $groups], $cur), self::site_admin());
        self::back();
    }

    /** Post types, categories and URL rules: the whole section is submitted together. */
    public static function save_scope_form() {
        self::guard('semust_sera_scope');
        $all = self::post_types();
        // phpcs:disable WordPress.Security.ValidatedSanitizedInput -- normalised by SEMUST_Sera_Permissions
        $types = isset($_POST['post_types']) && is_array($_POST['post_types']) ? array_map('sanitize_key', wp_unslash($_POST['post_types'])) : [];
        $in = [
            'post_types' => count(array_intersect(array_keys($all), $types)) === count($all) ? null : array_values(array_intersect(array_keys($all), $types)),
            'categories' => [
                'include' => isset($_POST['cat_include']) && is_array($_POST['cat_include']) ? array_map('absint', $_POST['cat_include']) : [],
                'exclude' => isset($_POST['cat_exclude']) && is_array($_POST['cat_exclude']) ? array_map('absint', $_POST['cat_exclude']) : [],
            ],
            'urls' => [
                'include' => isset($_POST['url_include']) ? sanitize_textarea_field(wp_unslash($_POST['url_include'])) : '',
                'exclude' => isset($_POST['url_exclude']) ? sanitize_textarea_field(wp_unslash($_POST['url_exclude'])) : '',
            ],
        ];
        // phpcs:enable
        self::save_admin(SEMUST_Sera_Permissions::normalize_admin($in, self::admin()), self::site_admin());
        self::back();
    }

    public static function lock_form() {
        self::guard('semust_sera_lock');
        if (!empty($_POST['unlock'])) {
            $id = absint($_POST['unlock']);
            delete_post_meta($id, self::LOCK_META);
            self::log(self::site_admin(), 'admin', 'unlocked: ' . get_permalink($id));
        } elseif (!empty($_POST['lock_url'])) {
            $url = esc_url_raw(wp_unslash($_POST['lock_url']));
            $obj = SEMUST_Resolver::resolve(['url' => $url]);
            if (!is_wp_error($obj) && $obj['type'] === 'post') {
                update_post_meta($obj['id'], self::LOCK_META, '1');
                self::log(self::site_admin(), 'admin', 'locked: ' . $obj['url']);
            }
        }
        self::back();
    }

    public static function freeze_form() {
        self::guard('semust_sera_freeze');
        $admin = self::admin();
        $freezes = $admin['freezes'];
        if (isset($_POST['freeze_remove']) && $_POST['freeze_remove'] !== '') {
            array_splice($freezes, absint($_POST['freeze_remove']), 1);
        } else {
            $freezes[] = [
                'from'   => isset($_POST['freeze_from']) ? sanitize_text_field(wp_unslash($_POST['freeze_from'])) : '',
                'to'     => isset($_POST['freeze_to']) ? sanitize_text_field(wp_unslash($_POST['freeze_to'])) : '',
                'reason' => isset($_POST['freeze_reason']) ? sanitize_text_field(wp_unslash($_POST['freeze_reason'])) : '',
            ];
        }
        self::save_admin(SEMUST_Sera_Permissions::normalize_admin(['freezes' => $freezes], $admin), self::site_admin());
        self::back();
    }

    // ---------------------------------------------------------------------------------- views

    /** Public post types Sera can target, name => label (attachments never). */
    public static function post_types() {
        $out = [];
        foreach (get_post_types(['public' => true], 'objects') as $name => $t) {
            if ($name !== 'attachment') {
                $out[$name] = $t->labels->singular_name;
            }
        }
        return $out;
    }

    public static function group_labels() {
        return [
            'titles_meta'         => __('Titles and meta descriptions', 'semust'),
            'social_meta'         => __('Social sharing tags (Open Graph)', 'semust'),
            'image_alt'           => __('Image alt text', 'semust'),
            'headings'            => __('Heading structure (H1-H6)', 'semust'),
            'internal_links'      => __('New internal links', 'semust'),
            'link_fixes'          => __('Link fixes', 'semust'),
            'content_edit'        => __('Adding and refreshing content', 'semust'),
            'articles'            => __('Publishing new articles', 'semust'),
            'eeat_profiles'       => __('Author and organisation details', 'semust'),
            'seo_plugin_fields'   => __('SEO plugin page fields (focus keyword, cornerstone)', 'semust'),
            'seo_plugin_settings' => __('SEO plugin settings', 'semust'),
            'schema'              => __('Structured data (JSON-LD)', 'semust'),
            'indexing'            => __('Canonical, noindex, robots', 'semust'),
            'redirects'           => __('Redirects', 'semust'),
            'site_settings'       => __('Site settings', 'semust'),
        ];
    }

    private static function ceiling_labels() {
        return [
            'off'         => __('Off', 'semust'),
            'allow'       => __('Allow', 'semust'),
            'wp_approval' => __('Only with WordPress approval', 'semust'),
        ];
    }

    private static function style_label($style) {
        $l = ['auto' => __('Automatic', 'semust'), 'approve' => __('With approval', 'semust'), 'off' => __('Off', 'semust')];
        return isset($l[$style]) ? $l[$style] : '—';
    }

    /** The permissions, printed by wp-admin → Semust → İzinler (admin/views/sera-permissions.php). */
    public static function render_tab() {
        $admin = self::admin();
        $remote = self::remote();
        $post = esc_url(admin_url('admin-post.php'));
        ?>
        <div class="semust-card" id="semust-sera-permissions-card">
            <h2><?php esc_html_e('Sera permissions', 'semust'); ?></h2>
            <p class="description"><?php esc_html_e('What Sera may change on this site. The SEMUST app can narrow this further, but never go above it.', 'semust'); ?></p>
            <form method="post" action="<?php echo $post; ?>" id="semust-sera-permissions">
                <input type="hidden" name="action" value="semust_sera_permissions" />
                <?php wp_nonce_field('semust_sera_permissions'); ?>
                <p><label for="semust-sera-preset"><strong><?php esc_html_e('Preset', 'semust'); ?></strong></label>
                    <select name="preset" id="semust-sera-preset">
                        <option value="dengeli" <?php selected($admin['preset'], 'dengeli'); ?>><?php esc_html_e('Balanced (recommended)', 'semust'); ?></option>
                        <option value="temkinli" <?php selected($admin['preset'], 'temkinli'); ?>><?php esc_html_e('Cautious: every change needs my approval in WordPress', 'semust'); ?></option>
                        <option value="ozel" <?php selected($admin['preset'], 'ozel'); ?>><?php esc_html_e('Custom', 'semust'); ?></option>
                    </select></p>
                <table class="widefat striped semust-sera-groups">
                    <thead><tr><th><?php esc_html_e('What Sera changes', 'semust'); ?></th><th><?php esc_html_e('On this site', 'semust'); ?></th><th><?php esc_html_e('Set in SEMUST', 'semust'); ?></th></tr></thead>
                    <tbody>
                    <?php foreach (self::group_labels() as $g => $label) : ?>
                        <tr>
                            <td><?php echo esc_html($label); ?></td>
                            <td><select name="group[<?php echo esc_attr($g); ?>]">
                                <?php foreach (self::ceiling_labels() as $v => $l) : ?>
                                    <option value="<?php echo esc_attr($v); ?>" <?php selected($admin['groups'][$g], $v); ?>><?php echo esc_html($l); ?></option>
                                <?php endforeach; ?>
                            </select></td>
                            <td><?php echo esc_html(self::style_label(isset($remote['groups'][$g]) ? $remote['groups'][$g] : '')); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p><button type="submit" class="button button-primary"><?php esc_html_e('Save', 'semust'); ?></button></p>
            </form>

            <h3><?php esc_html_e('Where Sera may work', 'semust'); ?></h3>
            <form method="post" action="<?php echo $post; ?>" id="semust-sera-scope">
                <input type="hidden" name="action" value="semust_sera_scope" />
                <?php wp_nonce_field('semust_sera_scope'); ?>
                <p><strong><?php esc_html_e('Post types', 'semust'); ?></strong><br />
                <?php foreach (self::post_types() as $name => $label) : ?>
                    <label style="margin-right:12px"><input type="checkbox" name="post_types[]" value="<?php echo esc_attr($name); ?>" <?php checked(!is_array($admin['post_types']) || in_array($name, $admin['post_types'], true)); ?> /> <?php echo esc_html($label); ?></label>
                <?php endforeach; ?></p>
                <?php $cats = get_terms(['taxonomy' => 'category', 'hide_empty' => false, 'number' => 200]); ?>
                <?php if (!is_wp_error($cats) && $cats) : ?>
                <p><strong><?php esc_html_e('Categories Sera must not touch', 'semust'); ?></strong><br />
                <?php foreach ($cats as $c) : ?>
                    <label style="margin-right:12px"><input type="checkbox" name="cat_exclude[]" value="<?php echo (int) $c->term_id; ?>" <?php checked(in_array((int) $c->term_id, $admin['categories']['exclude'], true)); ?> /> <?php echo esc_html($c->name); ?></label>
                <?php endforeach; ?></p>
                <p><strong><?php esc_html_e('Only these categories (none ticked: all)', 'semust'); ?></strong><br />
                <?php foreach ($cats as $c) : ?>
                    <label style="margin-right:12px"><input type="checkbox" name="cat_include[]" value="<?php echo (int) $c->term_id; ?>" <?php checked(in_array((int) $c->term_id, $admin['categories']['include'], true)); ?> /> <?php echo esc_html($c->name); ?></label>
                <?php endforeach; ?></p>
                <?php endif; ?>
                <p><label><strong><?php esc_html_e('Only these addresses (one per line, * for any text; empty: all)', 'semust'); ?></strong><br />
                    <textarea name="url_include" rows="3" cols="60" placeholder="/blog/*"><?php echo esc_textarea(implode("\n", $admin['urls']['include'])); ?></textarea></label></p>
                <p><label><strong><?php esc_html_e('Never these addresses', 'semust'); ?></strong><br />
                    <textarea name="url_exclude" rows="3" cols="60" placeholder="/urun/*"><?php echo esc_textarea(implode("\n", $admin['urls']['exclude'])); ?></textarea></label></p>
                <p class="description"><?php esc_html_e('Always off limits: cart, checkout and account pages, the privacy and terms pages, and protected or unpublished posts.', 'semust'); ?></p>
                <p><button type="submit" class="button button-primary"><?php esc_html_e('Save', 'semust'); ?></button></p>
            </form>

            <h3><?php esc_html_e('Locked pages', 'semust'); ?></h3>
            <form method="post" action="<?php echo $post; ?>" id="semust-sera-lock">
                <input type="hidden" name="action" value="semust_sera_lock" />
                <?php wp_nonce_field('semust_sera_lock'); ?>
                <ul>
                <?php foreach (self::locked_posts() as $l) : ?>
                    <li><a href="<?php echo esc_url($l['url']); ?>"><?php echo esc_html($l['title'] !== '' ? $l['title'] : $l['url']); ?></a>
                        <button type="submit" class="button-link" name="unlock" value="<?php echo (int) $l['id']; ?>"><?php esc_html_e('Unlock', 'semust'); ?></button></li>
                <?php endforeach; ?>
                </ul>
                <p><input type="url" name="lock_url" class="regular-text" placeholder="<?php echo esc_attr(home_url('/ornek-sayfa/')); ?>" />
                    <button type="submit" class="button"><?php esc_html_e('Lock this page', 'semust'); ?></button></p>
            </form>

            <h3><?php esc_html_e('Freeze periods', 'semust'); ?></h3>
            <form method="post" action="<?php echo $post; ?>" id="semust-sera-freeze">
                <input type="hidden" name="action" value="semust_sera_freeze" />
                <?php wp_nonce_field('semust_sera_freeze'); ?>
                <p class="description"><?php esc_html_e('Sera writes nothing in a freeze; undo still works.', 'semust'); ?></p>
                <ul>
                <?php foreach ($admin['freezes'] as $i => $f) : ?>
                    <li><?php echo esc_html($f['from'] . ' → ' . $f['to'] . ($f['reason'] !== '' ? ' · ' . $f['reason'] : '')); ?>
                        <button type="submit" class="button-link" name="freeze_remove" value="<?php echo (int) $i; ?>"><?php esc_html_e('Remove', 'semust'); ?></button></li>
                <?php endforeach; ?>
                <?php foreach (isset($remote['freezes']) && is_array($remote['freezes']) ? $remote['freezes'] : [] as $f) : ?>
                    <li><?php echo esc_html($f['from'] . ' → ' . $f['to'] . ($f['reason'] !== '' ? ' · ' . $f['reason'] : '') . ' (' . __('set in SEMUST', 'semust') . ')'); ?></li>
                <?php endforeach; ?>
                </ul>
                <p><input type="date" name="freeze_from" /> → <input type="date" name="freeze_to" />
                    <input type="text" name="freeze_reason" maxlength="120" placeholder="<?php esc_attr_e('Reason (campaign, migration…)', 'semust'); ?>" />
                    <button type="submit" class="button"><?php esc_html_e('Add', 'semust'); ?></button></p>
            </form>

            <h3><?php esc_html_e('History', 'semust'); ?></h3>
            <ul id="semust-sera-history">
            <?php foreach (self::history() as $h) : ?>
                <li><?php echo esc_html(get_date_from_gmt(gmdate('Y-m-d H:i:s', strtotime($h['at'])), 'Y-m-d H:i') . ' · ' . $h['by'] . ' · ' . $h['what']); ?></li>
            <?php endforeach; ?>
            </ul>
        </div>
        <?php
    }
}
