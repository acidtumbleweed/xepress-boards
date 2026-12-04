// Boards: the article and page editor's 🗂️ button: find a forum or topic by name and insert a link to it.
(function () {
    'use strict';
    var script = document.currentScript;
    var base = script && script.src.indexOf('/plugin/') > 0 ? script.src.slice(0, script.src.indexOf('/plugin/')) : '';
    var escape = function (s) {
        return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
    };

    var open = function (editor) {
        var selected = (editor.s.sel ? String(editor.s.sel.toString()) : '').trim();
        editor.s.save();
        var modal = document.createElement('div');
        modal.className = 'modal is-active xp-component-modal';
        modal.innerHTML = '<div class="modal-background" data-close></div><div class="modal-card">'
            + '<header class="modal-card-head"><p class="modal-card-title">🗂️ Link to the forums</p><button type="button" class="delete" data-close aria-label="Close"></button></header>'
            + '<section class="modal-card-body"><div class="field"><label class="label" for="xb-find">Forum or topic</label>'
            + '<div class="control"><input class="input" id="xb-find" type="search" autocomplete="off" placeholder="Type a few letters of its name"></div></div>'
            + '<div class="xb-find-list" role="listbox" style="max-height: 18rem; overflow: auto"></div>'
            + '<p class="help">To show a topic as a card instead, use the Component button: Forum topic.</p></section>'
            + '<footer class="modal-card-foot buttons"><button type="button" class="button" data-close>Cancel</button></footer></div>';
        document.body.appendChild(modal);
        var input = modal.querySelector('#xb-find'), list = modal.querySelector('.xb-find-list'), asked = 0, timer = null;
        var close = function () { modal.remove(); editor.s.restore(); };
        modal.querySelectorAll('[data-close]').forEach(function (el) { el.addEventListener('click', close); });
        var search = function () {
            var ask = ++asked;
            fetch(base + '/p/boards/find?q=' + encodeURIComponent(input.value.trim()), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : { items: [] }; })
                .then(function (answer) {
                    if (ask !== asked) return;
                    list.innerHTML = (answer.items || []).map(function (item, i) {
                        return '<a href="#" class="panel-block" data-i="' + i + '"><span class="tag mr-2">' + escape(item.kind) + '</span>' + escape(item.title) + '</a>';
                    }).join('') || '<p class="has-text-grey p-2">Nothing by that name.</p>';
                    list.querySelectorAll('[data-i]').forEach(function (a) {
                        a.addEventListener('click', function (e) {
                            e.preventDefault();
                            var item = answer.items[+a.getAttribute('data-i')];
                            modal.remove();
                            editor.s.restore();
                            editor.s.insertHTML('<a href="' + escape(item.url) + '">' + escape(selected || item.title) + '</a>');
                        });
                    });
                });
        };
        input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(search, 200); });
        input.focus();
        search();
    };

    if (window.xepressEditor) window.xepressEditor.addButton({ name: 'boards-link', text: '🗂️', tooltip: 'Link to a forum or topic', exec: open });
})();
