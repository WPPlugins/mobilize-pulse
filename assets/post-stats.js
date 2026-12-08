/*
 * Mobilize Pulse page numbers (plugin 1.1): fills the "Views (30 days)" list column, the block editor's
 * "Mobilize Pulse" panel and Pulse › Overview's "Pages losing visits" card from one cached admin-ajax call.
 * No markup from the answer is ever inserted as HTML: every value goes in as text.
 */
(function () {
    'use strict';
    var cfg = window.mobilizePulsePages;
    if (!cfg) {
        return;
    }
    var t = cfg.i18n || {};
    var nf;
    try { nf = new Intl.NumberFormat(cfg.locale || undefined); } catch (e) { nf = new Intl.NumberFormat(); }
    var n = function (v) { return nf.format(v || 0); };
    var fmt = function (s) { var a = arguments; var i = 0; return String(s).replace(/%(\d+\$)?s/g, function () { i++; return a[i]; }).replace('%%', '%'); };

    var promise = null;
    function load() {
        if (!promise) {
            var body = new URLSearchParams();
            body.set('action', 'mobilize_pulse_pages');
            body.set('nonce', cfg.nonce);
            promise = fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    if (!j || !j.success) { throw new Error((j && j.data && j.data.message) || t.failed); }
                    return j.data;
                });
        }
        return promise;
    }

    /** Same rules as the server's path_of / UrlSanitizer.NormalizePath. */
    function pathOf(url) {
        var p;
        try { p = new URL(url, location.origin).pathname; } catch (e) { return ''; }
        try { p = decodeURIComponent(p); } catch (e) { /* keep encoded */ }
        p = p.toLowerCase();
        if (p.length > 1) { p = p.replace(/\/+$/, ''); }
        return p || '/';
    }

    /** [pageviews, visitors, entries] for a path, or null when it isn't in the list. */
    function row(data, path) {
        return Object.prototype.hasOwnProperty.call(data.pages, path) ? data.pages[path] : null;
    }

    function viewsText(data, path) {
        var r = row(data, path);
        if (r) { return n(r[0]); }
        return data.floor > 0 ? fmt(t.under, n(data.floor)) : '0';
    }

    // ---------------------------------------------------------------- list column
    function fillColumn() {
        var cells = document.querySelectorAll('.mp-views[data-mp-path]');
        if (!cells.length) { return; }
        load().then(function (data) {
            cells.forEach(function (el) {
                var path = el.getAttribute('data-mp-path');
                var r = row(data, path);
                el.textContent = viewsText(data, path);
                el.classList.toggle('mp-views--zero', !r);
                if (r) {
                    el.title = n(r[1]) + ' ' + t.visitors.toLowerCase() + ' · ' + n(r[2]) + ' ' + t.entries.toLowerCase();
                }
            });
        }).catch(function (err) {
            cells.forEach(function (el) { el.textContent = '—'; el.title = err.message || t.failed; });
        });
    }

    // ---------------------------------------------------------------- Overview: pages losing visits
    function fillLosing() {
        var list = document.querySelector('[data-mp-losing]');
        if (!list) { return; }
        function done() { list.setAttribute('aria-busy', 'false'); while (list.firstChild) { list.removeChild(list.firstChild); } }
        load().then(function (data) {
            done();
            if (!data.losing.length) {
                var empty = document.createElement('li');
                empty.className = 'mp-row mp-row--empty';
                empty.textContent = t.noLosing;
                list.appendChild(empty);
                return;
            }
            data.losing.forEach(function (l) {
                var li = document.createElement('li');
                li.className = 'mp-row mp-losing-row';
                var main = document.createElement('span');
                main.className = 'mp-row-main';
                var title = document.createElement('span');
                title.className = 'mp-row-label';
                title.textContent = l.title || l.path;
                var detail = document.createElement('span');
                detail.className = 'mp-row-detail';
                detail.textContent = (l.title ? l.path + ' · ' : '') + fmt(t.losingRow, n(l.visits), n(l.previous), Math.round(l.drop));
                main.appendChild(title);
                main.appendChild(detail);
                li.appendChild(main);
                if (l.edit) {
                    var a = document.createElement('a');
                    a.className = 'mp-losing-edit';
                    a.href = l.edit;
                    a.textContent = t.edit;
                    li.appendChild(a);
                }
                list.appendChild(li);
            });
        }).catch(function (err) {
            done();
            var li = document.createElement('li');
            li.className = 'mp-row mp-row--empty';
            li.textContent = err.message || t.failed;
            list.appendChild(li);
        });
    }

    // ---------------------------------------------------------------- block editor panel
    function registerPanel() {
        var wp = window.wp;
        if (!wp || !wp.plugins || !wp.element || !wp.data) { return; }
        var Panel = (wp.editor && wp.editor.PluginDocumentSettingPanel) || (wp.editPost && wp.editPost.PluginDocumentSettingPanel);
        if (!Panel) { return; }
        var el = wp.element.createElement;
        var useState = wp.element.useState;
        var useEffect = wp.element.useEffect;
        var useSelect = wp.data.useSelect;

        function Numbers() {
            var post = useSelect(function (select) {
                var ed = select('core/editor');
                return { status: ed.getEditedPostAttribute('status'), link: ed.getPermalink ? ed.getPermalink() : ed.getEditedPostAttribute('link') };
            }, []);
            var state = useState(null);
            var data = state[0];
            var setData = state[1];
            var errState = useState('');
            useEffect(function () {
                if (post.status !== 'publish') { return; }
                load().then(setData).catch(function (e) { errState[1](e.message || t.failed); });
            }, [post.status]);

            if (post.status !== 'publish') { return el('p', { className: 'mp-panel-note' }, t.draft); }
            if (errState[0]) { return el('p', { className: 'mp-panel-note' }, errState[0]); }
            if (!data) { return el('p', { className: 'mp-panel-note' }, t.loading); }
            var path = pathOf(post.link || '');
            var r = row(data, path);
            var stat = function (label, value) {
                return el('div', { className: 'mp-panel-stat' }, el('span', { className: 'mp-panel-value' }, value), el('span', { className: 'mp-panel-label' }, label));
            };
            return el('div', { className: 'mp-panel' },
                el('div', { className: 'mp-panel-eyebrow' }, t.last30),
                r ? el('div', { className: 'mp-panel-stats' }, stat(t.pageviews, n(r[0])), stat(t.visitors, n(r[1])), stat(t.entries, n(r[2])))
                  : el('p', { className: 'mp-panel-note' }, data.floor > 0 ? fmt(t.under, n(data.floor)) + ' ' + t.pageviews.toLowerCase() : t.none),
                el('a', { className: 'mp-panel-link', href: data.contentUrl, target: '_blank', rel: 'noopener' }, t.open + ' ↗'));
        }

        wp.plugins.registerPlugin('mobilize-pulse-page-numbers', {
            render: function () { return el(Panel, { name: 'mobilize-pulse-page-numbers', title: t.panel, className: 'mp-panel-wrap' }, el(Numbers)); },
            icon: null,
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { fillColumn(); fillLosing(); });
    } else {
        fillColumn();
        fillLosing();
    }
    registerPanel();
})();
