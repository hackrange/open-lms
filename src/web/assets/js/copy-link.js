/**
 * Copy buttons: a button with data-copy-target="<input id>" copies that
 * field's value to the clipboard and says so on the button for a moment.
 *
 * Author: Tim Rice
 */
(function () {
    'use strict';

    function flashLabel(btn, text) {
        var original = btn.innerHTML;
        btn.textContent = text;
        btn.disabled = true;
        setTimeout(function () {
            btn.innerHTML = original;
            btn.disabled = false;
        }, 1500);
    }

    document.addEventListener('click', function (ev) {
        var btn = ev.target.closest('[data-copy-target]');
        if (!btn) {
            return;
        }
        var field = document.getElementById(btn.getAttribute('data-copy-target'));
        if (!field) {
            return;
        }
        var text = field.value;

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () {
                flashLabel(btn, 'Copied');
            }, function () {
                field.select();
                flashLabel(btn, 'Press Ctrl+C');
            });
            return;
        }
        // Older browsers, or a page served without a secure context.
        field.select();
        try {
            document.execCommand('copy');
            flashLabel(btn, 'Copied');
        } catch (e) {
            flashLabel(btn, 'Press Ctrl+C');
        }
    });
})();
