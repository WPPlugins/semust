<?php
/**
 * A person edited what Sera wrote (Sera plan 13 "Heartbeat", part B11d). When a post is saved in
 * WordPress, the fields Sera changed on it are read again; one that no longer holds Sera's value is
 * told to Sera with the next pull (a decision "edited"), and Sera closes that change: it won't
 * measure, undo or rewrite what a person now owns.
 *
 * It is a pull like everything else between the plugin and Semust: the plugin makes no outbound call
 * (wordpress.org guideline 7; plan 02), so there is no webhook, no secret and no public receiver.
 */
class SEMUST_Sera_Edits {

    /** @var array post id => true */
    private static $saved = [];

    public static function init() {
        add_action('save_post', [__CLASS__, 'saved'], 99, 2);
        add_action('shutdown', [__CLASS__, 'check']);
    }

    /** SEO plugins save their own fields on save_post too, some later than any priority here: look at the end. */
    public static function saved($post_id, $post) {
        if (!wp_is_post_revision($post_id) && !wp_is_post_autosave($post_id) && SEMUST_Changes::journal($post_id)) {
            self::$saved[(int) $post_id] = true;
        }
    }

    public static function check() {
        if (!self::$saved || !SEMUST_Sera::has_key()) {
            return;
        }
        foreach (array_slice(array_keys(self::$saved), 0, 20) as $post_id) {
            try {
                foreach (self::edited($post_id) as $change_id) {
                    SEMUST_Sera_Panel::record_edit($change_id);
                }
            } catch (\Throwable $e) {
                // A saved post must never fail for this.
            }
        }
        self::$saved = [];
    }

    /** The change ids of a post whose field holds something else now. */
    public static function edited($post_id) {
        $obj = SEMUST_Resolver::post_object($post_id);
        if (is_wp_error($obj)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach (SEMUST_Changes::journal($post_id) as $e) { // newest first: an older change of the same field was ours to replace
            if (!is_array($e) || !isset($e['change_id'], $e['field']) || (isset($e['by']) ? $e['by'] : '') !== 'sera' || (isset($e['status']) ? $e['status'] : '') !== 'applied') {
                continue;
            }
            $key = $e['field'] . '|' . wp_json_encode(isset($e['ref']) ? $e['ref'] : []);
            $field = SEMUST_Fields::get($e['field']);
            if (isset($seen[$key]) || !$field) {
                continue;
            }
            $seen[$key] = true;
            $now = $field->current($obj, $e);
            if (is_wp_error($now) || !SEMUST_Change_Journal::same($now, $e['after'])) {
                $out[] = $e['change_id'];
            }
        }
        return $out;
    }
}
