<?php
/**
 * The two safe ways to change page content, shared by links, headings and image alt text.
 * Moved here from SEMUST_Links (1.7.0) unchanged, so every content write has the same contract:
 * change one thing through $mutate, write, read back, roll back on any mismatch.
 *
 * $mutate gets the current text and returns ['ok' => true, 'content' => new] or
 * ['ok' => false, 'reason' => …]. The writers return ['ok' => true, 'before', 'after'] or
 * ['ok' => false, 'reason' => …]; the caller turns a reason into its own error.
 */
class SEMUST_Content_Writer {

    /**
     * post_content, written straight to the row rather than through wp_update_post. API requests
     * run with no logged-in user, so wp_update_post passes content through kses, which strips
     * iframes and other embeds, and a rollback through the same path strips them from the
     * ORIGINAL too. A direct write stores exactly the verified bytes, a rollback restores exactly
     * the old ones, and the post's modified date stays put.
     */
    public static function post_content($post_id, callable $mutate) {
        global $wpdb;

        clean_post_cache($post_id);
        $post = get_post($post_id);
        if (!$post) {
            return ['ok' => false, 'reason' => 'post_not_found'];
        }
        $before  = $post->post_content;
        $mutated = $mutate($before);
        if (empty($mutated['ok'])) {
            return ['ok' => false, 'reason' => isset($mutated['reason']) ? $mutated['reason'] : 'mutate_failed'];
        }

        $set = function ($content) use ($wpdb, $post_id) {
            $ok = $wpdb->update($wpdb->posts, ['post_content' => $content], ['ID' => $post_id], ['%s'], ['%d']);
            clean_post_cache($post_id);
            return $ok !== false;
        };
        if (!$set($mutated['content'])) {
            return ['ok' => false, 'reason' => 'write_failed'];
        }
        $stored = $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $post_id));
        if ($stored !== $mutated['content']) {
            $set($before);
            return ['ok' => false, 'reason' => 'readback_mismatch'];
        }
        return ['ok' => true, 'before' => $before, 'after' => $mutated['content']];
    }

    /**
     * One string field of one Elementor element. replace_element_field refuses if anything other
     * than that field changed; the tree is read back and restored on any mismatch.
     */
    public static function elementor_field($post_id, $element_id, $field, callable $mutate) {
        $previous_raw = get_post_meta($post_id, '_elementor_data', true);
        $tree = is_string($previous_raw) && $previous_raw !== '' ? json_decode($previous_raw, true) : null;
        if (!is_array($tree)) {
            return ['ok' => false, 'reason' => 'elementor_data_unreadable'];
        }

        $settings = self::elementor_settings($tree, $element_id);
        if ($settings === null || !isset($settings[$field]) || !is_string($settings[$field])) {
            return ['ok' => false, 'reason' => 'element_not_found'];
        }

        $before  = $settings[$field];
        $mutated = $mutate($before);
        if (empty($mutated['ok'])) {
            return ['ok' => false, 'reason' => isset($mutated['reason']) ? $mutated['reason'] : 'mutate_failed'];
        }

        $updated = SEMUST_Heading_Mutator::replace_element_field($tree, $element_id, $field, $mutated['content']);
        if (empty($updated['ok'])) {
            return ['ok' => false, 'reason' => $updated['reason']];
        }
        $encoded = SEMUST_Heading_Mutator::encode_tree($updated['elements']);
        if ($encoded === null) {
            return ['ok' => false, 'reason' => 'encode_failed'];
        }

        // update_post_meta, not wp_update_post: the post's modified date stays as it was.
        update_post_meta($post_id, '_elementor_data', wp_slash($encoded));

        $stored = get_post_meta($post_id, '_elementor_data', true);
        if (json_decode((string) $stored, true) !== $updated['elements']) {
            update_post_meta($post_id, '_elementor_data', wp_slash($previous_raw));
            return ['ok' => false, 'reason' => 'readback_mismatch'];
        }

        // Markup changed, not styles: Elementor's CSS stays valid and is NOT regenerated (that
        // rebuilds every page's CSS). Only the rendered-element cache must go.
        delete_post_meta($post_id, '_elementor_element_cache');

        return ['ok' => true, 'before' => $before, 'after' => $mutated['content']];
    }

    /**
     * The whole Elementor tree in one write (B10b's link fields change every widget that links one
     * address, all or nothing). $mutate gets the decoded tree and returns ['ok' => true, 'tree' => new]
     * or ['ok' => false, 'reason']; the caller's pure code proves the change is only its own.
     */
    public static function elementor_tree_write($post_id, callable $mutate) {
        $previous_raw = get_post_meta($post_id, '_elementor_data', true);
        $tree = is_string($previous_raw) && $previous_raw !== '' ? json_decode($previous_raw, true) : null;
        if (!is_array($tree)) {
            return ['ok' => false, 'reason' => 'elementor_data_unreadable'];
        }
        $mutated = $mutate($tree);
        if (empty($mutated['ok'])) {
            return ['ok' => false, 'reason' => isset($mutated['reason']) ? $mutated['reason'] : 'mutate_failed'];
        }
        $encoded = SEMUST_Heading_Mutator::encode_tree($mutated['tree']);
        if ($encoded === null) {
            return ['ok' => false, 'reason' => 'encode_failed'];
        }
        update_post_meta($post_id, '_elementor_data', wp_slash($encoded));
        $stored = get_post_meta($post_id, '_elementor_data', true);
        if (json_decode((string) $stored, true) !== $mutated['tree']) {
            update_post_meta($post_id, '_elementor_data', wp_slash($previous_raw));
            return ['ok' => false, 'reason' => 'readback_mismatch'];
        }
        delete_post_meta($post_id, '_elementor_element_cache');
        return ['ok' => true, 'before' => $tree, 'after' => $mutated['tree']];
    }

    /**
     * The decoded Elementor tree when Elementor renders this post, else null. _elementor_data can
     * outlive a switch back to the WordPress editor, and with Elementor deactivated WordPress
     * renders post_content even for builder pages; then post_content is what must be edited.
     */
    public static function elementor_tree($post_id) {
        if (!defined('ELEMENTOR_VERSION') || get_post_meta($post_id, '_elementor_edit_mode', true) !== 'builder') {
            return null;
        }
        $raw = get_post_meta($post_id, '_elementor_data', true);
        $tree = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        return is_array($tree) && !empty($tree) ? $tree : null;
    }

    public static function elementor_settings(array $tree, $element_id) {
        $settings = null;
        SEMUST_Heading_Locator::walk($tree, function ($el) use ($element_id, &$settings) {
            if (isset($el['id']) && (string) $el['id'] === (string) $element_id) {
                $settings = isset($el['settings']) && is_array($el['settings']) ? $el['settings'] : [];
            }
        });
        return $settings;
    }
}
