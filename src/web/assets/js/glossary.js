/*
 * Glossary terms inside a lesson: opens a term's definition in a dialog instead
 * of navigating away. Definitions are already on the page (see
 * partials/glossary-modal.php) and are cloned, never built from a string.
 * With JavaScript off each term is a plain link to the glossary page.
 *
 * Author: Tim Rice
 */
(function () {
    'use strict';

    var data    = document.getElementById('glossaryData');
    var modal   = document.getElementById('glossaryModal');
    var titleEl = document.getElementById('glossaryModalTitle');
    var bodyEl  = document.getElementById('glossaryModalBody');
    if (!data || !modal || !titleEl || !bodyEl) { return; }

    var saveBtn   = document.getElementById('glossarySave');
    var saveLabel = document.getElementById('glossarySaveLabel');
    var actions   = modal.querySelector('.modal-actions');
    var lastFocus = null;
    var current   = null;   // the entry element the dialog is showing

    function definitionFor(slug) {
        return data.querySelector('[data-glossary-term="' + (window.CSS && CSS.escape ? CSS.escape(slug) : slug) + '"]');
    }

    /* Reflect whether this term is already one of the learner's flashcards. */
    function paintSaveButton() {
        if (!saveBtn || !saveLabel || !current) { return; }
        var saved = current.getAttribute('data-glossary-saved') === '1';
        saveBtn.disabled = saved;
        saveLabel.textContent = saved ? 'In your flashcards' : 'Save as flashcard';
    }

    function open(slug, trigger) {
        var entry = definitionFor(slug);
        if (!entry) { return false; }

        lastFocus = trigger || document.activeElement;
        current   = entry;
        titleEl.textContent = entry.getAttribute('data-glossary-title') || '';

        while (bodyEl.firstChild) { bodyEl.removeChild(bodyEl.firstChild); }
        Array.prototype.forEach.call(entry.childNodes, function (node) {
            bodyEl.appendChild(node.cloneNode(true));
        });
        paintSaveButton();

        modal.hidden = false;
        modal.classList.add('open');
        bodyEl.scrollTop = 0;
        bodyEl.focus();
        return true;
    }

    function close() {
        modal.classList.remove('open');
        modal.hidden = true;
        if (lastFocus && typeof lastFocus.focus === 'function') { lastFocus.focus(); }
        lastFocus = null;
    }

    document.addEventListener('click', function (ev) {
        var link = ev.target.closest ? ev.target.closest('a.glossary-term') : null;
        if (link) {
            // Let a modified click (new tab, save) behave normally.
            if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey || ev.button !== 0) { return; }
            if (open(link.getAttribute('data-glossary') || '', link)) { ev.preventDefault(); }
            return;
        }
        if (ev.target === modal) { close(); }
    });

    var closeBtn = document.getElementById('glossaryClose');
    var doneBtn  = document.getElementById('glossaryDone');
    if (closeBtn) { closeBtn.addEventListener('click', close); }
    if (doneBtn)  { doneBtn.addEventListener('click', close); }

    /* Save the term to the learner's flashcards in the background.
     * The server re-checks course access. */
    if (saveBtn && actions) {
        saveBtn.addEventListener('click', function () {
            if (!current || saveBtn.disabled) { return; }
            var body = new URLSearchParams();
            body.set('c', actions.getAttribute('data-course') || '');
            body.set('glossary_id', current.getAttribute('data-glossary-id') || '');
            body.set('csrf_token', actions.getAttribute('data-csrf') || '');

            saveBtn.disabled = true;
            if (saveLabel) { saveLabel.textContent = 'Saving...'; }

            fetch('/flashcard-add.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: body.toString()
            })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) {
                        current.setAttribute('data-glossary-saved', '1');
                    }
                    paintSaveButton();
                })
                .catch(function () {
                    // Network trouble: let them try again.
                    saveBtn.disabled = false;
                    if (saveLabel) { saveLabel.textContent = 'Save as flashcard'; }
                });
        });
    }

    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && modal.classList.contains('open')) { close(); }
    });
})();
