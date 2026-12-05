<?php
/**
 * Sera's panel in wp-admin (Sera plan 27, part B9b): the top-level "Semust" menu and its pages,
 * Sera's push and the decisions Sera pulls back, the site admin's own undo, the editor panel and
 * the dashboard widget. The rules are SEMUST_Sera_Decisions (pure, PHPUnit).
 *
 * The plugin still makes no outbound call: Sera pushes the panel (POST /sera/panel) and pulls the
 * decisions (GET /sera/decisions, POST /sera/decisions/ack), all three with the Sera key over
 * HTTPS whatever the switch says (a stopped Sera must still see a site admin's undo). Everything
 * else here is local and keeps working when Semust is down: Değişiklikler, Geri al, "tümünü geri
 * al", Durdur, İzinler, the editor's lock.
 *
 * Every wp-admin handler starts with SEMUST_Sera_Access::guard() (manage_options + its nonce);
 * the AJAX ones with check_ajax_referer() + manage_options. SeraPanelTest checks it by source.
 */
class SEMUST_Sera_Panel {

    const PANEL       = 'semust_sera_panel';
    const NOTIFY      = 'semust_sera_notify';
    const NOTICE_META = 'semust_sera_notice_dismissed';
    const UNDO_ALL    = 'semust_sera_undo_all_';  // + user id: the batch run's skipped ids
    const UNDO_BATCH  = 10;
    const STALE_HOURS = 36;

    const PAGE_OVERVIEW      = 'semust-sera';
    const PAGE_APPROVALS     = 'semust-sera-approvals';
    const PAGE_CHANGES       = 'semust-sera-changes';
    const PAGE_PERMISSIONS   = 'semust-sera-permissions';
    const PAGE_NOTIFICATIONS = 'semust-sera-notifications';
    const PAGE_CONNECTION    = 'semust';

    public static function init() {
        add_action('admin_post_semust_sera_decide', [__CLASS__, 'decide_form']);
        add_action('admin_post_semust_sera_bulk', [__CLASS__, 'bulk_form']);
        add_action('admin_post_semust_sera_stop', [__CLASS__, 'stop_form']);
        add_action('admin_post_semust_sera_undo', [__CLASS__, 'undo_form']);
        add_action('admin_post_semust_sera_undo_all', [__CLASS__, 'undo_all_form']);
        add_action('admin_post_semust_sera_cap', [__CLASS__, 'cap_form']);
        add_action('admin_post_semust_sera_notify', [__CLASS__, 'notify_form']);
        add_action('admin_post_semust_sera_notice_dismiss', [__CLASS__, 'notice_dismiss_form']);
        add_action('wp_ajax_semust_sera_undo_all', [__CLASS__, 'ajax_undo_all']);
        add_action('wp_ajax_semust_sera_editor', [__CLASS__, 'ajax_editor']);

        add_action('admin_menu', [__CLASS__, 'add_bubble'], 99);
        // The old Settings → SEMUST address: as soon as the menu exists (WordPress 7.3 answers 404
        // for it before admin_init; found on the lab's nightly profile p10), and the later hooks
        // as a fallback.
        add_action('admin_menu', [__CLASS__, 'redirect_old_page'], 1000);
        add_action('admin_init', [__CLASS__, 'redirect_old_page']);
        add_action('admin_page_access_denied', [__CLASS__, 'redirect_old_page']);
        add_action('wp_dashboard_setup', [__CLASS__, 'dashboard_widget']);
        add_action('admin_notices', [__CLASS__, 'daily_notice']);
        add_action('enqueue_block_editor_assets', [__CLASS__, 'editor_assets']);
        add_action('add_meta_boxes', [__CLASS__, 'meta_box']);
        add_action('save_post', [__CLASS__, 'save_meta_box'], 10, 2);
    }

    public static function register_routes() {
        $perm = ['SEMUST_Sera_Access', 'permission_sync'];
        register_rest_route('semust/v1', '/sera/panel', [
            'methods' => WP_REST_Server::CREATABLE, 'permission_callback' => $perm, 'callback' => [__CLASS__, 'rest_panel'],
        ]);
        register_rest_route('semust/v1', '/sera/decisions', [
            'methods' => WP_REST_Server::READABLE, 'permission_callback' => $perm, 'callback' => [__CLASS__, 'rest_decisions'],
        ]);
        register_rest_route('semust/v1', '/sera/decisions/ack', [
            'methods' => WP_REST_Server::CREATABLE, 'permission_callback' => $perm, 'callback' => [__CLASS__, 'rest_ack'],
        ]);
    }

    // -------------------------------------------------------------------------------- storage

    public static function panel() {
        $p = get_option(self::PANEL, []);
        return is_array($p) ? $p : [];
    }

    public static function decisions() {
        $d = get_option(SEMUST_Sera_Access::DECISIONS, []);
        return is_array($d) ? $d : [];
    }

    private static function save_decisions(array $list) {
        update_option(SEMUST_Sera_Access::DECISIONS, SEMUST_Sera_Decisions::cap(SEMUST_Sera_Decisions::prune($list, time())), false);
    }

    public static function notify() {
        $n = get_option(self::NOTIFY, []);
        $n = is_array($n) ? $n : [];
        return [
            'widget' => isset($n['widget']) ? (bool) $n['widget'] : true,
            'notice' => isset($n['notice']) ? (bool) $n['notice'] : false,
            'bubble' => isset($n['bubble']) ? (bool) $n['bubble'] : true,
        ];
    }

    /** The waiting items the site admin has not decided on yet. */
    public static function open_items() {
        return SEMUST_Sera_Decisions::open_items(self::panel(), self::decisions());
    }

    /** A decision by the logged-in site admin. */
    private static function record($change_id, $decision, $after_hash = '', $until = '', $reason = '') {
        $d = SEMUST_Sera_Decisions::make('d' . wp_generate_password(15, false, false), $change_id, $decision, $after_hash, $until,
            $reason, SEMUST_Sera_Access::site_admin(), gmdate('c'), SEMUST_Sera::today());
        if ($d === null) {
            return false;
        }
        self::save_decisions(SEMUST_Sera_Decisions::add(self::decisions(), $d));
        return true;
    }

    /** A person edited the field after Sera's change (SEMUST_Sera_Edits): told to Sera once. */
    public static function record_edit($change_id) {
        foreach (self::decisions() as $d) {
            if (is_array($d) && isset($d['change_id'], $d['decision']) && $d['change_id'] === $change_id && $d['decision'] === 'edited') {
                return;
            }
        }
        self::record($change_id, 'edited');
    }

    /** The panel's waiting item with this change and text, or null: nothing is decided unseen. */
    private static function waiting_item($change_id, $hash) {
        foreach (self::open_items() as $w) {
            if ($w['change_id'] === $change_id && $w['after_hash'] === $hash) {
                return $w;
            }
        }
        return null;
    }

    // ------------------------------------------------------------------------------- the REST

    public static function rest_panel($request) {
        if (strlen((string) $request->get_body()) > SEMUST_Sera_Decisions::PANEL_MAX_BYTES) {
            return new WP_Error('semust_payload_too_large', __('The panel payload is too large.', 'semust'), ['status' => 413]);
        }
        $panel = SEMUST_Sera_Decisions::normalize_panel($request->get_json_params());
        if ($panel === null) {
            return new WP_Error('semust_invalid_panel', __('The panel payload is not valid.', 'semust'), ['status' => 400]);
        }
        $panel['received_at'] = gmdate('c');
        update_option(self::PANEL, $panel, false);
        return rest_ensure_response(['success' => true, 'open' => count(self::open_items())]);
    }

    /** What the site admin decided that Sera has not read yet, oldest first. */
    public static function rest_decisions($request) {
        return rest_ensure_response(['success' => true, 'decisions' => SEMUST_Sera_Decisions::pending(self::decisions())]);
    }

    /** Sera read them: {results: {id: result}}. */
    public static function rest_ack($request) {
        $p = $request->get_json_params();
        $results = is_array($p) && isset($p['results']) && is_array($p['results']) ? $p['results'] : [];
        if (count($results) > SEMUST_Sera_Decisions::MAX) {
            return new WP_Error('semust_payload_too_large', __('Too many decisions in one ack.', 'semust'), ['status' => 413]);
        }
        $clean = [];
        foreach ($results as $id => $r) {
            if (is_string($id) && preg_match('/^d[A-Za-z0-9]{1,40}$/', $id) && is_scalar($r)) {
                $clean[$id] = (string) $r;
            }
        }
        // Like every Sera route: a body without what it needs writes nothing (scenario step 02 posts
        // to every route and diffs the site).
        if (!$clean) {
            return new WP_Error('semust_invalid_ack', __('The ack names no decision.', 'semust'), ['status' => 400]);
        }
        $current = self::decisions();
        $list = SEMUST_Sera_Decisions::ack($current, $clean, gmdate('c'));
        if ($list !== $current) {
            self::save_decisions($list);
        }
        return rest_ensure_response(['success' => true, 'acked' => count(SEMUST_Sera_Decisions::pending($current)) - count(SEMUST_Sera_Decisions::pending($list))]);
    }

    // ---------------------------------------------------------------------------------- forms

    private static function back($page, array $args = []) {
        $to = add_query_arg($args, admin_url('admin.php?page=' . $page));
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only used as a local redirect target
        $ref = isset($_REQUEST['_semust_back']) ? esc_url_raw(wp_unslash($_REQUEST['_semust_back'])) : '';
        if ($ref !== '' && strpos($ref, admin_url()) === 0) {
            $to = add_query_arg($args, $ref);
        }
        wp_safe_redirect($to);
        exit;
    }

    /** Onayla / Reddet / Ertele on one waiting item. */
    public static function decide_form() {
        SEMUST_Sera_Access::guard('semust_sera_decide');
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() checked the nonce
        $change_id = isset($_POST['change_id']) ? sanitize_text_field(wp_unslash($_POST['change_id'])) : '';
        $hash = isset($_POST['after_hash']) ? sanitize_key(wp_unslash($_POST['after_hash'])) : '';
        $decision = isset($_POST['decision']) ? sanitize_key(wp_unslash($_POST['decision'])) : '';
        $until = isset($_POST['until']) ? sanitize_text_field(wp_unslash($_POST['until'])) : '';
        $reason = isset($_POST['reason']) ? sanitize_text_field(wp_unslash($_POST['reason'])) : '';
        $confirmed = !empty($_POST['confirm_explicit']);
        // phpcs:enable
        $item = self::waiting_item($change_id, $hash);
        if ($item === null || !in_array($decision, ['approve', 'reject', 'postpone'], true)) {
            self::back(self::PAGE_APPROVALS, ['decided' => 'not_found']);
        }
        // The explicit tier (canonical, noindex, redirects) is approved one at a time, after the
        // site admin ticked that they saw every address it touches (plan 27 §2).
        if ($decision === 'approve' && $item['tier'] >= 2 && !$confirmed) {
            self::back(self::PAGE_APPROVALS, ['decided' => 'confirm_needed']);
        }
        $ok = self::record($change_id, $decision, $hash, $until, $reason);
        self::back(self::PAGE_APPROVALS, ['decided' => $ok ? $decision : 'invalid']);
    }

    /** Toplu onay: auto- and approval-tier items only; the explicit tier is never bulk-approved. */
    public static function bulk_form() {
        SEMUST_Sera_Access::guard('semust_sera_bulk');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- guard() checked the nonce; each item is checked below
        $items = isset($_POST['items']) && is_array($_POST['items']) ? array_map('sanitize_text_field', wp_unslash($_POST['items'])) : [];
        $n = 0;
        foreach (array_slice($items, 0, SEMUST_Sera_Decisions::WAITING_MAX) as $it) {
            $parts = explode('|', (string) $it, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $w = self::waiting_item($parts[0], $parts[1]);
            if ($w !== null && $w['tier'] < 2 && self::record($w['change_id'], 'approve', $w['after_hash'])) {
                $n++;
            }
        }
        self::back(self::PAGE_APPROVALS, ['decided' => 'bulk', 'n' => $n]);
    }

    /** Sera'yı durdur: the switch off, from wp-admin alone (works with Semust down). */
    public static function stop_form() {
        SEMUST_Sera_Access::guard('semust_sera_stop');
        SEMUST_Sera::disable();
        SEMUST_Sera_Access::log(SEMUST_Sera_Access::site_admin(), 'admin', 'Sera stopped');
        self::back(self::PAGE_OVERVIEW, ['stopped' => '1']);
    }

    /** Geri al on one journal entry (Değişiklikler, the overview, the classic editor box). */
    public static function undo_form() {
        SEMUST_Sera_Access::guard('semust_sera_undo');
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- guard() checked the nonce (GET links from the editor box too)
        $change_id = isset($_REQUEST['change_id']) ? sanitize_text_field(wp_unslash($_REQUEST['change_id'])) : '';
        $res = self::undo_one($change_id);
        self::back(self::PAGE_CHANGES, ['undone' => is_wp_error($res) ? str_replace('semust_', '', $res->get_error_code()) : 'ok']);
    }

    /** "Sera'nın tüm değişikliklerini geri al", one batch of 10 per submit (plan 02 §6). */
    public static function undo_all_form() {
        SEMUST_Sera_Access::guard('semust_sera_undo_all');
        $r = self::undo_all_batch(get_current_user_id());
        self::back(self::PAGE_CHANGES, ['undo_all' => $r['remaining'], 'n' => count($r['undone']), 'skipped' => count($r['skipped'])]);
    }

    public static function ajax_undo_all() {
        check_ajax_referer('semust_sera_undo_all', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        wp_send_json_success(self::undo_all_batch(get_current_user_id()));
    }

    public static function cap_form() {
        SEMUST_Sera_Access::guard('semust_sera_cap');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the nonce
        $cap = isset($_POST['daily_cap']) ? absint($_POST['daily_cap']) : SEMUST_Sera_Gate::DEFAULT_CAP;
        update_option(SEMUST_Sera::CAP, SEMUST_Sera_Gate::clamp_cap($cap));
        SEMUST_Sera_Access::log(SEMUST_Sera_Access::site_admin(), 'admin', 'daily cap: ' . SEMUST_Sera::site_cap());
        self::back(self::PAGE_PERMISSIONS, ['saved' => '1']);
    }

    public static function notify_form() {
        SEMUST_Sera_Access::guard('semust_sera_notify');
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() checked the nonce
        update_option(self::NOTIFY, ['widget' => !empty($_POST['widget']), 'notice' => !empty($_POST['notice']), 'bubble' => !empty($_POST['bubble'])], false);
        // phpcs:enable
        self::back(self::PAGE_NOTIFICATIONS, ['saved' => '1']);
    }

    public static function notice_dismiss_form() {
        SEMUST_Sera_Access::guard('semust_sera_notice_dismiss');
        update_user_meta(get_current_user_id(), self::NOTICE_META, SEMUST_Sera::today());
        wp_safe_redirect(admin_url());
        exit;
    }

    // ------------------------------------------------------------------------------------ undo

    /**
     * The site admin undoes one change (any client's: it is their site). A Sera change is then
     * reported to Sera as an "undone" decision, so its row closes as undone by the site admin and
     * the same change is never proposed again (plan 02 §6).
     *
     * @return true|WP_Error
     */
    public static function undo_one($change_id) {
        if (!SEMUST_Change_Journal::valid_id($change_id)) {
            return new WP_Error('semust_invalid_change_id', 'change_id', ['status' => 400]);
        }
        $found = SEMUST_Changes::locate($change_id);
        if ($found === null) {
            return new WP_Error('semust_change_not_found', 'not found', ['status' => 404]);
        }
        list($post_id, $entry) = $found;
        $done = SEMUST_Changes::undo_entry($post_id, $entry, SEMUST_Sera_Access::site_admin());
        if (is_wp_error($done)) {
            return $done;
        }
        if ((isset($entry['by']) ? $entry['by'] : '') === 'sera') {
            self::record($change_id, 'undone');
        }
        return true;
    }

    /**
     * Sera's applied changes, newest first, ten at a time. Fields edited since are skipped (and
     * listed, never overwritten); the skipped ids are kept per user for the next batch.
     *
     * @return array ['undone' => ids, 'skipped' => [id => code], 'remaining' => int]
     */
    public static function undo_all_batch($user_id) {
        $key = self::UNDO_ALL . (int) $user_id;
        $skip = get_transient($key);
        $skip = is_array($skip) ? $skip : [];
        $todo = self::sera_applied($skip);
        $out = ['undone' => [], 'skipped' => [], 'remaining' => 0];
        foreach (array_slice($todo, 0, self::UNDO_BATCH) as $row) {
            $id = $row['entry']['change_id'];
            $res = self::undo_one($id);
            if (is_wp_error($res)) {
                $skip[$id] = str_replace('semust_', '', $res->get_error_code());
                $out['skipped'][$id] = $skip[$id];
            } else {
                $out['undone'][] = $id;
            }
        }
        $out['remaining'] = count(self::sera_applied($skip));
        if ($out['remaining'] > 0) {
            set_transient($key, $skip, HOUR_IN_SECONDS);
        } else {
            delete_transient($key);
        }
        return $out;
    }

    /** Sera's changes still applied on the site, newest first, minus $skip. */
    public static function sera_applied(array $skip = []) {
        return array_values(array_filter(SEMUST_Changes::all_entries(), function ($row) use ($skip) {
            $e = $row['entry'];
            return (isset($e['by']) ? $e['by'] : '') === 'sera' && (isset($e['status']) ? $e['status'] : 'applied') === 'applied'
                && !isset($skip[$e['change_id']]);
        }));
    }

    // ----------------------------------------------------------------------------------- menu

    public static function icon() {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M10 18.5a.9.9 0 0 1-.9-.9v-6.2C5.6 11.3 3 8.6 3 5V3.9c0-.5.4-.9.9-.9H5c3 0 5.4 1.9 6 4.6C11.9 5.8 13.8 4.5 16 4.5h1.1c.5 0 .9.4.9.9v.6c0 3.4-2.5 6.2-6.1 6.5v5.1a.9.9 0 0 1-.9.9z"/></svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /** The top-level "Semust" menu (plan 27 §3), below Settings. Sera's pages exist once Sera has a key. */
    public static function add_menu() {
        $cap = 'manage_options';
        if (!SEMUST_Sera::has_key()) {
            add_menu_page(__('SEMUST SEO Plugin', 'semust'), 'Semust', $cap, self::PAGE_CONNECTION, [__CLASS__, 'render_connection'], self::icon(), 81);
            add_submenu_page(self::PAGE_CONNECTION, __('Connection', 'semust'), __('Connection', 'semust'), $cap, self::PAGE_CONNECTION, [__CLASS__, 'render_connection']);
            add_submenu_page(self::PAGE_CONNECTION, __('Changes', 'semust'), __('Changes', 'semust'), $cap, self::PAGE_CHANGES, [__CLASS__, 'render_changes']);
            return;
        }
        $top = self::PAGE_OVERVIEW;
        add_menu_page(__('Sera', 'semust'), 'Semust', $cap, $top, [__CLASS__, 'render_overview'], self::icon(), 81);
        add_submenu_page($top, __('Sera', 'semust'), __('Sera', 'semust'), $cap, self::PAGE_OVERVIEW, [__CLASS__, 'render_overview']);
        add_submenu_page($top, __('Waiting for approval', 'semust'), __('Waiting for approval', 'semust'), $cap, self::PAGE_APPROVALS, [__CLASS__, 'render_approvals']);
        add_submenu_page($top, __('Changes', 'semust'), __('Changes', 'semust'), $cap, self::PAGE_CHANGES, [__CLASS__, 'render_changes']);
        add_submenu_page($top, __('Permissions', 'semust'), __('Permissions', 'semust'), $cap, self::PAGE_PERMISSIONS, [__CLASS__, 'render_permissions']);
        add_submenu_page($top, __('WordPress notifications', 'semust'), __('Notifications', 'semust'), $cap, self::PAGE_NOTIFICATIONS, [__CLASS__, 'render_notifications']);
        add_submenu_page($top, __('Connection', 'semust'), __('Connection and llms.txt', 'semust'), $cap, self::PAGE_CONNECTION, [__CLASS__, 'render_connection']);
    }

    /**
     * The count bubble for waiting approvals, added after registration: a bubble inside the menu
     * title would change the page hook names with every count.
     */
    public static function add_bubble() {
        global $menu, $submenu;
        if (!SEMUST_Sera::has_key() || !current_user_can('manage_options') || !self::notify()['bubble']) {
            return;
        }
        $n = count(self::open_items());
        if ($n < 1) {
            return;
        }
        $bubble = ' <span class="awaiting-mod count-' . (int) $n . '"><span class="pending-count">' . number_format_i18n($n) . '</span></span>';
        foreach ((array) $menu as $i => $item) {
            if (isset($item[2]) && $item[2] === self::PAGE_OVERVIEW) {
                $menu[$i][0] .= $bubble; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- the documented way to add a menu bubble
            }
        }
        foreach (isset($submenu[self::PAGE_OVERVIEW]) ? $submenu[self::PAGE_OVERVIEW] : [] as $i => $item) {
            if (isset($item[2]) && $item[2] === self::PAGE_APPROVALS) {
                $submenu[self::PAGE_OVERVIEW][$i][0] .= $bubble; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
            }
        }
    }

    /** Settings → SEMUST moved: the old address (wizard, bookmarks, the Plugins screen) still works. */
    public static function redirect_old_page() {
        global $pagenow;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a redirect only
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ($pagenow !== 'options-general.php' || $page !== self::PAGE_CONNECTION) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the query is passed on unchanged
        $args = array_map('sanitize_text_field', wp_unslash($_GET));
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    // ---------------------------------------------------------------------------------- pages

    private static function view($name, array $vars = []) {
        extract($vars, EXTR_SKIP); // phpcs:ignore WordPress.PHP.DontExtract -- view locals
        include SEMUST_PLUGIN_DIR . 'admin/views/' . $name . '.php';
    }

    public static function render_overview() {
        self::view('sera-overview');
    }

    public static function render_approvals() {
        self::view('sera-approvals');
    }

    public static function render_changes() {
        self::view('sera-changes');
    }

    public static function render_permissions() {
        self::view('sera-permissions');
    }

    public static function render_notifications() {
        self::view('sera-notifications');
    }

    public static function render_connection() {
        include SEMUST_PLUGIN_DIR . 'admin/views/settings-page.php';
    }

    /** The status pill: what the site admin sees first (plan 27 §3). */
    public static function state() {
        if (!SEMUST_Sera::enabled()) {
            return SEMUST_Sera_Access::has_admin() ? 'stopped' : 'waiting_permission';
        }
        $admin = SEMUST_Sera_Access::admin();
        $remote = SEMUST_Sera_Access::remote();
        $freezes = array_merge($admin['freezes'], isset($remote['freezes']) && is_array($remote['freezes']) ? $remote['freezes'] : []);
        if (SEMUST_Sera_Permissions::frozen($freezes, SEMUST_Sera::today()) !== null) {
            return 'frozen';
        }
        $panel = self::panel();
        if (isset($panel['status']['state']) && $panel['status']['state'] === 'paused') {
            return 'paused';
        }
        return 'on';
    }

    public static function state_label($state) {
        $l = [
            'on'                 => __('On', 'semust'),
            'stopped'            => __('Stopped', 'semust'),
            'waiting_permission' => __('Waiting for permission', 'semust'),
            'frozen'             => __('Frozen', 'semust'),
            'paused'             => __('Paused', 'semust'),
        ];
        return isset($l[$state]) ? $l[$state] : $state;
    }

    public static function tier_label($tier) {
        if ($tier >= 2) {
            return __('Explicit approval', 'semust');
        }
        return $tier === 1 ? __('Approval', 'semust') : __('Automatic', 'semust');
    }

    public static function field_label($field) {
        $l = [
            'seo_title'        => __('SEO title', 'semust'),
            'meta_description' => __('Meta description', 'semust'),
            'post_title'       => __('Post title', 'semust'),
            'og_title'         => __('Open Graph title', 'semust'),
            'og_description'   => __('Open Graph description', 'semust'),
            'og_image'         => __('Open Graph image', 'semust'),
            'image_alt'        => __('Image alt text', 'semust'),
            'heading_level'    => __('Heading level', 'semust'),
            'heading_text'     => __('Heading text', 'semust'),
            'post_update'      => __('Content', 'semust'),
            'focus_keyword'    => __('Focus keyword', 'semust'),
            'cornerstone'      => __('Cornerstone content', 'semust'),
            'seo_setting'      => __('SEO plugin setting', 'semust'),
            'link_href'        => __('Link address', 'semust'),
            'link_nofollow'    => __('Link nofollow', 'semust'),
            'link_text'        => __('Link text', 'semust'),
            'link_aria_label'  => __('Link label (screen readers)', 'semust'),
            'content_section'  => __('New section', 'semust'),
            'content_answer'   => __('Answer under a heading', 'semust'),
            'canonical'        => __('Canonical address', 'semust'),
            'robots_index'     => __('Index setting (noindex)', 'semust'),
            'redirect'         => __('Redirect', 'semust'),
            'json_ld'          => __('Structured data', 'semust'),
            'site_setting'     => __('Site setting', 'semust'),
            'link_insert'      => __('Internal link', 'semust'),
            'author_profile'   => __('Author profile', 'semust'),
            'article'          => __('New article', 'semust'),
        ];
        return isset($l[$field]) ? $l[$field] : $field;
    }

    /** What a change of the whole site is about: the setting, or the address a redirect starts at (B11b). */
    public static function site_target(array $entry) {
        $ref = isset($entry['ref']) && is_array($entry['ref']) ? $entry['ref'] : [];
        if (isset($entry['field']) && $entry['field'] === 'redirect') {
            return isset($ref['from']) ? (string) $ref['from'] : '';
        }
        if (isset($entry['field']) && $entry['field'] === 'site_setting') {
            $l = [
                'llms_txt'         => __('llms.txt for AI search engines', 'semust'),
                'security_headers' => __('Safe security headers', 'semust'),
                'pingback_off'     => __('XML-RPC pingback switched off', 'semust'),
                'core_sitemap'     => __('WordPress sitemap', 'semust'),
                'robots_ai'        => __('robots.txt open to AI search engines', 'semust'),
                'robots_sitemap'   => __('Sitemap line in robots.txt', 'semust'),
                'indexnow_key'     => __('IndexNow key file', 'semust'),
            ];
            $name = isset($ref['setting']) ? (string) $ref['setting'] : '';
            return isset($l[$name]) ? $l[$name] : $name;
        }
        if (isset($entry['field']) && $entry['field'] === 'author_profile') {
            $u = get_userdata(isset($ref['author']) ? (int) $ref['author'] : 0);
            $what = isset($ref['key']) && $ref['key'] === 'profiles' ? __('Profile links', 'semust') : __('Biography', 'semust');
            return ($u ? $u->display_name . ': ' : '') . $what;
        }
        if (isset($entry['field']) && $entry['field'] === 'article') {
            return __('The blog', 'semust');
        }
        return self::setting_label(isset($ref['setting']) ? $ref['setting'] : '');
    }

    /** An SEO plugin setting's name for people (B10a): "title_template.post" → "Title template: Posts". */
    public static function setting_label($name) {
        $m = SEMUST_SEO_Config_Map::match((string) $name);
        if ($m === null) {
            return (string) $name;
        }
        $type_label = function ($pt) {
            $o = get_post_type_object($pt);
            return $o ? $o->labels->name : $pt;
        };
        $tax_label = function ($tax) {
            $o = get_taxonomy($tax);
            return $o ? $o->labels->name : $tax;
        };
        switch ($m[0]) {
            case 'title_template.{pt}':
                /* translators: %s: a post type, e.g. Posts */
                return sprintf(__('Title template: %s', 'semust'), $type_label($m[1]['pt']));
            case 'title_template.tax.{tax}':
                /* translators: %s: a taxonomy, e.g. Categories */
                return sprintf(__('Title template: %s archives', 'semust'), $tax_label($m[1]['tax']));
            case 'index.tax.{tax}':
                /* translators: %s: a taxonomy, e.g. Tags */
                return sprintf(__('%s archives in search results', 'semust'), $tax_label($m[1]['tax']));
        }
        $l = [
            'separator'               => __('Title separator', 'semust'),
            'index.date'              => __('Date archives in search results', 'semust'),
            'index.author'            => __('Author archives in search results', 'semust'),
            'attachment.redirect'     => __('Attachment pages redirect to their post', 'semust'),
            'sitemap.enabled'         => __('XML sitemap', 'semust'),
            'sitemap.include_images'  => __('Images in the XML sitemap', 'semust'),
            'knowledge_graph.type'    => __('Organisation or person', 'semust'),
            'knowledge_graph.name'    => __('Organisation name', 'semust'),
            'knowledge_graph.logo'    => __('Organisation logo', 'semust'),
            'breadcrumbs.enabled'     => __('Breadcrumbs', 'semust'),
            'social.default_og_image' => __('Default social sharing image', 'semust'),
            'social.twitter_card'     => __('Twitter card type', 'semust'),
            'social.profiles'         => __('The organisation\'s social profiles', 'semust'),
        ];
        return isset($l[$m[0]]) ? $l[$m[0]] : (string) $name;
    }

    /** A journal value for people: an SEO setting's "1" / "0" is On / Off. */
    public static function value_label(array $entry, $value) {
        $value = SEMUST_Change_Journal::norm($value);
        if ($entry['field'] === 'cornerstone') {
            return $value === '1' ? __('On', 'semust') : __('Off', 'semust');
        }
        if ($entry['field'] === 'link_nofollow') {
            return $value === '1' ? 'nofollow' : __('Followed', 'semust');
        }
        if ($entry['field'] === 'content_section') {
            // The section's heading stands for it; "" before Sera added it.
            $s = SEMUST_Content_Section::parse((string) $value);
            return !empty($s['ok']) ? $s['heading'] : ($value === '' ? __('(none)', 'semust') : $value);
        }
        if ($entry['field'] === 'content_answer') {
            // The answer's own words (B10d); "" before Sera added it.
            $a = SEMUST_Content_Section::parse_answer((string) $value);
            return !empty($a['ok']) ? implode(' · ', SEMUST_Content_Section::texts([$a['block']])) : ($value === '' ? __('(none)', 'semust') : $value);
        }
        if ($entry['field'] === 'article' && $value === '') {
            return __('Not published', 'semust');
        }
        if ($entry['field'] === 'link_href' && $value === '') {
            return __('Link removed (text kept)', 'semust');
        }
        if ($entry['field'] === 'site_setting' && ($value === '1' || $value === '')) {
            return $value === '1' ? __('On', 'semust') : __('Off', 'semust');
        }
        if ($entry['field'] === 'seo_setting') {
            $spec = SEMUST_SEO_Config_Map::spec(isset($entry['ref']['setting']) ? $entry['ref']['setting'] : '');
            if ($spec && $spec['type'] === 'bool') {
                return $value === '1' ? __('On', 'semust') : __('Off', 'semust');
            }
        }
        return $value;
    }

    /** Sera's label (pre-rendered in the site's language) when it sent one, else the plugin's own. */
    public static function group_label($group, $sent = '') {
        if ($sent !== '') {
            return $sent;
        }
        $l = SEMUST_Sera_Access::group_labels();
        return isset($l[$group]) ? $l[$group] : $group;
    }

    public static function by_label($by) {
        if ($by === 'sera') {
            return 'Sera';
        }
        if ($by === 'app') {
            return 'SEMUST';
        }
        if (strpos((string) $by, 'site_admin:') === 0) {
            return sprintf(__('Site admin (%s)', 'semust'), substr($by, 11));
        }
        return (string) $by;
    }

    /** "Son güncelleme: 12 dk önce", or the 36-hour warning. */
    public static function freshness() {
        $panel = self::panel();
        $age = SEMUST_Sera_Decisions::age_hours($panel, time());
        if ($age === null) {
            return ['stale' => true, 'text' => __('Sera has not sent this site an update yet.', 'semust')];
        }
        if ($age >= self::STALE_HOURS) {
            return ['stale' => true, 'text' => sprintf(__('Sera has not reached this site for %d hours. A hosting firewall blocking SEMUST is the usual cause. Changes, Undo, Stop and Permissions keep working here.', 'semust'), (int) $age)];
        }
        return ['stale' => false, 'text' => sprintf(__('Last update: %s ago', 'semust'), human_time_diff((int) strtotime($panel['received_at']), time()))];
    }

    public static function app_url() {
        $panel = self::panel();
        return !empty($panel['app_url']) ? $panel['app_url'] : SEMUST_Connect::app_url();
    }

    // ------------------------------------------------------------------- dashboard and notice

    public static function dashboard_widget() {
        if (!current_user_can('manage_options') || !SEMUST_Sera::has_key() || !self::notify()['widget']) {
            return;
        }
        wp_add_dashboard_widget('semust_sera_today', __('Sera today', 'semust'), function () {
            $panel = self::panel();
            $status = isset($panel['status']) ? $panel['status'] : ['today_done' => 0, 'today_planned' => 0];
            $open = count(self::open_items());
            $state = self::state();
            echo '<div class="semust-admin semust-sera-widget">';
            echo '<p><span class="semust-pill semust-pill--' . esc_attr($state) . '">' . esc_html(self::state_label($state)) . '</span></p>';
            echo '<p class="semust-widget-counts" data-done="' . (int) $status['today_done'] . '" data-planned="' . (int) $status['today_planned'] . '" data-waiting="' . (int) $open . '">';
            echo esc_html(sprintf(__('Done today: %1$d of %2$d planned · Waiting for your approval: %3$d', 'semust'), (int) $status['today_done'], (int) $status['today_planned'], $open));
            echo '</p>';
            foreach (isset($panel['alerts']) ? array_slice($panel['alerts'], 0, 3) : [] as $a) {
                echo '<p class="semust-alert">' . esc_html($a['text']) . '</p>';
            }
            echo '<p><a class="button" href="' . esc_url(admin_url('admin.php?page=' . self::PAGE_OVERVIEW)) . '">' . esc_html__('Open Sera', 'semust') . '</a></p>';
            echo '</div>';
        });
    }

    /** An admin notice after Sera's daily work, on the Dashboard, off by default (plan 27 §3). */
    public static function daily_notice() {
        if (!current_user_can('manage_options') || !SEMUST_Sera::has_key() || !self::notify()['notice']) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->id !== 'dashboard') {
            return;
        }
        if (get_user_meta(get_current_user_id(), self::NOTICE_META, true) === SEMUST_Sera::today()) {
            return;
        }
        $panel = self::panel();
        $done = isset($panel['status']['today_done']) ? (int) $panel['status']['today_done'] : 0;
        $open = count(self::open_items());
        if ($done + $open === 0) {
            return;
        }
        $dismiss = wp_nonce_url(admin_url('admin-post.php?action=semust_sera_notice_dismiss'), 'semust_sera_notice_dismiss');
        echo '<div class="notice notice-info" id="semust-sera-daily-notice"><p>'
            . esc_html(sprintf(__('Sera made %1$d changes today; %2$d wait for your approval.', 'semust'), $done, $open))
            . ' <a href="' . esc_url(admin_url('admin.php?page=' . self::PAGE_OVERVIEW)) . '">' . esc_html__('Open Sera', 'semust') . '</a>'
            . ' · <a href="' . esc_url($dismiss) . '">' . esc_html__('Hide for today', 'semust') . '</a></p></div>';
    }

    // ------------------------------------------------------------------------------- editor

    /** Sera's changes on one post, newest first, without the restore data. */
    public static function post_changes($post_id) {
        $out = [];
        foreach (SEMUST_Changes::journal($post_id) as $e) {
            if (!is_array($e) || !isset($e['change_id'])) {
                continue;
            }
            $out[] = [
                'change_id' => $e['change_id'],
                'field'     => self::field_label(isset($e['field']) ? $e['field'] : ''),
                'before'    => SEMUST_Change_Journal::norm(isset($e['before']) ? $e['before'] : ''),
                'after'     => SEMUST_Change_Journal::norm(isset($e['after']) ? $e['after'] : ''),
                'by'        => self::by_label(isset($e['by']) ? $e['by'] : ''),
                'status'    => isset($e['status']) ? $e['status'] : 'applied',
                'at'        => isset($e['at']) ? $e['at'] : '',
            ];
        }
        return array_slice($out, 0, 20);
    }

    private static function editor_state($post_id) {
        return [
            'postId'  => (int) $post_id,
            'locked'  => get_post_meta($post_id, SEMUST_Sera_Access::LOCK_META, true) === '1',
            'changes' => self::post_changes($post_id),
        ];
    }

    /** The Gutenberg document panel "Semust Sera" (no build step: wp.element.createElement). */
    public static function editor_assets() {
        global $post;
        if (!current_user_can('manage_options') || !SEMUST_Sera::has_key() || !$post) {
            return;
        }
        wp_enqueue_script('semust-sera-editor', SEMUST_PLUGIN_URL . 'admin/js/editor-panel.js',
            ['wp-plugins', 'wp-edit-post', 'wp-element', 'wp-components'], SEMUST_VERSION, true);
        wp_localize_script('semust-sera-editor', 'semustSeraEditor', array_merge(self::editor_state($post->ID), [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('semust_sera_editor'),
            'i18n'    => [
                'title'    => __('Semust Sera', 'semust'),
                'editable' => __('Sera may edit this page', 'semust'),
                'none'     => __('Sera has not changed this page.', 'semust'),
                'undo'     => __('Undo', 'semust'),
                'undone'   => __('Undone', 'semust'),
                'failed'   => __('Could not undo: the field was edited since.', 'semust'),
            ],
        ]));
    }

    /** The editor panel's lock switch and undo: {op: lock|unlock|undo, post_id, change_id}. */
    public static function ajax_editor() {
        check_ajax_referer('semust_sera_editor', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        $op = isset($_POST['op']) ? sanitize_key(wp_unslash($_POST['op'])) : '';
        if (!$post_id || !get_post($post_id)) {
            wp_send_json_error(['message' => 'No such post'], 404);
        }
        if ($op === 'lock' || $op === 'unlock') {
            self::set_lock($post_id, $op === 'lock');
        } elseif ($op === 'undo') {
            $change_id = isset($_POST['change_id']) ? sanitize_text_field(wp_unslash($_POST['change_id'])) : '';
            if (SEMUST_Change_Journal::find(SEMUST_Changes::journal($post_id), $change_id) === null) {
                wp_send_json_error(['message' => 'Not a change on this post'], 404);
            }
            $res = self::undo_one($change_id);
            if (is_wp_error($res)) {
                wp_send_json_error(array_merge(['code' => str_replace('semust_', '', $res->get_error_code())], self::editor_state($post_id)), 409);
            }
        } else {
            wp_send_json_error(['message' => 'Unknown op'], 400);
        }
        wp_send_json_success(self::editor_state($post_id));
    }

    private static function set_lock($post_id, $locked) {
        $was = get_post_meta($post_id, SEMUST_Sera_Access::LOCK_META, true) === '1';
        if ($locked === $was) {
            return;
        }
        if ($locked) {
            update_post_meta($post_id, SEMUST_Sera_Access::LOCK_META, '1');
        } else {
            delete_post_meta($post_id, SEMUST_Sera_Access::LOCK_META);
        }
        SEMUST_Sera_Access::log(SEMUST_Sera_Access::site_admin(), 'admin', ($locked ? 'locked: ' : 'unlocked: ') . get_permalink($post_id));
    }

    /** The classic editor's box; hidden in the block editor, which has the document panel. */
    public static function meta_box() {
        if (!current_user_can('manage_options') || !SEMUST_Sera::has_key()) {
            return;
        }
        foreach (array_keys(SEMUST_Sera_Access::post_types()) as $type) {
            add_meta_box('semust-sera-box', __('Semust Sera', 'semust'), [__CLASS__, 'render_meta_box'], $type, 'side', 'default',
                ['__back_compat_meta_box' => true]);
        }
    }

    public static function render_meta_box($post) {
        $locked = get_post_meta($post->ID, SEMUST_Sera_Access::LOCK_META, true) === '1';
        wp_nonce_field('semust_sera_box', 'semust_sera_box_nonce');
        echo '<input type="hidden" name="semust_sera_box_present" value="1" />';
        echo '<p><label><input type="checkbox" name="semust_sera_editable" value="1" ' . checked(!$locked, true, false) . ' /> '
            . esc_html__('Sera may edit this page', 'semust') . '</label></p>';
        $changes = self::post_changes($post->ID);
        if (!$changes) {
            echo '<p class="description">' . esc_html__('Sera has not changed this page.', 'semust') . '</p>';
            return;
        }
        echo '<ul class="semust-sera-box-changes">';
        foreach ($changes as $c) {
            echo '<li><strong>' . esc_html($c['field']) . '</strong> · ' . esc_html($c['by']) . '<br />' . esc_html(wp_trim_words($c['after'], 12));
            if ($c['status'] === 'applied') {
                $url = wp_nonce_url(add_query_arg(['action' => 'semust_sera_undo', 'change_id' => $c['change_id'],
                    '_semust_back' => rawurlencode(get_edit_post_link($post->ID, 'raw'))], admin_url('admin-post.php')), 'semust_sera_undo');
                echo ' <a href="' . esc_url($url) . '">' . esc_html__('Undo', 'semust') . '</a>';
            } else {
                echo ' <em>' . esc_html__('Undone', 'semust') . '</em>';
            }
            echo '</li>';
        }
        echo '</ul>';
    }

    public static function save_meta_box($post_id, $post) {
        if (!isset($_POST['semust_sera_box_present'], $_POST['semust_sera_box_nonce'])) {
            return;
        }
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['semust_sera_box_nonce'])), 'semust_sera_box')) {
            return;
        }
        if (!current_user_can('manage_options') || wp_is_post_revision($post_id) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) {
            return;
        }
        self::set_lock($post_id, empty($_POST['semust_sera_editable']));
    }
}
