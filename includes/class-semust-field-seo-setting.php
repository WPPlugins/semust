<?php
/**
 * seo_setting (Sera plan 25 §3, part B10a): one whitelisted setting of the site's SEO plugin,
 * named by SEMUST_SEO_Config_Map (ref.setting, e.g. "title_template.post", "sitemap.enabled").
 * A site-level field: its journal entry lives in the site journal (SEMUST_Changes, post id 0),
 * with the plugin's exact old values, and undo restores them.
 *
 * Writes need an adapter for the plugin's version (an unknown version is read-only,
 * seo_config_read_only) and the site admin's "SEO eklentisi ayarları" group, closed by default.
 */
class SEMUST_Field_Seo_Setting extends SEMUST_Field {

    public function scope() {
        return 'seo';
    }

    public function level() {
        return 'site';
    }

    public function supported() {
        return SEMUST_SEO_Config::plugin() !== null;
    }

    public function validate($value, array $ref) {
        $name = isset($ref['setting']) ? (string) $ref['setting'] : '';
        $ok = SEMUST_SEO_Config_Map::validate($name, $value);
        if ($ok === true) {
            return true;
        }
        $messages = [
            'setting_unknown'   => sprintf('%s is not a setting Sera can change.', $name),
            'setting_read_only' => sprintf('%s is reported, never changed.', $name),
            'invalid_value'     => sprintf('Not a valid value for %s.', $name),
            'value_too_long'    => sprintf('The value for %s is too long.', $name),
        ];
        return $this->error($ok, $messages[$ok], $ok === 'setting_unknown' || $ok === 'setting_read_only' ? 422 : 400);
    }

    public function read(array $obj, array $ref) {
        $name = isset($ref['setting']) ? (string) $ref['setting'] : '';
        $plugin = SEMUST_SEO_Config::plugin();
        if ($plugin === null) {
            return $this->error('field_unsupported', 'seo_setting needs Yoast SEO or Rank Math.', 422);
        }
        if (isset($ref['plugin']) && $ref['plugin'] !== '' && $ref['plugin'] !== $plugin) {
            // Proposed for another plugin (the site switched since): its names may mean something else here.
            return $this->error('seo_plugin_changed', sprintf('The change was proposed for %s; the site now runs %s.', $ref['plugin'], $plugin), 409);
        }
        return SEMUST_SEO_Config::read($name);
    }

    public function write(array $obj, array $ref, $value, array $read) {
        if (!SEMUST_SEO_Config::writable()) {
            return $this->error('seo_config_read_only', 'Semust has no adapter for this version of the SEO plugin yet; its settings are read only.', 422);
        }
        $name = (string) $ref['setting'];
        $w = SEMUST_SEO_Config::write($name, (string) $value, $read);
        if (is_wp_error($w)) {
            return $w;
        }
        return ['after' => $w['after'], 'restore' => ['plugin' => $read['plugin'], 'setting' => $name, 'state' => $read['state']]];
    }

    /** Sampled pages and what each will print (plan 25 §3). */
    public function checks(array $entry) {
        return SEMUST_SEO_Config::checks(isset($entry['ref']['setting']) ? (string) $entry['ref']['setting'] : '', (string) $entry['after'], SEMUST_Change_Journal::norm($entry['before']));
    }

    public function current(array $obj, array $entry) {
        $r = SEMUST_SEO_Config::read($entry['restore']['setting']);
        return is_wp_error($r) ? $r : $r['value'];
    }

    public function restore(array $obj, array $entry) {
        $r = $entry['restore'];
        return SEMUST_SEO_Config::restore($r['setting'], $r['state'], $r['plugin']);
    }
}
