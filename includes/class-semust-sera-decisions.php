<?php
/**
 * The rules of Sera's wp-admin panel (Sera plan 27, part B9b): pure, so every rule is unit
 * tested without WordPress.
 *
 * WHY. The plugin never calls Semust (wordpress.org guideline 7, and hosts that block outbound
 * requests). Sera pushes what the panel shows (POST /sera/panel) and pulls what the site admin
 * decided (GET /sera/decisions, then POST /sera/decisions/ack). So two things live on the site:
 *  - the panel: Sera's last push, checked and bounded here before it is stored;
 *  - the decisions: Onayla / Reddet / Ertele, and the site admin's own undos, waiting for Sera.
 *
 * Rules:
 *  - a decision names the text it was made on (after_hash): an Onayla never approves a text the
 *    site admin didn't see, and the plugin's apply check asks for the same hash;
 *  - a newer decision on the same change replaces one Sera has not read yet (a change of mind);
 *  - Sera's ack keeps the entry (the panel shows "Sera'ya iletildi ✓", and an approval must
 *    still be found when Sera writes the change); acked entries go after 30 days;
 *  - at most MAX entries: the oldest acked go first, never an unread one while an acked one is left.
 */
class SEMUST_Sera_Decisions {

    const MAX              = 500;
    const KEEP_ACKED_DAYS  = 30;
    const PANEL_MAX_BYTES  = 262144; // 256 KB
    const WAITING_MAX      = 100;
    const KINDS            = ['approve', 'reject', 'postpone', 'undone', 'edited'];
    /** Told about a change that is already on the site: no text was decided on. */
    const ON_SITE          = ['undone', 'edited'];
    /** What Sera answers per decision in the ack. "stale": the proposal changed, the new one waits. */
    const RESULTS          = ['applied', 'approved', 'rejected', 'postponed', 'undone', 'stale', 'not_waiting', 'invalid_day', 'superseded', 'unknown'];
    const STATES           = ['on', 'paused', 'waiting_permission', 'off'];
    const ITEM_STATUSES    = ['live', 'planned', 'failed', 'waiting', 'undone', 'withdrawn'];

    /**
     * The fingerprint of a proposed value: the first 16 hex of SHA-256 over the value as the
     * change journal compares it. Sera computes the same over the change's after value.
     */
    public static function after_hash($value) {
        return substr(hash('sha256', SEMUST_Change_Journal::norm($value)), 0, 16);
    }

    public static function valid_hash($h) {
        return is_string($h) && preg_match('/^[a-f0-9]{16}$/', $h) === 1;
    }

    public static function valid_day($d) {
        return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
    }

    /**
     * A decision as the site admin's form made it, checked. Approve, reject and postpone need the
     * hash of the text they were made on; postpone needs a later day; undone names a change only.
     *
     * @return array|null
     */
    public static function make($id, $change_id, $decision, $after_hash, $until, $reason, $by, $at, $today) {
        if (!SEMUST_Change_Journal::valid_id($change_id) || !in_array($decision, self::KINDS, true)) {
            return null;
        }
        if (!in_array($decision, self::ON_SITE, true) && !self::valid_hash($after_hash)) {
            return null;
        }
        if ($decision === 'postpone' && (!self::valid_day($until) || strcmp($until, $today) <= 0)) {
            return null;
        }
        return [
            'id'         => (string) $id,
            'change_id'  => (string) $change_id,
            'decision'   => $decision,
            'after_hash' => in_array($decision, self::ON_SITE, true) ? '' : (string) $after_hash,
            'until'      => $decision === 'postpone' ? (string) $until : '',
            'reason'     => self::cut((string) $reason, 300),
            'by'         => (string) $by,
            'at'         => (string) $at,
            'acked_at'   => '',
            'result'     => '',
        ];
    }

    /** Oldest first. A decision Sera hasn't read on the same change is replaced, not kept twice. */
    public static function add(array $list, array $d, $max = self::MAX) {
        $list = array_values(array_filter($list, function ($e) use ($d) {
            return !(is_array($e) && isset($e['change_id']) && $e['change_id'] === $d['change_id'] && empty($e['acked_at']));
        }));
        $list[] = $d;
        return self::cap($list, $max);
    }

    public static function cap(array $list, $max = self::MAX) {
        $list = array_values($list);
        while (count($list) > max(1, (int) $max)) {
            $drop = 0;
            foreach ($list as $i => $e) {
                if (!empty($e['acked_at'])) {
                    $drop = $i;
                    break;
                }
            }
            array_splice($list, $drop, 1);
        }
        return $list;
    }

    /** What Sera has not read yet, oldest first. */
    public static function pending(array $list) {
        return array_values(array_filter($list, function ($e) {
            return is_array($e) && empty($e['acked_at']);
        }));
    }

    /** Sera's ack: id => result. Unknown ids and results are ignored; an acked entry stays acked. */
    public static function ack(array $list, array $results, $now) {
        foreach ($list as $i => $e) {
            if (!is_array($e) || !isset($e['id']) || !empty($e['acked_at']) || !array_key_exists($e['id'], $results)) {
                continue;
            }
            $r = (string) $results[$e['id']];
            $list[$i]['acked_at'] = (string) $now;
            $list[$i]['result'] = in_array($r, self::RESULTS, true) ? $r : 'unknown';
        }
        return array_values($list);
    }

    /** Acked entries older than KEEP_ACKED_DAYS go. $now is a unix time. */
    public static function prune(array $list, $now) {
        $limit = (int) $now - self::KEEP_ACKED_DAYS * 86400;
        return array_values(array_filter($list, function ($e) use ($limit) {
            if (!is_array($e)) {
                return false;
            }
            if (empty($e['acked_at'])) {
                return true;
            }
            $t = strtotime((string) $e['acked_at']);
            return $t === false || $t >= $limit;
        }));
    }

    /**
     * Did the site admin approve exactly this text? The plugin's apply check for a group that
     * needs WordPress approval: the change id AND the hash of the value being written.
     */
    public static function approved(array $list, $change_id, $hash) {
        foreach ($list as $e) {
            if (is_array($e) && isset($e['change_id'], $e['decision'], $e['after_hash'])
                && $e['change_id'] === $change_id && $e['decision'] === 'approve' && $e['after_hash'] === $hash
                && !in_array(isset($e['result']) ? $e['result'] : '', ['stale', 'not_waiting'], true)) {
                return true;
            }
        }
        return false;
    }

    /** The newest decision on this change and text (any kind), or null. */
    public static function latest(array $list, $change_id, $hash = null) {
        $found = null;
        foreach ($list as $e) {
            if (is_array($e) && isset($e['change_id']) && $e['change_id'] === $change_id
                && ($hash === null || (isset($e['after_hash']) && $e['after_hash'] === $hash))) {
                $found = $e;
            }
        }
        return $found;
    }

    /**
     * Waiting items the site admin has not said yes or no to (the menu bubble, Onay bekleyenler).
     * Ertele only moves the day: the item still waits for a yes, and shows its new day.
     */
    public static function open_items(array $panel, array $list) {
        $out = [];
        foreach (isset($panel['waiting']) && is_array($panel['waiting']) ? $panel['waiting'] : [] as $w) {
            $d = self::latest($list, $w['change_id'], $w['after_hash']);
            if ($d === null || $d['decision'] === 'postpone' || (isset($d['result']) && $d['result'] === 'stale')) {
                $out[] = $w;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------------------ the panel

    /**
     * Sera's push, checked and bounded. Text is kept as text (escaped when printed); URLs must be
     * http(s); lists are capped. Returns null for anything that isn't a panel.
     *
     * @return array|null
     */
    public static function normalize_panel($in) {
        if (!is_array($in) || !isset($in['generated_at']) || !is_string($in['generated_at']) || strtotime($in['generated_at']) === false) {
            return null;
        }
        $status = isset($in['status']) && is_array($in['status']) ? $in['status'] : [];
        $state = isset($status['state']) ? (string) $status['state'] : '';
        if (!in_array($state, self::STATES, true)) {
            return null;
        }
        $out = [
            'v'            => 1,
            'generated_at' => (string) $in['generated_at'],
            'lang'         => isset($in['lang']) && $in['lang'] === 'en' ? 'en' : 'tr',
            'status'       => [
                'state'         => $state,
                'paused_until'  => isset($status['paused_until']) && is_string($status['paused_until']) ? self::cut($status['paused_until'], 40) : null,
                'today_done'    => self::count($status, 'today_done'),
                'today_planned' => self::count($status, 'today_planned'),
                'text'          => isset($status['text']) ? self::cut($status['text'], 300) : '',
            ],
            'today'         => [],
            'tomorrow'      => [],
            'waiting'       => [],
            'waiting_total' => 0,
            'recent'        => [],
            'alerts'        => [],
            'weekly'        => null,
            'app_url'       => self::url(isset($in['app_url']) ? $in['app_url'] : ''),
        ];
        foreach (self::listed($in, 'today', 200) as $t) {
            $item = self::item($t);
            if ($item !== null) {
                $out['today'][] = $item;
            }
        }
        foreach (self::listed($in, 'recent', 50) as $t) {
            $item = self::item($t);
            if ($item !== null) {
                $out['recent'][] = $item;
            }
        }
        foreach (self::listed($in, 'tomorrow', 30) as $t) {
            if (is_array($t) && isset($t['group']) && is_string($t['group'])) {
                $out['tomorrow'][] = ['group' => self::cut($t['group'], 40), 'label' => self::cut(isset($t['label']) ? $t['label'] : '', 120),
                                      'count' => self::count($t, 'count')];
            }
        }
        foreach (self::listed($in, 'waiting', self::WAITING_MAX) as $w) {
            if (!is_array($w) || !isset($w['change_id'], $w['after_hash']) || !SEMUST_Change_Journal::valid_id($w['change_id']) || !self::valid_hash($w['after_hash'])) {
                continue;
            }
            $out['waiting'][] = [
                'change_id'     => (string) $w['change_id'],
                'after_hash'    => (string) $w['after_hash'],
                'group'         => self::cut(isset($w['group']) ? $w['group'] : '', 40),
                'field'         => self::cut(isset($w['field']) ? $w['field'] : '', 40),
                'label'         => self::cut(isset($w['label']) ? $w['label'] : '', 120),
                'tier'          => max(0, min(3, self::count($w, 'tier'))),
                'url'           => self::url(isset($w['url']) ? $w['url'] : ''),
                'title'         => self::cut(isset($w['title']) ? $w['title'] : '', 200),
                'before'        => self::cut(isset($w['before']) ? $w['before'] : '', 5000),
                'after'         => self::cut(isset($w['after']) ? $w['after'] : '', 5000),
                'reason'        => self::cut(isset($w['reason']) ? $w['reason'] : '', 1000),
                'waiting_since' => self::cut(isset($w['waiting_since']) ? $w['waiting_since'] : '', 40),
                'day'           => isset($w['day']) && self::valid_day($w['day']) ? $w['day'] : '',
            ];
        }
        $out['waiting_total'] = max(count($out['waiting']), self::count($in, 'waiting_total'));
        foreach (self::listed($in, 'alerts', 20) as $a) {
            if (is_array($a) && isset($a['text'])) {
                $out['alerts'][] = ['kind' => self::cut(isset($a['kind']) ? $a['kind'] : '', 60), 'text' => self::cut($a['text'], 500),
                                    'url' => self::url(isset($a['url']) ? $a['url'] : '')];
            }
        }
        if (isset($in['weekly']) && is_array($in['weekly']) && isset($in['weekly']['text'])) {
            $out['weekly'] = ['text' => self::cut($in['weekly']['text'], 2000), 'app_url' => self::url(isset($in['weekly']['app_url']) ? $in['weekly']['app_url'] : '')];
        }
        return $out;
    }

    /** Hours since the push, for "Son güncelleme" and the 36-hour warning. */
    public static function age_hours(array $panel, $now) {
        $t = isset($panel['received_at']) ? strtotime((string) $panel['received_at']) : false;
        return $t === false ? null : max(0, ((int) $now - $t) / 3600);
    }

    private static function item($t) {
        if (!is_array($t) || !isset($t['change_id']) || !SEMUST_Change_Journal::valid_id($t['change_id'])) {
            return null;
        }
        $status = isset($t['status']) ? (string) $t['status'] : '';
        return [
            'change_id' => (string) $t['change_id'],
            'group'     => self::cut(isset($t['group']) ? $t['group'] : '', 40),
            'label'     => self::cut(isset($t['label']) ? $t['label'] : '', 120),
            'title'     => self::cut(isset($t['title']) ? $t['title'] : '', 200),
            'url'       => self::url(isset($t['url']) ? $t['url'] : ''),
            'status'    => in_array($status, self::ITEM_STATUSES, true) ? $status : 'planned',
            'at'        => self::cut(isset($t['at']) ? $t['at'] : '', 40),
        ];
    }

    private static function listed(array $in, $key, $max) {
        return isset($in[$key]) && is_array($in[$key]) ? array_slice(array_values($in[$key]), 0, $max) : [];
    }

    private static function count(array $a, $key) {
        return isset($a[$key]) && is_numeric($a[$key]) ? max(0, (int) $a[$key]) : 0;
    }

    private static function url($u) {
        return is_string($u) && preg_match('#^https?://[^\s"<>]+$#i', $u) === 1 ? self::cut($u, 2000) : '';
    }

    private static function cut($s, $max) {
        if (!is_scalar($s)) {
            return '';
        }
        $s = (string) $s;
        return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
    }
}
