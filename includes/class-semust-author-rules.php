<?php
/**
 * An author's public profile as Sera may complete it (Sera plan 25 E-E-A-T, part B13a): pure rules,
 * unit tested without WordPress. The WordPress side is SEMUST_Authors.
 *
 * Two things only, both already on the author's own WordPress profile: the biography and the links
 * to their profiles elsewhere (LinkedIn, a bar association page). Never the name, the e-mail, the
 * login, the password or the role: those are the person's account.
 *
 * WHY THE LIST ONLY GROWS. "profiles" is the whole list, one address a line, sorted. A new value
 * must hold every address the owner already has: Sera adds what the owner told it, it never drops
 * or replaces a person's link.
 */
class SEMUST_Author_Rules {

    const KEYS = ['bio', 'profiles'];

    const BIO_MAX = 1000;
    const MAX_PROFILES = 10;

    /** Yoast keeps one address per network in a user field of its own; there is no field for any other site. */
    const YOAST = [
        'facebook'   => ['facebook.com'],
        'instagram'  => ['instagram.com'],
        'linkedin'   => ['linkedin.com'],
        'pinterest'  => ['pinterest.com'],
        'soundcloud' => ['soundcloud.com'],
        'tumblr'     => ['tumblr.com'],
        'twitter'    => ['x.com', 'twitter.com'],
        'youtube'    => ['youtube.com'],
        'wikipedia'  => ['wikipedia.org'],
    ];

    /** Where the profiles live: yoast | rank_math | semust (no SEO plugin: printed in Semust's own Article). Null: nowhere Sera can write. */
    public static function store($seo_plugin) {
        $map = ['yoast' => 'yoast', 'rank_math' => 'rank_math', 'none' => 'semust'];
        return isset($map[$seo_plugin]) ? $map[$seo_plugin] : null;
    }

    /** @return true|string true, or why the value is refused */
    public static function validate($key, $value) {
        if (!in_array($key, self::KEYS, true)) {
            return 'unknown_key';
        }
        if (!is_string($value)) {
            return 'invalid_value';
        }
        if ($value === '') {
            return true; // what an undo of a first value means; write() refuses it unless it was empty
        }
        if ($key === 'bio') {
            if (preg_match('/[<>\[\]]|https?:\/\//i', $value) || trim($value) !== $value) {
                return 'invalid_value'; // text about a person: no markup, no shortcode, no links
            }
            return mb_strlen($value, 'UTF-8') <= self::BIO_MAX ? true : 'value_too_long';
        }
        $urls = explode("\n", $value);
        if (count($urls) > self::MAX_PROFILES) {
            return 'value_too_long';
        }
        foreach ($urls as $u) { // what the owner typed may miss its https://; what Sera adds may not (plan())
            if (preg_match('/^[^\s<>"\'\\\\]{1,300}$/', $u) !== 1) {
                return 'invalid_value';
            }
        }
        return self::join($urls) === $value ? true : 'invalid_value';
    }

    public static function is_url($u) {
        return is_string($u) && strlen($u) <= 300 && preg_match('#^https://[a-z0-9.-]+\.[a-z]{2,}(/[^\s<>"\'\\\\]*)?$#i', $u) === 1;
    }

    /** A list as the value says it: unique, sorted, one a line. */
    public static function join(array $urls) {
        $urls = array_values(array_unique(array_filter(array_map('trim', $urls), 'strlen')));
        sort($urls, SORT_STRING);
        return implode("\n", $urls);
    }

    public static function split($value) {
        return $value === '' ? [] : explode("\n", (string) $value);
    }

    /** What a page that names the first new address must hold: its last piece, because "/" may be printed as "\/". */
    public static function trace($after, $before) {
        $new = array_values(array_diff(self::split($after), self::split($before)));
        if (!$new) {
            return '';
        }
        $path = trim((string) parse_url($new[0], PHP_URL_PATH), '/');
        return $path === '' ? (string) parse_url($new[0], PHP_URL_HOST) : basename($path);
    }

    /** The network field a Yoast address belongs to, or null. */
    public static function yoast_key($url) {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        foreach (self::YOAST as $key => $hosts) {
            foreach ($hosts as $h) {
                if ($host === $h || substr($host, -strlen('.' . $h)) === '.' . $h) {
                    return $key;
                }
            }
        }
        return null;
    }

    /** "https://x.com/ayse" → "ayse": both plugins keep the handle and put the address before it themselves. */
    public static function handle($url) {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        $first = explode('/', $path)[0];
        return preg_match('/^@?([A-Za-z0-9_]{1,30})$/', $first, $m) ? $m[1] : '';
    }

    /** What the stored twitter field says, as an address. */
    public static function twitter_url($raw) {
        $raw = trim((string) $raw);
        if ($raw === '' || preg_match('#^https?://#i', $raw)) {
            return $raw;
        }
        return 'https://x.com/' . ltrim($raw, '@');
    }

    /**
     * The list a plugin's stored fields stand for.
     *
     * @param string $store  yoast | rank_math | semust
     * @param array  $fields meta key => raw value ('' when absent)
     */
    public static function read($store, array $fields) {
        $out = [];
        foreach ($fields as $key => $raw) {
            $raw = is_string($raw) ? trim($raw) : '';
            if ($raw === '') {
                continue;
            }
            if ($key === 'twitter') {
                $out[] = self::twitter_url($raw);
            } elseif ($key === 'additional_profile_urls' || $key === 'semust_profiles') {
                $out = array_merge($out, preg_split('/\s+/', $raw));
            } else {
                $out[] = $raw;
            }
        }
        return self::join($out);
    }

    /** The meta keys a store keeps the list in. */
    public static function keys($store) {
        if ($store === 'yoast') {
            return array_keys(self::YOAST);
        }
        return $store === 'rank_math' ? ['facebook', 'twitter', 'additional_profile_urls'] : ['semust_profiles'];
    }

    /**
     * The fields to write for a new list: only what is added, each where the plugin reads it.
     *
     * @return array|string meta key => new raw value, or why it can't be stored
     */
    public static function plan($store, array $fields, $value) {
        $have = self::split(self::read($store, $fields));
        $want = self::split($value);
        if (array_diff($have, $want)) {
            return 'profile_removed'; // the owner's own link: Sera only adds
        }
        $out = [];
        foreach (array_diff($want, $have) as $url) {
            if (!self::is_url($url)) {
                return 'invalid_value';
            }
            $key = $store === 'semust' ? null : self::yoast_key($url);
            if ($store === 'rank_math' && $key !== 'facebook' && $key !== 'twitter') {
                $key = null;
            }
            if ($store === 'yoast' && $key === null) {
                return 'profile_unsupported';
            }
            $free = $key !== null && !isset($out[$key]) && trim(isset($fields[$key]) ? (string) $fields[$key] : '') === '';
            if ($store === 'yoast' && !$free) {
                return 'profile_taken'; // one address a network
            }
            if ($free) {
                $out[$key] = $key === 'twitter' ? self::handle($url) : $url;
                if ($out[$key] === '') {
                    return 'invalid_value';
                }
                continue;
            }
            $list = $store === 'rank_math' ? 'additional_profile_urls' : 'semust_profiles';
            $now = isset($out[$list]) ? $out[$list] : (isset($fields[$list]) ? trim((string) $fields[$list]) : '');
            $out[$list] = trim($now . ($store === 'rank_math' ? ' ' : "\n") . $url);
        }
        return $out;
    }
}
