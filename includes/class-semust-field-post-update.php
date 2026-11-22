<?php
/**
 * post_update: the journal entry /update-post leaves (article publishing, plan 02 "/update-post
 * fixes"). Not settable through /change-apply; only undone through /change-undo, which restores
 * the title, slug, status, excerpt, author, content and SEO title/description exactly as they
 * were, and only while none of them was edited since.
 *
 * The content comes back byte for byte: from the revision saved just before the write, or, on
 * sites with revisions off, from a copy in the entry when it is small enough. Without either the
 * undo is refused rather than half done.
 */
class SEMUST_Field_Post_Update extends SEMUST_Field {

    const INLINE_MAX = 200000;

    public function applicable() {
        return false;
    }

    /** The comparable state of a post. */
    public static function snapshot($post_id) {
        clean_post_cache($post_id);
        $p = get_post($post_id);
        $seo = [];
        foreach (['seo_title', 'meta_description'] as $f) {
            $r = SEMUST_SEO_Plugins::read($post_id, $f);
            $seo[$f] = is_wp_error($r) ? null : $r['value'];
        }
        return [
            'title'       => $p ? $p->post_title : '',
            'slug'        => $p ? $p->post_name : '',
            'status'      => $p ? $p->post_status : '',
            'excerpt'     => $p ? $p->post_excerpt : '',
            'author'      => $p ? (int) $p->post_author : 0,
            'content_sha' => $p ? hash('sha256', $p->post_content) : '',
            'seo'         => $seo,
        ];
    }

    /** Before /update-post writes: the snapshot plus what undo needs to put it back. */
    public static function capture($post_id) {
        $value = self::snapshot($post_id);
        $post = get_post($post_id);
        $content = ['revision' => 0, 'inline' => null];
        $rev = (int) wp_save_post_revision($post_id);
        if (!$rev) {
            $latest = wp_get_post_revisions($post_id, ['numberposts' => 1]);
            $latest = $latest ? reset($latest) : null;
            $rev = $latest && $latest->post_content === $post->post_content ? (int) $latest->ID : 0;
        }
        if ($rev) {
            $content['revision'] = $rev;
        } elseif (strlen($post->post_content) <= self::INLINE_MAX) {
            $content['inline'] = $post->post_content;
        }
        $seo = [];
        foreach (['seo_title', 'meta_description'] as $f) {
            $r = SEMUST_SEO_Plugins::read($post_id, $f);
            if (!is_wp_error($r)) {
                $seo[$f] = ['plugin' => $r['plugin'], 'state' => $r['state']];
            }
        }
        return ['value' => $value, 'restore' => ['content' => $content, 'seo' => $seo]];
    }

    public function read(array $obj, array $ref) {
        return $this->error('field_not_allowed', 'post_update is written by /update-post only.', 403);
    }

    public function write(array $obj, array $ref, $value, array $read) {
        return $this->error('field_not_allowed', 'post_update is written by /update-post only.', 403);
    }

    public function current(array $obj, array $entry) {
        return self::snapshot($obj['id']);
    }

    public function restore(array $obj, array $entry) {
        $id = $obj['id'];
        $before = $entry['before'];
        $restore = $entry['restore'];
        $content = $this->content_before($restore['content'], $before['content_sha']);
        if ($content === null) {
            return $this->error('not_restorable', 'The old content was not kept (revisions are off and it was too large).', 409);
        }

        $r = wp_update_post([
            'ID'           => $id,
            'post_title'   => wp_slash($before['title']),
            'post_name'    => $before['slug'],
            'post_status'  => $before['status'],
            'post_excerpt' => wp_slash($before['excerpt']),
            'post_author'  => (int) $before['author'],
        ], true);
        if (is_wp_error($r)) {
            return $r;
        }
        // wp_update_post re-saves the content through kses (no user on API calls): put the exact
        // old bytes back afterwards.
        $w = SEMUST_Content_Writer::post_content($id, function () use ($content) {
            return ['ok' => true, 'content' => $content];
        });
        if (empty($w['ok'])) {
            return $this->error('write_refused', __('The change was refused by a safety check and nothing was written.', 'semust'), 409, ['reason' => $w['reason']]);
        }
        foreach ($restore['seo'] as $field => $s) {
            SEMUST_SEO_Plugins::restore($id, $field, $s['state'], $s['plugin']);
        }
        return true;
    }

    private function content_before(array $c, $sha) {
        if (!empty($c['revision'])) {
            $rev = get_post((int) $c['revision']);
            if ($rev && hash('sha256', $rev->post_content) === $sha) {
                return $rev->post_content;
            }
        }
        if (isset($c['inline']) && is_string($c['inline']) && hash('sha256', $c['inline']) === $sha) {
            return $c['inline'];
        }
        return null;
    }
}
