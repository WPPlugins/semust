<?php
/**
 * Image alt text inside HTML: pure, unit tested without WordPress (Sera plan 02, part B2).
 *
 * WHY written into the page. Sera's alt text has to stay when the Semust plugin is gone (the
 * user's rule, 2026-11-17: changes are made on the page and stay). A render-time filter would
 * vanish on deactivation, so the alt is written into the <img> tag of the content that renders.
 *
 * Safety: exactly one <img> with that src must exist (else "ambiguous" / "not_found"), only that
 * tag's alt attribute changes, and splice() proves the bytes before and after the tag are equal.
 */
class SEMUST_Image_Alt {

    /**
     * Every <img> tag in $html.
     *
     * @return array[] start, end, tag, src, alt (null when the attribute is absent), attachment_id (from class wp-image-N, 0 if none)
     */
    public static function find_images($html) {
        $out = [];
        if (!is_string($html) || $html === '' || !preg_match_all('/<img\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            return $out;
        }
        foreach ($m[0] as $hit) {
            $tag = $hit[0];
            $start = $hit[1];
            $out[] = [
                'start'         => $start,
                'end'           => $start + strlen($tag),
                'tag'           => $tag,
                'src'           => (string) self::attr($tag, 'src'),
                'alt'           => self::attr($tag, 'alt'),
                'attachment_id' => self::class_attachment_id($tag),
            ];
        }
        return $out;
    }

    /**
     * An attribute's decoded value, or null when the tag doesn't have it. The leading
     * whitespace keeps data-alt / data-src out, and the "=" keeps srcset out.
     */
    public static function attr($tag, $name) {
        $re = '/\s' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>\/=`]+))/i';
        if (!preg_match($re, $tag, $m, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }
        $raw = $m[1] !== null ? $m[1] : ($m[2] !== null ? $m[2] : $m[3]);
        return html_entity_decode((string) $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public static function class_attachment_id($tag) {
        $class = self::attr($tag, 'class');
        return $class !== null && preg_match('/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $class, $m) ? (int) $m[1] : 0;
    }

    /** The one <img> whose src is exactly $src. */
    public static function locate($html, $src) {
        $hits = array_values(array_filter(self::find_images($html), function ($img) use ($src) {
            return $img['src'] === $src;
        }));
        if (!$hits) {
            return ['found' => false, 'reason' => 'image_not_found'];
        }
        if (count($hits) > 1) {
            return ['found' => false, 'reason' => 'ambiguous', 'count' => count($hits)];
        }
        return ['found' => true, 'image' => $hits[0]];
    }

    /**
     * The tag with its alt set to $alt. An existing alt keeps its place; a missing one is added
     * right after src, where core's image block puts it.
     */
    public static function set_alt($tag, $alt) {
        $value = htmlspecialchars((string) $alt, ENT_QUOTES, 'UTF-8');
        $re = '/(\salt\s*=\s*)(?:"[^"]*"|\'[^\']*\'|[^\s"\'>\/=`]+)/i';
        if (preg_match($re, $tag)) {
            return preg_replace_callback($re, function ($m) use ($value) {
                return $m[1] . '"' . $value . '"';
            }, $tag, 1);
        }
        $src = '/(\ssrc\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>\/=`]+))/i';
        if (preg_match($src, $tag)) {
            return preg_replace($src, '$1 alt="' . str_replace(['\\', '$'], ['\\\\', '\\$'], $value) . '"', $tag, 1);
        }
        return preg_replace('/^<img\b/i', '<img alt="' . str_replace(['\\', '$'], ['\\\\', '\\$'], $value) . '"', $tag, 1);
    }

    /**
     * Replace the tag at $start, proving nothing else moved.
     *
     * @return array ['ok' => true, 'content' => string] | ['ok' => false, 'reason' => string]
     */
    public static function splice($html, $start, $old_tag, $new_tag) {
        if (substr($html, $start, strlen($old_tag)) !== $old_tag) {
            return ['ok' => false, 'reason' => 'content_changed'];
        }
        $new = substr($html, 0, $start) . $new_tag . substr($html, $start + strlen($old_tag));
        $tail = strlen($html) - $start - strlen($old_tag);
        if (substr($new, 0, $start) !== substr($html, 0, $start)
            || substr($new, strlen($new) - $tail) !== substr($html, strlen($html) - $tail)) {
            return ['ok' => false, 'reason' => 'verify_failed'];
        }
        return ['ok' => true, 'content' => $new];
    }

    /**
     * Put $before_tag back where $after_tag is. Refuses unless $after_tag is there exactly once:
     * a human who edited the tag since wins.
     */
    public static function revert($html, $after_tag, $before_tag) {
        $count = substr_count($html, $after_tag);
        if ($count !== 1) {
            return ['ok' => false, 'reason' => $count === 0 ? 'changed_since' : 'ambiguous'];
        }
        return self::splice($html, strpos($html, $after_tag), $after_tag, $before_tag);
    }
}
