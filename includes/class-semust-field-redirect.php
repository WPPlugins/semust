<?php
/**
 * redirect (Sera plan 13, part B11b): ref {from} = an address that is gone, value = the page of this
 * site it should lead to ("" = no rule). A change of the whole site: the address has no post, so the
 * journal is the site's. Sera only, in the permission group "redirects", closed until the site admin
 * opens it. Where the rule lives is SEMUST_Redirects::store().
 *
 * Only a rule this site doesn't have yet can be made. An address that has one, the owner's or an
 * older one of ours, is refused: Sera never edits or removes a rule it did not make.
 */
class SEMUST_Field_Redirect extends SEMUST_Field {

    public function level() {
        return 'site';
    }

    public function validate($value, array $ref) {
        if (!is_string($value)) {
            return $this->error('invalid_value', 'value must be a page address', 400);
        }
        $from = $this->from($ref);
        $bad = SEMUST_Redirect_Rules::bad_source($from);
        if ($bad !== null) {
            return $this->error($bad, 'ref.from must be a page address of this site', 400);
        }
        if ($value === '') {
            return $this->error('invalid_value', 'A rule is taken away by undo, not by an empty value.', 400);
        }
        $bad = SEMUST_Redirect_Rules::bad_target($from, $value, [home_url(), site_url()]);
        if ($bad !== null) {
            return $this->error($bad, 'The target must be another page of this site.', 422);
        }
        if (SEMUST_Redirect_Rules::loops(SEMUST_Redirects::rules(), $from, $value)) {
            return $this->error('redirect_loop', 'The target leads back to the same address.', 422);
        }
        return true;
    }

    public function read(array $obj, array $ref) {
        $rule = SEMUST_Redirects::get($this->from($ref));
        return ['value' => $rule['to'], 'id' => $rule['id']];
    }

    public function write(array $obj, array $ref, $value, array $read) {
        $from = $this->from($ref);
        if ($read['value'] !== '') {
            return $this->error('redirect_exists', 'This address already has a redirect; it was left as it is.', 409);
        }
        if (SEMUST_Redirects::live_at($from) !== null) {
            return $this->error('source_is_live', 'A page is published at this address; it takes no redirect.', 409);
        }
        $made = SEMUST_Redirects::create($from, $value, '');
        if ($made === null) {
            return $this->refused();
        }
        $now = SEMUST_Redirects::get($from, $made['store']);
        if (SEMUST_Redirect_Rules::path($now['to']) !== SEMUST_Redirect_Rules::path($value)) {
            SEMUST_Redirects::remove($from, $made);
            return $this->refused();
        }
        return ['after' => $value, 'restore' => ['from' => $from, 'store' => $made['store'], 'id' => $now['id'], 'to' => $now['to']]];
    }

    public function current(array $obj, array $entry) {
        $r = $entry['restore'];
        $now = SEMUST_Redirects::get($r['from'], $r['store']);
        // The same rule with the same target, however the store writes it; the owner's edit differs.
        return $now['id'] === $r['id'] && $now['to'] === $r['to'] ? $entry['after'] : $now['to'];
    }

    public function restore(array $obj, array $entry) {
        SEMUST_Redirects::remove($entry['restore']['from'], $entry['restore']);
        return true;
    }

    private function from(array $ref) {
        return SEMUST_Redirect_Rules::path(isset($ref['from']) && is_string($ref['from']) ? $ref['from'] : '');
    }

    private function refused() {
        return new WP_Error('semust_write_refused', __('The change was refused by a safety check and nothing was written.', 'semust'),
            ['status' => 409, 'reason' => 'readback_mismatch']);
    }
}
