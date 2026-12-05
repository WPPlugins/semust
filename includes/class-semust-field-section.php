<?php
/**
 * content_section (B10c): Sera adds one section (a heading and its paragraphs) to a post's
 * content, through /change-apply and the journal like every other field; undo takes exactly
 * those bytes out again. Plan 02's content_revision as built (DECISIONS 2026-12-02): Sera's
 * approval happens before the write, so there is no pending revision. The bytes are decided by
 * the pure SEMUST_Content_Section.
 *
 * ref = {heading: the new section's heading (as in the value), before: the H2/H3 it goes in
 * front of, "" for the end of the content}.
 */
class SEMUST_Field_Section extends SEMUST_Field {

    public function validate($value, array $ref) {
        $s = SEMUST_Content_Section::parse($value);
        if (empty($s['ok'])) {
            return $this->error('invalid_value', 'value must be one <h2> or <h3>, then 1-12 <p>, <ul>/<ol> or (under an <h2>) <h3> blocks, plain text only', 400);
        }
        if (!isset($ref['heading']) || !is_string($ref['heading'])
            || SEMUST_Content_Section::plain($ref['heading']) !== $s['heading']) {
            return $this->error('missing_ref', 'ref.heading must be the section\'s heading', 400);
        }
        if (isset($ref['before']) && (!is_string($ref['before']) || strlen($ref['before']) > 300)) {
            return $this->error('missing_ref', 'ref.before must be a heading of the content, or ""', 400);
        }
        return true;
    }

    /** "" while the section is not in the content; its heading once a heading with that text is. */
    public function read(array $obj, array $ref) {
        $ok = $this->posts_only($obj);
        if (is_wp_error($ok)) {
            return $ok;
        }
        $id = $obj['id'];
        clean_post_cache($id);
        $post = get_post($id);
        $html = $post ? $post->post_content : '';
        if (SEMUST_Content_Section::builder($html, SEMUST_Content_Writer::elementor_tree($id) !== null) !== '') {
            return $this->refused('builder_content');
        }
        $before = isset($ref['before']) ? (string) $ref['before'] : '';
        if ($before !== '' && !SEMUST_Content_Section::has_heading($html, $before)) {
            return $this->error('heading_not_found', 'The heading the section goes before is no longer in the content.', 409, ['reason' => 'heading_not_found']);
        }
        $heading = isset($ref['heading']) ? (string) $ref['heading'] : '';
        return ['value' => SEMUST_Content_Section::has_heading($html, $heading) ? SEMUST_Content_Section::plain($heading) : '',
                'state' => ['source' => 'post_content']];
    }

    public function write(array $obj, array $ref, $value, array $read) {
        $s = SEMUST_Content_Section::parse($value);
        $before = isset($ref['before']) ? (string) $ref['before'] : '';
        $edits = null;
        $w = SEMUST_Content_Writer::post_content($obj['id'], function ($html) use ($s, $before, &$edits) {
            $r = SEMUST_Content_Section::insert($html, $s, $before);
            if (empty($r['ok'])) {
                return $r;
            }
            $edits = $r['edits'];
            return ['ok' => true, 'content' => $r['content']];
        });
        if (empty($w['ok'])) {
            return $this->refused($w['reason']);
        }
        return ['after' => (string) $value, 'restore' => ['source' => 'post_content', 'edits' => $edits]];
    }

    public function current(array $obj, array $entry) {
        clean_post_cache($obj['id']);
        $post = get_post($obj['id']);
        return $post && SEMUST_Byte_Edits::holds($post->post_content, $entry['restore']['edits']) ? $entry['after'] : null;
    }

    public function restore(array $obj, array $entry) {
        $edits = $entry['restore']['edits'];
        $w = SEMUST_Content_Writer::post_content($obj['id'], function ($html) use ($edits) {
            return SEMUST_Byte_Edits::revert($html, $edits);
        });
        if (empty($w['ok'])) {
            return $w['reason'] === 'changed_since'
                ? $this->error('changed_since', __('The field was changed since; the newer value was kept.', 'semust'), 409)
                : $this->refused($w['reason']);
        }
        return true;
    }

    protected function refused($reason) {
        $messages = [
            'builder_content'   => 'This page is built with a page builder; Sera adds sections only to plain post content.',
            'section_exists'    => 'The content already has a heading with this text.',
            'heading_not_found' => 'The heading the section goes before is no longer in the content.',
            'answer_exists'     => 'The heading already starts with this answer.',
        ];
        return $this->error(isset($messages[$reason]) ? $reason : 'write_refused',
            isset($messages[$reason]) ? $messages[$reason] : __('The change was refused by a safety check and nothing was written.', 'semust'),
            409, ['reason' => $reason]);
    }
}
