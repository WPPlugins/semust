<?php
/**
 * heading_level: today's heading fixer (/heading-apply, 1.6.0), journaled so it can be undone.
 * ref = {text, level}: the heading's rendered text and the level it is expected at; value = the
 * new level (1-6). The locator and mutator are the same pure classes /heading-apply uses.
 */
class SEMUST_Field_Heading_Level extends SEMUST_Field {

    public function validate($value, array $ref) {
        if (!is_numeric($value) || (int) $value < 1 || (int) $value > 6) {
            return $this->error('invalid_level', __('Heading level must be between 1 and 6', 'semust'), 400);
        }
        if (empty($ref['text']) || !is_string($ref['text'])) {
            return $this->error('missing_ref', 'ref.text (the heading text) is required', 400);
        }
        return true;
    }

    /** What undo needs to find the heading again; also used by /heading-apply's journal entry. */
    public static function restore_data(array $found) {
        return [
            'source'     => isset($found['source']) ? $found['source'] : null,
            'element_id' => isset($found['element_id']) ? $found['element_id'] : null,
            'field'      => isset($found['field']) ? $found['field'] : null,
        ];
    }

    public function read(array $obj, array $ref) {
        $ok = $this->posts_only($obj);
        if (is_wp_error($ok)) {
            return $ok;
        }
        if (!SEMUST_Headings::is_supported()) {
            return $this->error('unsupported_environment', __('This feature requires a newer WordPress version.', 'semust'), 501);
        }
        $level = $this->find_level($obj['id'], (string) $ref['text'], isset($ref['level']) ? (int) $ref['level'] : 0);
        if ($level === null) {
            return $this->error('heading_not_found', __('This heading is no longer in the page content', 'semust'), 409);
        }
        return ['value' => $level['level'], 'state' => ['found' => $level['found']]];
    }

    public function write(array $obj, array $ref, $value, array $read) {
        $found = $read['state']['found'];
        $r = (new SEMUST_Headings())->change_level($obj['id'], $found, (int) $value);
        if (is_wp_error($r)) {
            return $r;
        }
        return ['after' => (int) $value, 'restore' => self::restore_data($found)];
    }

    public function current(array $obj, array $entry) {
        $level = $this->find_level($obj['id'], (string) $entry['ref']['text'], (int) $entry['after']);
        return $level === null ? null : $level['level'];
    }

    public function restore(array $obj, array $entry) {
        $headings = new SEMUST_Headings();
        $found = $headings->find($obj['id'], (string) $entry['ref']['text'], (int) $entry['after']);
        if (empty($found['found'])) {
            return $this->error('changed_since', __('The field was changed since; the newer value was kept.', 'semust'), 409);
        }
        $r = $headings->change_level($obj['id'], $found, (int) $entry['before']);
        return is_wp_error($r) ? $r : true;
    }

    /** The level this heading is at now: the expected one first, then any other. */
    private function find_level($post_id, $text, $expected) {
        $headings = new SEMUST_Headings();
        $levels = array_unique(array_merge($expected >= 1 && $expected <= 6 ? [$expected] : [], [1, 2, 3, 4, 5, 6]));
        foreach ($levels as $level) {
            $found = $headings->find($post_id, $text, $level);
            if (!empty($found['found'])) {
                return ['level' => $level, 'found' => $found];
            }
        }
        return null;
    }
}
