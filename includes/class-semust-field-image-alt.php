<?php
/**
 * image_alt: written into the page itself (Sera plan 02, "Fields in 1.8"), so it stays without
 * the Semust plugin. ref = {src}: the image's exact src as /resolve lists it.
 *
 * Where it goes, by what renders the page:
 *  - post_content (classic, Gutenberg, WPBakery shortcodes): the alt attribute of that one <img>;
 *  - an Elementor text-editor or HTML widget: the same, inside that widget's field;
 *  - an Elementor image widget: Elementor prints the attachment's alt, so the attachment's.
 * The attachment's _wp_attachment_image_alt is also written so future inserts get the alt, but
 * ONLY when it is empty: Elementor's image widget and wp_get_attachment_image print it on every
 * page that uses the image, so overwriting a set one would change other pages (plan check, 02 §5).
 */
class SEMUST_Field_Image_Alt extends SEMUST_Field {

    const META = '_wp_attachment_image_alt';

    public function validate($value, array $ref) {
        if (!is_scalar($value)) {
            return $this->error('invalid_value', 'value must be a string', 400);
        }
        if (empty($ref['src']) || !is_string($ref['src'])) {
            return $this->error('missing_ref', 'ref.src (the image src from /resolve) is required', 400);
        }
        return $this->check_length($value);
    }

    /** Every image of the content that renders, for /resolve. */
    public static function images($post_id) {
        $out = [];
        $tree = SEMUST_Content_Writer::elementor_tree($post_id);
        if ($tree === null) {
            $post = get_post($post_id);
            foreach (SEMUST_Image_Alt::find_images($post ? $post->post_content : '') as $img) {
                $out[] = ['attachment_id' => $img['attachment_id'] ?: (int) attachment_url_to_postid($img['src']),
                          'src' => $img['src'], 'alt' => (string) $img['alt']];
            }
            return $out;
        }
        SEMUST_Heading_Locator::walk($tree, function ($el) use (&$out) {
            $s = isset($el['settings']) && is_array($el['settings']) ? $el['settings'] : [];
            if (isset($el['widgetType']) && $el['widgetType'] === 'image' && !empty($s['image']['url'])) {
                $aid = isset($s['image']['id']) ? (int) $s['image']['id'] : 0;
                $out[] = ['attachment_id' => $aid, 'src' => (string) $s['image']['url'], 'alt' => self::elementor_alt($aid, $s['image'])];
            }
            foreach (['editor', 'html'] as $f) {
                if (isset($s[$f]) && is_string($s[$f])) {
                    foreach (SEMUST_Image_Alt::find_images($s[$f]) as $img) {
                        $out[] = ['attachment_id' => $img['attachment_id'], 'src' => $img['src'], 'alt' => (string) $img['alt']];
                    }
                }
            }
        });
        return $out;
    }

    public function read(array $obj, array $ref) {
        $ok = $this->posts_only($obj);
        if (is_wp_error($ok)) {
            return $ok;
        }
        $id  = $obj['id'];
        $src = (string) $ref['src'];
        $tree = SEMUST_Content_Writer::elementor_tree($id);

        if ($tree === null) {
            clean_post_cache($id);
            $post = get_post($id);
            $loc = SEMUST_Image_Alt::locate($post ? $post->post_content : '', $src);
            if (empty($loc['found'])) {
                return $this->not_found($loc['reason']);
            }
            $img = $loc['image'];
            return ['value' => $img['alt'], 'state' => [
                'source' => 'post_content', 'tag' => $img['tag'], 'start' => $img['start'],
                'attachment_id' => $img['attachment_id'] ?: (int) attachment_url_to_postid($src),
            ]];
        }

        $hits = [];
        SEMUST_Heading_Locator::walk($tree, function ($el) use (&$hits, $src) {
            $s = isset($el['settings']) && is_array($el['settings']) ? $el['settings'] : [];
            if (isset($el['widgetType']) && $el['widgetType'] === 'image' && isset($s['image']['url']) && $s['image']['url'] === $src) {
                $hits[] = ['source' => 'elementor_widget', 'element_id' => (string) $el['id'],
                           'attachment_id' => isset($s['image']['id']) ? (int) $s['image']['id'] : 0, 'image' => $s['image']];
            }
            foreach (['editor', 'html'] as $f) {
                if (isset($s[$f]) && is_string($s[$f])) {
                    $loc = SEMUST_Image_Alt::locate($s[$f], $src);
                    if (!empty($loc['found'])) {
                        $hits[] = ['source' => 'elementor_field', 'element_id' => (string) $el['id'], 'field' => $f, 'img' => $loc['image']];
                    } elseif ($loc['reason'] === 'ambiguous') {
                        $hits[] = ['ambiguous' => true];
                        $hits[] = ['ambiguous' => true];
                    }
                }
            }
        });
        if (count($hits) !== 1) {
            return $this->not_found($hits ? 'ambiguous' : 'image_not_found');
        }
        $hit = $hits[0];
        if ($hit['source'] === 'elementor_widget') {
            if ($hit['attachment_id'] <= 0) {
                return $this->error('target_unsupported', 'This Elementor image is not in the media library; its alt can only be set in Elementor.', 422);
            }
            return ['value' => self::elementor_alt($hit['attachment_id'], $hit['image']), 'state' => [
                'source' => 'elementor_widget', 'element_id' => $hit['element_id'], 'attachment_id' => $hit['attachment_id'],
            ]];
        }
        $img = $hit['img'];
        return ['value' => $img['alt'], 'state' => [
            'source' => 'elementor_field', 'element_id' => $hit['element_id'], 'field' => $hit['field'],
            'tag' => $img['tag'], 'start' => $img['start'],
            'attachment_id' => $img['attachment_id'] ?: (int) attachment_url_to_postid($src),
        ]];
    }

    public function write(array $obj, array $ref, $value, array $read) {
        $id    = $obj['id'];
        $value = sanitize_text_field((string) $value);
        $st    = $read['state'];
        $aid   = (int) $st['attachment_id'];
        $att   = $aid > 0 ? self::meta_state($aid) : ['exists' => false, 'value' => null];
        $att_empty = !$att['exists'] || (string) $att['value'] === '';

        $restore = ['source' => $st['source'], 'attachment_id' => $aid, 'attachment' => $att, 'wrote_attachment' => false];

        if ($st['source'] === 'elementor_widget') {
            if (!$att_empty) {
                // Elementor prints the attachment's alt on every page that uses the image.
                return $this->error('attachment_alt_in_use', 'This image already has an alt in the media library, used on every page that shows it; change it there.', 409);
            }
            $restore['element_id'] = $st['element_id'];
        } else {
            $new_tag = SEMUST_Image_Alt::set_alt($st['tag'], $value);
            $mutate = function ($html) use ($st, $new_tag) {
                return SEMUST_Image_Alt::splice($html, $st['start'], $st['tag'], $new_tag);
            };
            $r = $st['source'] === 'post_content'
                ? SEMUST_Content_Writer::post_content($id, $mutate)
                : SEMUST_Content_Writer::elementor_field($id, $st['element_id'], $st['field'], $mutate);
            if (empty($r['ok'])) {
                return $this->refused($r['reason']);
            }
            $restore += ['before_tag' => $st['tag'], 'after_tag' => $new_tag,
                         'element_id' => isset($st['element_id']) ? $st['element_id'] : null, 'field' => isset($st['field']) ? $st['field'] : null];
        }

        if ($aid > 0 && $att_empty && $value !== '') {
            update_post_meta($aid, self::META, wp_slash($value));
            $restore['wrote_attachment'] = true;
        }
        if ($st['source'] !== 'post_content') {
            delete_post_meta($id, '_elementor_element_cache');
        }
        return ['after' => $value, 'restore' => $restore];
    }

    public function current(array $obj, array $entry) {
        $r  = $entry['restore'];
        $id = $obj['id'];
        if ($r['source'] === 'elementor_widget') {
            return get_post_meta((int) $r['attachment_id'], self::META, true);
        }
        $html = $this->field_html($id, $r);
        if (substr_count($html, $r['after_tag']) === 1) {
            return $entry['after'];
        }
        $loc = SEMUST_Image_Alt::locate($html, (string) $entry['ref']['src']);
        return empty($loc['found']) ? null : $loc['image']['alt'];
    }

    public function restore(array $obj, array $entry) {
        $r  = $entry['restore'];
        $id = $obj['id'];
        if ($r['source'] !== 'elementor_widget') {
            $mutate = function ($html) use ($r) {
                return SEMUST_Image_Alt::revert($html, $r['after_tag'], $r['before_tag']);
            };
            $w = $r['source'] === 'post_content'
                ? SEMUST_Content_Writer::post_content($id, $mutate)
                : SEMUST_Content_Writer::elementor_field($id, $r['element_id'], $r['field'], $mutate);
            if (empty($w['ok'])) {
                return $w['reason'] === 'changed_since'
                    ? $this->error('changed_since', __('The field was changed since; the newer value was kept.', 'semust'), 409)
                    : $this->refused($w['reason']);
            }
        }
        // The attachment goes back only if it still holds what we wrote: someone may have set it since.
        $aid = (int) $r['attachment_id'];
        if (!empty($r['wrote_attachment']) && $aid > 0 && get_post_meta($aid, self::META, true) === (string) $entry['after']) {
            if (empty($r['attachment']['exists'])) {
                delete_post_meta($aid, self::META);
            } else {
                update_post_meta($aid, self::META, wp_slash((string) $r['attachment']['value']));
            }
        }
        if ($r['source'] !== 'post_content') {
            delete_post_meta($id, '_elementor_element_cache');
        }
        return true;
    }

    // ---------------------------------------------------------------------------- internals

    private function field_html($post_id, array $r) {
        if ($r['source'] === 'post_content') {
            clean_post_cache($post_id);
            $post = get_post($post_id);
            return $post ? $post->post_content : '';
        }
        $tree = SEMUST_Content_Writer::elementor_tree($post_id);
        $settings = is_array($tree) ? SEMUST_Content_Writer::elementor_settings($tree, $r['element_id']) : null;
        return is_array($settings) && isset($settings[$r['field']]) && is_string($settings[$r['field']]) ? $settings[$r['field']] : '';
    }

    /** What Elementor prints: the attachment's alt, else its caption, else its title. */
    private static function elementor_alt($aid, $image) {
        if (class_exists('\\Elementor\\Control_Media') && method_exists('\\Elementor\\Control_Media', 'get_image_alt')) {
            return (string) \Elementor\Control_Media::get_image_alt(is_array($image) ? $image : ['id' => $aid]);
        }
        $alt = $aid > 0 ? (string) get_post_meta($aid, self::META, true) : (is_array($image) && isset($image['alt']) ? (string) $image['alt'] : '');
        return trim(wp_strip_all_tags($alt));
    }

    private static function meta_state($aid) {
        $exists = metadata_exists('post', $aid, self::META);
        return ['exists' => $exists, 'value' => $exists ? get_post_meta($aid, self::META, true) : null];
    }

    private function not_found($reason) {
        return $reason === 'ambiguous'
            ? $this->error('ambiguous', 'More than one image on the page has this src.', 409, ['reason' => 'ambiguous'])
            : $this->error('image_not_found', 'No image with this src in the content that renders this page.', 409, ['reason' => $reason]);
    }

    private function refused($reason) {
        return $this->error('write_refused', __('The change was refused by a safety check and nothing was written.', 'semust'), 409, ['reason' => $reason]);
    }
}
