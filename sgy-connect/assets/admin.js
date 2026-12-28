/* Surplus-GY Connect: the requests behind the Surplus-GY screens. Text from outside is only ever written as text. */
(function () {
    'use strict';
    var say = SGYConnect.say;
    var $ = function (selector, root) { return (root || document).querySelector(selector); };

    function ask(action, data) {
        var body = new FormData();
        body.append('action', 'sgy_connect_' + action);
        body.append('nonce', SGYConnect.nonce);
        Object.keys(data || {}).forEach(function (key) {
            if (key === 'mappings') {
                Object.keys(data.mappings).forEach(function (slug) { body.append('mappings[' + slug + ']', data.mappings[slug]); });
            } else {
                body.append(key, data[key]);
            }
        });
        return fetch(SGYConnect.url, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (r) { return r.json(); }, function () { throw new Error(say.offline); })
            .then(function (r) {
                if (!r || !r.success) { throw new Error((r && r.data && r.data.message) || say.offline); }
                return r.data || {};
            }, function (e) { throw e.message === say.offline ? e : new Error(say.offline); });
    }

    function tell(node, text, good) {
        if (!node) { return; }
        node.textContent = text;
        node.className = 'sgy-said' + (good === true ? ' is-good' : good === false ? ' is-bad' : '');
    }
    function fill(text) {
        var values = [].slice.call(arguments, 1);
        return text.replace(/%(?:(\d)\$)?s/g, function (_, n) { return values[n ? n - 1 : 0]; });
    }
    function make(tag, text, className) {
        var node = document.createElement(tag);
        if (text !== undefined && text !== null) { node.textContent = text; }
        if (className) { node.className = className; }
        return node;
    }

    // ── buttons that ask one thing ──────────────────────────────────────────
    document.querySelectorAll('[data-sgy]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (button.dataset.ask && !window.confirm(say[button.dataset.ask])) { return; }
            var out = $('.sgy-said', button.closest('section, form'));
            var data = {};
            if (button.dataset.sgy === 'mappings') {
                data.mappings = {};
                document.querySelectorAll('#sgy-mappings select').forEach(function (s) { data.mappings[s.dataset.slug] = s.value || 0; });
            }
            button.disabled = true;
            tell(out, '…');
            ask(button.dataset.sgy, data).then(function (r) {
                tell(out, r.message || say.saved, true);
                if (button.dataset.sgy === 'disconnect' || button.dataset.sgy === 'check_all') { location.reload(); }
            }).catch(function (e) { tell(out, e.message, false); }).then(function () { button.disabled = false; });
        });
    });

    // ── connecting ──────────────────────────────────────────────────────────
    var connect = $('#sgy-connect-form');
    if (connect) {
        connect.addEventListener('submit', function (e) {
            e.preventDefault();
            var out = $('.sgy-said', connect), button = $('button', connect);
            button.disabled = true;
            tell(out, say.connecting);
            ask('connect', { key: connect.key.value.trim(), secret: connect.secret.value.trim() }).then(function (r) {
                tell(out, r.message, true);
                setTimeout(function () { location.href = location.pathname + '?page=sgy-connect'; }, 1200);
            }).catch(function (e) { tell(out, e.message, false); button.disabled = false; });
        });
    }
    var vat = $('#sgy-vat');
    if (vat) {
        var rate = function () { $('.sgy-vat-rate').hidden = vat.value !== '1'; };
        vat.addEventListener('change', rate);
        rate();
    }

    /** Follow a job that runs in the background, from the moment the page opens. */
    function follow(box, name, parts) {
        var bar = $('progress', box), out = $('.sgy-said', box), timer = null;
        function show(job) {
            var running = job.status === 'running';
            bar.parentNode.hidden = !running;
            bar.max = job.total || 1;
            bar.value = job.done || 0;
            parts.start.hidden = running;
            parts.stop.hidden = !running;
            if (parts.resume) { parts.resume.hidden = job.status !== 'stopped'; }
            if (running) {
                tell(out, fill(say.progress, job.done || 0, job.total || '…'));
            } else if (job.status !== 'idle') {
                tell(out, (job.status === 'stopped' ? (job.message || say.stopped) + ' ' : '') + parts.end(job), job.status === 'done' && !job.failed);
            }
            clearTimeout(timer);
            if (running) { timer = setTimeout(look, 3000); }
        }
        function look() {
            ask(name + '_progress').then(function (job) { show(job); if (job.status !== 'running' && parts.after) { parts.after(job); } })
                .catch(function (e) { tell(out, e.message, false); timer = setTimeout(look, 15000); });
        }
        function press(button, action, confirmation) {
            if (!button) { return; }
            button.addEventListener('click', function () {
                if (confirmation && !window.confirm(confirmation)) { return; }
                button.disabled = true;
                ask(name + '_' + action).then(show).catch(function (e) { tell(out, e.message, false); }).then(function () { button.disabled = false; });
            });
        }
        press(parts.start, 'start', parts.confirm);
        press(parts.stop, 'stop');
        press(parts.resume, 'resume');
        show(JSON.parse(box.dataset.job));
    }

    var send = $('#sgy-send');
    if (send) {
        follow(send, 'send', {
            start: $('#sgy-send-start'), stop: $('#sgy-send-stop'), resume: $('#sgy-send-resume'),
            end: function (j) { return fill(say.sent, j.created || 0, j.updated_rows || 0, j.matched || 0, j.left_out || 0, j.failed || 0); },
            after: function (j) { if (j.left_out || j.failed || j.created) { location.reload(); } }
        });
    }

    // ── bringing products in ────────────────────────────────────────────────
    var box = $('#sgy-import');
    if (!box) { return; }
    var grid = $('#sgy-grid'), pager = $('#sgy-pager'), form = $('#sgy-filters'), chosen = $('#sgy-chosen'), page = 1, listed = false;

    follow(box, 'all', {
        start: $('#sgy-all-start'), stop: $('#sgy-all-stop'), confirm: say.bringAll,
        end: function (j) {
            var notes = $('#sgy-notes');
            notes.textContent = '';
            (j.notes || []).forEach(function (n) { notes.appendChild(make('li', n)); });
            return fill(say.brought, j.created || 0, j.matched || 0, j.skipped || 0, j.failed || 0);
        },
        after: function () { load(); }
    });

    function price(row) {
        var converted = row.store_currency && row.price_converted !== null && row.price_converted !== undefined;
        return converted ? row.store_currency + ' ' + row.price_converted : 'GYD ' + Number(row.price || 0).toLocaleString();
    }
    function card(row) {
        var article = make('article'), button, out;
        article.row = row;
        if (!row.from_here) {
            var tick = make('input');
            tick.type = 'checkbox';
            tick.setAttribute('aria-label', fill(say.choose, row.title));
            tick.addEventListener('change', count);
            article.appendChild(tick);
        }
        var picture = row.images && row.images[0] ? make('img') : make('div', null, 'sgy-blank');
        if (picture.tagName === 'IMG') { picture.src = row.images[0]; picture.alt = ''; picture.loading = 'lazy'; }
        article.appendChild(picture);
        article.appendChild(make('h3', row.title));
        article.appendChild(make('p', price(row), 'sgy-price'));
        article.appendChild(make('p', (row.category_title ? row.category_title + ', ' : '') + (row.stock >= 999990 ? say.always : fill(say.stock, row.stock))));
        var foot = make('footer');
        if (row.from_here) {
            foot.appendChild(make('span', say.here, 'sgy-tag sgy-good'));
        } else {
            button = make('button', row.here ? say.again : say.bring, 'button');
            button.type = 'button';
            button.addEventListener('click', function () { bring(article); });
            foot.appendChild(button);
        }
        out = make('p', '', 'sgy-said');
        out.style.margin = '8px 0 0';
        foot.appendChild(out);
        article.appendChild(foot);
        return article;
    }
    function count() {
        var n = grid.querySelectorAll('input:checked').length;
        chosen.disabled = !n;
        if (n) { chosen.textContent = fill(say.chosen, n); }
    }
    function bring(article) {
        var out = $('.sgy-said', article), button = $('button', article);
        button.disabled = true;
        tell(out, say.busy);
        return ask('bring_in', { row: JSON.stringify(article.row) }).then(function (r) {
            tell(out, r.message || say.done, !r.message);
            var tick = $('input', article);
            if (tick) { tick.checked = false; count(); }
        }).catch(function (e) { tell(out, e.message, false); }).then(function () { button.disabled = false; });
    }
    chosen.addEventListener('click', function () {
        var list = [].slice.call(grid.querySelectorAll('input:checked')).map(function (t) { return t.closest('article'); });
        chosen.disabled = true;
        list.reduce(function (before, one) { return before.then(function () { return bring(one); }); }, Promise.resolve()).then(count);
    });
    function load() {
        grid.setAttribute('aria-busy', 'true');
        ask('fetch', { page: page, search: form.search.value, category: form.category.value, sort: form.sort.value }).then(function (d) {
            if (!listed && d.categories) {
                d.categories.forEach(function (c) { var o = make('option', c.name + ' (' + c.count + ')'); o.value = c.id; form.category.appendChild(o); });
                listed = true;
            }
            grid.textContent = '';
            (d.products || []).forEach(function (row) { grid.appendChild(card(row)); });
            if (!d.products || !d.products.length) { grid.appendChild(make('p', say.none)); }
            pager.textContent = '';
            if (d.last_page > 1) {
                [[say.previous, -1], [null, 0], [say.next, 1]].forEach(function (b) {
                    if (!b[1]) { pager.appendChild(make('span', fill(say.page, d.page, d.last_page))); return; }
                    var button = make('button', b[0], 'button');
                    button.type = 'button';
                    button.disabled = d.page + b[1] < 1 || d.page + b[1] > d.last_page;
                    button.addEventListener('click', function () { page = d.page + b[1]; load(); form.scrollIntoView(); });
                    pager.appendChild(button);
                });
            }
            count();
        }).catch(function (e) { grid.textContent = ''; var p = make('p'); tell(p, e.message, false); grid.appendChild(p); }).then(function () { grid.setAttribute('aria-busy', 'false'); });
    }
    form.addEventListener('submit', function (e) { e.preventDefault(); page = 1; load(); });
    [form.category, form.sort].forEach(function (s) { s.addEventListener('change', function () { page = 1; load(); }); });
    load();
})();
