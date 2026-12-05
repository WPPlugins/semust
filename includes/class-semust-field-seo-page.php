<?php
/**
 * focus_keyword and cornerstone (Sera plan 25 §2, part B10a): the SEO plugin's own per-page
 * fields beyond title and meta. Yoast and Rank Math only; the keys and value rules are
 * SEMUST_SEO_Config_Map::PAGE_FIELDS.
 *
 * Neither prints on the page: they feed the plugin's own content analysis and internal-link
 * suggestions, so the user's Yoast / Rank Math score agrees with what Sera optimises. The live
 * check can only confirm the page did not change; the read back here is the real check.
 *
 * focus_keyword on Rank Math is a comma list whose first entry is the primary keyword: Sera sets
 * the primary one and keeps the secondary ones. Undo puts the whole old list back.
 */
class SEMUST_Field_Seo_Page extends SEMUST_Field {

    public function scope() {
        return 'seo';
    }

    public function supported() {
        return SEMUST_SEO_Config_Map::page_key($this->name, SEMUST_SEO_Plugins::primary()) !== null;
    }

    public function validate($value, array $ref) {
        if (!is_string($value)) {
            return $this->error('invalid_value', 'value must be a string', 400);
        }
        if ($this->name === 'cornerstone') {
            return $value === '1' || $value === '' ? true : $this->error('invalid_value', 'cornerstone is "1" or ""', 400);
        }
        if (strpos($value, ',') !== false || preg_match('/[<>]/', $value)) {
            return $this->error('invalid_value', 'a focus keyword is one phrase, without commas or markup', 400);
        }
        return mb_strlen($value, 'UTF-8') <= 100 ? true : $this->error('value_too_long', 'focus_keyword is longer than 100 characters.', 400, ['max' => 100]);
    }

    public function read(array $obj, array $ref) {
        $ok = $this->posts_only($obj);
        if (is_wp_error($ok)) {
            return $ok;
        }
        $plugin = SEMUST_SEO_Plugins::primary();
        $key = SEMUST_SEO_Config_Map::page_key($this->name, $plugin);
        if ($key === null) {
            return $this->error('field_unsupported', sprintf('%s cannot be written on this site (SEO plugin: %s).', $this->name, $plugin), 422);
        }
        $exists = metadata_exists('post', $obj['id'], $key);
        $raw = $exists ? get_post_meta($obj['id'], $key, true) : null;
        return ['value' => self::value_of($this->name, $plugin, $raw), 'state' => ['exists' => $exists, 'value' => $raw],
                'plugin' => $plugin, 'key' => $key];
    }

    public function write(array $obj, array $ref, $value, array $read) {
        $id = $obj['id'];
        $key = $read['key'];
        if ($this->name === 'cornerstone') {
            if ($value === '') {
                delete_post_meta($id, $key);
            } else {
                update_post_meta($id, $key, SEMUST_SEO_Config_Map::cornerstone_in($read['plugin'], $value));
            }
        } else {
            $stored = SEMUST_SEO_Config_Map::focus_store($read['plugin'], $read['state']['value'], sanitize_text_field($value));
            $stored === '' ? delete_post_meta($id, $key) : update_post_meta($id, $key, wp_slash($stored));
        }
        $now = metadata_exists('post', $id, $key) ? get_post_meta($id, $key, true) : null;
        if (self::value_of($this->name, $read['plugin'], $now) !== sanitize_text_field($value)) {
            $this->put_back($id, $key, $read['state'], $read['plugin']);
            return new WP_Error('semust_write_refused', __('The change was refused by a safety check and nothing was written.', 'semust'),
                ['status' => 409, 'reason' => 'readback_mismatch']);
        }
        SEMUST_SEO_Plugins::after_write($id, $read['plugin']);
        return ['after' => self::value_of($this->name, $read['plugin'], $now),
                'restore' => ['plugin' => $read['plugin'], 'key' => $key, 'state' => $read['state']]];
    }

    public function current(array $obj, array $entry) {
        $key = $entry['restore']['key'];
        $raw = metadata_exists('post', $obj['id'], $key) ? get_post_meta($obj['id'], $key, true) : null;
        return self::value_of($this->name, $entry['restore']['plugin'], $raw);
    }

    public function restore(array $obj, array $entry) {
        $r = $entry['restore'];
        $this->put_back($obj['id'], $r['key'], $r['state'], $r['plugin']);
        return true;
    }

    private function put_back($id, $key, array $state, $plugin) {
        if (empty($state['exists'])) {
            delete_post_meta($id, $key);
        } else {
            update_post_meta($id, $key, wp_slash($state['value']));
        }
        SEMUST_SEO_Plugins::after_write($id, $plugin);
    }

    private static function value_of($field, $plugin, $raw) {
        return $field === 'cornerstone' ? SEMUST_SEO_Config_Map::cornerstone_out($raw) : SEMUST_SEO_Config_Map::focus_primary($plugin, $raw);
    }
}
