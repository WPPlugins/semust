<?php
/**
 * Redirect rules, pure (Sera plan 13, part B11b): what may be a rule, where a request leads, and
 * how like an old address a page is. The WordPress side is SEMUST_Redirects.
 *
 * A source is a path on this site as people type it: decoded, no query, no trailing slash, lower
 * case ("/eski-sayfa"). A target is a full address on this site.
 */
class SEMUST_Redirect_Rules {

    const MAX_RULES = 1000;
    const MAX_PATH  = 1000;

    /** Never a source: WordPress itself, and files the server or an SEO plugin serves. */
    const RESERVED = '~^/(wp-admin|wp-login\.php|wp-json|wp-content|wp-includes|wp-cron\.php|xmlrpc\.php|admin|feed|robots\.txt|llms(-full)?\.txt|\.well-known|[^/]*sitemap[^/]*\.xml)(/|$)~i';

    /** The path of an address as a rule keeps it, or null when it can't be one. */
    public static function path($address) {
        $address = trim((string) $address);
        if ($address === '' || strlen($address) > self::MAX_PATH * 3) {
            return null;
        }
        $p = preg_match('~^https?://~i', $address) ? parse_url($address, PHP_URL_PATH) : preg_replace('/[?#].*$/s', '', $address);
        if (!is_string($p) || $p === '' || $p[0] !== '/') {
            return null;
        }
        $p = rawurldecode($p);
        if (preg_match('/[\x00-\x1f<>"\\\\*]/', $p) || strpos($p, '//') !== false || strpos($p, '/..') !== false || !preg_match('//u', $p)) {
            return null;
        }
        $p = rtrim($p, '/');
        $p = function_exists('mb_strtolower') ? mb_strtolower($p, 'UTF-8') : strtolower($p);
        return $p === '' ? '/' : (strlen($p) > self::MAX_PATH ? null : $p);
    }

    /** @return string|null why a source can't have a rule (an error code), null when it can */
    public static function bad_source($path) {
        if ($path === null || $path === '/') {
            return 'invalid_source';
        }
        return preg_match(self::RESERVED, $path) ? 'invalid_source' : null;
    }

    /** @return string|null why this target can't be used */
    public static function bad_target($from, $to, array $own) {
        if (!SEMUST_Value_Rules::same_site($to, $own) || preg_match('/[\s<>"\']/', $to)) {
            return 'target_off_site';
        }
        $path = self::path($to);
        if ($path === null || ($path !== '/' && preg_match(self::RESERVED, $path))) {
            return 'invalid_target';
        }
        return $path === $from ? 'redirect_loop' : null;
    }

    /**
     * Where a source leads through the rules: the last target, or null (no rule, or a loop).
     * Following at request time keeps every rule one hop for the visitor without rewriting the
     * rules that came before.
     *
     * @param array $rules source path => ['to' => address, …]
     */
    public static function follow(array $rules, $from) {
        $seen = [$from => true];
        $to = null;
        while (isset($rules[$from]['to'])) {
            $to = (string) $rules[$from]['to'];
            $next = self::path($to);
            if ($next === null || isset($seen[$next])) {
                return isset($seen[$next]) ? null : $to;
            }
            $seen[$next] = true;
            $from = $next;
        }
        return $to;
    }

    /** Would this new rule close a circle? */
    public static function loops(array $rules, $from, $to) {
        $rules[$from] = ['to' => $to];
        return self::follow($rules, $from) === null;
    }

    /** The visitor's query goes along (a campaign link keeps its tags). */
    public static function with_query($to, $query) {
        $query = (string) $query;
        if ($query === '' || strpos($to, '?') !== false || strpos($to, '#') !== false) {
            return $to;
        }
        return $to . '?' . $query;
    }

    /** The words of an old address, the last segment first: "/blog/2019/nafaka-nasil-alinir.html" → [nafaka, nasil, alinir]. */
    public static function words($path) {
        $parts = array_values(array_filter(explode('/', (string) $path), 'strlen'));
        $last = $parts ? (string) end($parts) : '';
        $last = preg_replace('/\.(html?|php|aspx?)$/i', '', $last);
        $words = preg_split('/[^\p{L}\p{N}]+/u', $last, -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_filter($words ?: [], function ($w) {
            return strlen($w) > 2 && !preg_match('/^\d+$/', $w);
        }));
    }
}
