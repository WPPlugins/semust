/*
 * Sera's wp-admin pages (Sera plan 27 §3). Everything works without this file (plain forms); it
 * adds the confirm dialog for explicit-tier approvals and runs "Sera'nın tüm değişikliklerini
 * geri al" in AJAX batches of 10 instead of one submit per batch.
 */
(function () {
    'use strict';
    var cfg = window.semustSera || {};

    // Explicit tier: a confirm dialog naming the address, on top of the required checkbox.
    document.querySelectorAll('form.semust-decide[data-explicit="1"]').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            var btn = e.submitter;
            if (!btn || btn.value !== 'approve') {
                return;
            }
            var box = form.querySelector('input[name="confirm_explicit"]');
            var msg = (cfg.confirmExplicit || 'Approve this change on %s?').replace('%s', form.getAttribute('data-url') || '');
            if (!window.confirm(msg)) {
                e.preventDefault();
                return;
            }
            if (box) {
                box.checked = true;
            }
        });
    });

    // Undo all, ten at a time, until nothing is left.
    var undoAll = document.getElementById('semust-sera-undo-all');
    if (undoAll && cfg.ajaxUrl) {
        undoAll.addEventListener('submit', function (e) {
            e.preventDefault();
            if (!window.confirm(cfg.confirmUndoAll || 'Undo all of Sera\'s changes?')) {
                return;
            }
            var progress = undoAll.querySelector('.semust-progress');
            var button = undoAll.querySelector('button');
            var done = 0;
            var skipped = 0;
            button.disabled = true;
            var step = function () {
                var body = new FormData();
                body.append('action', 'semust_sera_undo_all');
                body.append('nonce', undoAll.getAttribute('data-nonce'));
                fetch(cfg.ajaxUrl, {method: 'POST', credentials: 'same-origin', body: body})
                    .then(function (r) { return r.json(); })
                    .then(function (r) {
                        if (!r || !r.success) {
                            throw new Error('failed');
                        }
                        done += r.data.undone.length;
                        skipped += Object.keys(r.data.skipped).length;
                        progress.textContent = (cfg.undoProgress || '%1$d undone, %2$d skipped, %3$d left')
                            .replace('%1$d', done).replace('%2$d', skipped).replace('%3$d', r.data.remaining);
                        if (r.data.remaining > 0 && (r.data.undone.length > 0 || Object.keys(r.data.skipped).length > 0)) {
                            step();
                        } else {
                            window.location.reload();
                        }
                    })
                    .catch(function () {
                        button.disabled = false;
                        progress.textContent = cfg.undoFailed || 'Stopped; submit again to continue.';
                    });
            };
            step();
        });
    }
})();
