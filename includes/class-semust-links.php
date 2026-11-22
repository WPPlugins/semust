<?php
/**
 * Internal link apply/undo — WordPress-facing shell.
 *
 * All placement decisions live in SEMUST_Link_Inserter (pure, unit tested).
 * This class only does I/O: resolve the post, pick the content that actually
 * renders, write, read back, roll back, and keep an undo record.
 *
 * Safety contract, in order:
 *  1. The only bytes ever added are `<a href="…">` and `</a>` around the anchor;
 *     the inserter proves that removing them gives the original back.
 *  2. What is written is read back from the database; any difference rolls the
 *     write back and refuses.
 *  3. Every applied link is recorded on the post (_semust_internal_links), and
 *     /link-undo removes exactly that link again — even if the post was edited
 *     elsewhere in the meantime.
 * The dashboard adds a fourth check after this one returns: it fetches the live
 * page and undoes the change when the page differs by more than the link.
 */
class SEMUST_Links {

    const UNDO_META  = '_semust_internal_links';
    const UNDO_LIMIT = 50; // per post

    /** @var SEMUST_Posts */
    private $posts;

    public function __construct($posts = null) {
        $this->posts = $posts instanceof SEMUST_Posts ? $posts : new SEMUST_Posts();
    }

    /** Capability names advertised through /info. Same environment floor as the heading fixer. */
    public static function capabilities() {
        return SEMUST_Headings::is_supported() ? ['internal_link'] : [];
    }

    // ----------------------------------------------------------- REST: locate

    /** Where would the link go? Never writes anything. */
    public function locate($request) {
        $ctx = $this->context($request);
        if (is_wp_error($ctx)) {
            return $ctx;
        }

        $found = SEMUST_Link_Inserter::locate($ctx['post']['content'], $ctx['elementor'], $ctx['target']);
        $found['post_id']   = $ctx['post_id'];
        $found['post_type'] = isset($ctx['post']['type']) ? $ctx['post']['type'] : '';
        $found['builder']   = $ctx['elementor'] !== null ? 'elementor' : 'wordpress';
        unset($found['start'], $found['end'], $found['anchor_html']); // re-derived at apply time, never trusted from the wire

        return rest_ensure_response($found);
    }

    // ------------------------------------------------------------ REST: apply

    /** Add one internal link. One link per call, by design. */
    public function apply($request) {
        $ctx = $this->context($request);
        if (is_wp_error($ctx)) {
            return $ctx;
        }

        // Re-locate from the stored content rather than trusting anything from
        // the preview: if the page changed since, this diverges and refuses.
        $found = SEMUST_Link_Inserter::locate($ctx['post']['content'], $ctx['elementor'], $ctx['target']);
        if (empty($found['found'])) {
            $reason = isset($found['reason']) ? $found['reason'] : 'not_found';
            return new WP_Error(
                $reason === 'already_linked' ? 'semust_already_linked' : 'semust_link_spot_not_found',
                $reason === 'already_linked'
                    ? __('This page already links to the target.', 'semust')
                    : __('The paragraph or anchor text is no longer in the page.', 'semust'),
                ['status' => 409, 'reason' => $reason]
            );
        }

        $pinned = (string) $request->get_param('source');
        if ($pinned !== '' && $pinned !== $found['source']) {
            return new WP_Error('semust_content_changed', __('The page changed since the preview. Please preview again.', 'semust'),
                ['status' => 409, 'reason' => 'content_changed']);
        }

        $url  = $ctx['target']['url'];
        $wrap = function ($html) use ($found, $url) {
            // The field is re-read at write time; if it moved since locate, the
            // offsets no longer point at the anchor and nothing is written.
            if (substr($html, $found['start'], $found['end'] - $found['start']) !== $found['anchor_html']) {
                return ['ok' => false, 'reason' => 'content_changed'];
            }
            return SEMUST_Link_Inserter::wrap($html, $found['start'], $found['end'], $url);
        };

        $result = $found['source'] === 'elementor_widget'
            ? $this->write_elementor($ctx['post_id'], $found['element_id'], $found['field'], $wrap)
            : $this->write_post_content($ctx['post_id'], $wrap);
        if (is_wp_error($result)) {
            return $result;
        }

        $open        = '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">';
        $anchor_html = $found['anchor_html'];
        $change      = [
            'change_id'   => wp_generate_uuid4(),
            'url'         => $url,
            'source'      => $found['source'],
            'element_id'  => $found['element_id'],
            'field'       => $found['field'],
            'needle'      => $open . $anchor_html . '</a>',
            'anchor_html' => $anchor_html,
            'hash_before' => hash('sha256', $result['before']),
            'hash_after'  => hash('sha256', $result['after']),
            'applied_at'  => gmdate('c'),
        ];
        $this->remember($ctx['post_id'], $change);
        $this->after_write($ctx['post_id']);

        return rest_ensure_response([
            'success'           => true,
            'post_id'           => $ctx['post_id'],
            'change_id'         => $change['change_id'],
            'source'            => $found['source'],
            'element_id'        => $found['element_id'],
            'field'             => $found['field'],
            'inserted'          => $change['needle'],
            'bytes_added'       => strlen($open) + 4,
            'hash_before'       => $change['hash_before'],
            'hash_after'        => $change['hash_after'],
            'readback_verified' => true,
        ]);
    }

    // ------------------------------------------------------------- REST: undo

    /**
     * Remove a link this plugin added. Identified by the source page and the
     * target URL (optionally a change_id); only links recorded in our own undo
     * log are ever touched, never links the author made by hand.
     */
    public function undo($request) {
        if (!SEMUST_Headings::is_supported()) {
            return $this->unsupported();
        }

        $source_url = esc_url_raw((string) $request->get_param('url'));
        $target_url = esc_url_raw((string) $request->get_param('target_url'));
        $change_id  = sanitize_text_field((string) $request->get_param('change_id'));

        $post = $source_url !== '' ? $this->posts->find_by_url($source_url) : null;
        if (!$post) {
            return new WP_Error('semust_post_not_found', __('No post found for this URL', 'semust'), ['status' => 404]);
        }
        $post_id = (int) $post['post_id'];

        $log    = $this->changes($post_id);
        $change = null;
        foreach ($log as $entry) {
            if (($change_id !== '' && $entry['change_id'] === $change_id) || ($change_id === '' && $entry['url'] === $target_url)) {
                $change = $entry;
                break; // newest first
            }
        }
        if ($change === null) {
            return new WP_Error('semust_change_not_found', __('No link added by SEMUST was found for this target.', 'semust'),
                ['status' => 404, 'reason' => 'change_not_found']);
        }

        $strip = function ($html) use ($change) {
            $count = substr_count($html, $change['needle']);
            if ($count === 0) {
                return ['ok' => false, 'reason' => 'link_already_removed'];
            }
            if ($count > 1) {
                return ['ok' => false, 'reason' => 'ambiguous'];
            }
            $at  = strpos($html, $change['needle']);
            $new = substr($html, 0, $at) . $change['anchor_html'] . substr($html, $at + strlen($change['needle']));
            // The only bytes removed are the two tags we once added.
            if (strlen($html) - strlen($new) !== strlen($change['needle']) - strlen($change['anchor_html'])) {
                return ['ok' => false, 'reason' => 'verify_failed'];
            }
            return ['ok' => true, 'content' => $new];
        };

        $result = $change['source'] === 'elementor_widget'
            ? $this->write_elementor($post_id, $change['element_id'], $change['field'], $strip)
            : $this->write_post_content($post_id, $strip);

        if (is_wp_error($result)) {
            $data = $result->get_error_data();
            if (is_array($data) && isset($data['reason']) && $data['reason'] === 'link_already_removed') {
                // Someone removed it by hand: the page is already in the undone state.
                $this->forget($post_id, $change['change_id']);
                return rest_ensure_response(['success' => true, 'post_id' => $post_id, 'already_removed' => true]);
            }
            return $result;
        }

        $this->forget($post_id, $change['change_id']);
        $this->after_write($post_id);

        return rest_ensure_response([
            'success'           => true,
            'post_id'           => $post_id,
            'change_id'         => $change['change_id'],
            'removed'           => $change['needle'],
            'readback_verified' => true,
        ]);
    }

    // ------------------------------------------------------------ write paths
    //
    // Both moved to SEMUST_Content_Writer (1.8), shared with headings and image alt text.

    /** @return array|WP_Error ['before' => old field, 'after' => new field] */
    private function write_elementor($post_id, $element_id, $field, callable $mutate) {
        return $this->written(SEMUST_Content_Writer::elementor_field($post_id, $element_id, $field, $mutate));
    }

    /** @return array|WP_Error ['before' => old content, 'after' => new content] */
    private function write_post_content($post_id, callable $mutate) {
        return $this->written(SEMUST_Content_Writer::post_content($post_id, $mutate));
    }

    private function written(array $r) {
        return empty($r['ok']) ? $this->refuse($r['reason']) : ['before' => $r['before'], 'after' => $r['after']];
    }

    // ----------------------------------------------------------------- helpers

    private function context($request) {
        if (!SEMUST_Headings::is_supported()) {
            return $this->unsupported();
        }

        $source_url = esc_url_raw((string) $request->get_param('url'));
        $target_url = esc_url_raw((string) $request->get_param('target_url'));
        $paragraph  = trim(wp_unslash((string) $request->get_param('paragraph_text')));
        $anchor     = trim(wp_unslash((string) $request->get_param('anchor_text')));

        if ($source_url === '' || $target_url === '' || $paragraph === '' || $anchor === '') {
            return new WP_Error('semust_missing_params', __('url, target_url, paragraph_text and anchor_text are required', 'semust'), ['status' => 400]);
        }
        if (!$this->is_own_site($target_url)) {
            // Internal links only: a leaked API key must not be able to plant external links.
            return new WP_Error('semust_external_target', __('The target must be a page on this site.', 'semust'), ['status' => 400]);
        }

        $post = $this->posts->find_by_url($source_url);
        if (!$post) {
            return new WP_Error('semust_post_not_found', __('No post found for this URL', 'semust'), ['status' => 404]);
        }
        $post_id = (int) $post['post_id'];

        return [
            'post'      => $post,
            'post_id'   => $post_id,
            'elementor' => $this->elementor_tree($post_id),
            'target'    => ['paragraph' => $paragraph, 'anchor' => $anchor, 'url' => $target_url],
        ];
    }

    private function elementor_tree($post_id) {
        return SEMUST_Content_Writer::elementor_tree($post_id);
    }

    private function is_own_site($url) {
        $host = wp_parse_url($url, PHP_URL_HOST);
        $home = wp_parse_url(home_url(), PHP_URL_HOST);
        $strip = function ($h) {
            return strtolower(preg_replace('/^www\./i', '', (string) $h));
        };
        return $host && $home && $strip($host) === $strip($home);
    }

    private function changes($post_id) {
        $log = get_post_meta($post_id, self::UNDO_META, true);
        return is_array($log) ? $log : [];
    }

    private function remember($post_id, array $change) {
        $log = $this->changes($post_id);
        array_unshift($log, $change);
        update_post_meta($post_id, self::UNDO_META, array_slice($log, 0, self::UNDO_LIMIT));
    }

    private function forget($post_id, $change_id) {
        $log = array_values(array_filter($this->changes($post_id), function ($e) use ($change_id) {
            return $e['change_id'] !== $change_id;
        }));
        if ($log) {
            update_post_meta($post_id, self::UNDO_META, $log);
        } else {
            delete_post_meta($post_id, self::UNDO_META);
        }
    }

    /** Purge page caches so the dashboard's live check sees the new page (SEMUST_Cache, 1.8). */
    private function after_write($post_id) {
        SEMUST_Cache::purge_post($post_id);
    }

    private function refuse($reason) {
        return new WP_Error(
            'semust_link_write_refused',
            __('The change was refused by a safety check and nothing was written.', 'semust'),
            ['status' => 409, 'reason' => $reason]
        );
    }

    private function unsupported() {
        return new WP_Error('semust_unsupported_environment', __('This feature requires a newer WordPress version.', 'semust'),
            ['status' => 501, 'supported' => false, 'reason' => 'unsupported_environment',
             'requires' => ['wp' => SEMUST_Headings::MIN_WP_VERSION, 'php' => SEMUST_Headings::MIN_PHP_VERSION, 'plugin' => '1.7.0']]);
    }
}
