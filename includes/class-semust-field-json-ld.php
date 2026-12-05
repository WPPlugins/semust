<?php
/**
 * json_ld (Sera plan 13, part B11c): which structured data types Semust adds to a page, as a list
 * from SEMUST_Schema_Build::TYPES ("Article,BreadcrumbList", "" = none). Never JSON: the nodes are
 * made from WordPress data when the page is served (SEMUST_Schema). Sera only, group "schema".
 */
class SEMUST_Field_Json_Ld extends SEMUST_Field {

    public function scope() {
        return 'seo';
    }

    public function validate($value, array $ref) {
        return SEMUST_Schema_Build::parse($value) !== null ? true
            : $this->error('invalid_value', 'json_ld is a list of: ' . implode(', ', SEMUST_Schema_Build::TYPES), 400);
    }

    public function read(array $obj, array $ref) {
        $ok = $this->posts_only($obj);
        if (is_wp_error($ok)) {
            return $ok;
        }
        $exists = metadata_exists('post', $obj['id'], SEMUST_Schema::META);
        return ['value' => implode(',', SEMUST_Schema::types($obj['id'])), 'state' => $exists ? (string) get_post_meta($obj['id'], SEMUST_Schema::META, true) : null];
    }

    public function write(array $obj, array $ref, $value, array $read) {
        $types = SEMUST_Schema_Build::parse($value);
        $have = [];
        foreach (SEMUST_Schema_Build::nodes($types, SEMUST_Schema::data($obj['id'], $types)) as $n) {
            $have[] = $n['@type'];
        }
        $lacks = array_values(array_diff($types, $have));
        if ($lacks) { // an FAQ without visible questions, a breadcrumb of one step, a product without WooCommerce
            return $this->error('no_data', 'This page has no data for: ' . implode(', ', $lacks), 422, ['types' => $lacks]);
        }
        $this->put($obj['id'], $value === '' ? null : $value);
        return ['after' => implode(',', SEMUST_Schema::types($obj['id'])), 'restore' => ['state' => $read['state']]];
    }

    public function current(array $obj, array $entry) {
        return implode(',', SEMUST_Schema::types($obj['id']));
    }

    public function restore(array $obj, array $entry) {
        $this->put($obj['id'], $entry['restore']['state']);
        return true;
    }

    private function put($id, $value) {
        $value === null ? delete_post_meta($id, SEMUST_Schema::META) : update_post_meta($id, SEMUST_Schema::META, $value);
    }
}
