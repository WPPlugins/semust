<?php
/**
 * Heading level fixer — WordPress-facing shell.
 *
 * All decision logic lives in the two pure classes (SEMUST_Heading_Locator and
 * SEMUST_Heading_Mutator) which are unit tested without WordPress. This class
 * only does I/O: resolve the post, read, hand off, write, read back, roll back.
 */
class SEMUST_Headings {

    /** Feature-level requirements. Deliberately stricter than the plugin header. */
    const MIN_WP_VERSION  = '6.0';
    const MIN_PHP_VERSION = '7.4';

    const CHANGE_LOG_OPTION = 'semust_heading_changes';
    const CHANGE_LOG_LIMIT  = 50;

    /** @var SEMUST_Posts */
    private $posts;

    public function __construct($posts = null) {
        $this->posts = $posts instanceof SEMUST_Posts ? $posts : new SEMUST_Posts();
    }

    // ------------------------------------------------------------ environment

    /**
     * Is this install allowed to run the heading fixer at all?
     *
     * The plugin as a whole still supports WordPress 5.0 — llms.txt and post
     * sync work fine there. Only this feature is gated, so old sites keep
     * everything else.
     */
    public static function is_supported() {
        if (version_compare(get_bloginfo('version'), self::MIN_WP_VERSION, '<')) {
            return false;
        }
        if (version_compare(PHP_VERSION, self::MIN_PHP_VERSION, '<')) {
            return false;
        }
        return true;
    }

    /** Capability names advertised through /info. */
    public static function capabilities() {
        return self::is_supported() ? ['heading_fix'] : [];
    }

    public static function environment() {
        return [
            'wp_version'        => get_bloginfo('version'),
            'php_version'       => PHP_VERSION,
            'plugin_version'    => defined('SEMUST_VERSION') ? SEMUST_VERSION : null,
            'elementor_active'  => defined('ELEMENTOR_VERSION'),
            'elementor_version' => defined('ELEMENTOR_VERSION') ? ELEMENTOR_VERSION : null,
        ];
    }

    /**
     * Typed refusal for unsupported installs.
     *
     * The routes stay registered on purpose: an unregistered route would 404,
     * which is indistinguishable from "plugin too old". A typed 501 lets the
     * dashboard tell the user exactly what to upgrade.
     */
    private function unsupported_response() {
        return new WP_Error(
            'semust_unsupported_environment',
            __('This feature requires a newer WordPress version.', 'semust'),
            [
                'status'    => 501,
                'supported' => false,
                'reason'    => 'unsupported_environment',
                'requires'  => [
                    'wp'     => self::MIN_WP_VERSION,
                    'php'    => self::MIN_PHP_VERSION,
                    'plugin' => '1.6.0',
                ],
                'current'   => self::environment(),
            ]
        );
    }

    // ------------------------------------------------------------ REST: locate

    /**
     * Find a heading in page content. Never writes anything.
     */
    public function locate($request) {
        if (!self::is_supported()) {
            return $this->unsupported_response();
        }

        $target = $this->read_target($request);
        if (is_wp_error($target)) {
            return $target;
        }

        $post = $this->posts->find_by_url($target['url']);
        if (!$post) {
            return new WP_Error(
                'semust_post_not_found',
                __('No post found for this URL', 'semust'),
                ['status' => 404]
            );
        }

        $post_id = (int) $post['post_id'];
        $result  = SEMUST_Heading_Locator::locate(
            $post['content'],
            $this->read_elementor_data($post_id),
            ['text' => $target['text'], 'level' => $target['level']]
        );

        $result['post_id']   = $post_id;
        $result['post_type'] = isset($post['type']) ? $post['type'] : '';

        return rest_ensure_response($result);
    }

    // ------------------------------------------------------------- REST: apply

    /**
     * Apply a heading level change, one heading per call.
     *
     * There is intentionally no array form: bulk application is a product
     * constraint, not an omission.
     */
    public function apply($request) {
        if (!self::is_supported()) {
            return $this->unsupported_response();
        }

        $target = $this->read_target($request);
        if (is_wp_error($target)) {
            return $target;
        }

        $new_level = (int) $request->get_param('new_level');
        if ($new_level < 1 || $new_level > 6) {
            return new WP_Error(
                'semust_invalid_level',
                __('Heading level must be between 1 and 6', 'semust'),
                ['status' => 400]
            );
        }

        $post = $this->posts->find_by_url($target['url']);
        if (!$post) {
            return new WP_Error(
                'semust_post_not_found',
                __('No post found for this URL', 'semust'),
                ['status' => 404]
            );
        }

        $post_id = (int) $post['post_id'];

        // Re-locate from scratch rather than trusting offsets that travelled
        // through the network. If the page changed since preview, this diverges.
        $found = SEMUST_Heading_Locator::locate(
            $post['content'],
            $this->read_elementor_data($post_id),
            ['text' => $target['text'], 'level' => $target['level']]
        );

        if (empty($found['found'])) {
            return new WP_Error(
                'semust_heading_not_found',
                __('This heading is no longer in the page content', 'semust'),
                ['status' => 409, 'reason' => isset($found['reason']) ? $found['reason'] : 'not_found']
            );
        }

        $drift = $this->descriptor_drift($request, $found);
        if ($drift !== null) {
            return new WP_Error(
                'semust_content_changed',
                __('The page changed since the preview. Please preview again.', 'semust'),
                ['status' => 409, 'reason' => 'content_changed', 'mismatch' => $drift]
            );
        }

        $written = $this->change_level($post_id, $found, $new_level);
        if (is_wp_error($written)) {
            return $written;
        }
        return $this->success($post_id, $found, $new_level, $written['before'], $written['after'], $target['text']);
    }

    /**
     * Change one located heading's level. Shared by /heading-apply and the journaled
     * heading_level field of /change-apply (1.8).
     *
     * @return array|WP_Error ['before' => old content/tree, 'after' => new]
     */
    public function change_level($post_id, array $found, $new_level) {
        return $found['source'] === 'elementor_widget' || $found['source'] === 'elementor_raw'
            ? $this->apply_to_elementor($post_id, $found, $new_level)
            : $this->apply_to_post_content($post_id, $found, $new_level);
    }

    /** Locate a heading in the post's stored content (fresh, never cached). */
    public function find($post_id, $text, $level) {
        clean_post_cache($post_id);
        $post = get_post($post_id);
        if (!$post) {
            return ['found' => false, 'reason' => 'post_not_found'];
        }
        return SEMUST_Heading_Locator::locate($post->post_content, $this->read_elementor_data($post_id),
            ['text' => (string) $text, 'level' => (int) $level]);
    }

    /** Compare the descriptor the caller approved against what we just found. */
    private function descriptor_drift($request, array $found) {
        $checks = [
            'source'     => (string) $request->get_param('source'),
            'element_id' => (string) $request->get_param('element_id'),
            'field'      => (string) $request->get_param('field'),
        ];

        foreach ($checks as $key => $expected) {
            if ($expected === '') {
                continue; // caller did not pin this field
            }
            $actual = isset($found[$key]) ? (string) $found[$key] : '';
            if ($actual !== $expected) {
                return ['field' => $key, 'expected' => $expected, 'actual' => $actual];
            }
        }

        return null;
    }

    // ------------------------------------------------------------- write paths

    private function apply_to_elementor($post_id, array $found, $new_level) {
        $previous_raw = get_post_meta($post_id, '_elementor_data', true);
        $tree         = $this->decode_elementor($previous_raw);

        if ($tree === null) {
            return new WP_Error(
                'semust_elementor_data_unreadable',
                __('Could not read Elementor data for this page', 'semust'),
                ['status' => 500]
            );
        }

        $element_id = $found['element_id'];

        if ($found['mode'] === 'scalar') {
            $settings = $this->find_element_settings($tree, $element_id);
            if ($settings === null) {
                return $this->write_error('element_not_found');
            }

            $mutated = SEMUST_Heading_Mutator::set_header_size($settings, $found['current_level'], $new_level);
            if (!$mutated['ok']) {
                return $this->write_error($mutated['reason']);
            }

            $updated = SEMUST_Heading_Mutator::replace_element_settings($tree, $element_id, $mutated['settings']);
        } else {
            $settings = $this->find_element_settings($tree, $element_id);
            if ($settings === null) {
                return $this->write_error('element_not_found');
            }

            $field = $found['field'];
            $html  = isset($settings[$field]) ? (string) $settings[$field] : '';

            $mutated = SEMUST_Heading_Mutator::splice_level(
                $html,
                $found['digit_positions'],
                $found['current_level'],
                $new_level
            );
            if (!$mutated['ok']) {
                return $this->write_error($mutated['reason']);
            }

            $updated = SEMUST_Heading_Mutator::replace_element_field($tree, $element_id, $field, $mutated['content']);
        }

        if (!$updated['ok']) {
            return $this->write_error($updated['reason']);
        }

        $encoded = SEMUST_Heading_Mutator::encode_tree($updated['elements']);
        if ($encoded === null) {
            return $this->write_error('encode_failed');
        }

        update_post_meta($post_id, '_elementor_data', wp_slash($encoded));

        // Read back from the database and prove we stored what we intended.
        $stored = get_post_meta($post_id, '_elementor_data', true);
        if ($this->decode_elementor($stored) !== $updated['elements']) {
            update_post_meta($post_id, '_elementor_data', wp_slash($previous_raw));
            return $this->write_error('readback_mismatch');
        }

        $this->clear_elementor_cache($post_id);
        SEMUST_Cache::purge_post($post_id);

        return ['before' => $previous_raw, 'after' => $stored];
    }

    /**
     * Written through SEMUST_Content_Writer ($wpdb, read back, exact rollback) since 1.8. Before,
     * this went through wp_update_post, which runs kses for API requests (no user) and would strip
     * iframes from the content, and from the original on rollback too.
     */
    private function apply_to_post_content($post_id, array $found, $new_level) {
        $r = SEMUST_Content_Writer::post_content($post_id, function ($html) use ($found, $new_level) {
            return SEMUST_Heading_Mutator::splice_level($html, $found['digit_positions'], $found['current_level'], $new_level);
        });
        if (empty($r['ok'])) {
            return $this->write_error($r['reason']);
        }
        SEMUST_Cache::purge_post($post_id);
        return ['before' => $r['before'], 'after' => $r['after']];
    }

    // ----------------------------------------------------------------- helpers

    private function success($post_id, array $found, $new_level, $before, $after, $text) {
        $this->record_change($post_id, $found, $new_level, $before, $after);

        // Journaled since 1.8, so a heading fix from the app can be undone with /change-undo.
        $change_id = wp_generate_uuid4();
        SEMUST_Changes::journal_add($post_id, SEMUST_Change_Journal::entry(
            $change_id, 'heading_level', ['text' => (string) $text, 'level' => (int) $new_level],
            (int) $found['current_level'], (int) $new_level,
            SEMUST_Field_Heading_Level::restore_data($found), 'app', gmdate('c')
        ));

        return rest_ensure_response([
            'success'           => true,
            'change_id'         => $change_id,
            'post_id'           => $post_id,
            'source'            => $found['source'],
            'element_id'        => isset($found['element_id']) ? $found['element_id'] : null,
            'field'             => isset($found['field']) ? $found['field'] : null,
            'previous_level'    => (int) $found['current_level'],
            'new_level'         => (int) $new_level,
            'hash_before'       => hash('sha256', (string) $before),
            'hash_after'        => hash('sha256', (string) $after),
            'bytes_changed'     => count($found['digit_positions']) ?: 1,
            'readback_verified' => true,
        ]);
    }

    private function write_error($reason) {
        return new WP_Error(
            'semust_heading_write_refused',
            __('The change was refused by a safety check and nothing was written.', 'semust'),
            ['status' => 409, 'reason' => $reason]
        );
    }

    private function read_target($request) {
        $url = esc_url_raw((string) $request->get_param('url'));
        if (empty($url)) {
            return new WP_Error('semust_missing_url', __('URL is required', 'semust'), ['status' => 400]);
        }

        $text = trim(wp_unslash((string) $request->get_param('text')));
        if ($text === '') {
            return new WP_Error('semust_missing_text', __('Heading text is required', 'semust'), ['status' => 400]);
        }

        $level = (int) $request->get_param('current_level');
        if ($level < 1 || $level > 6) {
            return new WP_Error('semust_invalid_level', __('Heading level must be between 1 and 6', 'semust'), ['status' => 400]);
        }

        return ['url' => $url, 'text' => $text, 'level' => $level];
    }

    /** @return array|null Decoded tree, or null when unusable. */
    private function read_elementor_data($post_id) {
        $raw = get_post_meta($post_id, '_elementor_data', true);
        return $this->decode_elementor($raw);
    }

    private function decode_elementor($raw) {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function find_element_settings(array $tree, $element_id) {
        $settings = null;

        SEMUST_Heading_Locator::walk($tree, function ($element) use ($element_id, &$settings) {
            if (isset($element['id']) && (string) $element['id'] === (string) $element_id) {
                $settings = isset($element['settings']) && is_array($element['settings']) ? $element['settings'] : [];
            }
        });

        return $settings;
    }

    /**
     * Elementor caches generated CSS per post; stale CSS after a tag change can
     * make the page look broken even though the markup is correct.
     */
    private function clear_elementor_cache($post_id) {
        delete_post_meta($post_id, '_elementor_css');

        if (class_exists('\Elementor\Plugin')) {
            $elementor = \Elementor\Plugin::$instance;
            if ($elementor && isset($elementor->files_manager)) {
                $elementor->files_manager->clear_cache();
            }
        }
    }

    /** Keep a short, hashed audit trail so a change can be traced or undone. */
    private function record_change($post_id, array $found, $new_level, $before, $after) {
        $log = get_option(self::CHANGE_LOG_OPTION, []);
        if (!is_array($log)) {
            $log = [];
        }

        array_unshift($log, [
            'post_id'        => (int) $post_id,
            'source'         => $found['source'],
            'element_id'     => isset($found['element_id']) ? $found['element_id'] : null,
            'field'          => isset($found['field']) ? $found['field'] : null,
            'previous_level' => (int) $found['current_level'],
            'new_level'      => (int) $new_level,
            'hash_before'    => hash('sha256', (string) $before),
            'hash_after'     => hash('sha256', (string) $after),
            'applied_at'     => gmdate('c'),
        ]);

        update_option(self::CHANGE_LOG_OPTION, array_slice($log, 0, self::CHANGE_LOG_LIMIT), false);
    }
}
