/*
 * User typeahead. Wires any <input data-user-typeahead> to a native datalist
 * populated from /courses/user-search.php as the user types. The chosen value is
 * the username, which the server resolves on submit.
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

    function wire(input, index) {
        var listId = 'ut-list-' + index;
        var list = document.createElement('datalist');
        list.id = listId;
        input.setAttribute('list', listId);
        input.setAttribute('autocomplete', 'off');
        input.parentNode.appendChild(list);

        var role = input.getAttribute('data-role') || '';

        var lookup = debounce(function () {
            var q = input.value.trim();
            if (q.length < 2) { list.innerHTML = ''; return; }
            var url = '/courses/user-search.php?q=' + encodeURIComponent(q)
                + (role ? '&role=' + encodeURIComponent(role) : '');
            fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : []; })
                .then(function (items) {
                    list.innerHTML = '';
                    items.forEach(function (item) {
                        var opt = document.createElement('option');
                        opt.value = item.username;
                        opt.textContent = item.label || '';
                        list.appendChild(opt);
                    });
                })
                .catch(function () { /* ignore transient errors */ });
        }, 200);

        input.addEventListener('input', lookup);
    }

    document.addEventListener('DOMContentLoaded', function () {
        var inputs = document.querySelectorAll('input[data-user-typeahead]');
        Array.prototype.forEach.call(inputs, wire);
    });
})();
