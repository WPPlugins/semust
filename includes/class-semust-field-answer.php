<?php
/**
 * content_answer (B10d, plan 35): one answer block (a paragraph or a list) that Sera puts right
 * under a heading the post's content already has, as that heading's first block: the answer a
 * featured snippet quotes. Written and undone like content_section (journal, exact bytes); the
 * bytes are decided by SEMUST_Content_Section::insert_answer.
 *
 * ref = {heading: the content's H2/H3 the answer goes under}.
 */
class SEMUST_Field_Answer extends SEMUST_Field_Section {

    public function validate($value, array $ref) {
        $a = SEMUST_Content_Section::parse_answer($value);
        if (empty($a['ok'])) {
            return $this->error('invalid_value', 'value must be one <p> or one <ul>/<ol> of 2-10 <li>, plain text only', 400);
        }
        if (!isset($ref['heading']) || !is_string($ref['heading']) || trim($ref['heading']) === '' || strlen($ref['heading']) > 300) {
            return $this->error('missing_ref', 'ref.heading must be a heading of the content', 400);
        }
        return true;
    }

    /** "" while the heading has no answer from Sera; the heading must still be in the content. */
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
        $heading = isset($ref['heading']) ? (string) $ref['heading'] : '';
        if (!SEMUST_Content_Section::has_heading($html, $heading)) {
            return $this->error('heading_not_found', 'The heading the answer goes under is no longer in the content.', 409, ['reason' => 'heading_not_found']);
        }
        return ['value' => '', 'state' => ['source' => 'post_content']];
    }

    public function write(array $obj, array $ref, $value, array $read) {
        $a = SEMUST_Content_Section::parse_answer($value);
        $heading = (string) $ref['heading'];
        $edits = null;
        $w = SEMUST_Content_Writer::post_content($obj['id'], function ($html) use ($a, $heading, &$edits) {
            $r = SEMUST_Content_Section::insert_answer($html, $a['block'], $heading);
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
}
