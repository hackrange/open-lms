/*
 * Recipient type-ahead for the message composer. Each pick becomes a removable
 * chip backed by a hidden recipients[] input; groups and people share one list.
 * Candidates are embedded by the page, and the server re-checks every posted key.
 *
 * Author: Tim Rice
 */
(function () {
    'use strict';

    var MAX_SHOWN = 8;

    function wire(root) {
        var input   = root.querySelector('[data-recipient-input]');
        var chips   = root.querySelector('[data-recipient-chips]');
        var summary = root.querySelector('[data-recipient-summary]');
        if (!input || !chips) { return; }

        var data;
        try {
            data = JSON.parse(root.getAttribute('data-recipient-data') || '{}');
        } catch (e) {
            return;
        }
        var candidates = data.candidates || [];
        var picked = [];
        var matches = [];
        var active = -1;

        var box = document.createElement('div');
        box.className = 'ra-results';
        box.hidden = true;
        input.parentNode.style.position = 'relative';
        input.parentNode.appendChild(box);

        function close() { box.hidden = true; active = -1; }

        function available() {
            return candidates.filter(function (c) {
                return picked.every(function (p) { return p.key !== c.key; });
            });
        }

        function renderMatches() {
            box.innerHTML = '';
            if (!matches.length) { close(); return; }
            matches.forEach(function (c, i) {
                var item = document.createElement('button');
                item.type = 'button';
                item.className = 'ra-item' + (i === active ? ' active' : '');

                var tag = document.createElement('span');
                tag.className = 'ra-tag ' + (c.kind === 'group' ? 'ra-tag-group' : 'ra-tag-user');
                tag.textContent = c.kind === 'group' ? 'Group' : 'Person';
                item.appendChild(tag);

                var name = document.createElement('span');
                name.textContent = c.name;
                item.appendChild(name);

                if (c.hint) {
                    var hint = document.createElement('span');
                    hint.className = 'muted';
                    hint.style.fontSize = '0.85em';
                    hint.textContent = c.hint;
                    item.appendChild(hint);
                }

                item.addEventListener('mousedown', function (ev) {
                    // mousedown, not click: blur would close the box first.
                    ev.preventDefault();
                    pick(c);
                });
                box.appendChild(item);
            });
            box.hidden = false;
        }

        function search() {
            var needle = input.value.trim().toLowerCase();
            matches = available().filter(function (c) {
                return needle === '' || (c.name + ' ' + (c.hint || '')).toLowerCase().indexOf(needle) !== -1;
            }).slice(0, MAX_SHOWN);
            active = matches.length ? 0 : -1;
            renderMatches();
        }

        function renderChips() {
            chips.innerHTML = '';
            picked.forEach(function (c) {
                var chip = document.createElement('span');
                chip.className = 'recipient-chip' + (c.kind === 'group' ? ' recipient-chip-group' : '');

                var text = document.createElement('span');
                text.textContent = c.name;
                chip.appendChild(text);

                var remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'recipient-chip-remove';
                remove.setAttribute('aria-label', 'Remove ' + c.name);
                remove.textContent = '×';
                remove.addEventListener('click', function () {
                    picked = picked.filter(function (p) { return p.key !== c.key; });
                    renderChips();
                });
                chip.appendChild(remove);

                var hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'recipients[]';
                hidden.value = c.key;
                chip.appendChild(hidden);

                chips.appendChild(chip);
            });

            if (!summary) { return; }
            if (picked.length === 0) {
                summary.textContent = 'Nobody chosen yet. Type a group name or a person.';
            } else {
                var groups = picked.filter(function (c) { return c.kind === 'group'; }).length;
                var people = picked.length - groups;
                var parts = [];
                if (groups) { parts.push(groups + (groups === 1 ? ' group' : ' groups')); }
                if (people) { parts.push(people + (people === 1 ? ' person' : ' people')); }
                summary.textContent = 'Writing to ' + parts.join(' and ') + '.';
            }
            // Half-typed text is not a recipient; say so.
            if (input.value.trim() !== '') {
                summary.textContent += ' "' + input.value.trim() + '" is not picked yet.';
            }
        }

        function pick(c, refocus) {
            picked.push(c);
            input.value = '';
            renderChips();
            close();
            if (refocus !== false) { input.focus(); }
        }

        input.addEventListener('input', function () { search(); renderChips(); });
        input.addEventListener('focus', search);
        input.addEventListener('blur', function () {
            // Leaving the box takes the obvious match.
            setTimeout(function () {
                close();
                if (matches.length === 1 && input.value.trim() !== '') {
                    pick(matches[0], false);
                } else {
                    renderChips();
                }
            }, 120);
        });

        input.addEventListener('keydown', function (ev) {
            if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
                if (box.hidden) { search(); return; }
                ev.preventDefault();
                active += (ev.key === 'ArrowDown' ? 1 : -1);
                if (active < 0) { active = matches.length - 1; }
                if (active >= matches.length) { active = 0; }
                renderMatches();
                return;
            }
            if (ev.key === 'Enter') {
                // Enter picks a recipient; it must never submit a half-typed form.
                if (!box.hidden && matches[active]) {
                    ev.preventDefault();
                    pick(matches[active]);
                } else if (input.value.trim() !== '') {
                    ev.preventDefault();
                }
                return;
            }
            if (ev.key === 'Escape') {
                close();
                return;
            }
            if (ev.key === 'Backspace' && input.value === '' && picked.length) {
                // Backspace on an empty box takes back the last pick.
                picked.pop();
                renderChips();
            }
        });

        // Chips the page asked to start with (the group whose page this is).
        (data.preset || []).forEach(function (key) {
            var hit = candidates.filter(function (c) { return c.key === key; })[0];
            if (hit) { picked.push(hit); }
        });
        renderChips();
    }

    document.addEventListener('DOMContentLoaded', function () {
        var roots = document.querySelectorAll('[data-recipient-picker]');
        Array.prototype.forEach.call(roots, wire);
    });
})();
