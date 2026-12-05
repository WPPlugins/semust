<?php
/**
 * Changes existing links in page content (Sera plan 02 "/link-update", built in B10b as the
 * link_* fields of /change-apply). Pure: no WordPress calls, so every rule is unit tested.
 *
 * One change = every link on the page that points at one address (ref.href, optionally only
 * those with one anchor text, ref.text), in the content that renders the page: post_content
 * (classic, Gutenberg, page builders that store HTML) or the Elementor tree (HTML fields and
 * link controls). The edits are small pieces with their surroundings, so undo puts the exact
 * old bytes back and refuses when someone changed that spot since.
 *
 * Never touched: links inside HTML comments, <script> and <style>; links whose address also sits
 * in a Gutenberg block's attributes (rewriting the HTML alone would make the editor show
 * "unexpected content"); links in menus, widgets and the theme (not in the content at all).
 *
 * Fields and values:
 *   link_href        the new address, "" = unwrap the link and keep its text (a dead link)
 *   link_nofollow    "0" removes nofollow from rel, "1" adds it
 *   link_text        the new anchor text (only for anchors that are plain text)
 *   link_aria_label  the aria-label (links with no text)
 */
class SEMUST_Link_Editor {

    const FIELDS   = ['link_href', 'link_nofollow', 'link_text', 'link_aria_label'];
    const MAX_LINKS = 50;   // per change: more is not a link fix any more
    const CTX       = 24;   // bytes of surroundings kept for undo

    // -------------------------------------------------------------------------------- reading

    /**
     * Every <a> of $html outside comments, scripts and styles, in order.
     * @return array[] each: start, end, open (the opening tag), inner, href (raw attribute,
     *                 entities decoded), rel, aria, text (visible text, normalised)
     */
    public static function links($html) {
        $html = (string) $html;
        $skip = self::skip_ranges($html);
        $out = [];
        if (!preg_match_all('/<a\b[^>]*>(.*?)<\/a\s*>/is', $html, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return $out;
        }
        foreach ($m as $hit) {
            $start = $hit[0][1];
            if (self::inside($start, $skip)) {
                continue;
            }
            $whole = $hit[0][0];
            $open = substr($whole, 0, strpos($whole, '>') + 1);
            $inner = $hit[1][0];
            $out[] = [
                'start' => $start,
                'end'   => $start + strlen($whole),
                'open'  => $open,
                'inner' => $inner,
                'href'  => self::attr($open, 'href'),
                'rel'   => self::attr($open, 'rel'),
                'aria'  => self::attr($open, 'aria-label'),
                'text'  => self::text($inner),
            ];
        }
        return $out;
    }

    /** The links of $html that the change targets, with ref = {href, text?}. */
    public static function matching($html, array $ref, $base) {
        $key = self::url_key(isset($ref['href']) ? $ref['href'] : '', $base);
        if ($key === null) {
            return [];
        }
        $text = array_key_exists('text', $ref) && $ref['text'] !== null ? self::text((string) $ref['text']) : null;
        $out = [];
        foreach (self::links($html) as $l) {
            if ($l['href'] === null || self::url_key($l['href'], $base) !== $key) {
                continue;
            }
            if ($text !== null && $l['text'] !== $text) {
                continue;
            }
            $out[] = $l;
        }
        return $out;
    }

    /** The field's value as it is on these links (what /change-apply compares with expect_before). */
    public static function value($field, array $links, array $controls, array $ref) {
        if (!$links && !$controls) {
            return null;
        }
        switch ($field) {
            case 'link_href':
                return (string) $ref['href'];
            case 'link_nofollow':
                foreach ($links as $l) {
                    if (self::has_nofollow($l['rel'])) {
                        return '1';
                    }
                }
                foreach ($controls as $c) {
                    if (isset($c['value']['nofollow']) && $c['value']['nofollow'] === 'on') {
                        return '1';
                    }
                }
                return '0';
            case 'link_text':
                return $links ? $links[0]['text'] : null;
            case 'link_aria_label':
                return $links ? (string) $links[0]['aria'] : null;
        }
        return null;
    }

    /**
     * A comparable address: absolute, scheme and host lower case, no default port, percent
     * escapes decoded, no trailing slash (except the root), no #fragment; null for what is not a
     * web address (mailto:, tel:, javascript:, a bare #fragment).
     */
    public static function url_key($href, $base) {
        $href = trim(html_entity_decode((string) $href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($href === '' || $href[0] === '#' || preg_match('/^(mailto|tel|javascript|data|sms|whatsapp):/i', $href)) {
            return null;
        }
        $abs = self::absolute($href, (string) $base);
        if ($abs === null) {
            return null;
        }
        $p = parse_url($abs);
        if (!$p || empty($p['host']) || empty($p['scheme']) || !in_array(strtolower($p['scheme']), ['http', 'https'], true)) {
            return null;
        }
        $scheme = strtolower($p['scheme']);
        $port = isset($p['port']) && !(($scheme === 'http' && (int) $p['port'] === 80) || ($scheme === 'https' && (int) $p['port'] === 443))
            ? ':' . (int) $p['port'] : '';
        $path = isset($p['path']) && $p['path'] !== '' ? rawurldecode($p['path']) : '/';
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        $query = isset($p['query']) && $p['query'] !== '' ? '?' . rawurldecode($p['query']) : '';
        return $scheme . '://' . strtolower($p['host']) . $port . $path . $query;
    }

    // -------------------------------------------------------------------------------- editing

    /**
     * Change the matching links of one HTML string.
     * @param array $ctx ['base' => the page URL (relative links), 'home' => the site's home URL]
     * @return array ['ok' => true, 'content', 'edits', 'count'] | ['ok' => false, 'reason']
     */
    public static function edit_html($html, $field, array $ref, $value, array $ctx) {
        $html = (string) $html;
        $links = self::matching($html, $ref, $ctx['base']);
        if (!$links) {
            return ['ok' => true, 'content' => $html, 'edits' => [], 'count' => 0];
        }
        if (count($links) > self::MAX_LINKS) {
            return ['ok' => false, 'reason' => 'too_many_links'];
        }
        if (self::in_block_attributes($html, $ref, $ctx['base'])) {
            return ['ok' => false, 'reason' => 'link_in_block_attributes'];
        }
        $out = '';
        $pos = 0;
        $pieces = [];
        foreach ($links as $l) {
            $old = substr($html, $l['start'], $l['end'] - $l['start']);
            $new = self::rewrite($l, $field, $value, $ctx);
            if (is_array($new)) {
                return $new; // a refusal
            }
            $out .= substr($html, $pos, $l['start'] - $pos);
            if ($new !== $old) {
                $pieces[] = ['at' => strlen($out), 'old' => $old, 'new' => $new];
            }
            $out .= $new;
            $pos = $l['end'];
        }
        $out .= substr($html, $pos);
        $edits = [];
        foreach ($pieces as $p) {
            $edits[] = SEMUST_Byte_Edits::piece($out, $p['at'], $p['old'], $p['new']);
        }
        // The proof: undoing the edits gives the original bytes back, or nothing is written.
        $back = self::revert_html($out, $edits);
        if (empty($back['ok']) || $back['content'] !== $html) {
            return ['ok' => false, 'reason' => 'edit_not_reversible'];
        }
        return ['ok' => true, 'content' => $out, 'edits' => $edits, 'count' => count($edits)];
    }

    /** Put the old pieces back; refuses when a piece is no longer where (or what) it was. */
    public static function revert_html($html, array $edits) {
        return SEMUST_Byte_Edits::revert($html, $edits);
    }

    /** Is every edit still in place (the field still holds what was written)? */
    public static function holds($html, array $edits) {
        return SEMUST_Byte_Edits::holds($html, $edits);
    }

    /**
     * Change the matching links of an Elementor tree: every HTML string setting and, for
     * link_href and link_nofollow, every link control ({url, is_external, nofollow}).
     * @return array ['ok' => true, 'tree', 'edits', 'count'] | ['ok' => false, 'reason']
     */
    public static function edit_tree(array $tree, $field, array $ref, $value, array $ctx) {
        $edits = [];
        $count = 0;
        $refusal = null;
        $key = self::url_key(isset($ref['href']) ? $ref['href'] : '', $ctx['base']);
        $controls_too = in_array($field, ['link_href', 'link_nofollow'], true) && !array_key_exists('text', $ref);
        $new_tree = self::map_tree($tree, function (array $el) use ($field, $ref, $value, $ctx, $key, $controls_too, &$edits, &$count, &$refusal) {
            if ($refusal !== null || !isset($el['settings']) || !is_array($el['settings'])) {
                return $el;
            }
            $id = isset($el['id']) ? (string) $el['id'] : '';
            foreach (self::setting_paths($el['settings']) as $path) {
                $v = self::get_path($el['settings'], $path);
                if (is_string($v)) {
                    if (stripos($v, '<a') === false) {
                        continue;
                    }
                    $r = self::edit_html($v, $field, $ref, $value, $ctx);
                    if (empty($r['ok'])) {
                        $refusal = $r['reason'];
                        return $el;
                    }
                    if ($r['count'] > 0) {
                        $el['settings'] = self::set_path($el['settings'], $path, $r['content']);
                        $edits[] = ['id' => $id, 'path' => $path, 'kind' => 'html', 'edits' => $r['edits']];
                        $count += $r['count'];
                    }
                } elseif ($controls_too && is_array($v) && isset($v['url']) && is_string($v['url']) && self::url_key($v['url'], $ctx['base']) === $key) {
                    $nv = self::rewrite_control($v, $field, $value, $ctx);
                    if (!is_array($nv) || isset($nv['reason'])) {
                        $refusal = is_array($nv) && isset($nv['reason']) ? $nv['reason'] : 'control_unsupported';
                        return $el;
                    }
                    if ($nv !== $v) {
                        $el['settings'] = self::set_path($el['settings'], $path, $nv);
                        $edits[] = ['id' => $id, 'path' => $path, 'kind' => 'control', 'old' => $v, 'new' => $nv];
                        $count++;
                    }
                }
            }
            return $el;
        });
        if ($refusal !== null) {
            return ['ok' => false, 'reason' => $refusal];
        }
        if ($count > 0) {
            $back = self::revert_tree($new_tree, $edits);
            if (empty($back['ok']) || $back['tree'] !== $tree) {
                return ['ok' => false, 'reason' => 'edit_not_reversible'];
            }
        }
        return ['ok' => true, 'tree' => $new_tree, 'edits' => $edits, 'count' => $count];
    }

    /** The links and link controls of an Elementor tree that the change targets (for read). */
    public static function tree_matches(array $tree, array $ref, $base) {
        $links = [];
        $controls = [];
        $key = self::url_key(isset($ref['href']) ? $ref['href'] : '', $base);
        $with_text = array_key_exists('text', $ref) && $ref['text'] !== null;
        self::map_tree($tree, function (array $el) use ($ref, $base, $key, $with_text, &$links, &$controls) {
            if (isset($el['settings']) && is_array($el['settings'])) {
                foreach (self::setting_paths($el['settings']) as $path) {
                    $v = self::get_path($el['settings'], $path);
                    if (is_string($v) && stripos($v, '<a') !== false) {
                        foreach (self::matching($v, $ref, $base) as $l) {
                            $links[] = $l;
                        }
                    } elseif (!$with_text && is_array($v) && isset($v['url']) && is_string($v['url']) && $key !== null
                              && self::url_key($v['url'], $base) === $key) {
                        $controls[] = ['id' => isset($el['id']) ? (string) $el['id'] : '', 'path' => $path, 'value' => $v];
                    }
                }
            }
            return $el;
        });
        return ['links' => $links, 'controls' => $controls];
    }

    /**
     * Every link of an Elementor tree for /resolve: the <a>s of its HTML settings and its link
     * controls (a control has no text of its own; its rel is "nofollow" when switched on).
     */
    public static function tree_links(array $tree) {
        $out = [];
        self::map_tree($tree, function (array $el) use (&$out) {
            if (isset($el['settings']) && is_array($el['settings'])) {
                foreach (self::setting_paths($el['settings']) as $path) {
                    $v = self::get_path($el['settings'], $path);
                    if (is_string($v) && stripos($v, '<a') !== false) {
                        foreach (self::links($v) as $l) {
                            $l['control'] = false;
                            $out[] = $l;
                        }
                    } elseif (is_array($v) && isset($v['url']) && is_string($v['url']) && $v['url'] !== '') {
                        $out[] = ['href' => $v['url'], 'rel' => isset($v['nofollow']) && $v['nofollow'] === 'on' ? 'nofollow' : null,
                                  'aria' => null, 'text' => '', 'inner' => '', 'control' => true];
                    }
                }
            }
            return $el;
        });
        return $out;
    }

    public static function revert_tree(array $tree, array $edits) {
        $by_id = [];
        foreach ($edits as $e) {
            $by_id[$e['id']][] = $e;
        }
        $fail = null;
        $out = self::map_tree($tree, function (array $el) use ($by_id, &$fail) {
            $id = isset($el['id']) ? (string) $el['id'] : '';
            if ($fail !== null || !isset($by_id[$id]) || !isset($el['settings']) || !is_array($el['settings'])) {
                return $el;
            }
            foreach ($by_id[$id] as $e) {
                $cur = self::get_path($el['settings'], $e['path']);
                if ($e['kind'] === 'html') {
                    $r = is_string($cur) ? self::revert_html($cur, $e['edits']) : ['ok' => false];
                    if (empty($r['ok'])) {
                        $fail = 'changed_since';
                        return $el;
                    }
                    $el['settings'] = self::set_path($el['settings'], $e['path'], $r['content']);
                } else {
                    if ($cur !== $e['new']) {
                        $fail = 'changed_since';
                        return $el;
                    }
                    $el['settings'] = self::set_path($el['settings'], $e['path'], $e['old']);
                }
            }
            return $el;
        });
        $seen = 0;
        self::map_tree($tree, function (array $el) use ($by_id, &$seen) {
            if (isset($el['id']) && isset($by_id[(string) $el['id']])) {
                $seen++;
            }
            return $el;
        });
        if ($fail === null && $seen < count($by_id)) {
            $fail = 'changed_since'; // an element Sera changed is gone
        }
        return $fail === null ? ['ok' => true, 'tree' => $out] : ['ok' => false, 'reason' => $fail];
    }

    public static function tree_holds(array $tree, array $edits) {
        return !empty(self::revert_tree($tree, $edits)['ok']);
    }

    // ---------------------------------------------------------------------------- one link

    /** The new bytes of one <a>…</a>, or ['ok' => false, 'reason'] to refuse the change. */
    private static function rewrite(array $l, $field, $value, array $ctx) {
        $open = $l['open'];
        $tail = substr($open, -2) === '/>' ? 2 : 1;
        switch ($field) {
            case 'link_href':
                if ((string) $value === '') {
                    return $l['inner']; // unwrap: the text stays, the link goes
                }
                $href = self::new_href((string) $l['href'], (string) $value, $ctx);
                return self::set_attr($open, 'href', $href, $tail) . $l['inner'] . '</a>';
            case 'link_nofollow':
                $rel = self::rel_with((string) $l['rel'], (string) $value === '1');
                $open = $rel === '' ? self::drop_attr($open, 'rel') : self::set_attr($open, 'rel', $rel, $tail);
                return $open . $l['inner'] . '</a>';
            case 'link_text':
                if (strpos($l['inner'], '<') !== false) {
                    return ['ok' => false, 'reason' => 'anchor_has_markup'];
                }
                return $open . htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8') . '</a>';
            case 'link_aria_label':
                return self::set_attr($open, 'aria-label', (string) $value, $tail) . $l['inner'] . '</a>';
        }
        return ['ok' => false, 'reason' => 'unknown_field'];
    }

    private static function rewrite_control(array $c, $field, $value, array $ctx) {
        if ($field === 'link_href') {
            if ((string) $value === '') {
                return ['reason' => 'control_cannot_unwrap']; // a button without an address is broken, not fixed
            }
            $c['url'] = self::new_href((string) $c['url'], (string) $value, $ctx);
            return $c;
        }
        if ($field === 'link_nofollow') {
            $on = isset($c['nofollow']) && $c['nofollow'] === 'on';
            if ($on !== ((string) $value === '1')) {
                $c['nofollow'] = $on ? '' : 'on'; // a control without the key is left as it is
            }
            return $c;
        }
        return ['reason' => 'control_unsupported'];
    }

    /** The new address in the old one's form: a root-relative link stays relative, its #fragment stays. */
    private static function new_href($old, $new, array $ctx) {
        $old = html_entity_decode($old, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $frag = '';
        if (($h = strpos($old, '#')) !== false && strpos($new, '#') === false) {
            $frag = substr($old, $h);
        }
        $np = parse_url($new);
        $home = parse_url((string) $ctx['home']);
        if ($old !== '' && $old[0] === '/' && (strlen($old) < 2 || $old[1] !== '/') && $np && isset($np['host'], $home['host'])
            && strtolower($np['host']) === strtolower($home['host'])
            && (!isset($home['scheme'], $np['scheme']) || strtolower($home['scheme']) === strtolower($np['scheme']))) {
            $new = (isset($np['path']) && $np['path'] !== '' ? $np['path'] : '/') . (isset($np['query']) ? '?' . $np['query'] : '')
                . (isset($np['fragment']) ? '#' . $np['fragment'] : '');
        }
        return $new . $frag;
    }

    private static function rel_with($rel, $nofollow) {
        $tokens = preg_split('/\s+/', trim($rel), -1, PREG_SPLIT_NO_EMPTY);
        $tokens = array_values(array_filter($tokens, function ($t) {
            return strtolower($t) !== 'nofollow';
        }));
        if ($nofollow) {
            $tokens[] = 'nofollow';
        }
        return implode(' ', $tokens);
    }

    private static function has_nofollow($rel) {
        return $rel !== null && preg_match('/(^|\s)nofollow(\s|$)/i', $rel) === 1;
    }

    // ---------------------------------------------------------------------------- attributes

    private static function attr_re($name) {
        return '/(\s' . preg_quote($name, '/') . '\s*=\s*)("([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i';
    }

    /** An attribute's value with entities decoded, or null when the tag hasn't got it. */
    public static function attr($tag, $name) {
        if (!preg_match(self::attr_re($name), $tag, $m)) {
            return null;
        }
        $raw = isset($m[5]) && $m[5] !== '' ? $m[5] : (isset($m[4]) && $m[4] !== '' ? $m[4] : (isset($m[3]) ? $m[3] : ''));
        return html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function set_attr($tag, $name, $value, $tail) {
        $esc = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        if (preg_match(self::attr_re($name), $tag, $m, PREG_OFFSET_CAPTURE)) {
            $quote = $m[2][0][0] === "'" ? "'" : '"';
            $start = $m[2][1];
            return substr($tag, 0, $start) . $quote . $esc . $quote . substr($tag, $start + strlen($m[2][0]));
        }
        $cut = strlen($tag) - $tail;
        $before = rtrim(substr($tag, 0, $cut));
        return $before . ' ' . $name . '="' . $esc . '"' . substr($tag, $cut);
    }

    private static function drop_attr($tag, $name) {
        return preg_replace(self::attr_re($name), '', $tag, 1);
    }

    /** Visible text of an anchor: tags dropped, entities decoded, white space collapsed. */
    public static function text($inner) {
        $t = html_entity_decode(strip_tags((string) $inner), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = str_replace("\xC2\xA0", ' ', $t);
        return trim(preg_replace('/\s+/u', ' ', $t));
    }

    // ---------------------------------------------------------------------------- internals

    /** Byte ranges no link is taken from: comments (Gutenberg's block delimiters too), scripts, styles. */
    private static function skip_ranges($html) {
        $out = [];
        if (preg_match_all('/<!--.*?-->|<script\b.*?<\/script\s*>|<style\b.*?<\/style\s*>/is', $html, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as $r) {
                $out[] = [$r[1], $r[1] + strlen($r[0])];
            }
        }
        return $out;
    }

    private static function inside($offset, array $ranges) {
        foreach ($ranges as $r) {
            if ($offset >= $r[0] && $offset < $r[1]) {
                return true;
            }
        }
        return false;
    }

    /** Does a Gutenberg block keep this address in its attributes (the comment's JSON)? */
    public static function in_block_attributes($html, array $ref, $base) {
        $key = self::url_key(isset($ref['href']) ? $ref['href'] : '', $base);
        if ($key === null || !preg_match_all('/<!--\s+wp:[a-z0-9\/_-]+\s+(\{.*?\})\s+\/?-->/is', (string) $html, $m)) {
            return false;
        }
        foreach ($m[1] as $json) {
            $attrs = json_decode($json, true);
            if (is_array($attrs) && self::any_string($attrs, function ($s) use ($key, $base) {
                return self::url_key($s, $base) === $key;
            })) {
                return true;
            }
        }
        return false;
    }

    private static function any_string(array $a, callable $fn) {
        foreach ($a as $v) {
            if (is_string($v) && $v !== '' && $fn($v)) {
                return true;
            }
            if (is_array($v) && self::any_string($v, $fn)) {
                return true;
            }
        }
        return false;
    }

    private static function absolute($href, $base) {
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $href)) {
            return $href;
        }
        $b = parse_url($base);
        if (!$b || empty($b['host'])) {
            return null;
        }
        $scheme = isset($b['scheme']) ? $b['scheme'] : 'https';
        $origin = $scheme . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        if (substr($href, 0, 2) === '//') {
            return $scheme . ':' . $href;
        }
        if ($href[0] === '/') {
            return $origin . $href;
        }
        if ($href[0] === '?') {
            return $origin . (isset($b['path']) ? $b['path'] : '/') . $href;
        }
        $dir = isset($b['path']) ? preg_replace('#/[^/]*$#', '/', $b['path']) : '/';
        return $origin . ($dir === '' ? '/' : $dir) . $href;
    }

    /** Paths (lists of keys) of every string and every link control in an element's settings. */
    private static function setting_paths(array $settings, array $prefix = [], $depth = 0) {
        $out = [];
        if ($depth > 4) {
            return $out;
        }
        foreach ($settings as $k => $v) {
            $p = array_merge($prefix, [$k]);
            if (is_string($v)) {
                $out[] = $p;
            } elseif (is_array($v)) {
                if (isset($v['url']) && is_string($v['url'])) {
                    $out[] = $p; // a link control
                } else {
                    $out = array_merge($out, self::setting_paths($v, $p, $depth + 1));
                }
            }
        }
        return $out;
    }

    private static function get_path(array $a, array $path) {
        foreach ($path as $k) {
            if (!is_array($a) || !array_key_exists($k, $a)) {
                return null;
            }
            $a = $a[$k];
        }
        return $a;
    }

    private static function set_path(array $a, array $path, $value) {
        $k = array_shift($path);
        if (!$path) {
            $a[$k] = $value;
            return $a;
        }
        $a[$k] = self::set_path(isset($a[$k]) && is_array($a[$k]) ? $a[$k] : [], $path, $value);
        return $a;
    }

    private static function map_tree(array $elements, callable $fn) {
        foreach ($elements as $i => $el) {
            if (!is_array($el)) {
                continue;
            }
            $el = $fn($el);
            if (isset($el['elements']) && is_array($el['elements'])) {
                $el['elements'] = self::map_tree($el['elements'], $fn);
            }
            $elements[$i] = $el;
        }
        return $elements;
    }
}
