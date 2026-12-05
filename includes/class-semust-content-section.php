<?php
/**
 * content_section (B10c) and content_answer (B10d): text Sera adds to a post's content, for its
 * query-coverage sections (plan 19), answer blocks and FAQ sections (plan 35) and the thin and
 * structure fixes (plan 06 §H). Plan 02's content_revision as built (DECISIONS 2026-12-02).
 * Pure: the fields (SEMUST_Field_Section, SEMUST_Field_Answer) read and write the post, this
 * decides the bytes.
 *
 * A section's value is Sera's section as plain markup: one <h2>/<h3>, then blocks, text only:
 * <p>, <ul>/<ol> of plain <li> (B10d), and under an <h2> section <h3> questions (the FAQ shape,
 * B10d). An answer's value is one such block. Both are parsed and written again here as the
 * post's own kind of content: Gutenberg blocks when the post has blocks, classic markup
 * otherwise, so the editor opens the post without "invalid block".
 */
class SEMUST_Content_Section {

    const MAX_VALUE     = 12000;
    const MAX_BLOCKS    = 12;
    const MAX_HEADING   = 200;
    const MAX_PARAGRAPH = 2000;
    const MIN_ITEMS     = 2;
    const MAX_ITEMS     = 10;
    const MAX_ITEM      = 400;

    /** Page builders whose layout lives outside plain post_content markup: refused. */
    const BUILDER_SHORTCODES = '/\[(?:vc_|et_pb_|fusion_|cs_content|av_|tatsu_|themify_builder|fl_builder)/';

    /**
     * The section in the value: ['ok' => true, 'level' => 2|3, 'heading', 'blocks'] or
     * ['ok' => false, 'reason']. A block is ['type' => 'p'|'h3', 'text'] or
     * ['type' => 'ul'|'ol', 'items' => [...]]. No attributes, no other tags, no markup in the text.
     */
    public static function parse($value) {
        if (!is_string($value) || $value === '' || strlen($value) > self::MAX_VALUE) {
            return ['ok' => false, 'reason' => 'invalid_value'];
        }
        if (!preg_match('#^\s*<(h[23])>([^<>]*)</\1>(.*)$#su', $value, $m)) {
            return ['ok' => false, 'reason' => 'invalid_value'];
        }
        $level = (int) substr($m[1], 1);
        $heading = self::plain($m[2]);
        $blocks = self::blocks($m[3], $level === 2);
        if ($heading === '' || mb_strlen($heading, 'UTF-8') > self::MAX_HEADING || preg_match('/[<>]/', $heading) || $blocks === null) {
            return ['ok' => false, 'reason' => 'invalid_value'];
        }
        return ['ok' => true, 'level' => $level, 'heading' => $heading, 'blocks' => $blocks];
    }

    /**
     * content_answer's value: exactly one <p> or one list. ['ok' => true, 'block'] or
     * ['ok' => false, 'reason'].
     */
    public static function parse_answer($value) {
        if (!is_string($value) || $value === '' || strlen($value) > self::MAX_VALUE) {
            return ['ok' => false, 'reason' => 'invalid_value'];
        }
        $blocks = self::blocks($value, false);
        if ($blocks === null || count($blocks) !== 1) {
            return ['ok' => false, 'reason' => 'invalid_value'];
        }
        return ['ok' => true, 'block' => $blocks[0]];
    }

    /**
     * The body's blocks, or null when it isn't text-only markup of the allowed shapes: 1-12
     * blocks; lists of 2-10 items; <h3> questions only when $questions, each followed by text.
     */
    private static function blocks($body, $questions) {
        $out = [];
        $rest = (string) $body;
        while (($rest = ltrim($rest)) !== '') {
            if (preg_match('#^<p>([^<>]*)</p>#u', $rest, $m)) {
                $t = self::plain($m[1]);
                if ($t === '' || mb_strlen($t, 'UTF-8') > self::MAX_PARAGRAPH) {
                    return null;
                }
                $out[] = ['type' => 'p', 'text' => $t];
            } elseif (preg_match('#^<(ul|ol)>((?:\s*<li>[^<>]*</li>)+)\s*</\1>#u', $rest, $m)) {
                preg_match_all('#<li>([^<>]*)</li>#u', $m[2], $li);
                $items = array_map([__CLASS__, 'plain'], $li[1]);
                if (count($items) < self::MIN_ITEMS || count($items) > self::MAX_ITEMS) {
                    return null;
                }
                foreach ($items as $it) {
                    if ($it === '' || mb_strlen($it, 'UTF-8') > self::MAX_ITEM) {
                        return null;
                    }
                }
                $out[] = ['type' => $m[1], 'items' => $items];
            } elseif ($questions && preg_match('#^<h3>([^<>]*)</h3>#u', $rest, $m)) {
                $t = self::plain($m[1]);
                if ($t === '' || mb_strlen($t, 'UTF-8') > self::MAX_HEADING) {
                    return null;
                }
                $out[] = ['type' => 'h3', 'text' => $t];
            } else {
                return null;
            }
            $rest = substr($rest, strlen($m[0]));
        }
        if (!$out || count($out) > self::MAX_BLOCKS || end($out)['type'] === 'h3') {
            return null;
        }
        foreach ($out as $i => $b) {
            if ($b['type'] === 'h3' && $out[$i + 1]['type'] === 'h3') {
                return null; // a question with no answer
            }
            foreach (isset($b['items']) ? $b['items'] : [$b['text']] as $t) {
                if (preg_match('/[<>]/', $t)) {
                    return null; // markup hidden in entities
                }
            }
        }
        return $out;
    }

    /**
     * The section as the post's own markup: blocks when $blocks, classic otherwise. $wp is the
     * WordPress version whose block markup to write (null: the running one).
     */
    public static function render(array $s, $blocks, $wp = null) {
        $out = [self::render_heading($s['level'], $s['heading'], $blocks, $wp)];
        foreach ($s['blocks'] as $b) {
            $out[] = self::render_block($b, $blocks, $wp);
        }
        return implode($blocks ? "\n\n" : "\n", $out);
    }

    /** One block of a section or an answer, as the post's own markup. */
    public static function render_block(array $b, $blocks, $wp = null) {
        $e = function ($t) {
            return htmlspecialchars($t, ENT_NOQUOTES, 'UTF-8');
        };
        if ($b['type'] === 'h3') {
            return self::render_heading(3, $b['text'], $blocks, $wp);
        }
        if ($b['type'] === 'p') {
            return $blocks ? "<!-- wp:paragraph -->\n<p>" . $e($b['text']) . "</p>\n<!-- /wp:paragraph -->" : '<p>' . $e($b['text']) . '</p>';
        }
        $tag = $b['type'];
        if (!$blocks) {
            $li = '';
            foreach ($b['items'] as $it) {
                $li .= "\n<li>" . $e($it) . '</li>';
            }
            return "<{$tag}>{$li}\n</{$tag}>";
        }
        $attr = $tag === 'ol' ? ' {"ordered":true}' : '';
        if (self::wp_at_least('6.1', $wp)) {
            // As WordPress 6.1+ saves a list: list-item blocks, no class (6.6+ adds wp-block-list
            // when it renders and accepts this form through the list block's v3 deprecation).
            $li = [];
            foreach ($b['items'] as $it) {
                $li[] = "<!-- wp:list-item -->\n<li>" . $e($it) . "</li>\n<!-- /wp:list-item -->";
            }
            return "<!-- wp:list{$attr} -->\n<{$tag}>" . implode("\n\n", $li) . "</{$tag}>\n<!-- /wp:list -->";
        }
        $li = '';
        foreach ($b['items'] as $it) {
            $li .= '<li>' . $e($it) . '</li>';
        }
        return "<!-- wp:list{$attr} -->\n<{$tag}>{$li}</{$tag}>\n<!-- /wp:list -->";
    }

    private static function render_heading($level, $text, $blocks, $wp) {
        $tag = 'h' . $level;
        $t = htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8');
        if (!$blocks) {
            return "<{$tag}>{$t}</{$tag}>";
        }
        $attr = $level === 2 ? '' : ' {"level":' . $level . '}';
        // WordPress 6.2 added the wp-block-heading class to the saved heading (older markup
        // stays valid through the block's deprecation); before 6.2 the class makes it invalid.
        $class = self::wp_at_least('6.2', $wp) ? ' class="wp-block-heading"' : '';
        return "<!-- wp:heading{$attr} -->\n<{$tag}{$class}>{$t}</{$tag}>\n<!-- /wp:heading -->";
    }

    /** Is the WordPress whose markup we write ($wp, or the running one) at least $min? */
    public static function wp_at_least($min, $wp = null) {
        if ($wp === null) {
            $wp = function_exists('get_bloginfo') ? (string) get_bloginfo('version') : '99';
        }
        return version_compare($wp, $min, '>=');
    }

    /** The section's or answer's words as a person reads them (the panel, the tests). */
    public static function texts(array $blocks) {
        $out = [];
        foreach ($blocks as $b) {
            foreach (isset($b['items']) ? $b['items'] : [$b['text']] as $t) {
                $out[] = $t;
            }
        }
        return $out;
    }

    /** The page builder whose content this is ("" for plain post content). */
    public static function builder($html, $elementor) {
        if ($elementor) {
            return 'elementor';
        }
        return preg_match(self::BUILDER_SHORTCODES, (string) $html) ? 'shortcode_builder' : '';
    }

    /** The content's H1-H6 as [start, end, level, text] (comments, scripts and styles skipped). */
    public static function headings($html) {
        $html = (string) $html;
        $skip = [];
        if (preg_match_all('#<!--.*?-->|<script\b.*?</script>|<style\b.*?</style>#is', $html, $mm, PREG_OFFSET_CAPTURE)) {
            foreach ($mm[0] as $m) {
                $skip[] = [$m[1], $m[1] + strlen($m[0])];
            }
        }
        $out = [];
        if (preg_match_all('#<h([1-6])\b[^>]*>(.*?)</h\1\s*>#is', $html, $hm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($hm as $h) {
                $start = $h[0][1];
                foreach ($skip as $r) {
                    if ($start >= $r[0] && $start < $r[1]) {
                        continue 2;
                    }
                }
                $out[] = ['start' => $start, 'end' => $start + strlen($h[0][0]), 'level' => (int) $h[1][0],
                          'text' => self::plain(strip_tags($h[2][0]))];
            }
        }
        return $out;
    }

    /** Is a heading with this text in the content (any level)? */
    public static function has_heading($html, $text) {
        $want = self::key($text);
        foreach (self::headings($html) as $h) {
            if (self::key($h['text']) === $want) {
                return true;
            }
        }
        return false;
    }

    /**
     * Add the section before the H2/H3 named $before ("" = at the end of the content).
     * @return array ['ok' => true, 'content', 'edits'] | ['ok' => false, 'reason']
     */
    public static function insert($html, array $s, $before) {
        $html = (string) $html;
        if (self::has_heading($html, $s['heading'])) {
            return ['ok' => false, 'reason' => 'section_exists'];
        }
        $blocks = strpos($html, '<!-- wp:') !== false;
        $section = self::render($s, $blocks);
        if ($before === '' || $before === null) {
            $at = strlen(rtrim($html));
            $piece = ($at > 0 ? "\n\n" : '') . $section;
        } else {
            $at = null;
            foreach (self::headings($html) as $h) {
                if (($h['level'] === 2 || $h['level'] === 3) && self::key($h['text']) === self::key($before)) {
                    $at = $h['start'];
                    // A heading block starts at its comment, not at the <h2>.
                    if ($blocks && preg_match('#<!--\s+wp:heading\b[^>]*-->\s*$#', substr($html, 0, $at), $bm, PREG_OFFSET_CAPTURE)) {
                        $at = $bm[0][1];
                    }
                    break;
                }
            }
            if ($at === null) {
                return ['ok' => false, 'reason' => 'heading_not_found'];
            }
            $piece = $section . "\n\n";
        }
        $out = substr($html, 0, $at) . $piece . substr($html, $at);
        $edits = [SEMUST_Byte_Edits::piece($out, $at, '', $piece)];
        // The proof: undoing gives the original bytes back, or nothing is written.
        $back = SEMUST_Byte_Edits::revert($out, $edits);
        if (empty($back['ok']) || $back['content'] !== $html) {
            return ['ok' => false, 'reason' => 'edit_not_reversible'];
        }
        return ['ok' => true, 'content' => $out, 'edits' => $edits];
    }

    /**
     * content_answer: one block right under the H2/H3 named $heading, as its first block.
     * @return array ['ok' => true, 'content', 'edits'] | ['ok' => false, 'reason']
     */
    public static function insert_answer($html, array $block, $heading) {
        $html = (string) $html;
        $blocks = strpos($html, '<!-- wp:') !== false;
        $at = null;
        foreach (self::headings($html) as $h) {
            if (($h['level'] === 2 || $h['level'] === 3) && self::key($h['text']) === self::key($heading)) {
                $at = $h['end'];
                // A heading block ends at its closing comment, not at the </h2>.
                if ($blocks && preg_match('#^\s*<!--\s+/wp:heading\s+-->#', substr($html, $at), $em)) {
                    $at += strlen($em[0]);
                }
                break;
            }
        }
        if ($at === null) {
            return ['ok' => false, 'reason' => 'heading_not_found'];
        }
        $want = self::key(implode(' ', self::texts([$block])));
        if ($want !== '' && self::key(self::next_text(substr($html, $at))) === $want) {
            return ['ok' => false, 'reason' => 'answer_exists'];
        }
        $piece = ($blocks ? "\n\n" : "\n") . self::render_block($block, $blocks);
        $out = substr($html, 0, $at) . $piece . substr($html, $at);
        $edits = [SEMUST_Byte_Edits::piece($out, $at, '', $piece)];
        $back = SEMUST_Byte_Edits::revert($out, $edits);
        if (empty($back['ok']) || $back['content'] !== $html) {
            return ['ok' => false, 'reason' => 'edit_not_reversible'];
        }
        return ['ok' => true, 'content' => $out, 'edits' => $edits];
    }

    /** The text $html starts with when that is a paragraph or a list ("" otherwise; block comments skipped). */
    public static function next_text($html) {
        $html = preg_replace('#<!--.*?-->#s', '', (string) $html);
        if (preg_match('#^\s*<(p|ul|ol)\b[^>]*>(.*?)</\1>#is', $html, $m)) {
            return self::plain(strip_tags(str_replace('</li>', ' </li>', $m[2])));
        }
        return '';
    }

    /** Text as a person reads it: entities decoded, spaces squashed. */
    public static function plain($t) {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode((string) $t, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** Headings compared without case, Turkish too: "İ" lower-cases to "i" + a combining dot. */
    private static function key($t) {
        return str_replace(["\u{0307}", 'ı'], ['', 'i'], mb_strtolower(self::plain($t), 'UTF-8'));
    }
}
