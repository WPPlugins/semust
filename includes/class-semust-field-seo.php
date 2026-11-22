<?php
/**
 * seo_title, meta_description, og_title, og_description, og_image: written into the active SEO
 * plugin's own fields (they stay without the Semust plugin), or Semust's fallback meta when the
 * site has none. The I/O is SEMUST_SEO_Plugins; the keys are SEMUST_SEO_Keys.
 */
class SEMUST_Field_Seo extends SEMUST_Field {

    public function scope() {
        return 'seo';
    }

    public function supported() {
        return SEMUST_SEO_Keys::supports(SEMUST_SEO_Plugins::primary(), $this->name);
    }

    public function validate($value, array $ref) {
        if (!is_scalar($value)) {
            return $this->error('invalid_value', 'value must be a string', 400);
        }
        $len = $this->check_length($value);
        if (is_wp_error($len)) {
            return $len;
        }
        if ($this->name === 'og_image' && (string) $value !== '') {
            if (!SEMUST_Value_Rules::same_site((string) $value, self::own_hosts())) {
                return $this->error('og_image_off_site', 'og_image must be an image on this site.', 422);
            }
            if (!wp_http_validate_url((string) $value)) {
                return $this->error('invalid_value', 'og_image must be an http(s) URL', 400);
            }
        }
        return true;
    }

    /** This site's hosts: home, WordPress address, uploads, plus a CDN a site's own code adds. */
    private static function own_hosts() {
        $uploads = wp_upload_dir(null, false);
        $hosts = [home_url(), site_url(), isset($uploads['baseurl']) ? $uploads['baseurl'] : ''];
        return (array) apply_filters('semust_own_hosts', $hosts);
    }

    public function read(array $obj, array $ref) {
        $ok = $this->posts_only($obj);
        return is_wp_error($ok) ? $ok : SEMUST_SEO_Plugins::read($obj['id'], $this->name);
    }

    public function write(array $obj, array $ref, $value, array $read) {
        $r = SEMUST_SEO_Plugins::write($obj['id'], $this->name, $value, $read);
        if (is_wp_error($r)) {
            return $r;
        }
        return ['after' => $r['after'], 'restore' => ['plugin' => $read['plugin'], 'state' => $read['state']]];
    }

    public function current(array $obj, array $entry) {
        return SEMUST_SEO_Plugins::current($obj['id'], $this->name, $entry['restore']['plugin']);
    }

    public function restore(array $obj, array $entry) {
        return SEMUST_SEO_Plugins::restore($obj['id'], $this->name, $entry['restore']['state'], $entry['restore']['plugin']);
    }
}
