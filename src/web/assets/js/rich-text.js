/*
 * Minimal dependency-free rich text editor. Upgrades any
 * <textarea data-richtext> into a contenteditable surface with a small toolbar
 * and keeps the textarea in sync so the form submits HTML. The server sanitizes
 * the HTML on save (HtmlSanitizer), so this is purely an authoring convenience.
 *
 * Author: Tim Rice
 */
(function () {
    'use strict';

    // Block buttons use execCommand 'formatBlock' with an angle-bracketed value
    // (what Firefox and Chrome both accept); a second click returns to a paragraph.
    var BUTTONS = [
        { block: 'h2', label: 'H2', title: 'Heading' },
        { block: 'h3', label: 'H3', title: 'Subheading' },
        { block: 'p', label: 'P', title: 'Paragraph' },
        { cmd: 'bold', label: 'B', title: 'Bold', style: 'font-weight:bold;' },
        { cmd: 'italic', label: 'I', title: 'Italic', style: 'font-style:italic;' },
        { cmd: 'underline', label: 'U', title: 'Underline', style: 'text-decoration:underline;' },
        { cmd: 'insertUnorderedList', label: '• List', title: 'Bulleted list' },
        { cmd: 'insertOrderedList', label: '1. List', title: 'Numbered list' },
        { block: 'blockquote', label: '“ ”', title: 'Quote' },
        { block: 'pre', label: 'Code', title: 'Code block' },
        { cmd: 'createLink', label: 'Link', title: 'Insert link', prompt: 'Link URL:' },
        { cmd: 'unlink', label: 'Unlink', title: 'Remove link' },
        { cmd: 'removeFormat', label: 'Clear', title: 'Clear formatting' }
    ];

    function currentBlock() {
        try {
            return (document.queryCommandValue('formatBlock') || '').toLowerCase();
        } catch (err) {
            return '';
        }
    }

    function makeButton(spec, editable, textarea) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'rt-btn';
        b.title = spec.title;
        b.textContent = spec.label;
        if (spec.style) { b.setAttribute('style', spec.style); }
        b.addEventListener('click', function (ev) {
            ev.preventDefault();
            editable.focus();
            if (spec.block) {
                var next = currentBlock() === spec.block ? 'p' : spec.block;
                document.execCommand('formatBlock', false, '<' + next + '>');
            } else if (spec.prompt) {
                var url = window.prompt(spec.prompt, 'https://');
                if (!url) { return; }
                document.execCommand(spec.cmd, false, url);
            } else if (spec.insert) {
                // Drop a literal marker (e.g. [[trylab]]) at the cursor; the server
                // renderer upgrades it to a launch button.
                document.execCommand('insertText', false, spec.insert);
            } else {
                document.execCommand(spec.cmd, false, null);
            }
            sync(editable, textarea);
        });
        return b;
    }

    // Color picker for the selection. styleWithCSS emits <span style="color:...">,
    // which the server-side sanitizer keeps.
    function makeColorControl(editable, textarea) {
        var label = document.createElement('label');
        label.className = 'rt-btn rt-color';
        label.title = 'Text colour';
        label.textContent = 'A';

        var input = document.createElement('input');
        input.type = 'color';
        input.setAttribute('aria-label', 'Text colour');

        input.addEventListener('input', function () {
            editable.focus();
            try { document.execCommand('styleWithCSS', false, true); } catch (err) { /* older engines */ }
            document.execCommand('foreColor', false, input.value);
            sync(editable, textarea);
        });

        label.appendChild(input);
        return label;
    }

    function sync(editable, textarea) {
        textarea.value = editable.innerHTML;
    }

    function upgrade(textarea) {
        var wrap = document.createElement('div');
        wrap.className = 'rt-editor';

        var toolbar = document.createElement('div');
        toolbar.className = 'rt-toolbar';

        var editable = document.createElement('div');
        editable.className = 'rt-surface form-control';
        editable.setAttribute('contenteditable', 'true');
        editable.innerHTML = textarea.value || '';

        BUTTONS.forEach(function (spec) {
            toolbar.appendChild(makeButton(spec, editable, textarea));
        });
        toolbar.appendChild(makeColorControl(editable, textarea));

        // Lesson bodies can insert a live-lab "Try It Now" button as a shortcode.
        if (textarea.hasAttribute('data-lab-insert')) {
            toolbar.appendChild(makeButton(
                { insert: '[[trylab]]', label: '▶ Try-It Lab', title: 'Insert a Try It Now live-lab button' },
                editable, textarea
            ));
        }

        editable.addEventListener('input', function () { sync(editable, textarea); });
        editable.addEventListener('blur', function () { sync(editable, textarea); });
        // Keep the textarea current when the form submits.
        var form = textarea.closest('form');
        if (form) { form.addEventListener('submit', function () { sync(editable, textarea); }); }

        // Hide the raw textarea but keep it in the DOM for submission.
        textarea.style.display = 'none';
        textarea.parentNode.insertBefore(wrap, textarea);
        wrap.appendChild(toolbar);
        wrap.appendChild(editable);
        wrap.appendChild(textarea);
    }

    document.addEventListener('DOMContentLoaded', function () {
        // Produce <p> blocks on Enter rather than <div>, for cleaner saved HTML.
        try { document.execCommand('defaultParagraphSeparator', false, 'p'); } catch (err) { /* older engines */ }
        var areas = document.querySelectorAll('textarea[data-richtext]');
        Array.prototype.forEach.call(areas, upgrade);
    });
})();
