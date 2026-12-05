<?php
/**
 * canonical and robots_index (Sera plan 13, part B11a): written into the active SEO plugin's own
 * fields, or Semust's fallback meta when the site has none (printed by SEMUST_SEO_Plugins through
 * WordPress core's own canonical and robots tags). Keys and rules are SEMUST_Indexing_Map.
 *
 * Sera only, in the permission group "indexing", which the site admin has to open: a wrong
 * canonical or noindex takes a page out of Google. Sera itself only ever asks for "index".
 */
class SEMUST_Field_Indexing extends SEMUST_Field {

    public function scope() {
        return 'seo';
    }

    public function supported() {
        $plugin = SEMUST_SEO_Plugins::primary();
        if (SEMUST_Indexing_Map::keys($plugin, $this->name) === null) {
            return false;
        }
        return !($plugin === 'none' && $this->name === 'robots_index') || function_exists('wp_robots'); // WordPress 5.7
    }

    public function validate($value, array $ref) {
        if (!is_string($value)) {
            return $this->error('invalid_value', 'value must be a string', 400);
        }
        if ($this->name === 'robots_index') {
            return in_array($value, ['', 'index', 'noindex'], true) ? true : $this->error('invalid_value', 'robots_index is "index", "noindex" or ""', 400);
        }
        $bad = SEMUST_Indexing_Map::bad_canonical($value, [home_url(), site_url()]);
        if ($bad === 'canonical_off_site') {
            return $this->error($bad, 'A canonical must be a page on this site.', 422);
        }
        return $bad === null ? true : $this->error($bad, 'canonical must be a page address', 400);
    }

    public function read(array $obj, array $ref) {
        $ok = $this->posts_only($obj);
        if (is_wp_error($ok)) {
            return $ok;
        }
        $plugin = SEMUST_SEO_Plugins::primary();
        if (!$this->supported()) {
            return $this->error('field_unsupported', sprintf('%s cannot be written on this site (SEO plugin: %s).', $this->name, $plugin), 422);
        }
        $state = SEMUST_SEO_Plugins::raw_read($obj['id'], $plugin, SEMUST_Indexing_Map::keys($plugin, $this->name));
        return ['value' => SEMUST_Indexing_Map::value($plugin, $this->name, SEMUST_SEO_Plugins::raw_values($plugin, $state)),
                'state' => $state, 'plugin' => $plugin];
    }

    public function write(array $obj, array $ref, $value, array $read) {
        $id = $obj['id'];
        $plugin = $read['plugin'];
        $raw = SEMUST_SEO_Plugins::raw_values($plugin, $read['state']);
        if ($plugin === 'aioseo') {
            $raw = array_merge($raw, SEMUST_SEO_Plugins::raw_values($plugin, SEMUST_SEO_Plugins::raw_read($id, $plugin, SEMUST_Indexing_Map::AIOSEO_ROBOTS)));
        }
        $ok = SEMUST_SEO_Plugins::raw_write($id, $plugin, SEMUST_Indexing_Map::store($plugin, $this->name, $value, $raw), $read['state']);
        $now = $this->current($obj, ['restore' => ['plugin' => $plugin]]);
        if (!$ok || $now !== $value) {
            SEMUST_SEO_Plugins::restore($id, $this->name, $read['state'], $plugin);
            return new WP_Error('semust_write_refused', __('The change was refused by a safety check and nothing was written.', 'semust'),
                ['status' => 409, 'reason' => 'readback_mismatch']);
        }
        return ['after' => $now, 'restore' => ['plugin' => $plugin, 'state' => $read['state']]];
    }

    public function current(array $obj, array $entry) {
        $plugin = $entry['restore']['plugin'];
        $state = SEMUST_SEO_Plugins::raw_read($obj['id'], $plugin, SEMUST_Indexing_Map::keys($plugin, $this->name));
        return SEMUST_Indexing_Map::value($plugin, $this->name, SEMUST_SEO_Plugins::raw_values($plugin, $state));
    }

    public function restore(array $obj, array $entry) {
        return SEMUST_SEO_Plugins::restore($obj['id'], $this->name, $entry['restore']['state'], $entry['restore']['plugin']);
    }
}
