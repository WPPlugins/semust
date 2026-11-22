<?php
/**
 * The field registry (Sera plan 02 + 40): /change-apply dispatches by field and /info lists what
 * is registered, so a new field is one SEMUST_Field subclass and one register() call.
 *
 * Who may write what. The app key keeps exactly today's powers: the fields the app's one-click
 * fixes already write (SEO title, meta description, heading level), now journaled so they gain
 * undo. Everything new in 1.8 is Sera-only, behind the Sera key and the site admin's switch.
 */
class SEMUST_Fields {

    const APP_FIELDS = ['seo_title', 'meta_description', 'heading_level'];

    /** The app may also undo the journal entries /update-post leaves. */
    const APP_UNDO = ['seo_title', 'meta_description', 'heading_level', 'post_update'];

    /** @var SEMUST_Field[]|null */
    private static $fields = null;

    public static function register(SEMUST_Field $field) {
        self::boot();
        self::$fields[$field->name] = $field;
    }

    private static function boot() {
        if (self::$fields !== null) {
            return;
        }
        self::$fields = [];
        foreach (SEMUST_SEO_Keys::FIELDS as $name) {
            self::$fields[$name] = new SEMUST_Field_Seo($name);
        }
        self::$fields['image_alt'] = new SEMUST_Field_Image_Alt('image_alt');
        self::$fields['heading_level'] = new SEMUST_Field_Heading_Level('heading_level');
        self::$fields['post_update'] = new SEMUST_Field_Post_Update('post_update');
        do_action('semust_register_fields');
    }

    /** @return SEMUST_Field|null */
    public static function get($name) {
        self::boot();
        return isset(self::$fields[$name]) ? self::$fields[$name] : null;
    }

    /** Fields this site can hold, settable through /change-apply. */
    public static function supported() {
        self::boot();
        $out = [];
        foreach (self::$fields as $name => $f) {
            if ($f->applicable() && $f->supported()) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /** May this namespace ("app" or "sera") apply this field? */
    public static function can_apply($ns, $name) {
        return $ns === 'sera' ? self::get($name) !== null : in_array($name, self::APP_FIELDS, true);
    }

    public static function can_undo($ns, $name) {
        return $ns === 'sera' ? self::get($name) !== null : in_array($name, self::APP_UNDO, true);
    }
}
