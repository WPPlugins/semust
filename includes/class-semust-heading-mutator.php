<?php
/**
 * Heading mutator — changes a heading LEVEL and nothing else.
 *
 * Like the locator this class is PURE: strings and arrays in, strings and arrays
 * out, no WordPress calls. Every safety gate below is therefore provable by unit
 * test, independently of the write path.
 *
 * THE CORE INVARIANT
 * ------------------
 * Turning <h3> into <h2> changes exactly two bytes — the digit in the opening
 * tag and the digit in the closing tag — and does NOT change the string length.
 * (A Gutenberg block adds a third digit, in its {"level":N} comment.)
 *
 * That makes content loss detectable with a length comparison alone. If a bug
 * ever produced a truncated or emptied string, gate 1 rejects it before the
 * caller is allowed to write anything.
 */
class SEMUST_Heading_Mutator {

    const MIN_LEVEL = 1;
    const MAX_LEVEL = 6;

    /**
     * Rewrite a heading level inside raw content by splicing single digits.
     *
     * @param string $content         Current field/post content.
     * @param array  $digit_positions Byte offsets that each hold the level digit.
     * @param int    $current_level
     * @param int    $new_level
     * @return array ['ok' => bool, 'content' => string|null, 'reason' => string|null]
     */
    public static function splice_level($content, array $digit_positions, $current_level, $new_level) {
        $content       = (string) $content;
        $current_level = (int) $current_level;
        $new_level     = (int) $new_level;

        $invalid = self::validate_levels($current_level, $new_level);
        if ($invalid !== null) {
            return self::fail($invalid);
        }

        if (empty($digit_positions)) {
            return self::fail('no_positions');
        }

        if ($content === '') {
            return self::fail('empty_source');
        }

        $old_digit = (string) $current_level;
        $new_digit = (string) $new_level;

        // Every target byte must currently hold the level we expect. This is the
        // drift check at byte granularity.
        foreach ($digit_positions as $pos) {
            if (!is_int($pos) || $pos < 0 || $pos >= strlen($content)) {
                return self::fail('position_out_of_range');
            }
            if ($content[$pos] !== $old_digit) {
                return self::fail('unexpected_byte_at_position');
            }
        }

        $new_content = $content;
        foreach ($digit_positions as $pos) {
            $new_content[$pos] = $new_digit;
        }

        $gate = self::verify($content, $new_content, $digit_positions, $old_digit, $new_digit);
        if ($gate !== null) {
            return self::fail($gate);
        }

        return ['ok' => true, 'content' => $new_content, 'reason' => null];
    }

    /**
     * All safety gates. Returns null when everything passes, otherwise the name
     * of the gate that failed.
     *
     * These are deliberately redundant with splice_level(): they re-derive the
     * guarantees from the two strings alone, so a bug in offset computation is
     * still caught here.
     */
    public static function verify($old, $new, array $digit_positions, $old_digit, $new_digit) {
        // Gate 7 — never write emptiness.
        if ($old === '' || $new === '') {
            return 'gate_empty';
        }

        // Gate 1 — length must be identical. Alone this makes content loss impossible.
        if (strlen($old) !== strlen($new)) {
            return 'gate_length_changed';
        }

        // Gates 2 & 3 — exactly the expected bytes differ, at exactly the expected offsets.
        $expected = array_values(array_unique(array_map('intval', $digit_positions)));
        sort($expected);

        $diffs = [];
        $len   = strlen($old);
        for ($i = 0; $i < $len; $i++) {
            if ($old[$i] !== $new[$i]) {
                $diffs[] = $i;
                if (count($diffs) > count($expected)) {
                    return 'gate_too_many_bytes_changed';
                }
            }
        }

        if ($diffs !== $expected) {
            return 'gate_unexpected_diff_positions';
        }

        // Gate 4 — the changed bytes are the level digits, nothing else.
        foreach ($diffs as $pos) {
            if ($old[$pos] !== $old_digit || $new[$pos] !== $new_digit) {
                return 'gate_not_a_level_digit';
            }
        }

        // Gate 5 — independent proof: blank out every heading level digit in both
        // strings; what remains must be byte identical. If any other character
        // moved, this fails regardless of what the offsets claimed.
        if (self::normalize_levels($old) !== self::normalize_levels($new)) {
            return 'gate_content_differs';
        }

        // Gate 6 — no heading was added or removed.
        if (self::count_heading_tags($old) !== self::count_heading_tags($new)) {
            return 'gate_heading_count_changed';
        }

        return null;
    }

    /**
     * Replace every heading level digit with a placeholder so two strings can be
     * compared while ignoring the one thing we are allowed to change.
     */
    public static function normalize_levels($s) {
        $s = preg_replace('#<(/?)h[1-6]\b#i', '<$1h#', (string) $s);
        $s = preg_replace('#("level"\s*:\s*)[1-6]#', '$1#', (string) $s);
        return (string) $s;
    }

    /** Count opening heading tags. */
    public static function count_heading_tags($s) {
        return preg_match_all('#<h[1-6]\b#i', (string) $s);
    }

    // ------------------------------------------------- Elementor scalar field

    /**
     * Change an Elementor Heading widget's header_size and prove nothing else
     * in its settings moved.
     *
     * @return array ['ok' => bool, 'settings' => array|null, 'reason' => string|null]
     */
    public static function set_header_size(array $settings, $current_level, $new_level) {
        $current_level = (int) $current_level;
        $new_level     = (int) $new_level;

        $invalid = self::validate_levels($current_level, $new_level);
        if ($invalid !== null) {
            return ['ok' => false, 'settings' => null, 'reason' => $invalid];
        }

        $existing = isset($settings['header_size'])
            ? (string) $settings['header_size']
            : SEMUST_Heading_Locator::DEFAULT_HEADER_SIZE;

        if (SEMUST_Heading_Locator::level_from_tag($existing) !== $current_level) {
            return ['ok' => false, 'settings' => null, 'reason' => 'unexpected_header_size'];
        }

        $new_settings = $settings;
        $new_settings['header_size'] = 'h' . $new_level;

        $gate = self::verify_settings($settings, $new_settings, 'header_size');
        if ($gate !== null) {
            return ['ok' => false, 'settings' => null, 'reason' => $gate];
        }

        return ['ok' => true, 'settings' => $new_settings, 'reason' => null];
    }

    /**
     * Prove that exactly one key changed and every other key is byte identical.
     */
    public static function verify_settings(array $old, array $new, $field) {
        $old_keys = array_keys($old);
        $new_keys = array_keys($new);
        sort($old_keys);
        sort($new_keys);

        // header_size may be newly introduced when it was previously implicit.
        $added = array_diff($new_keys, $old_keys);
        if ($added !== [] && array_values($added) !== [$field]) {
            return 'gate_settings_keys_added';
        }
        if (array_diff($old_keys, $new_keys) !== []) {
            return 'gate_settings_keys_removed';
        }

        foreach ($old as $key => $value) {
            if ($key === $field) {
                continue;
            }
            if (!array_key_exists($key, $new)) {
                return 'gate_settings_keys_removed';
            }
            if (serialize($value) !== serialize($new[$key])) {
                return 'gate_settings_value_changed';
            }
        }

        return null;
    }

    // --------------------------------------------------------- Elementor tree

    /**
     * Count every node in an Elementor tree, so the caller can prove no branch
     * was dropped while editing.
     */
    public static function count_elements($elements) {
        $count = 0;
        SEMUST_Heading_Locator::walk($elements, function () use (&$count) {
            $count++;
        });
        return $count;
    }

    /**
     * Replace the settings of exactly one element, matched by id.
     *
     * @return array ['ok' => bool, 'elements' => array|null, 'reason' => string|null]
     */
    public static function replace_element_settings(array $elements, $element_id, array $new_settings) {
        $before = self::count_elements($elements);
        $hits   = 0;

        $updated = self::map_elements($elements, function ($element) use ($element_id, $new_settings, &$hits) {
            if (isset($element['id']) && (string) $element['id'] === (string) $element_id) {
                $hits++;
                $element['settings'] = $new_settings;
            }
            return $element;
        });

        if ($hits === 0) {
            return ['ok' => false, 'elements' => null, 'reason' => 'element_not_found'];
        }
        if ($hits > 1) {
            return ['ok' => false, 'elements' => null, 'reason' => 'element_id_not_unique'];
        }
        if (self::count_elements($updated) !== $before) {
            return ['ok' => false, 'elements' => null, 'reason' => 'gate_element_count_changed'];
        }

        return ['ok' => true, 'elements' => $updated, 'reason' => null];
    }

    /**
     * Replace a raw HTML settings field on exactly one element, matched by id.
     *
     * @return array ['ok' => bool, 'elements' => array|null, 'reason' => string|null]
     */
    public static function replace_element_field(array $elements, $element_id, $field, $new_value) {
        $target = null;

        SEMUST_Heading_Locator::walk($elements, function ($element) use ($element_id, &$target) {
            if (isset($element['id']) && (string) $element['id'] === (string) $element_id) {
                $target = $element;
            }
        });

        if ($target === null) {
            return ['ok' => false, 'elements' => null, 'reason' => 'element_not_found'];
        }

        $settings = isset($target['settings']) && is_array($target['settings']) ? $target['settings'] : [];
        $new_settings = $settings;
        $new_settings[$field] = $new_value;

        $gate = self::verify_settings($settings, $new_settings, $field);
        if ($gate !== null) {
            return ['ok' => false, 'elements' => null, 'reason' => $gate];
        }

        return self::replace_element_settings($elements, $element_id, $new_settings);
    }

    /**
     * Encode an Elementor tree for storage, refusing anything that would not
     * survive a round trip.
     *
     * Plain json_encode is used on purpose rather than wp_json_encode: the WP
     * wrapper tries to sanitize invalid UTF-8 and hand back a "fixed" string,
     * whereas here a failure to encode must abort the write instead of silently
     * rewriting the customer's data.
     *
     * @return string|null Encoded JSON, or null when it must not be written.
     */
    public static function encode_tree(array $elements) {
        $encoded = json_encode($elements);
        if ($encoded === false || $encoded === null) {
            return null;
        }
        if (json_decode($encoded, true) === null) {
            return null;
        }
        return $encoded;
    }

    /** Depth-first map that rebuilds the tree, preserving structure. */
    public static function map_elements($elements, callable $fn) {
        if (!is_array($elements)) {
            return $elements;
        }

        $out = [];
        foreach ($elements as $element) {
            if (!is_array($element)) {
                $out[] = $element;
                continue;
            }

            $element = $fn($element);

            if (isset($element['elements']) && is_array($element['elements'])) {
                $element['elements'] = self::map_elements($element['elements'], $fn);
            }

            $out[] = $element;
        }

        return $out;
    }

    // ------------------------------------------------------------------ helpers

    private static function validate_levels($current_level, $new_level) {
        if ($current_level < self::MIN_LEVEL || $current_level > self::MAX_LEVEL) {
            return 'invalid_current_level';
        }
        if ($new_level < self::MIN_LEVEL || $new_level > self::MAX_LEVEL) {
            return 'invalid_new_level';
        }
        if ($current_level === $new_level) {
            return 'no_change_requested';
        }
        return null;
    }

    private static function fail($reason) {
        return ['ok' => false, 'content' => null, 'reason' => $reason];
    }
}
