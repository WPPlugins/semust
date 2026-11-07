<?php
/**
 * Internal link inserter — decides WHERE an internal-link suggestion goes.
 *
 * PURE like SEMUST_Heading_Locator: strings and arrays in, arrays out, no
 * WordPress calls, so every rule is unit tested without WordPress.
 *
 * Why this exists: until 1.7.0 the dashboard rewrote post_content through
 * /update-post. Elementor pages render from _elementor_data, so on those the
 * link never appeared while the suggestion was marked implemented — and the
 * post's modified date moved anyway (minvalhukuk.com, 2026-09-28). This class
 * searches the content that is actually rendered and changes nothing but the
 * `<a href="…">` and `</a>` it adds around the anchor.
 *
 * The suggester's stored "modified_paragraph" is deliberately not used: in
 * some rows it drops words from the paragraph.
 */
class SEMUST_Link_Inserter {

    /**
     * Elementor widgets that hold prose, mapped to their HTML field. The HTML
     * widget is left out on purpose: it is hand-written markup (embeds, forms),
     * not text a reader expects a link in.
     */
    const ELEMENTOR_FIELDS = [
        'text-editor' => 'editor',
    ];

    /** Characters on each side of the anchor used to pin the paragraph. */
    const WINDOW = 40;

    /** Never put a link inside these. */
    const FORBIDDEN_TAGS = ['a', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'script', 'style', 'button', 'figcaption', 'code', 'pre', 'textarea', 'select'];

    /** Tags that end a run of text; their boundary is never part of an anchor. */
    const BLOCK_TAGS = ['p', 'div', 'li', 'ul', 'ol', 'td', 'th', 'tr', 'table', 'blockquote', 'br', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'section', 'figure', 'figcaption', 'pre', 'hr'];

    /** Typographic variants folded together; the crawler sees wptexturize output. */
    const FOLD = [
        "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{2033}" => '"',
        "\u{2018}" => "'", "\u{2019}" => "'", "\u{2032}" => "'",
        "\u{2013}" => '-', "\u{2014}" => '-',
    ];

    /**
     * Locate where the anchor goes.
     *
     * @param string     $post_content   Raw post_content.
     * @param array|null $elementor_data Decoded _elementor_data when the post is built with Elementor, else null.
     * @param array      $target         ['paragraph' => string, 'anchor' => string, 'url' => string]
     * @return array Always has 'found'. When found: source, element_id, field, start, end, context.
     */
    public static function locate($post_content, $elementor_data, array $target) {
        $paragraph = isset($target['paragraph']) ? (string) $target['paragraph'] : '';
        $anchor    = isset($target['anchor']) ? (string) $target['anchor'] : '';
        $url       = isset($target['url']) ? (string) $target['url'] : '';

        if (self::normalize($anchor) === '' || self::normalize($paragraph) === '' || !self::is_http_url($url)) {
            return ['found' => false, 'reason' => 'invalid_target'];
        }

        $fields = [];
        if (is_array($elementor_data) && !empty($elementor_data)) {
            // Built with Elementor: post_content is not what renders, so it is
            // not searched at all — editing it would change nothing visible.
            SEMUST_Heading_Locator::walk($elementor_data, function ($element) use (&$fields) {
                $type = isset($element['widgetType']) ? $element['widgetType'] : null;
                if ($type === null || !isset(self::ELEMENTOR_FIELDS[$type])) {
                    return;
                }
                $field = self::ELEMENTOR_FIELDS[$type];
                $settings = isset($element['settings']) && is_array($element['settings']) ? $element['settings'] : [];
                $fields[] = [
                    'source'     => 'elementor_widget',
                    'element_id' => isset($element['id']) ? (string) $element['id'] : '',
                    'field'      => $field,
                    'html'       => isset($settings[$field]) && is_string($settings[$field]) ? $settings[$field] : '',
                ];
            });
        } else {
            $fields[] = ['source' => 'post_content', 'element_id' => null, 'field' => null, 'html' => (string) $post_content];
        }

        foreach ($fields as $f) {
            if (self::links_to($f['html'], $url)) {
                return ['found' => false, 'reason' => 'already_linked'];
            }
        }

        $hits = [];
        $refusal = null;
        foreach ($fields as $f) {
            foreach (self::locate_in_html($f['html'], $paragraph, $anchor) as $hit) {
                if (isset($hit['reason'])) {
                    $refusal = $hit['reason'];
                    $hits[] = null; // still counts toward ambiguity
                    continue;
                }
                $hits[] = array_merge($hit, [
                    'source'     => $f['source'],
                    'element_id' => $f['element_id'],
                    'field'      => $f['field'],
                ]);
            }
        }

        if (count($hits) === 0) {
            return ['found' => false, 'reason' => 'paragraph_not_found'];
        }
        if (count($hits) > 1) {
            // Same sentence twice on the page: refuse rather than guess.
            return ['found' => false, 'reason' => 'ambiguous', 'count' => count($hits)];
        }
        if ($hits[0] === null) {
            return ['found' => false, 'reason' => $refusal];
        }

        $found = $hits[0];
        $found['found'] = true;
        return $found;
    }

    /**
     * Every place in $html where the paragraph's text around the anchor occurs.
     * Each entry is either ['start','end','context'] (byte offsets of the anchor
     * in $html) or ['reason'] when the spot exists but cannot take a link.
     */
    public static function locate_in_html($html, $paragraph, $anchor) {
        $p = self::normalize($paragraph);
        $a = self::normalize($anchor);
        $at = strpos($p, $a);
        if ($at === false) {
            return [['reason' => 'anchor_not_in_paragraph']];
        }

        $p_chars = self::chars($p);
        $a_len   = count(self::chars($a));
        $a_idx   = count(self::chars(substr($p, 0, $at)));
        $from    = max(0, $a_idx - self::WINDOW);
        $window  = implode('', array_slice($p_chars, $from, ($a_idx - $from) + $a_len + self::WINDOW));
        $offset  = $a_idx - $from;

        $map = self::text_map($html);
        $out = [];
        $search = 0;
        while (($b = strpos($map['text'], $window, $search)) !== false) {
            $search = $b + 1;
            $k = $map['byte_to_char'][$b] + $offset;
            $out[] = self::check_spot($map, $k, $a_len, $html);
        }
        return $out;
    }

    /** Wrap bytes [start, end) of $html in a link, and prove nothing else moved. */
    public static function wrap($html, $start, $end, $url) {
        $html = (string) $html;
        if (!self::is_http_url($url) || $start < 0 || $end <= $start || $end > strlen($html)) {
            return ['ok' => false, 'reason' => 'invalid_range'];
        }

        $open  = '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">';
        $close = '</a>';
        $new   = substr($html, 0, $start) . $open . substr($html, $start, $end - $start) . $close . substr($html, $end);

        // Removing exactly what we added must give the original back, byte for byte.
        $restored = substr($new, 0, $start) . substr($new, $start + strlen($open), $end - $start) . substr($new, $end + strlen($open) + strlen($close));
        if ($restored !== $html || strlen($new) !== strlen($html) + strlen($open) + strlen($close)) {
            return ['ok' => false, 'reason' => 'verify_failed'];
        }

        return ['ok' => true, 'content' => $new];
    }

    /** Does $html already link to $url (absolute or root-relative, trailing slash and #fragment ignored)? */
    public static function links_to($html, $url) {
        $want = self::url_key($url);
        if ($want === null || !preg_match_all('/<a\s[^>]*?href\s*=\s*(["\'])(.*?)\1/is', (string) $html, $m)) {
            return false;
        }
        foreach ($m[2] as $href) {
            $href = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (strpos($href, '/') === 0 && strpos($href, '//') !== 0) {
                $href = $want['origin'] . $href;
            }
            $got = self::url_key($href);
            if ($got !== null && $got['key'] === $want['key']) {
                return true;
            }
        }
        return false;
    }

    /** Text normalisation shared by the paragraph and the page: entities, nbsp, whitespace, quotes. */
    public static function normalize($s) {
        $s = html_entity_decode((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = str_replace("\xC2\xA0", ' ', $s);
        $s = strtr($s, self::FOLD);
        $collapsed = preg_replace('/\s+/u', ' ', $s);
        return trim($collapsed === null ? $s : $collapsed);
    }

    // ---------------------------------------------------------------- internals

    /**
     * Normalised text of an HTML fragment plus, for each character, the byte
     * span it came from, which text token it belongs to, and whether it sits
     * somewhere a link must not go (inside a link, heading, script, ...).
     */
    private static function text_map($html) {
        $chars = [];
        $text  = '';
        $byte_to_char = [];
        $stack = [];

        preg_match_all('/<!--.*?-->|<[^>]*>|[^<]+/s', (string) $html, $tokens, PREG_OFFSET_CAPTURE);
        foreach ($tokens[0] as $ti => $token) {
            list($tok, $pos) = $token;

            if ($tok[0] === '<') {
                if (strpos($tok, '<!--') === 0) {
                    continue;
                }
                $name = preg_match('#^</?\s*([a-zA-Z0-9]+)#', $tok, $nm) ? strtolower($nm[1]) : '';
                $closing   = isset($tok[1]) && $tok[1] === '/';
                $selfclose = substr($tok, -2) === '/>';
                if (in_array($name, self::FORBIDDEN_TAGS, true) && !$selfclose) {
                    if ($closing) {
                        $i = array_search($name, array_reverse($stack, true), true);
                        if ($i !== false) {
                            array_splice($stack, $i, 1);
                        }
                    } else {
                        $stack[] = $name;
                    }
                }
                if (in_array($name, self::BLOCK_TAGS, true) && $text !== '' && substr($text, -1) !== ' ') {
                    $byte_to_char[strlen($text)] = count($chars);
                    $text .= ' ';
                    $chars[] = ['start' => $pos, 'end' => $pos, 'tok' => -1, 'bad' => true, 'ch' => ' '];
                }
                continue;
            }

            preg_match_all('/&(?:#\d+|#x[0-9a-fA-F]+|[a-zA-Z][a-zA-Z0-9]*);|./su', $tok, $units, PREG_OFFSET_CAPTURE);
            foreach ($units[0] as $unit) {
                list($u, $upos) = $unit;
                $ch = strlen($u) > 1 && $u[0] === '&' ? html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $u;
                if ($ch === "\xC2\xA0" || preg_match('/^\s$/u', $ch)) {
                    $ch = ' ';
                }
                $ch = strtr($ch, self::FOLD);
                if ($ch === ' ' && ($text === '' || substr($text, -1) === ' ')) {
                    continue;
                }
                $byte_to_char[strlen($text)] = count($chars);
                $text .= $ch;
                $chars[] = ['start' => $pos + $upos, 'end' => $pos + $upos + strlen($u), 'tok' => $ti, 'bad' => !empty($stack), 'ch' => $ch];
            }
        }

        return ['text' => $text, 'chars' => $chars, 'byte_to_char' => $byte_to_char];
    }

    private static function check_spot(array $map, $k, $len, $html) {
        $chars = $map['chars'];
        if (!isset($chars[$k], $chars[$k + $len - 1])) {
            return ['reason' => 'paragraph_not_found'];
        }
        $tok = $chars[$k]['tok'];
        for ($j = $k; $j < $k + $len; $j++) {
            if ($chars[$j]['bad']) {
                return ['reason' => 'inside_link_or_heading'];
            }
            if ($chars[$j]['tok'] !== $tok) {
                return ['reason' => 'anchor_spans_tags'];
            }
        }
        $before = $k > 0 ? $chars[$k - 1]['ch'] : '';
        $after  = isset($chars[$k + $len]) ? $chars[$k + $len]['ch'] : '';
        if (self::is_word_char($before) || self::is_word_char($after)) {
            return ['reason' => 'anchor_cuts_a_word'];
        }

        $start = $chars[$k]['start'];
        $end   = $chars[$k + $len - 1]['end'];
        $from  = max(0, $start - 80);
        return [
            'start'       => $start,
            'end'         => $end,
            'anchor_html' => substr($html, $start, $end - $start),
            'context'     =>($from > 0 ? '…' : '') . substr($html, $from, $end - $from + 80) . (($end + 80) < strlen($html) ? '…' : ''),
        ];
    }

    private static function is_word_char($ch) {
        return $ch !== '' && preg_match('/^[\p{L}\p{N}]$/u', $ch) === 1;
    }

    private static function chars($s) {
        $out = preg_split('//u', (string) $s, -1, PREG_SPLIT_NO_EMPTY);
        return $out === false ? [] : $out;
    }

    private static function is_http_url($url) {
        return (bool) preg_match('#^https?://[^/\s"\'<>]+#i', (string) $url);
    }

    /** host+path identity of a URL: scheme, "www.", trailing slash and #fragment ignored. */
    private static function url_key($url) {
        $parts = parse_url(trim((string) $url));
        if (!is_array($parts) || empty($parts['host'])) {
            return null;
        }
        $host = strtolower(preg_replace('/^www\./i', '', $parts['host']));
        $path = rtrim(isset($parts['path']) ? rawurldecode($parts['path']) : '', '/');
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : 'https';
        return ['key' => $host . $path . $query, 'origin' => $scheme . '://' . $parts['host']];
    }
}
