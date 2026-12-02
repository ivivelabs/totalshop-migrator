/* TotalShop Migrator: runs the steps one after another, batch by batch, from the browser. */
(function () {
    'use strict';

    var $ = function (sel) { return document.querySelector(sel); };
    var paused = false;
    var running = false;

    function post(action, data) {
        var body = new FormData();
        body.append('action', 'tsm_' + action);
        body.append('nonce', TSM.nonce);
        Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });

        return fetch(TSM.ajax, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) {
                return r.json().catch(function () {
                    throw new Error('WordPress returned an unexpected answer (HTTP ' + r.status + '). The server may have timed out.');
                });
            })
            .then(function (json) {
                if (!json || !json.success) {
                    throw new Error((json && json.data && json.data.message) || 'Request failed.');
                }
                return json.data;
            });
    }

    function sleep(ms) { return new Promise(function (resolve) { setTimeout(resolve, ms); }); }

    function row(entity) { return document.querySelector('.tsm-progress tr[data-entity="' + entity + '"]'); }

    function setProgress(entity, done, total, text) {
        var tr = row(entity);
        var pct = total ? Math.round(done / total * 100) : 100;
        tr.querySelector('.tsm-bar span').style.width = pct + '%';
        tr.querySelector('.tsm-step-text').textContent = text;
    }

    function status(text, kind) {
        var el = $('#tsm-status');
        el.textContent = text;
        el.className = 'tsm-inline' + (kind ? ' tsm-' + kind : '');
    }

    function live(text, kind) {
        var box = $('#tsm-live');
        box.hidden = false;
        var line = document.createElement('div');
        line.className = kind ? 'tsm-' + kind : '';
        line.textContent = new Date().toLocaleTimeString() + '  ' + text;
        box.prepend(line);
        while (box.childNodes.length > 300) { box.removeChild(box.lastChild); }
    }

    function setRunning(on) {
        running = on;
        $('#tsm-start').disabled = on;
        $('#tsm-retry').disabled = on;
        $('#tsm-check').disabled = on;
        $('#tsm-pause').disabled = !on;
    }

    async function runStep(entity, mode) {
        var label = TSM.labels[entity];
        var prep = await post('prepare', { entity: entity, mode: mode });
        var total = prep.total;
        var offset = 0;
        var counts = { imported: 0, failed: 0, skipped: 0 };
        var attempt = 0;
        var maxSize = TSM.batchSizes[entity] || 10;
        var size = maxSize;

        setProgress(entity, 0, total, total ? '0 / ' + total : 'Nothing to send');
        live(label + ': ' + total + ' to send');

        while (offset < total) {
            if (paused) {
                setProgress(entity, offset, total, offset + ' / ' + total + ' (' + TSM.i18n.paused + ')');
                return false;
            }

            var res;
            try {
                // Only give up once a single record on its own keeps failing.
                res = await post('batch', { entity: entity, offset: offset, size: size, give_up: attempt >= 4 && size === 1 ? 1 : 0 });
            } catch (e) {
                res = { retry: true, error: e.message };
            }

            if (res.retry) {
                attempt++;
                // Usually a timeout: send fewer records at a time.
                size = Math.max(1, Math.floor(size / 2));
                var wait = Math.min(60, 5 * attempt);
                live(label + ': ' + res.error, 'warn');
                status(TSM.i18n.retrying.replace('%s', wait), 'warn');
                await sleep(wait * 1000);
                continue;
            }

            attempt = 0;
            size = Math.min(maxSize, size + 1);
            offset = res.next_offset;
            counts.imported += res.imported;
            counts.failed += res.failed;
            counts.skipped += res.skipped;
            (res.warnings || []).forEach(function (w) {
                live(label + ' #' + w.id + ': ' + w.message, 'warn');
            });
            (res.failures || []).forEach(function (f) {
                live(label + (f.id ? ' #' + f.id : '') + ' failed: ' + f.error, 'error');
            });

            var text = offset + ' / ' + total + ' · ' + counts.imported + ' ok' +
                (counts.failed ? ' · ' + counts.failed + ' failed' : '') +
                (counts.skipped ? ' · ' + counts.skipped + ' skipped' : '');
            setProgress(entity, offset, total, text);
            status(label + '…');
        }

        live(label + ': done (' + counts.imported + ' ok, ' + counts.failed + ' failed)', counts.failed ? 'warn' : 'ok');
        return true;
    }

    async function run(mode) {
        var entities = Array.prototype.slice.call(document.querySelectorAll('.tsm-entity:checked')).map(function (c) { return c.value; });
        // Always in the safe order, whatever order the boxes were ticked in.
        entities = TSM.entities.filter(function (e) { return entities.indexOf(e) !== -1; });
        if (!entities.length) { return; }
        if (mode === 'all' && !window.confirm(TSM.i18n.confirmAll)) { return; }

        paused = false;
        setRunning(true);
        try {
            for (var i = 0; i < entities.length; i++) {
                var finished = await runStep(entities[i], mode);
                if (!finished) { status(TSM.i18n.paused, 'warn'); return; }
            }
            status(TSM.i18n.done + '. Now press "Check now" below.', 'ok');
        } catch (e) {
            status(e.message, 'error');
            live(e.message, 'error');
        } finally {
            setRunning(false);
        }
    }

    async function check() {
        var el = $('#tsm-check-status');
        var problems = $('#tsm-problems');
        problems.innerHTML = '';
        $('#tsm-check').disabled = true;
        var allGood = true;

        try {
            for (var i = 0; i < TSM.entities.length; i++) {
                var entity = TSM.entities[i];
                el.textContent = 'Checking ' + TSM.labels[entity].toLowerCase() + '…';
                var r = await post('check', { entity: entity });
                var tr = document.querySelector('.tsm-check tr[data-entity="' + entity + '"]');
                tr.querySelector('.c-woo').textContent = r.woocommerce;
                tr.querySelector('.c-ok').textContent = r.ok;
                tr.querySelector('.c-failed').textContent = r.failed;
                tr.querySelector('.c-missing').textContent = r.missing;
                var complete = r.failed === 0 && r.missing === 0;
                allGood = allGood && complete;
                var result = tr.querySelector('.c-result');
                result.textContent = complete ? '✔ All there' : '✖ ' + (r.failed + r.missing) + ' not there';
                result.className = 'c-result ' + (complete ? 'tsm-ok' : 'tsm-error');

                if (r.problems.length) {
                    problems.appendChild(problemTable(entity, r));
                }
            }
            el.textContent = allGood ? 'Everything is in TotalShop.' : 'Some records are not in TotalShop. Fix the reasons below, then press "Retry failed & missing only".';
            el.className = 'tsm-inline ' + (allGood ? 'tsm-ok' : 'tsm-error');
        } catch (e) {
            el.textContent = e.message;
            el.className = 'tsm-inline tsm-error';
        } finally {
            $('#tsm-check').disabled = running;
        }
    }

    function problemTable(entity, r) {
        var wrap = document.createElement('div');
        var h = document.createElement('h3');
        var shown = r.problems.length;
        var total = r.failed + r.missing;
        h.textContent = TSM.labels[entity] + ' not in TotalShop (' + total + (shown < total ? ', first ' + shown + ' shown' : '') + ')';
        wrap.appendChild(h);

        var table = document.createElement('table');
        table.className = 'widefat striped';
        table.innerHTML = '<thead><tr><th>WooCommerce ID</th><th>Name</th><th>State</th><th>Reason</th></tr></thead>';
        var tbody = document.createElement('tbody');
        r.problems.forEach(function (p) {
            var tr = document.createElement('tr');
            [String(p.id), p.label, p.state === 'failed' ? 'Failed' : 'Missing', p.error || ''].forEach(function (v) {
                var td = document.createElement('td');
                td.textContent = v;
                tr.appendChild(td);
            });
            tbody.appendChild(tr);
        });
        table.appendChild(tbody);
        wrap.appendChild(table);
        return wrap;
    }

    document.addEventListener('DOMContentLoaded', function () {
        // Only shown while connected.
        if ($('#tsm-test')) $('#tsm-test').addEventListener('click', function () {
            var out = $('#tsm-test-result');
            out.textContent = 'Connecting…';
            out.className = 'tsm-inline';
            post('test').then(function (d) {
                var s = d.summary || {};
                var already = Object.keys(s).reduce(function (n, k) { return n + (s[k].imported || 0); }, 0);
                out.textContent = '✔ Connected to "' + d.store + '"' + (already ? ' (' + already + ' records already imported earlier)' : '');
                out.className = 'tsm-inline tsm-ok';
            }).catch(function (e) {
                out.textContent = '✖ ' + e.message;
                out.className = 'tsm-inline tsm-error';
            });
        });
        $('#tsm-start').addEventListener('click', function () { run('all'); });
        $('#tsm-retry').addEventListener('click', function () { run('retry'); });
        $('#tsm-pause').addEventListener('click', function () { paused = true; this.disabled = true; status('Pausing after this batch…', 'warn'); });
        $('#tsm-check').addEventListener('click', check);
        $('#tsm-clear-log').addEventListener('click', function () {
            if (window.confirm(TSM.i18n.confirmClear)) {
                post('clear_log').then(function () { window.location.reload(); });
            }
        });
        window.addEventListener('beforeunload', function (e) {
            if (running) { e.preventDefault(); e.returnValue = ''; }
        });
    });
})();
