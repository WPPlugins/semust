<?php
/**
 * link_href, link_nofollow, link_text, link_aria_label (B10b): Sera's link fixes, one field each,
 * through /change-apply and the journal like every other field (plan 02's /link-update and
 * /link-remove, built as fields so undo, the permission ceiling, Sera mode and the daily cap are
 * the same code). The rules are in the pure SEMUST_Link_Editor.
 *
 * ref = {href: the address the links point at now, text?: only links with this anchor text}.
 * One change edits every such link in the content that renders the page, in one write.
 */
class SEMUST_Field_Link extends SEMUST_Field {

    const MAX_URL = 2048;

    public function validate($value, array $ref) {
        if (!is_string($value)) {
            return $this->error('invalid_value', 'value must be a string', 400);
        }
        $href = isset($ref['href']) && is_string($ref['href']) ? $ref['href'] : '';
        if ($href === '' || strlen($href) > self::MAX_URL || SEMUST_Link_Editor::url_key($href, home_url('/')) === null) {
            return $this->error('missing_ref', 'ref.href (the address the links point at now) is required', 400);
        }
        if (array_key_exists('text', $ref) && (!is_string($ref['text']) || strlen($ref['text']) > 300)) {
            return $this->error('missing_ref', 'ref.text must be the anchor text', 400);
        }
        switch ($this->name) {
            case 'link_href':
                if ($value === '') {
                    return true; // unwrap
                }
                if (strlen($value) > self::MAX_URL || preg_match('/[\s"\'<>]/', $value) || !preg_match('#^https?://#i', $value)
                    || !SEMUST_Resolver::is_own_site($value)) {
                    return $this->error('invalid_value', 'value must be an http(s) address on this site, or "" to unwrap the link', 400);
                }
                return true;
            case 'link_nofollow':
                return in_array($value, ['0', '1'], true) ? true : $this->error('invalid_value', 'value must be "0" or "1"', 400);
            case 'link_text':
            case 'link_aria_label':
                if (!array_key_exists('text', $ref)) {
                    return $this->error('missing_ref', 'ref.text (the anchor text now, "" for empty links) is required', 400);
                }
                $max = $this->name === 'link_text' ? 100 : 120;
                if (trim($value) === '' || preg_match('/[<>]/', $value) || mb_strlen($value, 'UTF-8') > $max) {
                    return $this->error('invalid_value', sprintf('value must be plain text of 1-%d characters', $max), 400);
                }
                return true;
        }
        return $this->error('unknown_field', 'unknown link field', 400);
    }

    public function read(array $obj, array $ref) {
        $ok = $this->posts_only($obj);
        if (is_wp_error($ok)) {
            return $ok;
        }
        $id  = $obj['id'];
        $ctx = self::ctx($id);
        $tree = SEMUST_Content_Writer::elementor_tree($id);
        if ($tree !== null) {
            $m = SEMUST_Link_Editor::tree_matches($tree, $ref, $ctx['base']);
            $links = $m['links'];
            $controls = $m['controls'];
            $source = 'elementor';
        } else {
            clean_post_cache($id);
            $post = get_post($id);
            $html = $post ? $post->post_content : '';
            $links = SEMUST_Link_Editor::matching($html, $ref, $ctx['base']);
            $controls = [];
            $source = 'post_content';
            if ($links && SEMUST_Link_Editor::in_block_attributes($html, $ref, $ctx['base'])) {
                return $this->refused('link_in_block_attributes');
            }
        }
        if (!$links && !$controls) {
            return $this->error('link_not_found', 'No link to this address in the content that renders this page (menus, widgets and the theme are not content).', 409, ['reason' => 'link_not_found']);
        }
        if (count($links) + count($controls) > SEMUST_Link_Editor::MAX_LINKS) {
            return $this->refused('too_many_links');
        }
        if ($this->name === 'link_text') {
            foreach ($links as $l) {
                if (strpos($l['inner'], '<') !== false) {
                    return $this->refused('anchor_has_markup');
                }
            }
        }
        return ['value' => SEMUST_Link_Editor::value($this->name, $links, $controls, $ref),
                'state' => ['source' => $source, 'count' => count($links) + count($controls)]];
    }

    public function write(array $obj, array $ref, $value, array $read) {
        $id  = $obj['id'];
        $ctx = self::ctx($id);
        $field = $this->name;
        $edits = null;
        $count = 0;
        if ($read['state']['source'] === 'elementor') {
            $w = SEMUST_Content_Writer::elementor_tree_write($id, function (array $tree) use ($field, $ref, $value, $ctx, &$edits, &$count) {
                $r = SEMUST_Link_Editor::edit_tree($tree, $field, $ref, (string) $value, $ctx);
                if (empty($r['ok'])) {
                    return $r;
                }
                if ($r['count'] === 0) {
                    return ['ok' => false, 'reason' => 'nothing_to_change'];
                }
                $edits = $r['edits'];
                $count = $r['count'];
                return ['ok' => true, 'tree' => $r['tree']];
            });
        } else {
            $w = SEMUST_Content_Writer::post_content($id, function ($html) use ($field, $ref, $value, $ctx, &$edits, &$count) {
                $r = SEMUST_Link_Editor::edit_html($html, $field, $ref, (string) $value, $ctx);
                if (empty($r['ok'])) {
                    return $r;
                }
                if ($r['count'] === 0) {
                    return ['ok' => false, 'reason' => 'nothing_to_change'];
                }
                $edits = $r['edits'];
                $count = $r['count'];
                return ['ok' => true, 'content' => $r['content']];
            });
        }
        if (empty($w['ok'])) {
            return $this->refused($w['reason']);
        }
        return ['after' => (string) $value, 'restore' => ['source' => $read['state']['source'], 'edits' => $edits, 'count' => $count]];
    }

    public function current(array $obj, array $entry) {
        $r = $entry['restore'];
        $id = $obj['id'];
        if ($r['source'] === 'elementor') {
            $tree = SEMUST_Content_Writer::elementor_tree($id);
            return is_array($tree) && SEMUST_Link_Editor::tree_holds($tree, $r['edits']) ? $entry['after'] : null;
        }
        clean_post_cache($id);
        $post = get_post($id);
        return $post && SEMUST_Link_Editor::holds($post->post_content, $r['edits']) ? $entry['after'] : null;
    }

    public function restore(array $obj, array $entry) {
        $r = $entry['restore'];
        $id = $obj['id'];
        if ($r['source'] === 'elementor') {
            $w = SEMUST_Content_Writer::elementor_tree_write($id, function (array $tree) use ($r) {
                return SEMUST_Link_Editor::revert_tree($tree, $r['edits']);
            });
        } else {
            $w = SEMUST_Content_Writer::post_content($id, function ($html) use ($r) {
                return SEMUST_Link_Editor::revert_html($html, $r['edits']);
            });
        }
        if (empty($w['ok'])) {
            return $w['reason'] === 'changed_since'
                ? $this->error('changed_since', __('The field was changed since; the newer value was kept.', 'semust'), 409)
                : $this->refused($w['reason']);
        }
        return true;
    }

    /** The page's links for /resolve: address, text, nofollow, aria-label (at most 200). */
    public static function links($post_id) {
        $ctx = self::ctx($post_id);
        $tree = SEMUST_Content_Writer::elementor_tree($post_id);
        $out = [];
        $add = function (array $l, $where) use (&$out, $ctx) {
            if (count($out) >= 200 || $l['href'] === null || SEMUST_Link_Editor::url_key($l['href'], $ctx['base']) === null) {
                return;
            }
            $out[] = ['href' => SEMUST_Link_Editor::url_key($l['href'], $ctx['base']), 'text' => $l['text'],
                      'nofollow' => $l['rel'] !== null && preg_match('/(^|\s)nofollow(\s|$)/i', $l['rel']) === 1,
                      'aria_label' => (string) $l['aria'], 'markup' => strpos($l['inner'], '<') !== false, 'in' => $where];
        };
        if ($tree === null) {
            $post = get_post($post_id);
            foreach (SEMUST_Link_Editor::links($post ? $post->post_content : '') as $l) {
                $add($l, 'content');
            }
            return $out;
        }
        foreach (SEMUST_Link_Editor::tree_links($tree) as $l) {
            $add($l, $l['control'] ? 'control' : 'content');
        }
        return $out;
    }

    /** Relative links resolve against the page; a root-relative link stays relative when rewritten. */
    private static function ctx($post_id) {
        $base = get_permalink($post_id);
        return ['base' => $base ? $base : home_url('/'), 'home' => home_url('/')];
    }

    private function refused($reason) {
        $messages = [
            'link_in_block_attributes' => 'This address is also stored in a block\'s settings; change it in the block editor.',
            'anchor_has_markup'        => 'This link\'s text has formatting inside; it is changed only in the editor.',
            'too_many_links'           => 'More than 50 links to this address on the page; this is not a link fix.',
            'control_cannot_unwrap'    => 'A button\'s address can\'t be removed; change the button in Elementor.',
            'nothing_to_change'        => 'Every link to this address already has this value.',
        ];
        return $this->error(isset($messages[$reason]) ? $reason : 'write_refused',
            isset($messages[$reason]) ? $messages[$reason] : __('The change was refused by a safety check and nothing was written.', 'semust'),
            409, ['reason' => $reason]);
    }
}
