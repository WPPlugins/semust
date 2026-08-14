<?php
/**
 * Heading locator — finds a heading inside page/article CONTENT.
 *
 * This class is deliberately PURE: it takes strings and arrays, returns arrays,
 * and never calls a WordPress function. That makes every rule below unit
 * testable without bootstrapping WordPress, a database or Docker.
 *
 * SCOPE RULE (allowlist): only headings the site owner authored as content are
 * addressable. Everything else — theme templates, comment forms, Table of
 * Contents widgets and any other generated markup — is reported as
 * "general_structure" so the UI can honestly say we cannot change it.
 */
class SEMUST_Heading_Locator {

    /**
     * Elementor widgets we are willing to edit, mapped to the settings field
     * that holds the heading. Anything not listed here is general structure.
     */
    const ALLOWED_WIDGETS = [
        'heading'     => 'header_size', // scalar: "h2", "h3", ...
        'text-editor' => 'editor',      // raw HTML
        'html'        => 'html',        // raw HTML
    ];

    /** Elementor's Heading widget defaults to h2 when header_size is unset. */
    const DEFAULT_HEADER_SIZE = 'h2';

    /**
     * Locate a heading.
     *
     * @param string     $post_content   Raw post_content.
     * @param array|null $elementor_data Decoded _elementor_data, or null/[] when absent.
     * @param array      $target         ['text' => string, 'level' => int]
     * @return array Descriptor. Always has a boolean 'found' key.
     */
    public static function locate($post_content, $elementor_data, array $target) {
        $wanted_text  = self::normalize_text(isset($target['text']) ? $target['text'] : '');
        $wanted_level = isset($target['level']) ? (int) $target['level'] : 0;

        if ($wanted_text === '' || $wanted_level < 1 || $wanted_level > 6) {
            return ['found' => false, 'reason' => 'invalid_target'];
        }

        $candidates = [];
        $detected_as = null;

        if (is_array($elementor_data) && !empty($elementor_data)) {
            // The page is built with Elementor. post_content is not what gets
            // rendered, so editing it would change nothing — search Elementor only.
            self::collect_from_elementor($elementor_data, $wanted_text, $wanted_level, $candidates, $detected_as);
        } else {
            self::collect_from_post_content($post_content, $wanted_text, $wanted_level, $candidates);
        }

        if (count($candidates) === 0) {
            $out = ['found' => false, 'reason' => 'general_structure'];
            if ($detected_as !== null) {
                $out['detected_as'] = $detected_as;
            }
            return $out;
        }

        if (count($candidates) > 1) {
            // Refuse rather than guess: the audit gives us text + level only, so
            // we cannot tell which duplicate the user meant.
            return [
                'found'  => false,
                'reason' => 'ambiguous',
                'count'  => count($candidates),
            ];
        }

        $found = $candidates[0];
        $found['found'] = true;
        return $found;
    }

    // ---------------------------------------------------------------- Elementor

    private static function collect_from_elementor(array $elements, $wanted_text, $wanted_level, array &$candidates, &$detected_as) {
        self::walk($elements, function ($element) use ($wanted_text, $wanted_level, &$candidates, &$detected_as) {
            $widget_type = isset($element['widgetType']) ? $element['widgetType'] : null;
            if ($widget_type === null) {
                return;
            }

            $settings = isset($element['settings']) && is_array($element['settings']) ? $element['settings'] : [];
            $element_id = isset($element['id']) ? (string) $element['id'] : '';

            if (!isset(self::ALLOWED_WIDGETS[$widget_type])) {
                // Not editable. Record it once for diagnostics if the text matches,
                // so the API can explain WHY it is general structure.
                if ($detected_as === null && self::settings_contain_text($settings, $wanted_text)) {
                    $detected_as = 'elementor_widget:' . $widget_type;
                }
                return;
            }

            $field = self::ALLOWED_WIDGETS[$widget_type];

            if ($widget_type === 'heading') {
                $title = isset($settings['title']) ? (string) $settings['title'] : '';
                $size  = isset($settings['header_size']) ? (string) $settings['header_size'] : self::DEFAULT_HEADER_SIZE;
                $level = self::level_from_tag($size);

                if ($level === $wanted_level && self::normalize_text($title) === $wanted_text) {
                    $candidates[] = [
                        'source'          => 'elementor_widget',
                        'element_id'      => $element_id,
                        'field'           => $field,
                        'occurrence'      => 0,
                        'current_level'   => $level,
                        'text'            => self::normalize_text($title),
                        'mode'            => 'scalar',
                        'digit_positions' => [],
                        'context'         => '<h' . $level . '>' . self::normalize_text($title) . '</h' . $level . '>',
                    ];
                }
                return;
            }

            // text-editor / html: raw HTML inside a settings field.
            $html = isset($settings[$field]) ? (string) $settings[$field] : '';
            if ($html === '') {
                return;
            }

            foreach (self::find_raw_headings($html) as $i => $hit) {
                if ($hit['level'] === $wanted_level && $hit['text'] === $wanted_text) {
                    $candidates[] = [
                        'source'          => 'elementor_raw',
                        'element_id'      => $element_id,
                        'field'           => $field,
                        'occurrence'      => $i,
                        'current_level'   => $hit['level'],
                        'text'            => $hit['text'],
                        'mode'            => 'digit_splice',
                        'digit_positions' => [$hit['open_digit'], $hit['close_digit']],
                        'context'         => self::context_slice($html, $hit['start'], $hit['end']),
                    ];
                }
            }
        });
    }

    /**
     * Depth-first walk over the Elementor element tree.
     *
     * @param array    $elements
     * @param callable $visitor  Receives each element array.
     */
    public static function walk($elements, callable $visitor) {
        if (!is_array($elements)) {
            return;
        }

        foreach ($elements as $element) {
            if (!is_array($element)) {
                continue;
            }

            $visitor($element);

            if (isset($element['elements']) && is_array($element['elements'])) {
                self::walk($element['elements'], $visitor);
            }
        }
    }

    /** Shallow scan of a settings array for the wanted text (diagnostics only). */
    private static function settings_contain_text(array $settings, $wanted_text) {
        foreach ($settings as $value) {
            if (is_string($value) && self::normalize_text($value) !== '' && strpos(self::normalize_text($value), $wanted_text) !== false) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------ post_content

    private static function collect_from_post_content($post_content, $wanted_text, $wanted_level, array &$candidates) {
        $post_content = (string) $post_content;
        if ($post_content === '') {
            return;
        }

        // Gutenberg blocks first, so the raw scan below can skip their ranges
        // and we do not report the same heading twice.
        $block_ranges = [];
        foreach (self::find_gutenberg_headings($post_content) as $i => $hit) {
            $block_ranges[] = [$hit['start'], $hit['end']];

            if ($hit['level'] === $wanted_level && $hit['text'] === $wanted_text) {
                $candidates[] = [
                    'source'          => 'post_content_block',
                    'element_id'      => null,
                    'field'           => null,
                    'occurrence'      => $i,
                    'current_level'   => $hit['level'],
                    'text'            => $hit['text'],
                    'mode'            => 'digit_splice',
                    'digit_positions' => $hit['digit_positions'],
                    'context'         => self::context_slice($post_content, $hit['start'], $hit['end']),
                ];
            }
        }

        foreach (self::find_raw_headings($post_content) as $i => $hit) {
            if (self::within_any_range($hit['start'], $block_ranges)) {
                continue; // already handled as a Gutenberg block
            }
            if ($hit['level'] === $wanted_level && $hit['text'] === $wanted_text) {
                $candidates[] = [
                    'source'          => 'post_content_raw',
                    'element_id'      => null,
                    'field'           => null,
                    'occurrence'      => $i,
                    'current_level'   => $hit['level'],
                    'text'            => $hit['text'],
                    'mode'            => 'digit_splice',
                    'digit_positions' => [$hit['open_digit'], $hit['close_digit']],
                    'context'         => self::context_slice($post_content, $hit['start'], $hit['end']),
                ];
            }
        }
    }

    private static function within_any_range($offset, array $ranges) {
        foreach ($ranges as $range) {
            if ($offset >= $range[0] && $offset < $range[1]) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------- HTML search

    /**
     * Find every <hN>...</hN> in a raw HTML string, with byte offsets.
     *
     * No /u modifier on purpose: this matches ASCII structure only, so it keeps
     * working even if the surrounding content is not valid UTF-8. Offsets are
     * byte offsets either way.
     *
     * @return array<int, array>
     */
    public static function find_raw_headings($html) {
        $out = [];
        $html = (string) $html;

        if (!preg_match_all('#<h([1-6])\b[^>]*>(.*?)</h\1\s*>#is', $html, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return $out;
        }

        foreach ($matches as $m) {
            $full_text   = $m[0][0];
            $full_start  = $m[0][1];
            $full_end    = $full_start + strlen($full_text);
            $open_digit  = $m[1][1]; // offset of the digit inside "<hN"

            // Closing tag is "</hN...>"; find its digit by walking back from the end.
            $close_digit = self::closing_tag_digit_offset($html, $full_start, $full_end);
            if ($close_digit === null) {
                continue;
            }

            $out[] = [
                'level'       => (int) $m[1][0],
                'text'        => self::normalize_text($m[2][0]),
                'start'       => $full_start,
                'end'         => $full_end,
                'open_digit'  => $open_digit,
                'close_digit' => $close_digit,
            ];
        }

        return $out;
    }

    /** Byte offset of the level digit in the trailing "</hN>" of a match. */
    private static function closing_tag_digit_offset($html, $start, $end) {
        $tail = substr($html, $start, $end - $start);
        if (!preg_match('#</h([1-6])\s*>$#i', $tail, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        return $start + $m[1][1];
    }

    /**
     * Find Gutenberg heading blocks. Each carries up to three level digits:
     * the block comment attribute, the opening tag and the closing tag.
     *
     * @return array<int, array>
     */
    public static function find_gutenberg_headings($content) {
        $out = [];
        $content = (string) $content;

        $pattern = '#<!--\s*wp:heading\s*(\{.*?\})?\s*-->(.*?)<!--\s*/wp:heading\s*-->#is';
        if (!preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return $out;
        }

        foreach ($matches as $m) {
            $full_start = $m[0][1];
            $full_end   = $full_start + strlen($m[0][0]);

            $inner       = $m[2][0];
            $inner_start = $m[2][1];

            $headings = self::find_raw_headings($inner);
            if (count($headings) !== 1) {
                continue; // not a plain heading block; leave it alone
            }
            $heading = $headings[0];

            $positions = [
                $inner_start + $heading['open_digit'],
                $inner_start + $heading['close_digit'],
            ];

            // Optional {"level":N} in the block comment.
            if (isset($m[1]) && $m[1][1] >= 0 && $m[1][0] !== '') {
                if (preg_match('#"level"\s*:\s*([1-6])#', $m[1][0], $lm, PREG_OFFSET_CAPTURE)) {
                    $positions[] = $m[1][1] + $lm[1][1];
                }
            }

            sort($positions);

            $out[] = [
                'level'           => $heading['level'],
                'text'            => $heading['text'],
                'start'           => $full_start,
                'end'             => $full_end,
                'digit_positions' => $positions,
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------ helpers

    /** "h3" => 3. Returns 0 for anything unexpected. */
    public static function level_from_tag($tag) {
        if (preg_match('#^h([1-6])$#i', trim((string) $tag), $m)) {
            return (int) $m[1];
        }
        return 0;
    }

    /**
     * Normalize text for COMPARISON ONLY. Never applied to content we write.
     *
     * The audit stores the rendered text (entities decoded, tags stripped), so
     * source markup has to be reduced the same way before comparing.
     */
    public static function normalize_text($s) {
        $s = (string) $s;
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = strip_tags($s);
        $s = str_replace("\xC2\xA0", ' ', $s); // non-breaking space

        $collapsed = preg_replace('/\s+/u', ' ', $s);
        if ($collapsed === null) {
            $collapsed = preg_replace('/\s+/', ' ', $s); // invalid UTF-8 fallback
        }

        return trim((string) $collapsed);
    }

    /** Short surrounding slice for the preview UI. */
    private static function context_slice($haystack, $start, $end, $pad = 60) {
        $from = max(0, $start - $pad);
        $len  = ($end - $from) + $pad;
        $slice = substr($haystack, $from, $len);

        $prefix = $from > 0 ? '…' : '';
        $suffix = ($from + $len) < strlen($haystack) ? '…' : '';

        return $prefix . $slice . $suffix;
    }
}
