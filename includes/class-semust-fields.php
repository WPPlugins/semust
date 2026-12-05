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
        // B10a: the SEO plugin's own fields and settings (Yoast, Rank Math; Sera only).
        self::$fields['focus_keyword'] = new SEMUST_Field_Seo_Page('focus_keyword');
        self::$fields['cornerstone'] = new SEMUST_Field_Seo_Page('cornerstone');
        self::$fields['seo_setting'] = new SEMUST_Field_Seo_Setting('seo_setting');
        // B10b: link fixes (plan 02's /link-update and /link-remove, as fields; Sera only).
        foreach (SEMUST_Link_Editor::FIELDS as $name) {
            self::$fields[$name] = new SEMUST_Field_Link($name);
        }
        // B10c: a section Sera adds for searches the page doesn't answer (plan 19).
        self::$fields['content_section'] = new SEMUST_Field_Section('content_section');
        self::$fields['content_answer'] = new SEMUST_Field_Answer('content_answer'); // B10d
        // B11a: which address a page stands for and whether Google may index it (plan 13; Sera only).
        foreach (SEMUST_Indexing_Map::FIELDS as $name) {
            self::$fields[$name] = new SEMUST_Field_Indexing($name);
        }
        self::$fields['link_insert'] = new SEMUST_Field_Link_Insert('link_insert'); // B12c
        self::$fields['site_setting'] = new SEMUST_Field_Site_Setting('site_setting'); // B11d
        self::$fields['json_ld'] = new SEMUST_Field_Json_Ld('json_ld'); // B11c
        self::$fields['redirect'] = new SEMUST_Field_Redirect('redirect'); // B11b
        self::$fields['author_profile'] = new SEMUST_Field_Author_Profile('author_profile'); // B13a
        self::$fields['article'] = new SEMUST_Field_Article('article'); // B13b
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
