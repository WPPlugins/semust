<?php
/**
 * Byte-exact undo of Sera's edits to one HTML string (B10b's link fields, B10c's sections).
 * An edit is {at, old, new, pre, post}: where Sera's bytes went, what was there before, and the
 * 24 bytes around them when written. Undo finds each piece again and puts the old bytes back,
 * or refuses (changed_since) and changes nothing.
 */
class SEMUST_Byte_Edits {

    const CTX = 24; // bytes of surroundings kept with each piece

    /** The {at, old, new, pre, post} record of a piece written at $at in $out. */
    public static function piece($out, $at, $old, $new) {
        return [
            'old'  => $old,
            'new'  => $new,
            'at'   => $at,
            'pre'  => substr($out, max(0, $at - self::CTX), min(self::CTX, $at)),
            'post' => (string) substr($out, $at + strlen($new), self::CTX),
        ];
    }

    /** Put the old pieces back; refuses when a piece is no longer where (or what) it was. */
    public static function revert($html, array $edits) {
        $html = (string) $html;
        usort($edits, function ($a, $b) {
            return $b['at'] - $a['at'];
        });
        foreach ($edits as $e) {
            $at = self::locate($html, $e);
            if ($at === null) {
                return ['ok' => false, 'reason' => 'changed_since'];
            }
            $html = substr($html, 0, $at) . $e['old'] . substr($html, $at + strlen($e['new']));
        }
        return ['ok' => true, 'content' => $html];
    }

    /** Is every edit still in place (the field still holds what was written)? */
    public static function holds($html, array $edits) {
        return !empty(self::revert($html, $edits)['ok']);
    }

    /**
     * Where Sera's piece is now: its own bytes (a rewritten <a>…</a>, an unwrapped link's words,
     * an inserted section) find it, the 24 bytes around it choose between identical copies. The
     * surroundings can't be required whole: the bytes before a link are often the end of the link
     * next to it, which another link change rewrites and undoes in any order (lab B10b, p5/p7:
     * the empty link's aria-label after "devamı" was refused once the anchor-text change was
     * undone first). Order: the one copy with both sides as recorded; the only copy; the copy at
     * the recorded offset; the one copy with one side as recorded. Otherwise nothing is undone.
     */
    private static function locate($html, array $e) {
        $new = (string) $e['new'];
        if ($new === '') {
            return null;
        }
        $pre = (string) $e['pre'];
        $post = (string) $e['post'];
        $at = [];
        for ($p = strpos($html, $new); $p !== false; $p = strpos($html, $new, $p + 1)) {
            $at[] = $p;
        }
        $before = function ($p) use ($html, $pre) {
            return $pre === '' || ($p >= strlen($pre) && substr($html, $p - strlen($pre), strlen($pre)) === $pre);
        };
        $after = function ($p) use ($html, $post, $new) {
            return $post === '' || substr($html, $p + strlen($new), strlen($post)) === $post;
        };
        $both = array_values(array_filter($at, function ($p) use ($before, $after) {
            return $before($p) && $after($p);
        }));
        if (count($both) === 1) {
            return $both[0];
        }
        if (count($at) === 1) {
            return $at[0];
        }
        if (in_array((int) $e['at'], $at, true)) {
            return (int) $e['at'];
        }
        $one = array_values(array_filter($at, function ($p) use ($before, $after) {
            return $before($p) || $after($p);
        }));
        return count($one) === 1 ? $one[0] : null;
    }
}
