<?php
/**
 * Fixed-window request counter for the REST API key — pure, so it can be unit tested.
 *
 * WHY. The old limiter stored a bare count with set_transient(..., 60) on EVERY request, which
 * re-armed the 60 s expiry each time. The count only reset after a full minute of silence, so
 * the real rule was "100 requests without a one-minute pause", not "100 per minute". A user
 * applying internal links one after another (camlicaozelegitim.com, 2026-11-17: 22 applies in
 * 50 minutes, each a few API calls) hit "Rate limit exceeded" and stayed locked out for as long
 * as they kept working.
 *
 * Now the window starts at the first request and ends 60 s later, whatever happens in between.
 */
class SEMUST_Rate_Window {
    const LIMIT  = 100;
    const WINDOW = 60;

    /**
     * Count one request.
     *
     * @param mixed $state What the transient held: ['count' => int, 'start' => int], false when
     *                     absent, or a bare int from a plugin version before 1.7.2.
     * @param int   $now   Current Unix time.
     * @return array ['allowed' => bool, 'state' => array to store, 'ttl' => seconds left in window]
     */
    public static function hit($state, $now) {
        if (!is_array($state) || !isset($state['count'], $state['start'])
            || $now - (int) $state['start'] >= self::WINDOW || $now < (int) $state['start']) {
            // No window, a pre-1.7.2 bare count, an expired window, or a clock that went back.
            $state = ['count' => 0, 'start' => $now];
        }
        $ttl = max(1, self::WINDOW - ($now - (int) $state['start']));

        if ((int) $state['count'] >= self::LIMIT) {
            return ['allowed' => false, 'state' => $state, 'ttl' => $ttl];
        }
        $state['count'] = (int) $state['count'] + 1;
        return ['allowed' => true, 'state' => $state, 'ttl' => $ttl];
    }
}
