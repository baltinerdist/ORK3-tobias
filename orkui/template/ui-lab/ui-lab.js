/* UI Lab (temporary, DEV only): switches the review's enhancements on and off over the real pages.
   Loaded in <head> by default.theme so the classes are set before first paint. See README.md. */
(function (w, d) {
    'use strict';
    var FEATURES = w.UIX_FEATURES, TIPS = w.UIX_TIPS, KEY = 'uix_on', KNOWN = 'uix_known';
    var root = d.documentElement, original = false, on = load();
    var NAV = '.pn-tab-nav, .kn-tab-nav, .pk-tab-nav';

    function load() {
        var ids = FEATURES.map(function (f) { return f.id; });
        try {
            var s = JSON.parse(w.localStorage.getItem(KEY));
            var known = JSON.parse(w.localStorage.getItem(KNOWN));
            // Ideas added since the last visit start on, without disturbing earlier picks.
            if (Array.isArray(s)) {
                return FEATURES.filter(function (f) { return s.indexOf(f.id) > -1 || (known ? known.indexOf(f.id) < 0 : f.added); }).map(function (f) { return f.id; });
            }
        } catch (e) { /* first visit or storage blocked: everything on */ }
        return ids;
    }
    function save() { try { w.localStorage.setItem(KEY, JSON.stringify(on)); w.localStorage.setItem(KNOWN, JSON.stringify(FEATURES.map(function (f) { return f.id; }))); } catch (e) { /* not kept between pages */ } }
    function active(id) { return !original && on.indexOf(id) > -1; }
    function dark() { return root.getAttribute('data-theme') === 'dark'; }
    function all(sel, fn) { Array.prototype.forEach.call(d.querySelectorAll(sel), fn); }
    function el(tag, cls, text) { var n = d.createElement(tag); if (cls) { n.className = cls; } if (text) { n.textContent = text; } return n; }

    FEATURES.forEach(function (f) { root.classList.toggle('uix-' + f.id, active(f.id)); });

    /* ---- Style edits. Contrast, size and case are spread over thousands of rules, so edit the
       rules in place, as the real change would, and put the old values back when switched off. */
    // current colour: [darker one for light mode, lighter one for dark mode]
    var SWAP = {
        '#718096': ['#566173', '#a0aec0'], '#a0aec0': ['#5f6b7a', ''], '#3182ce': ['#2b6cb0', '#63b3ed'],
        '#4299e1': ['#2b6cb0', '#63b3ed'], '#e53e3e': ['#c53030', '#fc8181']
    };
    var ON_DARK = /newmenu|nav-|nsdd|hero|tooltip|#uix|sr-|scroll-|orkr/;
    var edits = [], seen = new WeakSet();

    function hex(v) {
        var m = /^rgb\((\d+), (\d+), (\d+)\)$/.exec(v.trim());
        return m ? '#' + m.slice(1).map(function (n) { return (+n + 256).toString(16).slice(1); }).join('') : v.trim().toLowerCase();
    }
    function edit(style, prop, value, id, darkValue) {
        edits.push({ s: style, p: prop, v: value, dv: darkValue === undefined ? value : darkValue, o: style.getPropertyValue(prop), i: style.getPropertyPriority(prop), id: id, now: '' });
    }
    function px(v) { var m = /^([\d.]+)(px|rem)$/.exec(v); return m ? parseFloat(m[1]) * (m[2] === 'rem' ? 16 : 1) : 0; }
    // radius: 3-5 = 4 (chips), 6-7 = 6 (controls), 8-9 = 8 (cards), 10-16 = 12 (windows). Pills and circles stay.
    function corner(n) { return n < 3 || n > 16 ? n : n < 6 ? 4 : n < 8 ? 6 : n < 10 ? 8 : 12; }
    // spacing: 4px steps. 1 to 3px are hairline nudges and stay.
    function step(n) { return n < 4 || n > 40 ? n : n < 6 ? 4 : n < 10 ? 8 : Math.round((n + 0.1) / 4) * 4; }
    var GAPS = ['padding', 'margin', 'gap'], SIDES = ['top', 'right', 'bottom', 'left'];
    function snap(s, prop, fn, id) {
        var v = s.getPropertyValue(prop);
        if (!v || !/^(-?[\d.]+(px)?|auto|\s)+$/.test(v)) { return !!v; }
        var n = v.replace(/(-?)([\d.]+)px/g, function (m, sign, x) { return sign + fn(+x) + 'px'; });
        if (n !== v) { edit(s, prop, n, id); }
        return true;
    }
    function scanShape(s, sel) {
        if (/#uix|sc-|scroll|orkr|flatpickr|highcharts|leaflet|::|:before|:after|%/.test(sel)) { return; }
        if (!snap(s, 'border-radius', corner, 'radius')) {
            ['top-left', 'top-right', 'bottom-left', 'bottom-right'].forEach(function (c) { snap(s, 'border-' + c + '-radius', corner, 'radius'); });
        }
        if (/\bi\b|icon|avatar|swatch|slider/.test(sel)) { return; }
        GAPS.forEach(function (g) {
            if (!snap(s, g, step, 'spacing') && g !== 'gap') { SIDES.forEach(function (x) { snap(s, g + '-' + x, step, 'spacing'); }); }
        });
    }
    function scanStyle(s, sel) {
        if (sel !== 'inline' && sel !== 'hero') { scanShape(s, sel); }
        else { snap(s, 'border-radius', corner, 'radius'); }
        if (!ON_DARK.test(sel)) {
            var darkRule = /data-theme="?dark/.test(sel);
            Array.prototype.filter.call(s, function (p) { return p === 'color' || /^--.*(text|link|label|danger)/.test(p); }).forEach(function (p) {
                var c = SWAP[hex(s.getPropertyValue(p))];
                if (c) { edit(s, p, darkRule ? '' : c[0], 'contrast', c[1]); }
            });
        }
        if (!/#uix/.test(sel)) {
            var size = px(s.fontSize);
            if (size >= 8 && size < 12 && !/icon|trend|\bi\b|::/.test(sel)) { edit(s, 'font-size', '12px', 'textsize'); }
            if (s.textTransform === 'uppercase') {
                edit(s, 'text-transform', 'none', 'sentence');
                if (s.letterSpacing) { edit(s, 'letter-spacing', 'normal', 'sentence'); }
            }
        }
    }
    function scanRules(rules) {
        Array.prototype.forEach.call(rules, function (r) {
            if (r.media && /print/.test(r.media.mediaText)) { return; }
            if (r.style && r.selectorText) { scanStyle(r.style, r.selectorText); }
            if (r.cssRules && r.cssRules.length) { scanRules(r.cssRules); }
        });
    }
    function scan() {
        Array.prototype.forEach.call(d.styleSheets, function (sheet) {
            if (seen.has(sheet) || (sheet.href && /ui-lab/.test(sheet.href))) { return; }
            var rules;
            try { rules = sheet.cssRules; } catch (e) { seen.add(sheet); return; } // another site's stylesheet
            if (!rules) { return; }
            seen.add(sheet); scanRules(rules);
        });
        all('#theme_container [style*="color"], #theme_container [style*="font-size"], #theme_container [style*="border-radius"]', function (n) {
            if (seen.has(n) || n.tagName === 'I') { return; }
            seen.add(n); scanStyle(n.style, n.closest('.pn-hero, .kn-hero, .pk-hero, .cp-hero, .rp-header') ? 'hero' : 'inline');
        });
    }
    function applyEdits() {
        edits.forEach(function (e) {
            var want = active(e.id) ? (dark() ? e.dv : e.v) : '';
            if (want === e.now) { return; }
            e.now = want;
            e.s.setProperty(e.p, want || e.o, e.i);
        });
    }

    /* ---- Page edits: each is safe to run again when content arrives late. ---- */
    function attr(n, name, value, id) {
        var k = 'uix-had-' + name;
        if (active(id)) {
            if (!n.hasAttribute(name)) { n.setAttribute(k, ''); n.setAttribute(name, value); }
        } else if (n.hasAttribute(k)) { n.removeAttribute(k); n.removeAttribute(name); }
    }
    function swap(n, text) {
        if (n.uixText === undefined) { n.uixText = n.textContent; }
        var t = active('confirm') ? text : n.uixText;
        if (n.textContent !== t) { n.textContent = t; }
    }
    function initials(name) {
        var p = name.replace(/\b(the|of|kingdom|heraldry|sample)\b/gi, ' ').trim().split(/\s+/).filter(Boolean);
        return ((p[0] || '?')[0] + (p.length > 1 ? p[p.length - 1][0] : '')).toUpperCase();
    }
    function decorate() {
        all('#newmenu .nav-icon-btn[title], #newmenu .nav-home-btn[title]', function (n) {
            if (n.title) { n.setAttribute('data-uix-label', n.title.split(':')[0]); }
            var name = n.title.split(': ').slice(1).join(': ');
            if (!name || n.hasAttribute('data-uix-name')) { return; }
            // Hovering shows the real name in place, so hold back the browser tooltip that repeats it.
            n.setAttribute('data-uix-name', name);
            var full = n.title;
            n.addEventListener('mouseenter', function () { if (active('navlabels')) { n.title = ''; } });
            n.addEventListener('mouseleave', function () { n.title = full; });
        });
        all('button, a, [role="button"]', function (n) {
            if (n.closest('#uix') || (n.textContent.trim() && n.textContent.trim() !== '×')) { return; }
            var name = n.getAttribute('data-tip') || n.title || (/close/.test(n.className) ? 'Close' : n.id === 'nav-mobile-home' ? 'Home' : /avatar-btn/.test(n.className) ? 'Your account' : '');
            if (name) { attr(n, 'aria-label', name, 'navlabels'); }
        });
        all('.nav-avatar-btn', function (n) { attr(n, 'aria-label', 'Your account', 'navlabels'); });

        all(NAV, function (nav) {
            attr(nav, 'role', 'tablist', 'keyboard');
            Array.prototype.forEach.call(nav.children, function (li) {
                var sel = /-tab-active/.test(li.className);
                attr(li, 'role', 'tab', 'keyboard');
                attr(li, 'tabindex', '0', 'keyboard');
                if (active('keyboard')) {
                    if (li.getAttribute('aria-selected') !== String(sel)) { li.setAttribute('aria-selected', sel); }
                    if (li.getAttribute('tabindex') !== (sel ? '0' : '-1')) { li.setAttribute('tabindex', sel ? '0' : '-1'); }
                } else { li.removeAttribute('aria-selected'); }
            });
            if (!nav.uixScroll) { nav.uixScroll = true; nav.addEventListener('scroll', function () { more(nav); }, { passive: true }); }
            more(nav);
        });
        all('.pn-stat-card-link, .kn-stat-card-link, .pk-stat-card-link', function (n) {
            attr(n, 'role', 'button', 'keyboard'); attr(n, 'tabindex', '0', 'keyboard');
        });

        all('.pn-delete-yes', function (n) { swap(n, n.closest('.pn-unit-quit-cell') ? 'Leave unit' : 'Delete'); });
        all('.pn-delete-no', function (n) { swap(n, 'Keep'); });
        all('.pn-lg-remove-yes', function (n) { swap(n, 'Remove'); });
        all('.pn-lg-remove-no', function (n) { swap(n, 'Keep'); });

        // Empty card + existing edit control = a next step. No control means no permission, so no button.
        all('.pn-card > .pn-empty, [class*="officer-list"] li > em', function (n) {
            var box = n.tagName === 'EM' ? n.parentElement : n;
            var card = n.closest('[class*="-card"]');
            var src = card && card.querySelector('.pn-card-edit-btn, [class*="edit-officers-btn"]');
            if (!src || box.querySelector('.uix-next')) { return; }
            var b = el('button', 'uix-next', src.title || src.getAttribute('data-tip'));
            b.type = 'button';
            b.addEventListener('click', function () { src.click(); });
            box.classList.add('uix-has-next'); box.appendChild(b);
        });

        all('.form-container > div', function (row) {
            var name = row.firstElementChild;
            if (!name || name.tagName !== 'SPAN' || name.querySelector('input, select, textarea')) { return; }
            Array.prototype.forEach.call(row.querySelectorAll('input:not([type="hidden"]):not([type="submit"]):not([type="radio"]):not([type="button"]), select, textarea'), function (i) {
                if (!i.labels || !i.labels.length) { attr(i, 'aria-label', name.textContent.replace(/[:\s]+$/, '').trim(), 'forms'); }
            });
        });

        all('.pn-avatar > img, .kn-park-tile-img-wrap > img, .kn-heraldry-frame > img, .pk-heraldry-frame > img, .hm-card img', function (img) {
            var box = img.parentElement, name = img.alt || '';
            var none = /\/0{4,6}\.(jpg|png)/.test(img.src) || (img.complete && img.src && !img.naturalWidth && img.loading !== 'lazy');
            if (!none || !name) { box.classList.remove('uix-noimg'); return; }
            var hue = 0, i;
            for (i = 0; i < name.length; i++) { hue = (hue * 31 + name.charCodeAt(i)) % 360; }
            box.classList.add('uix-noimg');
            box.setAttribute('data-uix-initials', initials(name));
            box.style.setProperty('--uix-hue', hue);
        });

        // Only the page you are on is marked: on some pages the trail ends at a parent page.
        function route(n) { return (n.href || '').split('Route=')[1]; }
        var here = (w.location.href.split('Route=')[1] || '').split(/[&#]/)[0];
        all('#navmenu li > a, #newmenu .nav-home-btn', function (n) {
            if (here && route(n) === here) { attr(n, 'aria-current', 'page', 'crumbs'); }
        });

        var search = d.getElementById('nav-search-toggle');
        if (search && !search.querySelector('.uix-kbd')) {
            var k = el('span', 'uix-kbd', '/'); k.setAttribute('aria-hidden', 'true'); search.appendChild(k);
        }
        w.UIX.onDecorate.forEach(function (fn) { fn(); });
    }
    function more(nav) { nav.classList.toggle('uix-more', nav.scrollWidth - nav.clientWidth - nav.scrollLeft > 4); }

    function apply() {
        FEATURES.forEach(function (f) { root.classList.toggle('uix-' + f.id, active(f.id)); });
        applyEdits(); decorate(); panelState();
        w.UIX.onApply.forEach(function (fn) { fn(); });
        // DataTables stores column widths when it starts; measure again for the new text sizes.
        var dt = w.jQuery && w.jQuery.fn.dataTable;
        if (dt && dt.tables) { dt.tables({ visible: true, api: true }).columns.adjust(); }
    }

    d.addEventListener('keydown', function (e) {
        var t = e.target, typing = t.closest && t.closest('input, textarea, select, [contenteditable="true"], dialog');
        if (e.ctrlKey || e.metaKey || e.altKey || e.defaultPrevented) { return; }
        if (e.key === '/' && !typing && active('shortcut')) {
            var s = d.getElementById('nav-search-toggle'), box = d.getElementById('UniversalSearch');
            if (!s || !box) { return; }
            e.preventDefault();
            if (!d.getElementById('nav-search-wrap').classList.contains('nav-search-open')) { s.click(); }
            box.focus();
            return;
        }
        if (!active('keyboard') || !t.matches) { return; }
        var tab = t.matches('li[role="tab"]');
        if ((e.key === 'Enter' || e.key === ' ') && (tab || t.matches('[class*="stat-card-link"]'))) { e.preventDefault(); t.click(); }
        if (tab && (e.key === 'ArrowRight' || e.key === 'ArrowLeft')) {
            var next = e.key === 'ArrowRight' ? t.nextElementSibling || t.parentElement.firstElementChild : t.previousElementSibling || t.parentElement.lastElementChild;
            e.preventDefault(); next.click(); next.focus();
        }
    });

    // For ui-lab-more.js, which holds the second batch.
    w.UIX = { active: active, all: all, el: el, attr: attr, onDecorate: [], onApply: [], demos: {}, closePanel: function () { ui.panel.hidden = true; panelState(); } };

    /* ---- Panel ---- */
    var ui = {};
    function link(id) {
        var home = (d.querySelector('#nav-mobile-home') || {}).href;
        var k = d.querySelector('.nav-home-btn[title^="My Kingdom"]'), p = d.querySelector('.nav-home-btn[title^="My Park"]');
        var me = d.querySelector('#nav-avatar-wrap a[href*="Player/profile/"]');
        function num(a) { var m = a && /(\d+)$/.exec(a.getAttribute('href')); return m && m[1]; }
        var kid = num(k), pid = num(p), uid = num(me);
        return {
            home: ['Home', home],
            kingdom: ['My kingdom', kid && home + 'Kingdom/profile/' + kid],
            park: ['My park', pid && home + 'Park/profile/' + pid],
            player: ['My profile', uid && home + 'Player/profile/' + uid],
            roster: ['Roster', kid && home + 'Reports/roster/Kingdom/' + kid],
            admin: ['Admin panel', d.querySelector('#nav-avatar-wrap a[href$="Route=Admin"]') && home + 'Admin'],
            adminplayer: ['Old player editor', uid && home + 'Admin/player/' + uid],
            login: ['Sign-in page', home + 'Login'],
            qualtest: ['Qualification tests', kid && home + 'QualTest/manage/' + kid],
            attendance: ['Kingdom attendance', kid && home + 'Attendance/kingdom/' + kid],
            createplayer: ['Create player', pid && home + 'Admin/createplayer/park/' + pid]
        }[id];
    }
    function btn(text, fn, cls) { var b = el('button', cls, text); b.type = 'button'; b.addEventListener('click', fn); return b; }
    function heading(cls, text) { var h = el('div', cls, text); h.setAttribute('role', 'heading'); h.setAttribute('aria-level', '2'); return h; }

    function build() {
        ui.box = el('div'); ui.box.id = 'uix';
        ui.panel = el('section', 'uix-panel'); ui.panel.hidden = true; ui.panel.setAttribute('aria-label', 'UI Lab');
        var head = el('div', 'uix-head');
        head.appendChild(heading('uix-h', 'UI Lab'));
        head.appendChild(el('p', '', 'Switch ideas on and off. Your choices follow you from page to page.'));
        var row = el('div', 'uix-row');
        row.appendChild(btn('All on', function () { on = FEATURES.map(function (f) { return f.id; }); original = false; save(); apply(); }));
        row.appendChild(btn('Only the new ones', function () { on = FEATURES.filter(function (f) { return f.batch; }).map(function (f) { return f.id; }); original = false; save(); apply(); }));
        row.appendChild(btn('All off', function () { on = []; original = false; save(); apply(); }));
        ui.copy = btn('Copy my picks', copy); row.appendChild(ui.copy);
        row.appendChild(btn('All tips reviewed', function () { ui.dialog.showModal(); }));
        head.appendChild(row); ui.panel.appendChild(head);

        var list = el('div', 'uix-list'), area = '';
        ui.checks = {};
        FEATURES.forEach(function (f) {
            if (f.area !== area) { area = f.area; list.appendChild(heading('uix-area', area)); }
            var item = el('div', 'uix-item'), c = el('input'), l = el('label', '', f.title), links = el('div');
            c.type = 'checkbox'; c.id = 'uix-c-' + f.id; l.htmlFor = c.id;
            c.addEventListener('change', function () {
                on = on.filter(function (i) { return i !== f.id; });
                if (c.checked) { on.push(f.id); }
                original = false; save(); apply();
            });
            ui.checks[f.id] = c;
            if (f.batch) { l.appendChild(el('span', 'uix-tag', 'New')); }
            item.appendChild(c); item.appendChild(l);
            item.appendChild(el('div', '', f.what)); item.appendChild(el('div', '', 'Why: ' + f.why));
            f.pages.forEach(function (p) { var t = link(p); if (t && t[1]) { var a = el('a', '', t[0]); a.href = t[1]; links.appendChild(a); } });
            if (f.demo) { links.appendChild(btn('Show the window', demoWhatsNew, 'uix-link')); }
            if (w.UIX.demos[f.id]) { links.appendChild(btn(w.UIX.demos[f.id][0], w.UIX.demos[f.id][1], 'uix-link')); }
            item.appendChild(links); list.appendChild(item);
        });
        ui.panel.appendChild(list); ui.box.appendChild(ui.panel);

        var bar = el('div', 'uix-bar');
        ui.cmp = btn('Show original', function () { original = !original; apply(); });
        ui.open = btn('UI Lab', function () { ui.panel.hidden = !ui.panel.hidden; panelState(); }, 'uix-open');
        bar.appendChild(ui.cmp); bar.appendChild(ui.open); ui.box.appendChild(bar);
        ui.box.appendChild(inventory());
        d.body.appendChild(ui.box);
    }
    function inventory() {
        var NAMES = { built: 'In the lab', good: 'Already good', later: 'Worth doing later', no: 'Not for the ORK' };
        var SRC = { ui: 'uidesign.tips, UI', ux: 'uidesign.tips, UX', ad: 'Adham Dannaway', up: 'UX Planet' };
        var dlg = ui.dialog = el('dialog'), head = el('div', 'uix-head'), body = el('div', 'uix-list');
        dlg.setAttribute('aria-label', 'All tips reviewed');
        head.appendChild(heading('uix-h', TIPS.length + ' tips reviewed'));
        head.appendChild(btn('Close', function () { dlg.close(); }));
        ['built', 'later', 'good', 'no'].forEach(function (v) {
            var rows = TIPS.filter(function (t) { return t[2] === v; }), table = el('table');
            if (!rows.length) { return; }
            body.appendChild(heading('uix-area', NAMES[v] + ' (' + rows.length + ')'));
            rows.forEach(function (t) {
                var f = FEATURES.filter(function (x) { return x.id === t[4]; })[0], tr = el('tr');
                [t[1], SRC[t[0]], [f && f.title + '.', t[3]].filter(Boolean).join(' ')].forEach(function (x) { tr.appendChild(el('td', '', x)); });
                table.appendChild(tr);
            });
            body.appendChild(table);
        });
        dlg.appendChild(head); dlg.appendChild(body);
        return dlg;
    }
    function copy() {
        var text = ['Keep', 'Drop'].map(function (h, i) {
            return h + ':\n' + (FEATURES.filter(function (f) { return (on.indexOf(f.id) > -1) === !i; }).map(function (f) { return '- ' + f.title + ' (' + f.id + ')'; }).join('\n') || '- none');
        }).join('\n\n');
        function done(m) { ui.copy.textContent = m; setTimeout(function () { ui.copy.textContent = 'Copy my picks'; }, 2000); }
        if (!w.navigator.clipboard) { w.orkAlert ? w.orkAlert({ title: 'My picks', body: text }) : done('Copy needs localhost'); return; }
        w.navigator.clipboard.writeText(text).then(function () { done('Copied'); }, function () { done('Copy was blocked'); });
    }
    function demoWhatsNew() {
        var o = el('div', 'wn-overlay wn-open'), m = el('div', 'wn-modal'), h = el('div', 'wn-header'), ul = el('ul', 'wn-items'), li = el('li', 'wn-item'), f = el('div', 'wn-footer');
        function close() { o.remove(); }
        var ic = el('span', 'wn-header-icon'); ic.appendChild(el('i', 'fas fa-star')); h.appendChild(ic);
        h.appendChild(el('span', 'wn-title', 'What’s New on the ORK?')); m.appendChild(h);
        li.appendChild(el('div', 'wn-item-body', 'Sample copy of the window shown after a release, so you can compare the two buttons.')); ul.appendChild(li); m.appendChild(ul);
        var a = el('a', 'wn-all-versions', 'See the Full Release Notes'); a.href = '#'; a.addEventListener('click', function (e) { e.preventDefault(); close(); });
        f.appendChild(a); f.appendChild(btn('Got it!', close, 'wn-dismiss')); m.appendChild(f); o.appendChild(m);
        ui.panel.hidden = true; panelState();
        d.body.appendChild(o); f.lastChild.focus();
    }
    function panelState() {
        if (!ui.box) { return; }
        FEATURES.forEach(function (f) { ui.checks[f.id].checked = on.indexOf(f.id) > -1; });
        ui.cmp.setAttribute('aria-pressed', original);
        ui.cmp.textContent = original ? 'Showing original' : 'Show original';
        ui.open.textContent = ui.panel.hidden ? 'UI Lab (' + on.length + ' on)' : 'Close lab';
        ui.open.setAttribute('aria-expanded', !ui.panel.hidden);
    }

    d.addEventListener('DOMContentLoaded', function () {
        var timer;
        function refresh() { scan(); applyEdits(); decorate(); }
        build(); refresh(); panelState();
        w.addEventListener('load', refresh);
        w.addEventListener('resize', function () { all(NAV, more); });
        new MutationObserver(function (list) {
            if (list.every(function (m) { return ui.box.contains(m.target); })) { return; }
            clearTimeout(timer); timer = setTimeout(refresh, 120);
        }).observe(d.body, { childList: true, subtree: true });
        new MutationObserver(applyEdits).observe(root, { attributes: true, attributeFilter: ['data-theme'] });
        d.addEventListener('click', function () { setTimeout(decorate, 0); });
    });
}(window, document));
