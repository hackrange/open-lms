/*
 * Accessible confirmation modal. Any form carrying a data-confirm attribute
 * opens a styled warning dialog before it submits, replacing the browser's
 * native confirm(). Attributes:
 *   data-confirm         the warning message (required)
 *   data-confirm-title   heading (default "Please confirm")
 *   data-confirm-button  confirm button label (default "Confirm")
 *   data-confirm-danger  present => confirm button styled as destructive
 *   data-confirm-phrase  a word the person must type before the button works
 *
 * The typed phrase is also posted as confirm_phrase so the server can check it.
 *
 * Author: Tim Rice
 */
(function () {
    'use strict';

    var overlay, box, titleEl, msgEl, okBtn, cancelBtn, pendingForm;
    var phraseWrap, phraseLabel, phraseInput, requiredPhrase = '';

    function build() {
        overlay = document.createElement('div');
        overlay.className = 'modal-overlay';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');

        box = document.createElement('div');
        box.className = 'modal-box';

        titleEl = document.createElement('h3');
        titleEl.className = 'modal-title';

        msgEl = document.createElement('p');
        msgEl.className = 'modal-message';

        phraseWrap = document.createElement('div');
        phraseWrap.className = 'modal-phrase';
        phraseWrap.hidden = true;
        phraseLabel = document.createElement('label');
        phraseLabel.className = 'modal-phrase-label';
        phraseLabel.setAttribute('for', 'confirmPhraseInput');
        phraseInput = document.createElement('input');
        phraseInput.type = 'text';
        phraseInput.id = 'confirmPhraseInput';
        phraseInput.className = 'form-control';
        phraseInput.setAttribute('autocomplete', 'off');
        phraseInput.setAttribute('autocapitalize', 'characters');
        phraseInput.setAttribute('spellcheck', 'false');
        phraseWrap.appendChild(phraseLabel);
        phraseWrap.appendChild(phraseInput);

        var actions = document.createElement('div');
        actions.className = 'modal-actions';

        cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'btn btn-secondary';
        cancelBtn.textContent = 'Cancel';

        okBtn = document.createElement('button');
        okBtn.type = 'button';
        okBtn.className = 'btn';

        actions.appendChild(cancelBtn);
        actions.appendChild(okBtn);
        box.appendChild(titleEl);
        box.appendChild(msgEl);
        box.appendChild(phraseWrap);
        box.appendChild(actions);
        overlay.appendChild(box);
        document.body.appendChild(overlay);

        cancelBtn.addEventListener('click', close);
        overlay.addEventListener('click', function (e) { if (e.target === overlay) { close(); } });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && overlay.classList.contains('open')) { close(); }
        });
        phraseInput.addEventListener('input', syncPhrase);
        phraseInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); if (!okBtn.disabled) { confirmNow(); } }
        });
        okBtn.addEventListener('click', confirmNow);
    }

    /** Whether what has been typed matches the phrase this action demands. */
    function phraseSatisfied() {
        return requiredPhrase === '' || phraseInput.value.trim() === requiredPhrase;
    }

    function syncPhrase() {
        okBtn.disabled = !phraseSatisfied();
    }

    function confirmNow() {
        var form = pendingForm;
        if (!form || !phraseSatisfied()) { return; }
        // Send the typed word so the server can check it too.
        if (requiredPhrase !== '') {
            var field = form.querySelector('input[name="confirm_phrase"]');
            if (!field) {
                field = document.createElement('input');
                field.type = 'hidden';
                field.name = 'confirm_phrase';
                form.appendChild(field);
            }
            field.value = phraseInput.value.trim();
        }
        close();
        form.dataset.confirmed = '1';
        if (typeof form.requestSubmit === 'function') { form.requestSubmit(); }
        else { form.submit(); }
    }

    function open(form) {
        pendingForm = form;
        titleEl.textContent = form.getAttribute('data-confirm-title') || 'Please confirm';
        msgEl.textContent = form.getAttribute('data-confirm') || 'Are you sure?';
        okBtn.textContent = form.getAttribute('data-confirm-button') || 'Confirm';
        okBtn.className = 'btn' + (form.hasAttribute('data-confirm-danger') ? ' btn-danger' : '');

        requiredPhrase = (form.getAttribute('data-confirm-phrase') || '').trim();
        phraseInput.value = '';
        phraseWrap.hidden = requiredPhrase === '';
        phraseLabel.textContent = 'Type ' + requiredPhrase + ' to continue';
        syncPhrase();

        overlay.classList.add('open');
        // Focus the phrase field when there is one.
        if (requiredPhrase !== '') { phraseInput.focus(); } else { okBtn.focus(); }
    }

    function close() {
        pendingForm = null;
        requiredPhrase = '';
        phraseInput.value = '';
        phraseWrap.hidden = true;
        okBtn.disabled = false;
        overlay.classList.remove('open');
    }

    document.addEventListener('DOMContentLoaded', function () {
        build();
        document.addEventListener('submit', function (e) {
            var form = e.target;
            if (form.matches && form.matches('form[data-confirm]') && form.dataset.confirmed !== '1') {
                e.preventDefault();
                open(form);
            }
        }, true);
    });
})();
