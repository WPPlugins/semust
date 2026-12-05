<?php
/**
 * site_setting (Sera plan 13, part B11d): ref {setting}, value by SEMUST_Site_Rules ("" = off). The
 * whole site's, so the journal is the site's and undo puts the old value back. Sera only, in the
 * permission group "site_settings".
 */
class SEMUST_Field_Site_Setting extends SEMUST_Field {

    public function level() {
        return 'site';
    }

    public function validate($value, array $ref) {
        $name = $this->setting($ref);
        $ok = SEMUST_Site_Rules::validate($name, $value, [home_url(), site_url()]);
        return $ok === true ? true : $this->error($ok, sprintf('Not a valid value for %s.', $name), $ok === 'setting_unknown' ? 422 : 400);
    }

    public function read(array $obj, array $ref) {
        return ['value' => SEMUST_Site_Settings::get($this->setting($ref))];
    }

    public function write(array $obj, array $ref, $value, array $read) {
        $name = $this->setting($ref);
        SEMUST_Site_Settings::set($name, $value);
        $now = SEMUST_Site_Settings::get($name);
        if ($now !== $value) {
            SEMUST_Site_Settings::set($name, $read['value']);
            return new WP_Error('semust_write_refused', __('The change was refused by a safety check and nothing was written.', 'semust'),
                ['status' => 409, 'reason' => 'readback_mismatch']);
        }
        return ['after' => $now, 'restore' => ['setting' => $name, 'value' => $read['value']]];
    }

    public function current(array $obj, array $entry) {
        return SEMUST_Site_Settings::get($entry['restore']['setting']);
    }

    public function restore(array $obj, array $entry) {
        SEMUST_Site_Settings::set($entry['restore']['setting'], $entry['restore']['value']);
        return true;
    }

    /** What the backend reads after the write, as a visitor or a robot would. */
    public function checks(array $entry) {
        $v = (string) $entry['after'];
        if ($v === '') {
            return [];
        }
        switch ($entry['restore']['setting']) {
            case 'llms_txt':
                return [['url' => home_url('/llms.txt'), 'contains' => '# ']];
            case 'security_headers':
                return [['url' => home_url('/'), 'headers' => SEMUST_Site_Rules::headers($v)]];
            case 'pingback_off':
                return [['url' => site_url('/xmlrpc.php'), 'xmlrpc' => true, 'lacks' => 'pingback.ping']];
            case 'core_sitemap':
                return [['url' => home_url('/wp-sitemap.xml'), 'contains' => '<sitemapindex']];
            case 'robots_ai':
                return [['url' => home_url('/robots.txt'), 'agents_open' => SEMUST_Site_Rules::AI_AGENTS]];
            case 'robots_sitemap':
                return [['url' => home_url('/robots.txt'), 'contains' => $v]];
            case 'indexnow_key':
                return [['url' => home_url('/' . $v . '.txt'), 'contains' => $v]];
        }
        return [];
    }

    private function setting(array $ref) {
        return isset($ref['setting']) && is_string($ref['setting']) ? $ref['setting'] : '';
    }
}
