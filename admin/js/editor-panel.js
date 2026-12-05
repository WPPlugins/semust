/*
 * "Semust Sera" in the block editor's document sidebar (Sera plan 27 §3): "Sera bu sayfayı
 * düzenleyebilir" (post meta _semust_sera_locked) and Sera's changes on this page, each with Geri
 * al. No build step: wp.element.createElement. The data comes from wp_localize_script; every
 * action goes to admin-ajax (semust_sera_editor, nonce + manage_options).
 */
(function (wp) {
    'use strict';
    var cfg = window.semustSeraEditor;
    if (!wp || !wp.plugins || !cfg) {
        return;
    }
    var Panel = (wp.editor && wp.editor.PluginDocumentSettingPanel) || (wp.editPost && wp.editPost.PluginDocumentSettingPanel);
    if (!Panel) {
        return; // WordPress before 5.3: no document panel API (the classic box covers the classic editor)
    }
    var el = wp.element.createElement;
    var useState = wp.element.useState;
    var ToggleControl = wp.components.ToggleControl;
    var Button = wp.components.Button;
    var t = cfg.i18n;

    function call(op, extra) {
        var body = new FormData();
        body.append('action', 'semust_sera_editor');
        body.append('nonce', cfg.nonce);
        body.append('op', op);
        body.append('post_id', cfg.postId);
        Object.keys(extra || {}).forEach(function (k) { body.append(k, extra[k]); });
        return fetch(cfg.ajaxUrl, {method: 'POST', credentials: 'same-origin', body: body}).then(function (r) { return r.json(); });
    }

    function SeraPanel() {
        var s = useState({locked: cfg.locked, changes: cfg.changes, error: ''});
        var state = s[0];
        var set = s[1];
        var apply = function (r) {
            if (r && r.data && r.data.changes) {
                set({locked: r.data.locked, changes: r.data.changes, error: r.success ? '' : t.failed});
            }
        };
        return el(Panel, {name: 'semust-sera', title: t.title, className: 'semust-sera-panel'},
            el(ToggleControl, {
                label: t.editable,
                checked: !state.locked,
                onChange: function (editable) { call(editable ? 'unlock' : 'lock').then(apply); }
            }),
            state.error ? el('p', {className: 'semust-sera-error', role: 'alert'}, state.error) : null,
            state.changes.length === 0 ? el('p', null, t.none) :
                el('ul', null, state.changes.map(function (c) {
                    return el('li', {key: c.change_id},
                        el('strong', null, c.field), ' · ', c.by, el('br'), c.after.slice(0, 80), ' ',
                        c.status === 'applied'
                            ? el(Button, {variant: 'link', isLink: true, onClick: function () { call('undo', {change_id: c.change_id}).then(apply); }}, t.undo)
                            : el('em', null, t.undone));
                }))
        );
    }

    wp.plugins.registerPlugin('semust-sera', {render: SeraPanel, icon: null});
})(window.wp);
