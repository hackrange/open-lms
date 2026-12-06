/*
 * Report audience type-ahead. Wires the filter box on the Engagement and Course
 * analytics pages to /admin/report-audience-search.php, listing matching users
 * and student groups. Picking one sets the hidden atype/aid fields and submits
 * the form, so the report reloads scoped to that audience.
 *
 * Author: Tim Rice
 */
(function () {
    'use strict';

    function debounce(fn, wait) {
        var t;
        return function () {
            var args = arguments, ctx = this;
            clearTimeout(t);
            t = setTimeout(function () { fn.apply(ctx, args); }, wait);
        };
    }

    function wire(input) {
        var form  = input.closest('form');
        if (!form) { return; }
        var aType = form.querySelector('input[name=atype]');
        var aId   = form.querySelector('input[name=aid]');

        var box = document.createElement('div');
        box.className = 'ra-results';
        box.hidden = true;
        input.parentNode.style.position = 'relative';
        input.parentNode.appendChild(box);

        var items = [];   // current results
        var active = -1;  // keyboard-highlighted index

        function close() { box.hidden = true; active = -1; }

        function render() {
            box.innerHTML = '';
            if (!items.length) { close(); return; }
            items.forEach(function (it, i) {
                var row = document.createElement('button');
                row.type = 'button';
                row.className = 'ra-item' + (i === active ? ' active' : '');
                var tag = document.createElement('span');
                tag.className = 'ra-tag ra-tag-' + it.type;
                tag.textContent = it.type === 'group' ? 'Group' : 'User';
                var label = document.createElement('span');
                label.textContent = it.label;
                row.appendChild(tag);
                row.appendChild(label);
                row.addEventListener('mousedown', function (e) {
                    e.preventDefault(); // keep focus; fire before blur
                    choose(it);
                });
                box.appendChild(row);
            });
            box.hidden = false;
        }

        function choose(it) {
            aType.value = it.type;
            aId.value = String(it.id);
            input.value = it.label;
            close();
            form.submit();
        }

        var lookup = debounce(function () {
            var q = input.value.trim();
            // Typing invalidates any prior selection until a new one is picked.
            aType.value = '';
            aId.value = '0';
            if (q.length < 2) { items = []; close(); return; }
            fetch('/admin/report-audience-search.php?q=' + encodeURIComponent(q), {
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            }).then(function (r) { return r.ok ? r.json() : []; })
              .then(function (data) { items = data || []; active = -1; render(); })
              .catch(function () { /* ignore transient errors */ });
        }, 200);

        input.addEventListener('input', lookup);
        input.addEventListener('focus', function () { if (items.length) { render(); } });
        input.addEventListener('keydown', function (e) {
            if (box.hidden) { return; }
            if (e.key === 'ArrowDown') { e.preventDefault(); active = Math.min(active + 1, items.length - 1); render(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); active = Math.max(active - 1, 0); render(); }
            else if (e.key === 'Enter') {
                if (active >= 0 && items[active]) { e.preventDefault(); choose(items[active]); }
                else if (items.length === 1) { e.preventDefault(); choose(items[0]); }
            } else if (e.key === 'Escape') { close(); }
        });
        document.addEventListener('click', function (e) {
            if (e.target !== input && !box.contains(e.target)) { close(); }
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var input = document.querySelector('input[data-report-audience]');
        if (input) { wire(input); }
    });
})();
