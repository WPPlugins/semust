<?php
/**
 * JSON-LD nodes from WordPress data, pure (Sera plan 13, part B11c). The WordPress side (what the
 * data is, where it prints) is SEMUST_Schema.
 *
 * Sera only ever says WHICH types a page should have. What is in them comes from WordPress at the
 * moment the page is served, so it never goes stale and holds nothing that isn't on the site: the
 * author, the dates, the categories, and for an FAQ exactly the questions and answers a visitor sees.
 */
class SEMUST_Schema_Build {

    /** The types Sera may ask for, in the order a value lists them. */
    const TYPES = ['Organization', 'WebSite', 'WebPage', 'Article', 'BreadcrumbList', 'FAQPage', 'Product'];

    /** Types that are an article in one form or another: an SEO plugin's own node is filled in, not repeated. */
    const ARTICLES = ['Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'ScholarlyArticle', 'Report'];

    const FAQ_MIN = 2;
    const FAQ_MAX = 20;

    /** "Article,BreadcrumbList" → its types in order, or null when it isn't a list of them. */
    public static function parse($value) {
        if (!is_string($value)) {
            return null;
        }
        if ($value === '') {
            return [];
        }
        $in = explode(',', $value);
        $out = array_values(array_intersect(self::TYPES, $in));
        return count($out) === count($in) && implode(',', $out) === $value ? $out : null;
    }

    /** Names no reader takes for a person: the node's author is then the site itself. */
    public static function generic_name($name, $site) {
        $n = function_exists('mb_strtolower') ? mb_strtolower(trim((string) $name), 'UTF-8') : strtolower(trim((string) $name));
        $s = function_exists('mb_strtolower') ? mb_strtolower(trim((string) $site), 'UTF-8') : strtolower(trim((string) $site));
        return $n === '' || $n === $s || strpos($n, '@') !== false
            || in_array($n, ['admin', 'administrator', 'yönetici', 'yonetici', 'editör', 'editor', 'editör', 'author', 'yazar', 'root', 'user', 'webmaster', 'site admin', 'wordpress'], true);
    }

    /** @param array $d url, title, lang, published, modified (ISO 8601), author {name, url}, image, site {name, url, logo}, crumbs [[name, url]], faq [[q, a]], product {…} */
    public static function nodes(array $types, array $d) {
        $site = $d['site'];
        $org = ['@type' => 'Organization', '@id' => $site['url'] . '#organization', 'name' => $site['name'], 'url' => $site['url']];
        if (!empty($site['logo'])) {
            $org['logo'] = ['@type' => 'ImageObject', 'url' => $site['logo']];
        }
        $out = [];
        foreach ($types as $t) {
            switch ($t) {
                case 'Organization':
                    $out[] = $org;
                    break;
                case 'WebSite':
                    $out[] = ['@type' => 'WebSite', '@id' => $site['url'] . '#website', 'url' => $site['url'], 'name' => $site['name'],
                              'inLanguage' => $d['lang'], 'publisher' => ['@id' => $site['url'] . '#organization']];
                    break;
                case 'WebPage':
                    $out[] = ['@type' => 'WebPage', '@id' => $d['url'], 'url' => $d['url'], 'name' => $d['title'], 'inLanguage' => $d['lang'],
                              'datePublished' => $d['published'], 'dateModified' => $d['modified']];
                    break;
                case 'Article':
                    $out[] = self::article($d, $org);
                    break;
                case 'BreadcrumbList':
                    if (count($d['crumbs']) > 1) {
                        $items = [];
                        foreach (array_values($d['crumbs']) as $i => $c) {
                            $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $c[0], 'item' => $c[1]];
                        }
                        $out[] = ['@type' => 'BreadcrumbList', '@id' => $d['url'] . '#breadcrumb', 'itemListElement' => $items];
                    }
                    break;
                case 'FAQPage':
                    if (count($d['faq']) >= self::FAQ_MIN) {
                        $qs = [];
                        foreach (array_slice($d['faq'], 0, self::FAQ_MAX) as $p) {
                            $qs[] = ['@type' => 'Question', 'name' => $p[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $p[1]]];
                        }
                        $out[] = ['@type' => 'FAQPage', '@id' => $d['url'] . '#faq', 'mainEntity' => $qs];
                    }
                    break;
                case 'Product':
                    if (!empty($d['product'])) {
                        $out[] = self::product($d, $org);
                    }
                    break;
            }
        }
        return $out;
    }

    private static function article(array $d, array $org) {
        $by = isset($d['author']) ? $d['author'] : ['name' => '', 'url' => ''];
        $author = self::generic_name($by['name'], $d['site']['name'])
            ? ['@type' => 'Organization', 'name' => $d['site']['name'], 'url' => $d['site']['url']]
            : array_filter(['@type' => 'Person', 'name' => $by['name'], 'url' => $by['url'], 'sameAs' => isset($by['same_as']) ? $by['same_as'] : []]);
        $a = ['@type' => 'Article', '@id' => $d['url'] . '#article', 'headline' => self::clip($d['title'], 110),
              'datePublished' => $d['published'], 'dateModified' => $d['modified'], 'author' => $author, 'publisher' => $org,
              'mainEntityOfPage' => $d['url'], 'inLanguage' => $d['lang']];
        if (!empty($d['image'])) {
            $a['image'] = [$d['image']];
        }
        return $a;
    }

    private static function product(array $d, array $org) {
        $p = $d['product'];
        $n = ['@type' => 'Product', '@id' => $d['url'] . '#product', 'name' => $d['title'], 'url' => $d['url']];
        foreach (['description', 'sku'] as $k) {
            if (!empty($p[$k])) {
                $n[$k] = $p[$k];
            }
        }
        if (!empty($d['image'])) {
            $n['image'] = [$d['image']];
        }
        if (isset($p['price']) && $p['price'] !== '' && !empty($p['currency'])) {
            $n['offers'] = ['@type' => 'Offer', 'url' => $d['url'], 'price' => $p['price'], 'priceCurrency' => $p['currency'],
                            'availability' => 'https://schema.org/' . (empty($p['in_stock']) ? 'OutOfStock' : 'InStock'), 'seller' => ['@id' => $org['@id']]];
        }
        return $n;
    }

    /**
     * Put nodes into a graph another plugin is about to print: a type it has is filled in where it
     * lacks something (an Article without its author), never repeated; the rest is added.
     */
    public static function merge(array $graph, array $nodes) {
        foreach ($nodes as $node) {
            $at = self::find($graph, $node['@type']);
            if ($at === null) {
                $graph['semust_' . strtolower($node['@type'])] = $node;
                continue;
            }
            if ($node['@type'] === 'Article') {
                foreach (['headline', 'datePublished', 'dateModified', 'author', 'publisher', 'image'] as $k) {
                    if (empty($graph[$at][$k]) && !empty($node[$k])) {
                        $graph[$at][$k] = $node[$k];
                    }
                }
            }
        }
        return $graph;
    }

    /** The key of the graph's node of a type, or null. */
    public static function find(array $graph, $type) {
        $want = $type === 'Article' ? self::ARTICLES : [$type];
        foreach ($graph as $k => $n) {
            if (is_array($n) && isset($n['@type']) && array_intersect((array) $n['@type'], $want)) {
                return $k;
            }
        }
        return null;
    }

    /**
     * The questions and answers a visitor sees in the content: a heading (h2-h4) that ends with a
     * question mark with the text up to the next heading, and <details><summary>.
     *
     * @return array [[question, answer], …]
     */
    public static function faq($html) {
        $html = preg_replace('/<!--.*?-->/s', '', (string) $html);
        $html = preg_replace('/\[\/?[a-z][a-z0-9_-]*(\s[^\]]*)?\]/i', ' ', $html); // shortcodes a builder left in the text
        $html = preg_replace('~<(script|style|noscript)\b[^>]*>.*?</\1>~is', '', $html);
        $out = [];
        $add = function ($q, $a) use (&$out) {
            $q = self::text($q);
            $a = self::text($a);
            $len = function_exists('mb_strlen') ? mb_strlen($a, 'UTF-8') : strlen($a);
            if (substr($q, -1) === '?' && $len >= 20 && !isset($out[$q]) && count($out) < self::FAQ_MAX) {
                $out[$q] = [$q, self::clip($a, 2000)];
            }
        };
        if (preg_match_all('~<details\b[^>]*>\s*<summary\b[^>]*>(.*?)</summary>(.*?)</details>~is', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $d) {
                $add($d[1], $d[2]);
            }
        }
        $rest = preg_replace('~<details\b.*?</details>~is', '', $html);
        $parts = preg_split('~(<h[1-6]\b[^>]*>.*?</h[1-6]>)~is', $rest, -1, PREG_SPLIT_DELIM_CAPTURE);
        for ($i = 1; $i < count($parts) - 1; $i += 2) {
            if (preg_match('~^<h[2-4]\b~i', $parts[$i])) {
                $add($parts[$i], $parts[$i + 1]);
            }
        }
        return array_values($out);
    }

    private static function text($html) {
        $t = preg_replace('~</(p|li|div|h[1-6]|tr|td)>|<br\s*/?>~i', ' ', (string) $html);
        $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $t));
    }

    private static function clip($s, $n) {
        if (!function_exists('mb_strlen') || mb_strlen($s, 'UTF-8') <= $n) {
            return $s;
        }
        $cut = mb_substr($s, 0, $n, 'UTF-8');
        $sp = mb_strrpos($cut, ' ', 0, 'UTF-8');
        return rtrim($sp > $n / 2 ? mb_substr($cut, 0, $sp, 'UTF-8') : $cut, ' ,;:-');
    }

    /** One safe <script>: "</script>" in a title can't close it (< and > are < and >). */
    public static function script(array $nodes) {
        $json = json_encode(['@context' => 'https://schema.org', '@graph' => array_values($nodes)],
            JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $json === false ? '' : '<script type="application/ld+json" class="semust-schema">' . $json . "</script>\n";
    }
}
