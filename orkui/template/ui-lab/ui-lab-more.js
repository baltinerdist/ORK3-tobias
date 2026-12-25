/* UI Lab (temporary, DEV only): the second batch of ideas. Loaded after ui-lab.js. See README.md. */
(function (w, d) {
    'use strict';
    var U = w.UIX, active = U.active, all = U.all, el = U.el, attr = U.attr;

    // Change an attribute that may already be set, and put the old value back when switched off.
    function over(n, name, value, id) {
        var k = 'uix' + name;
        if (active(id)) {
            if (n[k] === undefined) { n[k] = n.getAttribute(name); }
            if (n.getAttribute(name) !== value) { n.setAttribute(name, value); }
        } else if (n[k] !== undefined) {
            if (n[k] === null) { n.removeAttribute(name); } else { n.setAttribute(name, n[k]); }
            n[k] = undefined;
        }
    }
    // Add a note once. CSS shows it only while its idea is on.
    function once(host, cls, make) { if (host && !host.querySelector('.' + cls)) { make(); } }

    /* ---- orkconfirm: the browser popup becomes the ORK's own dialog. confirm() must answer at once,
       so answer "no", ask properly, then repeat the click and answer "yes" that time. ---- */
    var nativeConfirm = w.confirm, pass = null;
    var RISKY = /\b(delete|remove|revoke|deactivate)\b/i, VERB = /\b(delete|remove|revoke|deactivate|reactivate|move|replace)\b/i;
    function ask(msg, yes) {
        var v = VERB.exec(msg), label = v ? v[1].charAt(0).toUpperCase() + v[1].slice(1).toLowerCase() : 'Continue';
        var q = /^([^.?]{3,90}\?)\s*([\s\S]*)$/.exec(msg);
        var title = q ? q[1] : label + '?', body = q ? q[2] : msg.replace(/\s*(Continue|Proceed)\?\s*$/, '');
        // Two versions of orkConfirm exist; which one a page gets depends on the scripts it loads.
        if (w.orkConfirm.length > 1) { w.orkConfirm(body, yes, { title: title, okLabel: label, danger: RISKY.test(msg) }); }
        else { w.orkConfirm({ title: title, body: body, confirmLabel: label, danger: RISKY.test(msg), onConfirm: yes }); }
    }
    w.confirm = function (msg) {
        msg = String(msg);
        if (pass === msg) { pass = null; return true; }
        var e = w.event, t = e && e.type === 'click' && e.target && e.target.closest && e.target.closest('button, a, input, [onclick], [role="button"]');
        if (!active('orkconfirm') || !w.orkConfirm || !t) { return nativeConfirm.call(w, msg); }
        ask(msg, function () { pass = msg; t.click(); pass = null; });
        return false;
    };
    U.demos.orkconfirm = ['Show an example', function () { U.closePanel(); w.confirm('Remove the event logo? This cannot be undone.'); }];

    /* ---- consequences: one line above the button that does it ---- */
    var MOVE = 'Changes their home park and restarts Park Member Since. Awards and attendance stay. Their waiver is marked as not on file, so it needs recording again.';
    var WHY = {
        '#pn-revoke-award-save': 'Takes the award off this player\'s list. An officer can reactivate it later.',
        '#pn-revoke-all-save': 'Revokes every award and title. They can only be reactivated one at a time.',
        '#pn-move-submit': 'Awards and attendance stay. Their waiver is marked as not on file, so it needs recording again.', '#kn-moveplayer-submit': MOVE, '#pk-moveplayer-submit': MOVE, '#cp-mp-submit': MOVE,
        '#cp-tp-submit': 'Next you see a summary. Nothing moves until you confirm it.',
        '#pn-award-save-same': 'Saves straight away and keeps this window open for another.'
    };

    /* ---- examples: sample answers for the older forms ---- */
    var LIKE = {
        GivenName: 'e.g. Alex', Surname: 'e.g. Rivers', Persona: 'e.g. Alder of Oakmoor', UserName: 'e.g. alder_oakmoor', Email: 'e.g. alex@example.com',
        KingdomName: 'Start typing a kingdom', ParkName: 'Start typing a park', PlayerName: 'Start typing a persona', GivenBy: 'Start typing a persona', GivenAt: 'Start typing a park or kingdom',
        FromPlayerName: 'Start typing a persona', ToPlayerName: 'Start typing a persona', FromParkName: 'Start typing a park', ToParkName: 'Start typing a park', Suspendator: 'Start typing a persona',
        UnitName: 'e.g. Iron Wolves', FromUnit: 'Start typing a unit', ToUnit: 'Start typing a unit', EventName: 'e.g. Summer Midreign', Note: 'e.g. For running the spring feast', Terms: 'e.g. 1',
        StartDate: 'e.g. 2027-06-12', EndDate: 'e.g. 2027-06-14', SuspendedUntil: 'e.g. 2027-06-12', ReeveQualifiedUntil: 'e.g. 06/12/2027', CorporaQualifiedUntil: 'e.g. 06/12/2027'
    };

    /* ---- dates: a real date field in front of the text box, which still holds what gets saved ---- */
    var DATES = ['Date', 'DuesFrom', 'ReeveQualifiedUntil', 'CorporaQualifiedUntil', 'ParkMemberSince', 'SuspendedAt', 'SuspendedUntil', 'AttendanceDate'];
    function picker(i) { return w.jQuery && w.jQuery.datepicker && w.jQuery(i).hasClass('hasDatepicker') ? w.jQuery(i) : null; }
    function format(i) { var p = picker(i); return p ? p.datepicker('option', 'dateFormat') : 'yy-mm-dd'; }
    function iso(i) {
        var v = i.value.trim();
        if (/^\d{4}-\d\d-\d\d$/.test(v)) { return /^0000/.test(v) ? '' : v; }
        try { return v && picker(i) ? w.jQuery.datepicker.formatDate('yy-mm-dd', w.jQuery.datepicker.parseDate(format(i), v)) : ''; } catch (e) { return ''; }
    }
    function dateField(i) {
        if (!i.uixDate) {
            var n = i.uixDate = el('input', 'uix-date');
            n.type = 'date';
            n.setAttribute('aria-label', (i.getAttribute('aria-label') || (i.labels && i.labels[0] && i.labels[0].textContent) || i.name.replace(/([a-z])([A-Z])/g, '$1 $2')).replace(/[:\s]+$/, ''));
            n.addEventListener('change', function () {
                var p = picker(i), day = n.value ? new Date(n.value + 'T00:00:00') : null;
                i.value = day ? (p ? w.jQuery.datepicker.formatDate(format(i), day) : n.value) : '';
                var after = p && p.datepicker('option', 'onSelect');
                if (after) { after.call(i, i.value, {}); }
                i.dispatchEvent(new Event('change', { bubbles: true }));
            });
            i.classList.add('uix-has-date');
            i.after(n);
        }
        if (d.activeElement !== i.uixDate) { var v = iso(i); if (i.uixDate.value !== v) { i.uixDate.value = v; } }
    }

    /* ---- permissions: who can see this, next to the field that asks ---- */
    function note(host, text) { once(host, 'uix-note', function () { host.appendChild(el('div', 'uix-note', text)); }); }
    function fieldBox(sel) { var n = d.querySelector(sel); return n && n.closest('.sr-field, .form-container > div > span'); }

    /* ---- nextstep: after an award is saved, the buttons offer what comes next ---- */
    function nextStep(x) {
        var ok = d.getElementById(x + '-award-success'), close = d.getElementById(x + '-award-cancel'), box = d.getElementById(x + '-award-overlay'), add = x === 'pn' && d.getElementById('pn-award-save-same');
        if (!ok || !close || !box) { return; }
        function draw() {
            var on = box.uixSaved && active('nextstep'), text = on ? (x === 'pn' ? 'Done, show awards' : 'Done') : 'Close';
            if (close.textContent !== text) { close.textContent = text; }
            close.classList.toggle('uix-done', !!on);
            if (add && !add.querySelector('.fa-spin')) {
                var want = on ? ' Add another' : ' Add Award';
                if (add.lastChild.textContent.trim() !== want.trim()) { add.lastChild.textContent = want; }
            }
        }
        if (!box.uixNext) {
            box.uixNext = true;
            new MutationObserver(function () { if (ok.style.display !== 'none') { box.uixSaved = true; draw(); } }).observe(ok, { attributes: true, attributeFilter: ['style'] });
            new MutationObserver(function () { if (!/-open/.test(box.className)) { box.uixSaved = false; } draw(); }).observe(box, { attributes: true, attributeFilter: ['class'] });
            if (add) { new MutationObserver(draw).observe(add, { childList: true }); }
        }
        draw();
    }

    /* ---- optical: heraldry gets an equal area, not an equal box, so square and wide art look alike ---- */
    function balance(img) {
        var b = Math.min(img.clientWidth, img.clientHeight), r = img.naturalWidth / img.naturalHeight;
        if (!b || !r) { return; }
        var s = Math.min(img.clientWidth / img.naturalWidth, img.clientHeight / img.naturalHeight);
        var area = img.naturalWidth * s * img.naturalHeight * s;
        img.style.setProperty('--uix-opt', Math.min(1, Math.sqrt(0.72 * b * b / area)).toFixed(3));
        img.classList.add('uix-opt');
    }

    U.onDecorate.push(function () {
        Object.keys(WHY).forEach(function (sel) {
            var b = d.querySelector(sel), foot = b && b.closest('[class*="modal-footer"]');
            if (foot) { once(foot.parentElement, 'uix-why', function () { foot.before(el('div', 'uix-why', WHY[sel])); }); }
        });

        all('.form-container input[name], .form-container textarea[name]', function (i) {
            if (LIKE[i.name] && !i.disabled && /^(text|textarea)$/.test(i.type)) { attr(i, 'placeholder', LIKE[i.name], 'examples'); }
            if (i.name === 'Email') { attr(i, 'inputmode', 'email', 'dates'); }
            if (/numeric-field|integer-field/.test(i.className)) { attr(i, 'inputmode', 'numeric', 'dates'); }
        });
        all('#sr-password', function (i) { over(i, 'placeholder', 'At least 8 characters', 'examples'); });
        all('#sr-confirm', function (i) { over(i, 'placeholder', 'Same password again', 'examples'); });
        all('.form-container input[type="text"][name], input.datepicker', function (i) {
            if (!i.disabled && (DATES.indexOf(i.name) > -1 || i.classList.contains('datepicker'))) { dateField(i); }
        });

        note(fieldBox('#sr-given'), 'Private by default. Your profile shows it to other members only if you choose to.');
        note(fieldBox('#sr-surname'), 'Same as first name: private unless you choose to show it.');
        note(fieldBox('#sr-email'), 'Private by default. Used if you need to reset your password.');
        note(fieldBox('.form-container #Restricted'), 'Restricted hides the real name and email from other members, even if the player chose to show them. Park officers still see both.');
        note(fieldBox('.form-container #Waivered'), 'Records whether the park has a signed waiver for this player. Moving parks clears it.');

        ['pn', 'kn', 'pk'].forEach(nextStep);
        all('.kn-park-tile-img-wrap > img, .hm-card img', function (img) {
            if (img.complete) { balance(img); } else if (!img.uixWait) { img.uixWait = true; img.addEventListener('load', function () { balance(img); }); }
        });
        all('.pn-empty, .kn-empty, .pk-empty, .ev-empty, .en-empty', function (n) { n.classList.toggle('uix-ork', /^No\b/.test(n.textContent.trim())); });

        var side = d.querySelector('.lg-features-panel');
        once(side, 'uix-new', function () {
            var box = el('div', 'uix-new'), a = el('a', '', 'Find a park near you');
            box.appendChild(el('strong', '', 'New to Amtgard?'));
            box.appendChild(el('span', '', 'Amtgard is a club for medieval and fantasy combat, crafts and roleplay. Visit a park and its officers will set up your ORK account.'));
            a.href = d.querySelector('#nav-mobile-home') ? d.querySelector('#nav-mobile-home').href + 'Atlas' : '?Route=Atlas';
            box.appendChild(a); side.prepend(box);
        });
    });

    /* ---- tips: one tip box, kept inside the screen, for mouse, keyboard and touch ---- */
    var tip, shown = null, held = null, touch = false;
    function target(n) { return n && n.closest ? n.closest('[data-tip], [data-uix-title], .pk-stat-tip') : null; }
    function hide() { if (tip) { tip.hidden = true; } shown = null; }
    function show(n) {
        var text = n.getAttribute('data-tip') || n.getAttribute('data-uix-title') || (n.querySelector('.pk-stat-tip-text') || n).textContent.trim(), host = d.getElementById('uix');
        if (!text || !host || n.closest('#uix')) { return; }
        if (!tip) { tip = el('div', 'uix-tip'); tip.setAttribute('role', 'tooltip'); host.appendChild(tip); }
        tip.textContent = text; tip.hidden = false; shown = n;
        var r = n.getBoundingClientRect(), t = tip.getBoundingClientRect(), max = root().clientWidth - t.width - 8;
        tip.style.left = Math.max(8, Math.min(r.left + r.width / 2 - t.width / 2, max)) + 'px';
        tip.style.top = (r.top - t.height - 8 < 8 ? r.bottom + 8 : r.top - t.height - 8) + 'px';
    }
    function root() { return d.documentElement; }
    function skip(n) { return !active('tips') || !n || (!touch && n.closest('.dataTables_scrollBody')); }
    d.addEventListener('pointerdown', function (e) {
        touch = e.pointerType === 'touch';
        if (!touch) { return; }
        var n = e.target.closest && e.target.closest('[data-tip], [title], .pk-stat-tip');
        hide(); clearTimeout(held);
        if (!n || !active('tips')) { return; }
        if (n.title && !n.hasAttribute('data-tip')) { n.setAttribute('data-uix-title', n.title); }
        // Things that do something on tap show their tip on a long press; plain icons show it on tap.
        if (n.closest('a, button, input, select, [onclick], [role="button"], [role="tab"]')) { held = setTimeout(function () { show(n); }, 450); }
        else { show(n); }
    }, true);
    ['pointerup', 'pointercancel'].forEach(function (t) { d.addEventListener(t, function () { if (!shown) { clearTimeout(held); } }, true); });
    d.addEventListener('mouseover', function (e) { if (touch) { return; } var n = target(e.target); if (n === shown) { return; } if (skip(n)) { hide(); } else { show(n); } });
    d.addEventListener('focusin', function (e) { var n = target(e.target); if (!touch && !skip(n) && e.target.matches(':focus-visible')) { show(n); } });
    d.addEventListener('focusout', hide);
    w.addEventListener('scroll', hide, true);
    d.addEventListener('keydown', function (e) { if (e.key === 'Escape') { hide(); } });

    /* ---- charts: many-slice pies and slanted-label columns become bars you can read across ---- */
    var charts = {};
    function kind(o) { return (o.chart && (o.chart.type || o.chart.defaultSeriesType)) || (o.series && o.series[0] && o.series[0].type); }
    function points(s) { return (s.data || []).map(function (p) { return Array.isArray(p) ? { name: p[0], y: p[1] } : p && typeof p === 'object' ? p : { y: p }; }); }
    function copyOf(a, b) { return Object.assign({}, a, b); }
    function better(o) {
        var s = o.series || [], x = o.xAxis || {}, cats = x.categories || [], k = kind(o), pts, sum;
        if (k === 'pie' && s.length === 1 && points(s[0]).length > 4) {
            pts = points(s[0]).slice().sort(function (a, b) { return b.y - a.y; });
            sum = pts.reduce(function (n, p) { return n + p.y; }, 0);
            cats = pts.map(function (p) { return p.fullName || p.name; });
            var text = function () { return this.y.toLocaleString() + ' (' + (sum ? (100 * this.y / sum).toFixed(1) : 0) + '%)'; };
            var ink = getComputedStyle(root()).getPropertyValue('--ork-text').trim() || '#2d3748';
            return copyOf(o, {
                chart: copyOf(o.chart, { type: 'bar', height: pts.length * 28 + 30, marginLeft: undefined, marginRight: 90 }),
                xAxis: { categories: cats, tickLength: 0, lineWidth: 0, labels: { style: { fontSize: '12px', color: ink } } },
                yAxis: { title: { text: null }, min: 0, gridLineWidth: 0, labels: { enabled: false } },
                series: [{ name: s[0].name, data: pts.map(function (p) { return { y: p.y, name: p.name }; }), color: '#4338ca' }],
                plotOptions: { bar: { dataLabels: { enabled: true, formatter: text, style: { fontSize: '12px', color: ink, textShadow: 'none' }, color: ink } } },
                tooltip: { formatter: function () { return '<b>' + this.x + '</b>: ' + text.call(this); } }, legend: { enabled: false }
            });
        }
        var slanted = x.labels && x.labels.rotation, inTime = cats.some(function (c) { return /\b(19|20)\d\d\b|^(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\b/.test(c); });
        if (k === 'column' && slanted && cats.length > 4 && !inTime && !s.some(function (y) { return y.type && y.type !== 'column'; })) {
            var order = cats.map(function (c, i) { return i; });
            if (s.length === 1) { pts = points(s[0]); order.sort(function (a, b) { return pts[b].y - pts[a].y; }); }
            return copyOf(o, {
                chart: copyOf(o.chart, { type: 'bar', height: cats.length * (s.length > 1 ? 38 : 28) + 50, marginRight: 60 }),
                yAxis: Array.isArray(o.yAxis) ? o.yAxis : copyOf(o.yAxis, { gridLineWidth: 0 }),
                xAxis: copyOf(x, { categories: order.map(function (i) { return cats[i]; }), labels: copyOf(x.labels, { rotation: 0, align: 'right' }) }),
                series: s.map(function (y) { return copyOf(y, { type: undefined, data: order.map(function (i) { return y.data[i]; }) }); }),
                plotOptions: copyOf(o.plotOptions, { bar: (o.plotOptions || {}).column || {} })
            });
        }
        return null;
    }
    function patch(H) {
        if (!H || !H.Chart || H.uixPatched) { return H; }
        var Real = H.Chart;
        function make(o, done) {
            var b = better(o), box = o.chart && o.chart.renderTo;
            box = typeof box === 'string' ? d.getElementById(box) : box;
            if (!b || !box) { return new Real(o, done); }
            if (box.uixHeight === undefined) { box.uixHeight = box.style.height; }
            var on = active('charts');
            box.style.height = on ? b.chart.height + 'px' : box.uixHeight;
            var c = new Real(on ? b : o, done);
            charts[box.id] = { now: on, redo: function () { try { c.destroy(); } catch (e) { /* the page already removed it */ } make(o, done); } };
            return c;
        }
        make.prototype = Real.prototype;
        H.Chart = make; H.uixPatched = true;
        return H;
    }
    var H = patch(w.Highcharts);
    Object.defineProperty(w, 'Highcharts', { configurable: true, enumerable: true, get: function () { return patch(H); }, set: function (v) { H = v; } });
    U.onApply.push(function () {
        Object.keys(charts).forEach(function (id) { if (charts[id].now !== active('charts') && d.getElementById(id)) { charts[id].redo(); } });
        if (!active('tips')) { hide(); }
    });
}(window, document));
