<?php
/**
 * Limits on what /change-apply may write (Sera plan 26 "Blast radius", opened in B3). Pure PHP so
 * PHPUnit runs it without WordPress.
 *
 * - A length ceiling per text field. These are abuse limits, not SEO advice: Sera's skills keep
 *   titles near 60 characters; the plugin only refuses what no page should carry (a 1 MB title).
 * - og_image only on this site: plan 26 allows no external URLs in v1, so whoever holds a key
 *   can't point every shared link's preview at their own server. www. and the port are ignored;
 *   a CDN host is added with the `semust_own_hosts` filter (site code only, not via the API).
 */
class SEMUST_Value_Rules {

    const MAX_LENGTH = [
        'seo_title'        => 300,
        'og_title'         => 300,
        'meta_description' => 1000,
        'og_description'   => 1000,
        'image_alt'        => 500,
        'og_image'         => 2048,
    ];

    /** @return int|null the ceiling when $value is over it, null when it fits or the field has none */
    public static function too_long($field, $value) {
        if (!isset(self::MAX_LENGTH[$field])) {
            return null;
        }
        $n = function_exists('mb_strlen') ? mb_strlen((string) $value, 'UTF-8') : strlen((string) $value);
        return $n > self::MAX_LENGTH[$field] ? self::MAX_LENGTH[$field] : null;
    }

    /** example.com for http://WWW.Example.com:8080/x; null when it isn't an http(s) URL with a host. */
    public static function host($url) {
        $p = parse_url(trim((string) $url));
        if (!is_array($p) || empty($p['host']) || !isset($p['scheme']) || !in_array(strtolower($p['scheme']), ['http', 'https'], true)) {
            return null;
        }
        $h = strtolower(rtrim($p['host'], '.'));
        return strpos($h, 'www.') === 0 ? substr($h, 4) : $h;
    }

    /**
     * Is $url an http(s) URL, without user:pass, on one of $site_urls' hosts?
     *
     * @param string[] $site_urls home_url(), site_url(), the uploads base URL, extra hosts
     */
    public static function same_site($url, array $site_urls) {
        $p = parse_url(trim((string) $url));
        if (!is_array($p) || isset($p['user']) || isset($p['pass'])) {
            return false;
        }
        $host = self::host($url);
        if ($host === null) {
            return false;
        }
        foreach ($site_urls as $site) {
            $own = strpos((string) $site, '://') === false ? self::host('https://' . $site) : self::host($site);
            if ($own !== null && $own === $host) {
                return true;
            }
        }
        return false;
    }
}
