/*
 * Mobilize Pulse for WordPress: settings page behaviour and the dashboard widgets.
 * No libraries. Everything from the server is written with textContent / SVG attributes, never as HTML.
 */
(function () {
    'use strict';

    var cfg = window.mobilizePulse || {};
    var t = cfg.i18n || {};
    var SVG = 'http://www.w3.org/2000/svg';

    function $(sel, root) { return (root || document).querySelector(sel); }
    function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }
    function svg(tag, attrs) {
        var n = document.createElementNS(SVG, tag);
        Object.keys(attrs || {}).forEach(function (k) { n.setAttribute(k, attrs[k]); });
        return n;
    }
    function post(data) {
        var body = new FormData();
        Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
        return fetch(cfg.ajaxUrl || window.ajaxurl, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json(); });
    }

    /* ------------------------------------------------------------------ settings page */

    function settingsPage() {
        var toggle = $('#mp-server-key-toggle'), field = $('#mp-server-key');
        if (toggle && field) {
            toggle.addEventListener('click', function () {
                var show = field.type === 'password';
                field.type = show ? 'text' : 'password';
                toggle.textContent = show ? toggle.getAttribute('data-hide') : toggle.getAttribute('data-show');
            });
        }
        $all('[data-mp-confirm]').forEach(function (a) {
            a.addEventListener('click', function (e) { if (!window.confirm(a.getAttribute('data-mp-confirm'))) e.preventDefault(); });
        });
        var b = $('#mp-test'), out = $('#mp-test-result');
        if (b && out) {
            b.addEventListener('click', function () {
                b.disabled = true;
                out.className = 'mp-test-result';
                out.textContent = b.getAttribute('data-checking');
                post({ action: 'mobilize_pulse_test', nonce: b.getAttribute('data-nonce') }).then(function (r) {
                    out.textContent = (r && r.data && r.data.message) || b.getAttribute('data-failed');
                    out.className = 'mp-test-result ' + (r && r.success ? 'is-ok' : 'is-error');
                }).catch(function () {
                    out.textContent = b.getAttribute('data-failed');
                    out.className = 'mp-test-result is-error';
                }).then(function () { b.disabled = false; });
            });
        }
    }

    /* ------------------------------------------------------------------ formatting */

    var locale = cfg.locale || undefined;
    function nf(opts) { try { return new Intl.NumberFormat(locale, opts); } catch (e) { return new Intl.NumberFormat(undefined, opts); } }
    var whole = nf({ maximumFractionDigits: 0 });
    var compact = nf({ notation: 'compact', maximumFractionDigits: 1 });
    var pct = nf({ maximumFractionDigits: 1, minimumFractionDigits: 0 });

    function num(n) { return n >= 100000 ? compact.format(n) : whole.format(n); }
    function axisNum(n) { return n >= 10000 ? compact.format(n) : whole.format(n); }
    function duration(secs) {
        secs = Math.max(0, Math.round(secs || 0));
        var m = Math.floor(secs / 60), s = secs % 60;
        return m > 0 ? m + 'm ' + (s < 10 ? '0' : '') + s + 's' : s + 's';
    }
    function parseDay(d) { var p = d.split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); }
    function dayLabel(d, long) {
        try { return parseDay(d).toLocaleDateString(locale, long ? { weekday: 'short', month: 'short', day: 'numeric' } : { month: 'short', day: 'numeric' }); }
        catch (e) { return d; }
    }
    function change(cur, prev) {
        if (prev === null || prev === undefined || prev <= 0) return null;
        return (cur - prev) / prev * 100;
    }
    function fmt(s, v) { return String(s || '').replace('%s', v).replace('%1$s', v); }

    /* ------------------------------------------------------------------ widgets */

    var latest = {};        // last good answer per range
    var loading = {};       // one shared request per range (both widgets use 30d)

    function load(refresh, range) {
        range = range || '30d';
        if (loading[range] && !refresh) return loading[range];
        var data = { action: 'mobilize_pulse_stats', nonce: cfg.statsNonce || '', range: range };
        if (refresh) data.refresh = '1';
        loading[range] = post(data).then(function (r) {
            if (r && r.success && r.data && r.data.stats) { latest[range] = r.data; return { ok: true, data: r.data }; }
            return { ok: false, error: (r && r.data) || {} };
        }).catch(function () { return { ok: false, error: { message: t.failed } }; });
        return loading[range];
    }
    function stats30() { return latest['30d']; }

    function showMessage(box, error, isError) {
        var m = $('[data-mp-message]', box);
        if (!m) return;
        m.textContent = '';
        m.className = 'mp-message' + (isError ? ' is-error' : '');
        m.appendChild(el('div', '', error.message || t.failed));
        if (error.connect) {
            var a = el('a', 'mp-btn mp-btn--primary mp-btn--sm', t.reconnect);
            a.href = error.connect;
            m.appendChild(a);
        }
        m.hidden = false;
    }

    function setUpdated(box, fetched) {
        var u = $('[data-mp-updated]', box);
        if (!u || !fetched) return;
        var mins = Math.round((Date.now() / 1000 - fetched) / 60);
        u.textContent = mins < 1 ? t.justNow : fmt(t.updated, mins + ' min');
    }

    function setDashboardLink(box, url) {
        var a = $('[data-mp-dashboard]', box);
        if (a && url && /^https:\/\//.test(url)) a.href = url;
    }

    /* ---- traffic widget */

    var vsText = fmt(t.vsPrevious, 30);
    function kpiTile(label, value, cur, prev, invert) {
        var tile = el('div', 'mp-kpi');
        tile.appendChild(el('span', 'mp-kpi-label', label));
        tile.appendChild(el('span', 'mp-kpi-value', value));
        var c = change(cur, prev), delta;
        if (c === null) {
            delta = el('span', 'mp-delta is-none', t.noPrevious);
        } else {
            var up = c > 0.05, down = c < -0.05;
            var good = invert ? down : up, bad = invert ? up : down;
            delta = el('span', 'mp-delta ' + (good ? 'is-up' : bad ? 'is-down' : 'is-flat'));
            delta.appendChild(el('span', 'mp-delta-arrow', up ? '▲' : down ? '▼' : '•'));
            delta.appendChild(document.createTextNode(pct.format(Math.abs(c)) + '%'));
            delta.title = vsText;
            delta.setAttribute('aria-label', (up ? '+' : down ? '−' : '') + pct.format(Math.abs(c)) + '% ' + vsText);
        }
        tile.appendChild(delta);
        return tile;
    }

    function renderKpis(box, s, six) {
        var k = $('[data-mp-kpis]', box), c = s.current, p = s.previous || {};
        var has = !!s.previous;
        vsText = fmt(t.vsPrevious, s.days || 30);
        k.textContent = '';
        k.appendChild(kpiTile(t.visitors, num(c.visitors), c.visitors, has ? p.visitors : null));
        k.appendChild(kpiTile(t.visits, num(c.visits), c.visits, has ? p.visits : null));
        k.appendChild(kpiTile(t.pageviews, num(c.pageviews), c.pageviews, has ? p.pageviews : null));
        var hasLeads = c.leads !== null && c.leads !== undefined;
        if (hasLeads) k.appendChild(kpiTile(t.leads, num(c.leads), c.leads, has && p.leads !== null ? p.leads : null));
        if (six) {
            k.appendChild(kpiTile(t.bounceRate, pct.format(c.bounceRate) + '%', c.bounceRate, has ? p.bounceRate : null, true));
            k.appendChild(kpiTile(t.avgVisit, duration(c.avgVisitSeconds), c.avgVisitSeconds, has ? p.avgVisitSeconds : null));
        } else if (!hasLeads) {
            k.appendChild(kpiTile(t.avgVisit, duration(c.avgVisitSeconds), c.avgVisitSeconds, has ? p.avgVisitSeconds : null));
        }
    }

    function niceMax(v) {
        if (v <= 4) return 4;
        var exp = Math.pow(10, Math.floor(Math.log10(v))), f = v / exp;
        var steps = [1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10], n = 10;
        for (var i = 0; i < steps.length; i++) { if (f <= steps[i]) { n = steps[i]; break; } }
        return n * exp;
    }

    function smoothPath(pts) {
        if (!pts.length) return '';
        var d = 'M' + pts[0][0].toFixed(1) + ',' + pts[0][1].toFixed(1);
        for (var i = 1; i < pts.length; i++) {
            var p0 = pts[i - 1], p1 = pts[i], mx = (p0[0] + p1[0]) / 2;
            d += ' C' + mx.toFixed(1) + ',' + p0[1].toFixed(1) + ' ' + mx.toFixed(1) + ',' + p1[1].toFixed(1) + ' ' + p1[0].toFixed(1) + ',' + p1[1].toFixed(1);
        }
        return d;
    }

    function renderChart(box, s, metric, animate) {
        var holder = $('[data-mp-chart]', box);
        var days = s.trend || [];
        var prevDays = s.previousTrend || [];
        holder.textContent = '';
        if (!days.length) return;

        var W = Math.max(240, holder.clientWidth || 480), H = holder.clientHeight || 168;
        var padL = 36, padR = 10, padT = 10, padB = 22;
        var cur = days.map(function (d) { return d[metric] || 0; });
        var prev = days.map(function (_, i) { return prevDays[i] ? (prevDays[i][metric] || 0) : null; });
        var max = niceMax(Math.max.apply(null, cur.concat(prev.filter(function (v) { return v !== null; })).concat([1])));
        var x = function (i) { return padL + (days.length === 1 ? (W - padL - padR) / 2 : i * (W - padL - padR) / (days.length - 1)); };
        var y = function (v) { return padT + (H - padT - padB) * (1 - v / max); };

        var name = metric === 'pageviews' ? t.pageviews : metric === 'visits' ? t.visits : t.visitors;
        var label = String(t.chartLabel || '').replace('%1$s', name.toLowerCase());
        var root = svg('svg', { viewBox: '0 0 ' + W + ' ' + H, width: W, height: H, role: 'img', 'aria-label': label, tabindex: '0', focusable: 'true' });
        var defs = svg('defs');
        var grad = svg('linearGradient', { id: 'mp-area-fill', x1: '0', y1: '0', x2: '0', y2: '1' });
        grad.appendChild(svg('stop', { offset: '0%', 'stop-color': '#7b61f2', 'stop-opacity': '0.28' }));
        grad.appendChild(svg('stop', { offset: '100%', 'stop-color': '#7b61f2', 'stop-opacity': '0' }));
        defs.appendChild(grad);
        root.appendChild(defs);

        [0, 0.5, 1].forEach(function (f) {
            var v = max * f, yy = Math.round(y(v)) + 0.5;
            root.appendChild(svg('line', { 'class': 'mp-grid-line', x1: padL, x2: W - padR, y1: yy, y2: yy }));
            var tx = svg('text', { 'class': 'mp-axis', x: padL - 8, y: yy + 3.5, 'text-anchor': 'end' });
            tx.textContent = axisNum(v);
            root.appendChild(tx);
        });
        var ticks = W > 640 ? [0, Math.round((days.length - 1) / 4), Math.round((days.length - 1) / 2), Math.round(3 * (days.length - 1) / 4), days.length - 1] : [0, Math.floor((days.length - 1) / 2), days.length - 1];
        ticks.forEach(function (i, n) {
            var tx = svg('text', { 'class': 'mp-axis', x: x(i), y: H - 5, 'text-anchor': n === 0 ? 'start' : n === ticks.length - 1 ? 'end' : 'middle' });
            tx.textContent = dayLabel(days[i].date);
            root.appendChild(tx);
        });

        var pts = cur.map(function (v, i) { return [x(i), y(v)]; });
        var prevPts = [];
        prev.forEach(function (v, i) { if (v !== null) prevPts.push([x(i), y(v)]); });
        var line = smoothPath(pts);
        var area = line + ' L' + x(days.length - 1).toFixed(1) + ',' + y(0).toFixed(1) + ' L' + x(0).toFixed(1) + ',' + y(0).toFixed(1) + ' Z';

        if (prevPts.length > 1) root.appendChild(svg('path', { 'class': 'mp-line-prev', d: smoothPath(prevPts) }));
        root.appendChild(svg('path', { 'class': 'mp-area' + (animate ? ' mp-draw' : ''), d: area }));
        var path = svg('path', { 'class': 'mp-line', d: line });
        root.appendChild(path);
        var last = pts[pts.length - 1];
        root.appendChild(svg('circle', { 'class': 'mp-end-dot', cx: last[0], cy: last[1], r: 3.75 }));

        var hoverLine = svg('line', { 'class': 'mp-hover-line', y1: padT, y2: H - padB, visibility: 'hidden' });
        var hoverPrev = svg('circle', { 'class': 'mp-hover-dot-prev', r: 3.25, visibility: 'hidden' });
        var hoverDot = svg('circle', { 'class': 'mp-hover-dot', r: 4.25, visibility: 'hidden' });
        root.appendChild(hoverLine); root.appendChild(hoverPrev); root.appendChild(hoverDot);
        var hit = svg('rect', { x: padL, y: 0, width: Math.max(1, W - padL - padR), height: H, fill: 'transparent' });
        root.appendChild(hit);
        holder.appendChild(root);

        if (animate && path.getTotalLength) {
            var len = Math.ceil(path.getTotalLength());
            path.style.strokeDasharray = len;
            path.style.setProperty('--mp-len', len);
            path.setAttribute('class', 'mp-line mp-draw');
            path.addEventListener('animationend', function () { path.style.strokeDasharray = ''; }, { once: true });
        }

        var tip = el('div', 'mp-tooltip');
        tip.setAttribute('aria-hidden', 'true');
        holder.appendChild(tip);
        var current = -1;

        function show(i) {
            if (i < 0 || i >= days.length) return;
            current = i;
            var px = x(i), py = y(cur[i]);
            hoverLine.setAttribute('x1', px); hoverLine.setAttribute('x2', px); hoverLine.setAttribute('visibility', 'visible');
            hoverDot.setAttribute('cx', px); hoverDot.setAttribute('cy', py); hoverDot.setAttribute('visibility', 'visible');
            if (prev[i] !== null) {
                hoverPrev.setAttribute('cx', px); hoverPrev.setAttribute('cy', y(prev[i])); hoverPrev.setAttribute('visibility', 'visible');
            } else {
                hoverPrev.setAttribute('visibility', 'hidden');
            }
            tip.textContent = '';
            tip.appendChild(el('strong', '', dayLabel(days[i].date, true)));
            var r1 = el('div', 'mp-tt-row'), l1 = el('span'); l1.appendChild(el('i')); l1.appendChild(document.createTextNode(name));
            r1.appendChild(l1); r1.appendChild(el('b', '', whole.format(cur[i]))); tip.appendChild(r1);
            if (prev[i] !== null && prevDays[i]) {
                var r2 = el('div', 'mp-tt-row is-prev'), l2 = el('span'); l2.appendChild(el('i')); l2.appendChild(document.createTextNode(t.previousShort + ' · ' + dayLabel(prevDays[i].date)));
                r2.appendChild(l2); r2.appendChild(el('b', '', whole.format(prev[i]))); tip.appendChild(r2);
            }
            var scale = holder.clientWidth / W;
            var left = Math.min(Math.max(px * scale, 70), holder.clientWidth - 70);
            tip.style.left = left + 'px';
            tip.style.top = Math.max(0, py * (holder.clientHeight / H) - 64) + 'px';
            tip.classList.add('is-on');
            root.setAttribute('aria-label', label + '. ' + dayLabel(days[i].date, true) + ': ' + whole.format(cur[i]) + ' ' + name.toLowerCase());
        }
        function hide() {
            current = -1;
            [hoverLine, hoverDot, hoverPrev].forEach(function (n) { n.setAttribute('visibility', 'hidden'); });
            tip.classList.remove('is-on');
            root.setAttribute('aria-label', label);
        }
        function indexAt(clientX) {
            var r = root.getBoundingClientRect();
            var vx = (clientX - r.left) * (W / r.width);
            var step = (W - padL - padR) / Math.max(1, days.length - 1);
            return Math.max(0, Math.min(days.length - 1, Math.round((vx - padL) / step)));
        }
        hit.addEventListener('mousemove', function (e) { show(indexAt(e.clientX)); });
        hit.addEventListener('mouseleave', hide);
        hit.addEventListener('touchstart', function (e) { if (e.touches[0]) show(indexAt(e.touches[0].clientX)); }, { passive: true });
        hit.addEventListener('touchmove', function (e) { if (e.touches[0]) show(indexAt(e.touches[0].clientX)); }, { passive: true });
        root.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
                e.preventDefault();
                show(current < 0 ? days.length - 1 : current + (e.key === 'ArrowRight' ? 1 : -1));
            } else if (e.key === 'Escape') { hide(); }
        });
        root.addEventListener('blur', hide);
    }

    function trafficWidget(box) {
        var metric = 'visitors';
        var tabs = $all('[data-mp-metric]', box);
        tabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                metric = tab.getAttribute('data-mp-metric');
                tabs.forEach(function (o) { o.setAttribute('aria-selected', o === tab ? 'true' : 'false'); });
                if (stats30()) renderChart(box, stats30().stats, metric, false);
            });
        });

        function paint(res, animate) {
            box.setAttribute('aria-busy', 'false');
            if (!res.ok) {
                $('[data-mp-kpis]', box).hidden = true;
                $('.mp-chart-card', box).hidden = true;
                showMessage(box, res.error, true);
                return;
            }
            var s = res.data.stats;
            $('[data-mp-message]', box).hidden = true;
            $('[data-mp-kpis]', box).hidden = false;
            $('.mp-chart-card', box).hidden = false;
            if (s.property) $('[data-mp-property]', box).textContent = s.property;
            renderKpis(box, s);
            renderChart(box, s, metric, animate);
            var live = $('[data-mp-live]', box);
            if (s.liveNow && s.liveNow > 0) {
                $('[data-mp-live-text]', box).textContent = s.liveNow === 1 ? t.liveOne : fmt(t.liveMany, whole.format(s.liveNow));
                live.hidden = false;
            } else {
                live.hidden = true;
            }
            if (!s.current.visits && !s.current.pageviews) showMessage(box, { message: t.noData }, false);
            setUpdated(box, res.data.fetched);
            setDashboardLink(box, s.dashboardUrl);
        }

        load(false).then(function (r) { paint(r, true); });
        wireRefresh(box, function (r) { paint(r, false); });

        if (window.ResizeObserver) {
            var lastW = 0, holder = $('[data-mp-chart]', box);
            new ResizeObserver(function () {
                var w = holder.clientWidth;
                if (stats30() && Math.abs(w - lastW) > 4) { lastW = w; renderChart(box, stats30().stats, metric, false); }
            }).observe(holder);
        }
    }

    /* ---- lists (widget and Overview) */

    function renderRows(list, data, kind) {
        list.textContent = '';
        if (!data || !data.length) {
            var empty = el('li', 'mp-row mp-row--empty');
            empty.appendChild(el('span', 'mp-row-detail', t.noRows));
            list.appendChild(empty);
            return;
        }
        var max = Math.max.apply(null, data.map(function (r) { return r.value; }).concat([1]));
        data.forEach(function (r, i) {
            var li = el('li', 'mp-row');
            li.style.animationDelay = (i * 0.04) + 's';
            var bar = el('span', 'mp-row-bar');
            bar.style.width = Math.max(4, Math.round(r.value / max * 100)) + '%';
            bar.style.animationDelay = (i * 0.05) + 's';
            li.appendChild(bar);
            var main = el('span', 'mp-row-main');
            var labelText = r.label || (kind === 'pages' ? '/' : kind === 'sources' ? t.direct : '—');
            var lab = el('span', 'mp-row-label', labelText);
            lab.title = labelText;
            main.appendChild(lab);
            if (r.detail && r.detail !== labelText) { // "Direct" source: no second "Direct" under it
                var det = el('span', 'mp-row-detail', r.detail);
                det.title = r.detail;
                main.appendChild(det);
            }
            li.appendChild(main);
            li.appendChild(el('span', 'mp-row-value', num(r.value)));
            list.appendChild(li);
        });
    }

    /* ---- Pulse › Overview page */

    function overviewPage(box) {
        var metric = 'visitors', range = '30d';
        var tabs = $all('[data-mp-metric]', box);
        tabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                metric = tab.getAttribute('data-mp-metric');
                tabs.forEach(function (o) { o.setAttribute('aria-selected', o === tab ? 'true' : 'false'); });
                if (latest[range]) renderChart(box, latest[range].stats, metric, false);
            });
        });

        function paint(res, animate) {
            box.setAttribute('aria-busy', 'false');
            var parts = ['[data-mp-kpis]', '.mp-chart-card', '.mp-lists'];
            if (!res.ok) {
                parts.forEach(function (sel) { $(sel, box).hidden = true; });
                showMessage(box, res.error, true);
                return;
            }
            var s = res.data.stats;
            parts.forEach(function (sel) { $(sel, box).hidden = false; });
            $('[data-mp-message]', box).hidden = true;
            if (s.property) $('[data-mp-property]', box).textContent = s.property;
            $('[data-mp-range-label]', box).textContent = s.range || fmt(t.lastDays, s.days);
            $('[data-mp-legend-cur]', box).textContent = fmt(t.lastDays, s.days);
            $('[data-mp-legend-prev]', box).textContent = fmt(t.daysBefore, s.days);
            renderKpis(box, s, true);
            renderChart(box, s, metric, animate);
            $all('[data-mp-list-key]', box).forEach(function (list) {
                var key = list.getAttribute('data-mp-list-key');
                renderRows(list, s[key] || [], key === 'topPages' ? 'pages' : key === 'topSources' ? 'sources' : 'other');
            });
            var live = $('[data-mp-live]', box);
            if (s.liveNow && s.liveNow > 0) {
                $('[data-mp-live-text]', box).textContent = s.liveNow === 1 ? t.liveOne : fmt(t.liveMany, whole.format(s.liveNow));
                live.hidden = false;
            } else {
                live.hidden = true;
            }
            if (!s.current.visits && !s.current.pageviews) showMessage(box, { message: t.noData }, false);
            setUpdated(box, res.data.fetched);
            $all('[data-mp-dashboard]').forEach(function (a) { if (s.dashboardUrl && /^https:\/\//.test(s.dashboardUrl)) a.href = s.dashboardUrl; });
        }

        function go(refresh, animate) {
            box.setAttribute('aria-busy', 'true');
            box.classList.add('is-loading');
            return load(refresh, range).then(function (r) { box.classList.remove('is-loading'); paint(r, animate); });
        }

        $all('[data-mp-range]', box).forEach(function (input) {
            input.addEventListener('change', function () {
                if (!input.checked) return;
                range = input.value;
                box.setAttribute('data-mp-range-value', range);
                go(false, true);
            });
        });
        var refresh = $('[data-mp-refresh]', box);
        if (refresh) {
            refresh.addEventListener('click', function () {
                refresh.classList.add('is-spinning'); refresh.disabled = true;
                go(true, false).then(function () { refresh.classList.remove('is-spinning'); refresh.disabled = false; });
            });
        }
        go(false, true);

        if (window.ResizeObserver) {
            var lastW = 0, holder = $('[data-mp-chart]', box);
            new ResizeObserver(function () {
                var w = holder.clientWidth;
                if (latest[range] && Math.abs(w - lastW) > 4) { lastW = w; renderChart(box, latest[range].stats, metric, false); }
            }).observe(holder);
        }
    }

    /* ---- top pages / sources widget */

    function topWidget(box) {
        var which = 'pages';
        var buttons = $all('[data-mp-list]', box);
        buttons.forEach(function (b) {
            b.addEventListener('click', function () {
                which = b.getAttribute('data-mp-list');
                buttons.forEach(function (o) { o.setAttribute('aria-selected', o === b ? 'true' : 'false'); });
                if (stats30()) rows(stats30().stats);
            });
        });

        function rows(s) {
            renderRows($('[data-mp-rows]', box), (which === 'pages' ? s.topPages : s.topSources).slice(0, 5), which === 'pages' ? 'pages' : 'sources');
        }

        function paint(res) {
            box.setAttribute('aria-busy', 'false');
            if (!res.ok) {
                $('[data-mp-rows]', box).hidden = true;
                $('.mp-segmented', box).hidden = true;
                showMessage(box, res.error, true);
                return;
            }
            $('[data-mp-rows]', box).hidden = false;
            $('.mp-segmented', box).hidden = false;
            $('[data-mp-message]', box).hidden = true;
            rows(res.data.stats);
            setUpdated(box, res.data.fetched);
            setDashboardLink(box, res.data.stats.dashboardUrl);
        }

        load(false).then(paint);
        wireRefresh(box, paint);
    }

    var refreshers = [];
    function wireRefresh(box, paint) {
        refreshers.push(paint);
        var b = $('[data-mp-refresh]', box);
        if (!b) return;
        b.addEventListener('click', function () {
            $all('[data-mp-refresh]').forEach(function (x) { x.classList.add('is-spinning'); x.disabled = true; });
            load(true).then(function (r) {
                refreshers.forEach(function (p) { p(r); });
                $all('[data-mp-refresh]').forEach(function (x) { x.classList.remove('is-spinning'); x.disabled = false; });
            });
        });
    }

    function init() {
        settingsPage();
        var traffic = $('[data-mp-widget="traffic"]'), top = $('[data-mp-widget="top"]');
        if (traffic) trafficWidget(traffic);
        if (top) topWidget(top);
        var overview = $('[data-mp-overview]');
        if (overview) overviewPage(overview);
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
