<?php
/**
 * One writable field of a page, as /change-apply sees it (Sera plan 02 + 40, part B2).
 *
 * A new field is one subclass registered in SEMUST_Fields, never a new route. The journal and
 * the REST handlers (SEMUST_Changes) are the same for every field; an adapter only knows how to
 * read its value, write it with read-back, tell whether it still holds what was written, and put
 * the old bytes back.
 *
 * $obj is what SEMUST_Resolver returns. $entry is the journal entry (SEMUST_Change_Journal::entry).
 */
abstract class SEMUST_Field {

    /** @var string */
    public $name;

    public function __construct($name) {
        $this->name = $name;
    }

    /** 'seo' fields are refused while two SEO plugins are active (409 seo_plugin_conflict). */
    public function scope() {
        return 'content';
    }

    /** 'site' for a setting of the whole site (seo_setting): journaled in the site journal, no page target. */
    public function level() {
        return 'page';
    }

    /** Site-level fields: the pages the backend reads after the write, [['url' => …, 'title'|'contains' => …], …]. */
    public function checks(array $entry) {
        return [];
    }

    /** False for journal-only fields that /change-apply can't set (post_update). */
    public function applicable() {
        return true;
    }

    /** Can this site hold the field at all (an SEO plugin without OG fields can't)? */
    public function supported() {
        return true;
    }

    /** @return true|WP_Error */
    public function validate($value, array $ref) {
        return is_scalar($value) ? true : $this->error('invalid_value', 'value must be a string', 400);
    }

    /** @return array|WP_Error ['value' => mixed|null, 'state' => mixed] */
    abstract public function read(array $obj, array $ref);

    /** @return array|WP_Error ['after' => mixed, 'restore' => mixed] */
    abstract public function write(array $obj, array $ref, $value, array $read);

    /** @return mixed|WP_Error What the field holds now, compared with the entry's "after". */
    abstract public function current(array $obj, array $entry);

    /** @return true|WP_Error */
    abstract public function restore(array $obj, array $entry);

    /** @return true|WP_Error 400 value_too_long over SEMUST_Value_Rules' ceiling for this field */
    protected function check_length($value) {
        $max = SEMUST_Value_Rules::too_long($this->name, $value);
        return $max === null ? true
            : $this->error('value_too_long', sprintf('%s is longer than %d characters.', $this->name, $max), 400, ['max' => $max]);
    }

    protected function posts_only(array $obj) {
        return $obj['type'] === 'post' ? true
            : $this->error('target_unsupported', sprintf('%s can only be changed on posts, pages and products for now.', $this->name), 422);
    }

    protected function error($code, $message, $status, array $data = []) {
        return new WP_Error('semust_' . $code, $message, array_merge(['status' => $status], $data));
    }
}
