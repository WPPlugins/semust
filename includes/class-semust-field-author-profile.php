<?php
/**
 * author_profile (Sera plan 25 E-E-A-T, part B13a): ref {author, key: bio | profiles}. The biography and
 * the profile links of a person who writes on the site, from what the owner told Sera. A person is not
 * a page, so the journal is the site's. Undo puts every field back as it was, an absent one absent.
 *
 * Sera only, group "eeat_profiles"; Sera's side asks for approval every time.
 */
class SEMUST_Field_Author_Profile extends SEMUST_Field {

    public function level() {
        return 'site';
    }

    public function validate($value, array $ref) {
        $ok = SEMUST_Author_Rules::validate($this->key($ref), $value);
        return $ok === true ? true : $this->error($ok, sprintf('Not a valid author %s.', $this->key($ref)), $ok === 'unknown_key' ? 422 : 400);
    }

    public function read(array $obj, array $ref) {
        $u = SEMUST_Authors::user(isset($ref['author']) ? $ref['author'] : 0);
        if (!$u) {
            return $this->error('author_not_found', 'No author with published posts has this id.', 404);
        }
        $store = SEMUST_Authors::store();
        if ($this->key($ref) === 'profiles' && $store === null) {
            return $this->error('field_unsupported', 'The site\'s SEO plugin keeps author profiles where Semust can\'t write them.', 422);
        }
        $state = SEMUST_Authors::state($u->ID, SEMUST_Authors::keys($this->key($ref), $store));
        return ['value' => SEMUST_Authors::value($this->key($ref), $store, $state), 'state' => ['user' => (int) $u->ID, 'store' => $store, 'fields' => $state]];
    }

    public function write(array $obj, array $ref, $value, array $read) {
        $key = $this->key($ref);
        $s = $read['state'];
        if ($value === '') {
            return $this->error('invalid_value', 'An author\'s profile is added to, never emptied.', 400);
        }
        $set = ['description' => $value];
        if ($key === 'profiles') {
            $set = SEMUST_Author_Rules::plan($s['store'], array_map(function ($f) { return $f['value']; }, $s['fields']), $value);
            if (!is_array($set)) {
                return $this->error($set, 'These profile addresses can\'t be added to this author.', 422);
            }
        }
        foreach ($set as $meta => $v) {
            SEMUST_Authors::put($s['user'], $meta, true, $v);
        }
        $back = SEMUST_Authors::value($key, $s['store'], SEMUST_Authors::state($s['user'], array_keys($s['fields'])));
        $restore = ['user' => $s['user'], 'store' => $s['store'], 'fields' => array_intersect_key($s['fields'], $set)];
        if ($back !== $value) {
            $this->put_back($restore);
            return new WP_Error('semust_write_refused', __('The change was refused by a safety check and nothing was written.', 'semust'),
                ['status' => 409, 'reason' => 'readback_mismatch']);
        }
        return ['after' => $back, 'restore' => $restore];
    }

    public function current(array $obj, array $entry) {
        $r = $entry['restore'];
        $key = $this->key($entry['ref']);
        if (!get_userdata($r['user'])) {
            return $this->error('author_not_found', 'The author is no longer on the site.', 404);
        }
        return SEMUST_Authors::value($key, $r['store'], SEMUST_Authors::state($r['user'], SEMUST_Authors::keys($key, $r['store'])));
    }

    public function restore(array $obj, array $entry) {
        $this->put_back($entry['restore']);
        return true;
    }

    /**
     * A new profile address shows in the structured data of the author's posts. The biography shows
     * where the theme wants it, often only on the author's page: there is nothing to look for.
     */
    public function checks(array $entry) {
        if ($this->key($entry['ref']) !== 'profiles') {
            return [];
        }
        $trace = SEMUST_Author_Rules::trace((string) $entry['after'], SEMUST_Change_Journal::norm($entry['before']));
        $posts = SEMUST_Authors::newest($entry['restore']['user']);
        if ($trace === '' || !$posts) {
            return [];
        }
        if ($entry['restore']['store'] === 'semust') {
            // Our own Article node: on the posts that have one.
            $posts = array_values(array_filter($posts, function ($id) { return in_array('Article', SEMUST_Schema::types($id), true); }));
            if (!$posts) {
                return [];
            }
        }
        return [['url' => (string) get_permalink($posts[0]), 'contains' => $trace]];
    }

    private function put_back(array $restore) {
        foreach ($restore['fields'] as $meta => $s) {
            SEMUST_Authors::put($restore['user'], $meta, $s['exists'], $s['value']);
        }
    }

    private function key(array $ref) {
        return isset($ref['key']) && is_string($ref['key']) ? $ref['key'] : '';
    }
}
