<?php
/**
 * The site settings Sera may ask for (Sera plan 13, part B11d): names, values and what they do to a
 * robots.txt, pure and unit tested. The WordPress side is SEMUST_Site_Settings.
 *
 * A short closed list, each with its own value rule. Nothing here takes free text that ends up on a
 * page or in a header: never HSTS or CSP (either can lock a site's own visitors out), never a whole
 * robots.txt, never an option name.
 */
class SEMUST_Site_Rules {

    const SETTINGS = ['llms_txt', 'security_headers', 'pingback_off', 'core_sitemap', 'robots_ai', 'robots_sitemap', 'indexnow_key'];

    /** The safe headers, by the short name a value lists them with. */
    const HEADERS = [
        'nosniff'  => ['X-Content-Type-Options', 'nosniff'],
        'referrer' => ['Referrer-Policy', 'strict-origin-when-cross-origin'],
        'frame'    => ['X-Frame-Options', 'SAMEORIGIN'],
    ];

    /** The AI search and assistant crawlers the audit looks at (services/technical-seo-v2, audit-ai-crawler-blocked.go). */
    const AI_AGENTS = ['GPTBot', 'OAI-SearchBot', 'ClaudeBot', 'Claude-SearchBot', 'Google-Extended', 'PerplexityBot'];

    /** @return true|string true, or why the value is refused */
    public static function validate($name, $value, array $own) {
        if (!in_array($name, self::SETTINGS, true)) {
            return 'setting_unknown';
        }
        if (!is_string($value)) {
            return 'invalid_value';
        }
        if ($value === '') {
            return true;
        }
        switch ($name) {
            case 'security_headers':
                return self::headers($value) !== null ? true : 'invalid_value';
            case 'robots_sitemap':
                return strlen($value) < 500 && !preg_match('/[\s<>"\'#]/', $value) && SEMUST_Value_Rules::same_site($value, $own) ? true : 'invalid_value';
            case 'indexnow_key':
                return preg_match('/^[a-f0-9]{32}$/', $value) === 1 ? true : 'invalid_value';
        }
        return $value === '1' ? true : 'invalid_value';
    }

    /** "nosniff,frame" → the headers, or null when it isn't a list of them in order. */
    public static function headers($value) {
        $in = explode(',', (string) $value);
        $names = array_values(array_intersect(array_keys(self::HEADERS), $in));
        if (!$names || implode(',', $names) !== $value) {
            return null;
        }
        $out = [];
        foreach ($names as $n) {
            $out[self::HEADERS[$n][0]] = self::HEADERS[$n][1];
        }
        return $out;
    }

    /**
     * Open a robots.txt to the AI crawlers it shuts out: "Disallow: /" goes from the groups that name
     * only them. A group that also names "*" or another robot is left as it is: those rules are
     * somebody's decision about somebody else.
     */
    public static function open_ai($robots) {
        $ai = array_map('strtolower', self::AI_AGENTS);
        $lines = preg_split('/\r\n|\r|\n/', (string) $robots);
        $out = [];
        $agents = [];
        $in_rules = false;
        foreach ($lines as $line) {
            $l = trim(preg_replace('/#.*$/', '', $line));
            if (preg_match('/^user-agent\s*:\s*(.+)$/i', $l, $m)) {
                if ($in_rules) {
                    $agents = [];
                    $in_rules = false;
                }
                $agents[] = strtolower(trim($m[1]));
                $out[] = $line;
                continue;
            }
            if ($l !== '' && preg_match('/^(allow|disallow|crawl-delay)\s*:/i', $l)) {
                $in_rules = true;
                if ($agents && !array_diff($agents, $ai) && preg_match('/^disallow\s*:\s*\/\s*$/i', $l)) {
                    $out[] = 'Disallow:'; // an empty rule keeps the group whole and opens everything
                    continue;
                }
            }
            $out[] = $line;
        }
        return implode("\n", $out);
    }

    /** Add the sitemap line when the file names none. */
    public static function with_sitemap($robots, $url) {
        return preg_match('/^\s*sitemap\s*:/im', (string) $robots) ? (string) $robots : rtrim((string) $robots) . "\n\nSitemap: " . $url . "\n";
    }
}
