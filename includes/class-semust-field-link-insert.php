<?php
/**
 * link_insert (Sera plan 07 §1b, part B12c): one contextual link to another page of this site, put
 * around words the page already has. ref {anchor: those words, paragraph: the paragraph they stand
 * in}, value = the page it leads to ("" = not linked). Sera only, group "internal_links".
 *
 * The finding and the wrapping are SEMUST_Link_Inserter's, as for the app's own suggestions: exactly
 * one place, never inside a heading, another link or a button, never half a word, and nothing but the
 * two tags is added. What differs is that the change stands in the journal like every other field.
 */
class SEMUST_Field_Link_Insert extends SEMUST_Field {

    public function validate($value, array $ref) {
        if (!is_string($value) || $value === '') {
            return $this->error('invalid_value', 'A link needs its target; undo takes it away.', 400);
        }
        if (strlen($value) > 2048 || preg_match('/[\s<>"\']/', $value) || !SEMUST_Value_Rules::same_site($value, [home_url(), site_url()])) {
            return $this->error('external_target', __('The target must be a page on this site.', 'semust'), 400);
        }
        foreach (['anchor' => 200, 'paragraph' => 20000] as $k => $max) {
            if (!isset($ref[$k]) || !is_string($ref[$k]) || trim($ref[$k]) === '' || strlen($ref[$k]) > $max) {
                return $this->error('missing_ref', sprintf('ref.%s is required', $k), 400);
            }
        }
        return true;
    }

    /** The content's link to this target, if it has one already ("" otherwise). */
    public function read(array $obj, array $ref) {
        $ok = $this->posts_only($obj);
        if (is_wp_error($ok)) {
            return $ok;
        }
        $to = isset($ref['to']) && is_string($ref['to']) ? $ref['to'] : '';
        return ['value' => $to !== '' && SEMUST_Link_Inserter::links_to(SEMUST_Changes::source_html($obj['id']), $to) ? $to : '', 'state' => null];
    }

    public function write(array $obj, array $ref, $value, array $read) {
        $id = $obj['id'];
        clean_post_cache($id);
        $post = get_post($id);
        $found = SEMUST_Link_Inserter::locate($post ? $post->post_content : '', SEMUST_Content_Writer::elementor_tree($id),
            ['paragraph' => trim($ref['paragraph']), 'anchor' => trim($ref['anchor']), 'url' => $value]);
        if (empty($found['found'])) {
            $reason = isset($found['reason']) ? $found['reason'] : 'not_found';
            return $this->error($reason === 'already_linked' ? 'already_linked' : 'link_spot_not_found',
                $reason === 'already_linked' ? __('This page already links to the target.', 'semust') : __('The paragraph or anchor text is no longer in the page.', 'semust'),
                409, ['reason' => $reason]);
        }
        $wrap = function ($html) use ($found, $value) {
            if (substr($html, $found['start'], $found['end'] - $found['start']) !== $found['anchor_html']) {
                return ['ok' => false, 'reason' => 'content_changed'];
            }
            return SEMUST_Link_Inserter::wrap($html, $found['start'], $found['end'], $value);
        };
        $w = $this->put($id, $found, $wrap);
        if (empty($w['ok'])) {
            return $this->refused($w['reason']);
        }
        $needle = '<a href="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '">' . $found['anchor_html'] . '</a>';
        return ['after' => $value, 'restore' => ['source' => $found['source'], 'element_id' => $found['element_id'], 'field' => $found['field'],
                                                 'needle' => $needle, 'anchor_html' => $found['anchor_html']]];
    }

    /** Sera's own link, still exactly as it was put: null once it was moved, changed or removed. */
    public function current(array $obj, array $entry) {
        clean_post_cache($obj['id']);
        $r = $entry['restore'];
        $html = $r['source'] === 'elementor_widget' ? SEMUST_Changes::source_html($obj['id']) : (string) get_post_field('post_content', $obj['id'], 'raw');
        return substr_count($html, $r['needle']) === 1 ? $entry['after'] : null;
    }

    public function restore(array $obj, array $entry) {
        $r = $entry['restore'];
        $w = $this->put($obj['id'], $r, function ($html) use ($r) {
            if (substr_count($html, $r['needle']) !== 1) {
                return ['ok' => false, 'reason' => 'changed_since'];
            }
            $at = strpos($html, $r['needle']);
            return ['ok' => true, 'content' => substr($html, 0, $at) . $r['anchor_html'] . substr($html, $at + strlen($r['needle']))];
        });
        if (empty($w['ok'])) {
            return $w['reason'] === 'changed_since'
                ? $this->error('changed_since', __('The field was changed since; the newer value was kept.', 'semust'), 409) : $this->refused($w['reason']);
        }
        return true;
    }

    private function put($id, array $where, callable $mutate) {
        return $where['source'] === 'elementor_widget'
            ? SEMUST_Content_Writer::elementor_field($id, $where['element_id'], $where['field'], $mutate)
            : SEMUST_Content_Writer::post_content($id, $mutate);
    }

    private function refused($reason) {
        return $this->error('write_refused', __('The change was refused by a safety check and nothing was written.', 'semust'), 409, ['reason' => $reason]);
    }
}
