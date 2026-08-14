<?php
/**
 * Settings resolver — decides what a settings submission should produce.
 *
 * PURE: no WordPress calls, no $_POST, no options table. The sanitizers do the
 * nonce checking and the reading/writing; the rules live here so they can be
 * unit tested without WordPress.
 *
 * WHY THIS EXISTS
 * ---------------
 * Two settings forms used to share one option group. WordPress core writes
 * *every* option registered in a submitted group, passing null for the ones the
 * form did not contain — so saving one form silently reset the other one's
 * option. That cost the API key once (patched in 1.5.1) and the llms.txt
 * settings after that. The rules below make "this form did not include the
 * value" mean "leave it alone", in both directions.
 */
class SEMUST_Settings_Resolver {

    /** How a sanitize callback was reached. */
    const WRITE_PROGRAMMATIC = 'programmatic';
    const WRITE_OWN_FORM     = 'own_form';
    const WRITE_FOREIGN_FORM = 'foreign_form';

    const MIN_ENTRIES = 10;
    const MAX_ENTRIES = 5000;
    const DEFAULT_ENTRIES = 500;
    const DEFAULT_SCHEDULE = 3;
    const ALLOWED_SCHEDULES = [1, 3, 7];
    const DEFAULT_POST_TYPES = ['post', 'page'];

    /**
     * Work out how a sanitize callback was reached.
     *
     * This matters because register_setting()'s sanitize_callback is hooked to
     * "sanitize_option_{$option}", and update_option() pipes EVERY write through
     * sanitize_option() — not just Settings API form submissions. So the same
     * callback runs for a plain update_option() call made from AJAX, where none
     * of the form fields exist.
     *
     * Ignoring that is exactly what discarded the wizard's API key: the
     * "field missing → keep the stored value" branch, meant to protect against a
     * different form's submit, also swallowed every programmatic save.
     *
     * $submitted_group comes from $_POST['option_page'], which settings_fields()
     * writes and wp-admin/options.php reads. It is empty for any write that did
     * not come through a settings form.
     *
     * @param string $submitted_group
     * @param string $expected_group
     * @param bool   $field_present   Whether this option's field was in the POST.
     * @return string One of the WRITE_* constants.
     */
    public static function write_mode($submitted_group, $expected_group, $field_present) {
        if ((string) $submitted_group === '') {
            return self::WRITE_PROGRAMMATIC;
        }

        if ((string) $submitted_group !== (string) $expected_group || !$field_present) {
            return self::WRITE_FOREIGN_FORM;
        }

        return self::WRITE_OWN_FORM;
    }

    /**
     * Decide the API key to store.
     *
     * An empty submission never clears a stored key: the settings field is a
     * password input, and a password manager clearing it must not silently
     * disconnect the site. Clearing is only possible through the explicit
     * "remove" checkbox.
     *
     * @param string|null $submitted        Posted value, or null when the form had no such field.
     * @param string      $stored           Currently stored key.
     * @param bool        $remove_requested Explicit removal was asked for.
     * @return string
     */
    public static function resolve_api_key($submitted, $stored, $remove_requested = false) {
        if ($remove_requested) {
            return ''; // explicit wins over everything else
        }

        if ($submitted === null) {
            return (string) $stored; // field was not part of this form
        }

        $submitted = trim((string) $submitted);

        if ($submitted === '') {
            return (string) $stored; // "unchanged", not "delete"
        }

        return $submitted;
    }

    /**
     * Decide the llms.txt settings to store.
     *
     * @param array|null $input        Posted semust_settings array, or null when absent.
     * @param array      $current      Currently stored settings.
     * @param array      $public_types Post type slugs allowed on this site.
     * @return array
     */
    public static function resolve_llms_settings($input, array $current, array $public_types) {
        if (!is_array($input)) {
            // The submitted form did not contain these settings at all. This is
            // the mirror of the API-key guard and the fix for the bug where
            // saving the API form reset every llms.txt option.
            return $current;
        }

        // Start from what is already stored so keys this form never renders
        // (llms_site_description, llms_include_sitemap, ...) survive untouched.
        $out = $current;

        $out['llms_enabled'] = !empty($input['llms_enabled']);

        $raw_types = isset($input['llms_post_types']) && is_array($input['llms_post_types'])
            ? $input['llms_post_types']
            : [];
        $out['llms_post_types'] = array_values(array_intersect($raw_types, $public_types));
        if (empty($out['llms_post_types'])) {
            $out['llms_post_types'] = self::DEFAULT_POST_TYPES;
        }

        $out['llms_exclude_categories'] = self::to_id_list($input, 'llms_exclude_categories');
        $out['llms_exclude_tags'] = self::to_id_list($input, 'llms_exclude_tags');

        $out['llms_max_entries'] = isset($input['llms_max_entries'])
            ? max(self::MIN_ENTRIES, min(self::MAX_ENTRIES, absint_compat($input['llms_max_entries'])))
            : self::DEFAULT_ENTRIES;

        $schedule = isset($input['llms_schedule'])
            ? absint_compat($input['llms_schedule'])
            : self::DEFAULT_SCHEDULE;
        $out['llms_schedule'] = in_array($schedule, self::ALLOWED_SCHEDULES, true)
            ? $schedule
            : self::DEFAULT_SCHEDULE;

        return $out;
    }

    /**
     * Does the cron schedule need rebuilding after this change?
     */
    public static function schedule_changed(array $current, array $next) {
        $old_schedule = isset($current['llms_schedule']) ? $current['llms_schedule'] : self::DEFAULT_SCHEDULE;
        $old_enabled = isset($current['llms_enabled']) ? (bool) $current['llms_enabled'] : false;

        return $next['llms_schedule'] !== $old_schedule || $next['llms_enabled'] !== $old_enabled;
    }

    private static function to_id_list(array $input, $key) {
        if (!isset($input[$key]) || !is_array($input[$key])) {
            return [];
        }
        return array_map('absint_compat', $input[$key]);
    }
}

if (!function_exists('absint_compat')) {
    /**
     * absint() without WordPress, so this file stays unit testable on its own.
     * Identical behaviour: absolute integer value.
     */
    function absint_compat($maybeint) {
        return abs((int) $maybeint);
    }
}
