// Boards: the writing box's toolbar (bold, italic, quote, code, link, pictures by button, paste or drop), Quote
// buttons, confirmations, and times shown in the reader's own time zone.
(function () {
    'use strict';

    var surround = function (area, before, after, placeholder) {
        var start = area.selectionStart, end = area.selectionEnd, text = area.value.slice(start, end) || placeholder;
        area.setRangeText(before + text + after, start, end, 'end');
        area.selectionStart = start + before.length;
        area.selectionEnd = start + before.length + text.length;
        area.focus();
    };
    var linePrefix = function (area, prefix) {
        var start = area.value.lastIndexOf('\n', area.selectionStart - 1) + 1, end = area.selectionEnd;
        var lines = area.value.slice(start, end).split('\n').map(function (l) { return prefix + l; }).join('\n');
        area.setRangeText(lines, start, end, 'end');
        area.focus();
    };
    var insert = function (area, text) {
        var start = area.selectionStart;
        var before = start > 0 && area.value[start - 1] !== '\n' ? '\n' : '';
        area.setRangeText(before + text + '\n', start, area.selectionEnd, 'end');
        area.focus();
    };

    var upload = function (box, area, file) {
        var url = box.getAttribute('data-upload'), note = box.querySelector('[data-upload-note]');
        if (!url || !file || !/^image\//.test(file.type)) return;
        var data = new FormData();
        data.append('picture', file);
        data.append('_token', box.getAttribute('data-token'));
        if (note) note.textContent = 'Uploading ' + file.name + '…';
        fetch(url, { method: 'POST', body: data, credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (answer) {
                if (note) note.textContent = answer.ok ? '' : answer.error;
                if (answer.ok) insert(area, answer.markdown);
            })
            .catch(function () { if (note) note.textContent = 'The picture didn\'t upload. Try again?'; });
    };

    var wire = function (box) {
        var area = box.querySelector('textarea'), tools = box.querySelector('.xb-tools');
        if (!area || !tools) return;
        tools.hidden = false;
        tools.addEventListener('click', function (e) {
            var b = e.target.closest('button');
            if (!b) return;
            if (b.hasAttribute('data-wrap')) surround(area, b.getAttribute('data-wrap'), b.getAttribute('data-wrap'), 'text');
            else if (b.hasAttribute('data-line')) linePrefix(area, b.getAttribute('data-line'));
            else if (b.hasAttribute('data-link')) {
                var url = window.prompt('The link\'s address (https://…)', 'https://');
                if (url && /^(https?:\/\/|mailto:|\/)/i.test(url)) surround(area, '[', '](' + url.replace(/\)/g, '%29') + ')', 'link text');
            } else if (b.hasAttribute('data-upload-button')) box.querySelector('[data-upload-input]').click();
        });
        var input = box.querySelector('[data-upload-input]');
        if (input) input.addEventListener('change', function () { Array.prototype.forEach.call(input.files, function (f) { upload(box, area, f); }); input.value = ''; });
        if (box.getAttribute('data-upload')) {
            area.addEventListener('paste', function (e) {
                var files = Array.prototype.filter.call((e.clipboardData || {}).files || [], function (f) { return /^image\//.test(f.type); });
                if (files.length) { e.preventDefault(); files.forEach(function (f) { upload(box, area, f); }); }
            });
            area.addEventListener('dragover', function (e) { e.preventDefault(); box.classList.add('is-dragging'); });
            area.addEventListener('dragleave', function () { box.classList.remove('is-dragging'); });
            area.addEventListener('drop', function (e) {
                box.classList.remove('is-dragging');
                var files = Array.prototype.filter.call(e.dataTransfer.files || [], function (f) { return /^image\//.test(f.type); });
                if (files.length) { e.preventDefault(); files.forEach(function (f) { upload(box, area, f); }); }
            });
        }
    };

    var start = function () {
        document.querySelectorAll('.xb-compose').forEach(wire);
        document.querySelectorAll('.xb time.xb-when[datetime]').forEach(function (t) {
            var d = new Date(t.getAttribute('datetime'));
            if (!isNaN(d)) { t.title = t.textContent + ' UTC'; t.textContent = d.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }); }
        });
        document.addEventListener('click', function (e) {
            var q = e.target.closest('.xb [data-quote]');
            if (!q) return;
            var area = document.querySelector('#reply textarea');
            if (!area) return;
            var text = q.getAttribute('data-quote').split('\n').map(function (l) { return '> ' + l; }).join('\n');
            area.value += (area.value && !/\n$/.test(area.value) ? '\n\n' : '') + '> **' + q.getAttribute('data-quote-name') + '** wrote:\n' + text + '\n\n';
            area.focus();
            area.scrollIntoView({ block: 'center' });
        });
        document.addEventListener('submit', function (e) {
            var form = e.target, message = form.getAttribute('data-confirm') || (e.submitter && e.submitter.getAttribute('data-confirm'));
            if (form.closest('.xb') && message && !window.confirm(message)) e.preventDefault();
        });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
