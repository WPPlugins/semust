<?php
/**
 * The change journal: pure, so every rule is unit tested without WordPress (Sera plan 02, part B2).
 *
 * WHY. Before 1.8 only /link-apply kept an undo record. /update-post and /heading-apply wrote
 * with no before-value, so a bad change could not be taken back. Every write through
 * /change-apply now leaves one entry: what the field was, what it became, and the adapter's
 * own "restore" data, so undo puts the old bytes back exactly (the lab's break check compares
 * rows byte for byte, and so does a site owner who diffs a page).
 *
 * Rules:
 *  - newest first, at most LIMIT entries per object (the oldest is dropped);
 *  - a change_id is unique per object: replaying the same apply is answered from the journal,
 *    a different apply with the same id is refused;
 *  - undo restores only while the field still holds what we wrote ("changed_since"), so it
 *    never overwrites a human edit;
 *  - an undone entry stays, marked "undone", so a second undo is refused instead of repeated.
 */
class SEMUST_Change_Journal {

    const LIMIT = 50;

    /** The site journal (settings and, since 1.9, redirects): a site can have many more than a page. */
    const SITE_LIMIT = 300;

    /** change_id as the backend makes it: a UUID or a short slug. Bounded, no quotes or spaces. */
    const ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.:\-]{0,63}$/';

    public static function valid_id($id) {
        return is_string($id) && preg_match(self::ID_PATTERN, $id) === 1;
    }

    /**
     * A value as the API compares it. A field that is absent reads as '' (the backend sends
     * expect_before "" for "nothing there"); the journal keeps the real absent/empty state in
     * the adapter's restore data, so undo can tell them apart.
     */
    public static function norm($v) {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? '1' : '';
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        return is_string($v) ? $v : (string) json_encode($v);
    }

    public static function same($a, $b) {
        return self::norm($a) === self::norm($b);
    }

    /** @return array|null The entry with this change_id. */
    public static function find(array $log, $change_id) {
        foreach ($log as $entry) {
            if (is_array($entry) && isset($entry['change_id']) && $entry['change_id'] === $change_id) {
                return $entry;
            }
        }
        return null;
    }

    public static function add(array $log, array $entry, $limit = self::LIMIT) {
        array_unshift($log, $entry);
        return array_slice(array_values($log), 0, max(1, (int) $limit));
    }

    public static function replace(array $log, array $entry) {
        foreach ($log as $i => $e) {
            if (is_array($e) && isset($e['change_id']) && $e['change_id'] === $entry['change_id']) {
                $log[$i] = $entry;
            }
        }
        return array_values($log);
    }

    public static function entry($change_id, $field, array $ref, $before, $after, $restore, $by, $at) {
        return [
            'change_id' => (string) $change_id,
            'field'     => (string) $field,
            'ref'       => $ref,
            'before'    => $before,
            'after'     => $after,
            'restore'   => $restore,
            'by'        => (string) $by,
            'at'        => (string) $at,
            'status'    => 'applied',
        ];
    }

    public static function mark_undone(array $entry, $by, $at) {
        $entry['status']    = 'undone';
        $entry['undone_by'] = (string) $by;
        $entry['undone_at'] = (string) $at;
        return $entry;
    }

    /**
     * May this apply go ahead? Decided before anything is written.
     *
     * @return array ['ok' => true] | ['ok' => false, 'replay' => entry] | ['ok' => false, 'unchanged' => true]
     *               | ['ok' => false, 'code' => string, 'status' => int]
     */
    public static function apply_decision(array $log, $change_id, $field, $value, $current, $expect_before) {
        $previous = self::find($log, $change_id);
        if ($previous !== null) {
            // A retry after a timeout sends the same call again: answer it, don't write twice.
            if ($previous['field'] === $field && self::same($previous['after'], $value) && $previous['status'] === 'applied') {
                return ['ok' => false, 'replay' => $previous];
            }
            return ['ok' => false, 'code' => 'duplicate_change_id', 'status' => 409];
        }
        if (!self::same($current, $expect_before)) {
            return ['ok' => false, 'code' => 'stale_before', 'status' => 409];
        }
        if (self::same($current, $value)) {
            return ['ok' => false, 'unchanged' => true];
        }
        return ['ok' => true];
    }

    /** May this entry be undone, given what the field holds now? */
    public static function undo_decision($entry, $current) {
        if (!is_array($entry)) {
            return ['ok' => false, 'code' => 'change_not_found', 'status' => 404];
        }
        if ((isset($entry['status']) ? $entry['status'] : 'applied') !== 'applied') {
            return ['ok' => false, 'code' => 'already_undone', 'status' => 409];
        }
        if (!self::same($current, $entry['after'])) {
            return ['ok' => false, 'code' => 'changed_since', 'status' => 409];
        }
        return ['ok' => true];
    }

    /** Entries applied or undone at or after $since (ISO 8601, UTC), newest first. */
    public static function since(array $log, $since) {
        if ($since === '' || $since === null) {
            return array_values($log);
        }
        return array_values(array_filter($log, function ($e) use ($since) {
            $at = isset($e['at']) ? (string) $e['at'] : '';
            $undone = isset($e['undone_at']) ? (string) $e['undone_at'] : '';
            return strcmp($at, $since) >= 0 || ($undone !== '' && strcmp($undone, $since) >= 0);
        }));
    }
}
