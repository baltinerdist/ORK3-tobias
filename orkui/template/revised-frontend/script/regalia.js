/* ============================================================
   Regalia pages:
   - the player's Regalia page (Regalia_profile.tpl, #rg-page): garment tabs,
     the line labels on the figure, saving, picked makers and (for officers
     and coordinators) assignments;
   - the maker's work list (Regalia_work.tpl, #rg-work): Mark piece done;
   - the kingdom's Regalia Coordinators panel in the Kingdom Admin modal
     (Kingdomnew_index.tpl, #kn-rgc): appoint and remove coordinators.
   Writes go to RegaliaAjax. The regalia pages then reload, so every value,
   date and unit shown comes from the server; the coordinator panel updates
   in place, since a reload would close the Admin modal.

   Saving sends only the fields the player changed: the page shows lengths
   rounded to the unit, and sending them back unchanged would rewrite the
   stored value and its date.

   Everything a user typed (names, values) reaches the DOM through
   textContent or escaped markup, never raw HTML.
   ============================================================ */
(function () {
    'use strict';

    var page = document.getElementById('rg-page') || document.getElementById('rg-work') || document.getElementById('kn-rgc');
    if (!page) return;

    var UIR = page.getAttribute('data-uir') || '';
    var PID = page.getAttribute('data-player') || '0';
    var KID = page.getAttribute('data-kingdom') || '0';
    var UNIT = page.getAttribute('data-unit') === 'cm' ? 'cm' : 'in';
    var CAN_EDIT = page.getAttribute('data-can-edit') === '1';
    var DEBOUNCE = typeof AUTOCOMPLETE_DEBOUNCE_MS === 'number' ? AUTOCOMPLETE_DEBOUNCE_MS : 250;
    var area = document.getElementById('rg-area');

    function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
    function cssKey(k) { return String(k).replace(/[^a-z0-9_-]/gi, ''); }

    /* ---------- Talking to RegaliaAjax ---------- */

    var SESSION_MSG = 'Your session has ended, so nothing was saved. Sign in again, then make the change once more.';
    var FAIL_MSG = 'That did not work. Please try again.';

    /**
     * POST form fields; resolves to the JSON envelope. {status: -1, session:
     * true} only when the session has ended: a redirect, a login page served
     * in place of JSON, or status 5. Any other reply that is not JSON is a
     * plain failure.
     */
    function post(route, fields) {
        var body = new URLSearchParams();
        Object.keys(fields || {}).forEach(function (k) { body.append(k, fields[k]); });
        return fetch(UIR + 'RegaliaAjax/' + route, {
            method: 'POST',
            credentials: 'same-origin',
            redirect: 'manual',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest' },
            body: body.toString()
        }).then(function (res) {
            if (res.type === 'opaqueredirect' || (res.status >= 300 && res.status < 400)) return { status: -1, session: true };
            if (res.status >= 500) return { status: -1, error: FAIL_MSG };
            return res.text().then(function (text) {
                var j = null;
                try { j = JSON.parse(text); } catch (e) { j = null; }
                if (!j || typeof j.status !== 'number') {
                    var login = res.ok && /Login\/login|name=["']?password/i.test(text);
                    return login ? { status: -1, session: true } : { status: -1, error: FAIL_MSG };
                }
                if (j.status === 5) return { status: 5, session: true };
                return j;
            });
        }, function () {
            return { status: -1, error: 'The ORK could not be reached. Check your connection and try again.' };
        });
    }

    function errorOf(r) {
        if (r.session) return SESSION_MSG;
        return r.error || FAIL_MSG;
    }

    /** Writes a message into el; a session message gets a sign-in link. */
    function say(el, r, isError) {
        if (!el) return;
        el.textContent = typeof r === 'string' ? r : errorOf(r);
        el.classList.toggle('is-error', !!isError);
        if (r && r.session) {
            var a = document.createElement('a');
            a.href = UIR + 'Login/login';
            a.textContent = 'Sign in';
            el.appendChild(document.createTextNode(' '));
            el.appendChild(a);
        }
    }

    var toastTimer = null;
    function toast(msg, isError) {
        var t = document.getElementById('rg-toast');
        if (!t) return;
        t.textContent = msg;
        t.classList.toggle('is-error', !!isError);
        t.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { t.hidden = true; }, 4000);
    }

    /*
     * Unsaved edits. The player's editing section below replaces this; for
     * everyone else there is nothing to lose. While it is true, leaving the
     * page asks first, and actions that reload the page refuse to run.
     */
    var pendingEdits = function () { return false; };
    var leaving = false;
    var EDITS_FIRST = 'Save or discard your measurement and style changes first: this reloads the page.';

    /** True (and says why in msgEl) when unsaved edits would be lost. */
    function blockedByEdits(msgEl) {
        if (!pendingEdits()) return false;
        say(msgEl, EDITS_FIRST, true);
        return true;
    }

    window.addEventListener('beforeunload', function (e) {
        if (leaving || !pendingEdits()) return;
        e.preventDefault();
        e.returnValue = '';
    });

    /** The page's own reload after a write: never asks about leaving. */
    function reloadWith(msg) {
        try { sessionStorage.setItem('rg-flash', msg); } catch (e) { /* storage blocked */ }
        leaving = true;
        location.reload();
    }
    try {
        // Only a page that can show the toast takes the message.
        var flash = document.getElementById('rg-toast') ? sessionStorage.getItem('rg-flash') : null;
        if (flash) { sessionStorage.removeItem('rg-flash'); setTimeout(function () { toast(flash); }, 50); }
    } catch (e) { /* storage blocked */ }

    /* ---------- Tabs, line focus and how-to ---------- */

    function currentGarment() { return area ? area.getAttribute('data-garment') : ''; }

    function activate(garment, focusTab) {
        if (!area) return;
        var tab = document.querySelector('.rg-tab[data-garment="' + cssKey(garment) + '"]');
        if (!tab) return;
        area.setAttribute('data-garment', garment);
        area.setAttribute('aria-labelledby', tab.id);
        $all('.rg-tab').forEach(function (t) {
            var on = t === tab;
            t.classList.toggle('is-active', on);
            t.setAttribute('aria-selected', on ? 'true' : 'false');
            t.tabIndex = on ? 0 : -1;
        });
        $all('[data-garment]', area).forEach(function (el) {
            el.classList.toggle('is-active', el.getAttribute('data-garment') === garment);
        });
        if (focusTab) tab.focus();
        var first = document.querySelector('.rg-labels.is-active .rg-mlabel');
        highlight(first ? first.getAttribute('data-key') : '');
        try { history.replaceState(null, '', '#piece-' + garment); } catch (e) { /* file: or sandbox */ }
    }

    function highlight(key) {
        $all('.rg-line.is-focus, .rg-mlabel.is-focus').forEach(function (el) { el.classList.remove('is-focus'); });
        var howto = document.getElementById('rg-howto');
        if (!key) { if (howto) howto.hidden = true; return; }
        var k = cssKey(key);
        $all('.rg-gl.is-active .rg-line[data-key="' + k + '"], .rg-labels.is-active .rg-mlabel[data-key="' + k + '"]')
            .forEach(function (el) { el.classList.add('is-focus'); });
        var label = document.querySelector('.rg-labels.is-active .rg-mlabel[data-key="' + k + '"]');
        if (howto && label) {
            document.getElementById('rg-howto-label').textContent = label.getAttribute('data-label') || '';
            document.getElementById('rg-howto-text').textContent = label.getAttribute('data-howto') || '';
            howto.hidden = !label.getAttribute('data-howto');
        }
    }

    $all('.rg-tab').forEach(function (tab, i, tabs) {
        tab.tabIndex = tab.classList.contains('is-active') ? 0 : -1;
        tab.addEventListener('click', function () { activate(tab.getAttribute('data-garment')); });
        tab.addEventListener('keydown', function (e) {
            var step = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
            if (e.key === 'Home') step = -i;
            if (e.key === 'End') step = tabs.length - 1 - i;
            if (!step) return;
            e.preventDefault();
            var next = tabs[(i + step + tabs.length) % tabs.length];
            activate(next.getAttribute('data-garment'), true);
        });
    });

    $all('.rg-mlabel').forEach(function (label) {
        var key = label.getAttribute('data-key');
        label.addEventListener('focusin', function () { highlight(key); });
        label.addEventListener('mouseenter', function () { highlight(key); });
    });
    $all('.rg-line').forEach(function (line) {
        line.addEventListener('click', function () {
            var key = line.getAttribute('data-key');
            highlight(key);
            var input = document.querySelector('.rg-labels.is-active .rg-input[data-key="' + cssKey(key) + '"]');
            if (input) input.focus();
        });
    });

    var fromHash = (location.hash || '').replace(/^#piece-/, '');
    if (fromHash && document.querySelector('.rg-tab[data-garment="' + cssKey(fromHash) + '"]')) {
        activate(fromHash);
    } else if (area) {
        var firstLabel = document.querySelector('.rg-labels.is-active .rg-mlabel');
        highlight(firstLabel ? firstLabel.getAttribute('data-key') : '');
    }

    var printBtn = document.getElementById('rg-print');
    if (printBtn) printBtn.addEventListener('click', function () { window.print(); });

    /* ---------- Player search (global), shared by makers and assignments ---------- */

    /*
     * opts.scope: 'all' (default) searches every kingdom, ranking this one
     * first; 'kingdom' searches only KID and its principalities.
     * opts.place(input, results): positions the dropdown before it opens (a
     * dropdown inside a modal must be position:fixed or the modal clips it).
     */
    function playerSearch(input, hidden, results, onChange, opts) {
        if (!input || !hidden || !results) return;
        opts = opts || {};
        var scopeParam = opts.scope === 'kingdom' ? '' : '&scope=all';
        function open() {
            if (opts.place) opts.place(input, results);
            results.classList.add('kn-ac-open');
        }
        var timer = null;
        var seq = 0;
        var focused = -1;

        // Closing also drops any search still on its way, so it cannot reopen the list.
        function close() { clearTimeout(timer); seq++; results.classList.remove('kn-ac-open'); results.innerHTML = ''; focused = -1; }
        function items() { return $all('.kn-ac-item', results); }
        function setFocus(i) {
            var list = items();
            list.forEach(function (el, j) { el.classList.toggle('kn-ac-focused', j === i); });
            focused = i;
            if (list[i]) list[i].scrollIntoView({ block: 'nearest' });
        }
        function pick(el) {
            input.value = el.getAttribute('data-name');
            hidden.value = el.getAttribute('data-id');
            close();
            onChange(hidden.value);
        }
        function render(list) {
            results.innerHTML = '';
            if (!list.length) {
                var none = document.createElement('div');
                none.className = 'kn-ac-empty';
                none.textContent = 'No players found.';
                results.appendChild(none);
            }
            list.forEach(function (p) {
                var el = document.createElement('div');
                el.className = 'kn-ac-item';
                el.setAttribute('role', 'option');
                el.setAttribute('data-id', String(parseInt(p.MundaneId, 10) || 0));
                el.setAttribute('data-name', String(p.Persona || ''));
                el.appendChild(document.createTextNode(String(p.Persona || '')));
                if (p.KAbbr || p.PAbbr) {
                    var abbr = document.createElement('small');
                    abbr.textContent = '(' + String(p.KAbbr || '') + ':' + String(p.PAbbr || '') + ')';
                    el.appendChild(document.createTextNode(' '));
                    el.appendChild(abbr);
                }
                el.addEventListener('mousedown', function (e) { e.preventDefault(); pick(el); });
                results.appendChild(el);
            });
            open();
        }

        input.addEventListener('input', function () {
            hidden.value = '';
            onChange('');
            clearTimeout(timer);
            var q = input.value.trim();
            if (q.length < 2) { close(); return; }
            timer = setTimeout(function () {
                var mine = ++seq;
                fetch(UIR + 'KingdomAjax/playersearch/' + encodeURIComponent(KID) + scopeParam + '&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (list) { if (mine === seq) render(Array.isArray(list) ? list : []); })
                    .catch(function () { if (mine === seq) close(); });
            }, DEBOUNCE);
        });
        input.addEventListener('keydown', function (e) {
            var list = items();
            if (!results.classList.contains('kn-ac-open')) return;
            // Escape closes only the list, never the modal around it (the
            // modal's own Escape handler listens on the document).
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); return; }
            if (!list.length) return;
            if (e.key === 'ArrowDown') { e.preventDefault(); setFocus(Math.min(list.length - 1, focused + 1)); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); setFocus(Math.max(0, focused - 1)); }
            else if (e.key === 'Enter' && focused >= 0) { e.preventDefault(); pick(list[focused]); }
        });
        document.addEventListener('click', function (e) {
            if (!results.contains(e.target) && e.target !== input) close();
        });
    }

    /**
     * Swaps a row's buttons for "Sure? [Yes] [Cancel]"; Yes runs onYes(restore).
     * blocked(), when given, is asked again at Yes: true puts the buttons back.
     */
    function confirmInRow(holder, question, yesText, onYes, blocked) {
        if (!holder || holder.querySelector('.rg-confirm')) return;
        var saved = Array.prototype.slice.call(holder.childNodes);
        saved.forEach(function (n) { holder.removeChild(n); });
        var box = document.createElement('span');
        box.className = 'rg-confirm';
        box.setAttribute('role', 'group');
        var q = document.createElement('span');
        q.textContent = question;
        var yes = document.createElement('button');
        yes.type = 'button';
        yes.className = 'rg-btn rg-btn-small rg-btn-danger rg-confirm-yes';
        yes.textContent = yesText;
        var no = document.createElement('button');
        no.type = 'button';
        no.className = 'rg-btn rg-btn-small rg-btn-ghost rg-confirm-no';
        no.textContent = 'Cancel';
        box.appendChild(q);
        box.appendChild(yes);
        box.appendChild(no);
        holder.appendChild(box);
        no.focus();
        no.addEventListener('click', function () {
            holder.removeChild(box);
            saved.forEach(function (n) { holder.appendChild(n); });
        });
        yes.addEventListener('click', function () {
            if (blocked && blocked()) {
                holder.removeChild(box);
                saved.forEach(function (n) { holder.appendChild(n); });
                return;
            }
            yes.disabled = true;
            no.disabled = true;
            onYes(function restore() {
                if (box.parentNode) holder.removeChild(box);
                saved.forEach(function (n) { holder.appendChild(n); });
            });
        });
    }

    if (page.id === 'rg-work') { initWork(); return; }
    if (page.id === 'kn-rgc') { initCoordinators(); return; }

    /* ---------- The maker's work list ---------- */

    function initWork() {
        var table = document.getElementById('rg-work-table');
        var msg = document.getElementById('rg-work-msg');
        if (!table) return;
        var rows = table.querySelectorAll('tbody tr').length;
        if (window.jQuery && window.jQuery.fn && window.jQuery.fn.DataTable) {
            window.jQuery(table).DataTable({
                paging: rows > 25,
                pageLength: 25,
                searching: rows > 10,
                info: rows > 25,
                lengthChange: false,
                autoWidth: false,
                order: [[2, 'asc']],
                columnDefs: [{ targets: 'rg-col-actions', orderable: false }],
                language: { emptyTable: 'Nothing is assigned to you right now.' },
                dom: "<'ork-dt-top'lf>rt<'ork-dt-bot'ip>"
            });
        }
        table.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('.rg-work-done') : null;
            if (!btn) return;
            var row = btn.closest('tr');
            var id = row ? row.getAttribute('data-assignment-id') : '';
            confirmInRow(btn.parentNode, 'Finished? You will no longer see this piece.', 'Mark done', function (restore) {
                post('done/' + encodeURIComponent(id), {}).then(function (r) {
                    if (r.status === 0) { reloadWith('Marked done. Thank you!'); return; }
                    restore();
                    say(msg, r, true);
                });
            });
        });
    }

    /* ---------- Kingdom Admin: Regalia Coordinators ---------- */

    function initCoordinators() {
        var list = document.getElementById('kn-rgc-list');
        var empty = document.getElementById('kn-rgc-empty');
        var msg = document.getElementById('kn-rgc-msg');
        var addBtn = document.getElementById('kn-rgc-add');
        var search = document.getElementById('kn-rgc-search');
        var hidden = document.getElementById('kn-rgc-id');
        var picked = '';
        if (!list || !addBtn || !search || !hidden) return;

        // Officers with kingdom edit authority only: the panel sits in its own modal.
        var overlay = document.getElementById('kn-rgc-overlay');
        var opener = document.getElementById('kn-rgc-open');
        if (overlay && opener) {
            var closeOverlay = function () {
                if (overlay.hidden) return;
                overlay.hidden = true;
                document.body.style.overflow = '';
                opener.focus();
            };
            opener.addEventListener('click', function () {
                overlay.hidden = false;
                document.body.style.overflow = 'hidden';
                search.focus();
            });
            // Tab stays inside the open modal.
            overlay.addEventListener('keydown', function (e) {
                if (e.key !== 'Tab' || overlay.hidden) return;
                var stops = $all('a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])', overlay)
                    .filter(function (el) { return el.getClientRects().length > 0; });
                if (!stops.length) return;
                var first = stops[0];
                var last = stops[stops.length - 1];
                if (e.shiftKey && (document.activeElement === first || !overlay.contains(document.activeElement))) {
                    e.preventDefault();
                    last.focus();
                } else if (!e.shiftKey && document.activeElement === last) {
                    e.preventDefault();
                    first.focus();
                }
            });
            document.getElementById('kn-rgc-close').addEventListener('click', closeOverlay);
            var downOnSelf = false;
            overlay.addEventListener('mousedown', function (e) { downOnSelf = e.target === overlay; });
            overlay.addEventListener('click', function (e) { if (downOnSelf && e.target === overlay) closeOverlay(); });
            document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeOverlay(); });
        }

        // The panel opens and closes like the Admin modal's other panels.
        var hdr = document.getElementById('kn-rgc-hdr');
        var body = document.getElementById('kn-rgc-body');
        var chev = document.getElementById('kn-rgc-chev');
        if (hdr && body) {
            hdr.addEventListener('click', function () {
                var opening = body.hidden;
                body.hidden = !opening;
                hdr.setAttribute('aria-expanded', opening ? 'true' : 'false');
                if (chev) chev.classList.toggle('kn-admin-chevron-open', opening);
            });
        }

        function refreshEmpty() { if (empty) empty.hidden = list.children.length > 0; }

        var why = {};
        try { why = JSON.parse(list.getAttribute('data-why') || '{}') || {}; } catch (e) { why = {}; }

        /** One coordinator row, built from text only; inactive is '' when it grants today. */
        function rowFor(id, persona, inactive) {
            var li = document.createElement('li');
            li.className = 'kn-rgc-row';
            li.setAttribute('data-mundane-id', String(parseInt(id, 10) || 0));
            var name = document.createElement('a');
            name.className = 'kn-rgc-name';
            name.href = UIR + 'Player/profile/' + (parseInt(id, 10) || 0);
            name.textContent = persona;
            var actions = document.createElement('span');
            actions.className = 'rg-row-actions';
            var rm = document.createElement('button');
            rm.type = 'button';
            rm.className = 'rg-btn rg-btn-small rg-btn-ghost kn-rgc-remove';
            rm.textContent = 'Remove';
            actions.appendChild(rm);
            var who = document.createElement('span');
            who.className = 'kn-rgc-who';
            who.appendChild(name);
            if (inactive) {
                li.classList.add('is-inactive');
                var pill = document.createElement('span');
                pill.className = 'kn-rgc-inactive';
                pill.textContent = 'Inactive';
                var reason = document.createElement('span');
                reason.className = 'kn-rgc-why';
                reason.textContent = why[inactive] || 'This grants nothing for now.';
                who.appendChild(document.createTextNode(' '));
                who.appendChild(pill);
                who.appendChild(document.createTextNode(' '));
                who.appendChild(reason);
            }
            li.appendChild(who);
            li.appendChild(actions);
            return li;
        }

        playerSearch(search, hidden, document.getElementById('kn-rgc-results'), function (id) {
            addBtn.disabled = !id;
            picked = id ? search.value : '';
        }, {
            scope: 'kingdom',
            place: function (input, results) {
                if (typeof window.tnPositionAcFixed === 'function') window.tnPositionAcFixed(input, results);
            }
        });

        addBtn.addEventListener('click', function () {
            var id = hidden.value;
            if (!id) return;
            if (list.querySelector('[data-mundane-id="' + (parseInt(id, 10) || 0) + '"]')) {
                say(msg, 'Already a regalia coordinator.', false);
                return;
            }
            addBtn.disabled = true;
            say(msg, '', false);
            post('addcoordinator/' + encodeURIComponent(KID), { MundaneId: id }).then(function (r) {
                if (r.status === 0) {
                    list.appendChild(rowFor(id, picked, r.active === false ? String(r.inactive || 'standing') : ''));
                    refreshEmpty();
                    search.value = '';
                    hidden.value = '';
                    picked = '';
                    // active is null when their standing could not be read just now.
                    say(msg, r.active === false ? 'Coordinator added, but inactive for now.'
                        : (r.active === true ? 'Coordinator added.' : 'Coordinator added. Reload the page to see whether they are active.'), false);
                    return;
                }
                addBtn.disabled = false;
                say(msg, r, true);
            });
        });

        list.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('.kn-rgc-remove') : null;
            if (!btn) return;
            var row = btn.closest('.kn-rgc-row');
            var id = row ? row.getAttribute('data-mundane-id') : '';
            confirmInRow(btn.parentNode, 'Remove this coordinator?', 'Remove', function (restore) {
                post('removecoordinator/' + encodeURIComponent(KID), { MundaneId: id }).then(function (r) {
                    if (r.status === 0) {
                        row.parentNode.removeChild(row);
                        refreshEmpty();
                        say(msg, 'Coordinator removed.', false);
                        return;
                    }
                    restore();
                    say(msg, r, true);
                });
            });
        });
        refreshEmpty();
    }

    /* ---------- Picked makers (the player only) ---------- */

    var makerAdd = document.getElementById('rg-maker-add');
    var makerMsg = document.getElementById('rg-maker-msg');
    if (makerAdd) {
        var makerId = document.getElementById('rg-maker-id');
        playerSearch(document.getElementById('rg-maker-search'), makerId, document.getElementById('rg-maker-results'), function (id) {
            makerAdd.disabled = !id;
        });
        makerAdd.addEventListener('click', function () {
            if (!makerId.value || blockedByEdits(makerMsg)) return;
            makerAdd.disabled = true;
            post('addmaker', { MakerId: makerId.value }).then(function (r) {
                if (r.status === 0) { reloadWith('Maker added.'); return; }
                say(makerMsg, r, true);
                makerAdd.disabled = false;
            });
        });
    }
    page.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('.rg-maker-remove') : null;
        if (!btn) return;
        var row = btn.closest('.rg-maker');
        var id = row ? row.getAttribute('data-maker-id') : '';
        if (blockedByEdits(makerMsg)) return;
        confirmInRow(btn.parentNode, 'Remove this maker?', 'Remove', function (restore) {
            post('removemaker', { MakerId: id }).then(function (r) {
                if (r.status === 0) { reloadWith('Maker removed.'); return; }
                restore();
                say(makerMsg, r, true);
            });
        }, function () { return blockedByEdits(makerMsg); });
    });

    /* ---------- Assignments (officers and coordinators) ---------- */

    var asgTable = document.getElementById('rg-asg-table');
    if (asgTable) {
        var rows = asgTable.querySelectorAll('tbody tr').length;
        if (window.jQuery && window.jQuery.fn && window.jQuery.fn.DataTable) {
            window.jQuery(asgTable).DataTable({
                paging: rows > 10,
                searching: rows > 10,
                info: rows > 10,
                lengthChange: false,
                autoWidth: false,
                order: [[2, 'asc']],
                columnDefs: [{ targets: 'rg-col-actions', orderable: false }],
                language: { emptyTable: 'No open assignments.' },
                dom: "<'ork-dt-top'lf>rt<'ork-dt-bot'ip>"
            });
        }
        var asgMsg = document.getElementById('rg-assign-msg');
        var asgBtn = document.getElementById('rg-assign-btn');
        var asgMaker = document.getElementById('rg-assign-maker');
        playerSearch(document.getElementById('rg-assign-search'), asgMaker, document.getElementById('rg-assign-results'), function (id) {
            asgBtn.disabled = !id;
        });
        asgBtn.addEventListener('click', function () {
            if (!asgMaker.value || blockedByEdits(asgMsg)) return;
            asgBtn.disabled = true;
            post('assign/' + encodeURIComponent(PID), {
                MakerId: asgMaker.value,
                Garment: document.getElementById('rg-assign-garment').value
            }).then(function (r) {
                if (r.status === 0) { reloadWith('Maker assigned. They have been notified.'); return; }
                say(asgMsg, r, true);
                asgBtn.disabled = false;
            });
        });
        asgTable.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('.rg-asg-renew, .rg-asg-remove') : null;
            if (!btn) return;
            var row = btn.closest('tr');
            var id = row ? row.getAttribute('data-assignment-id') : '';
            if (blockedByEdits(asgMsg)) return;
            if (btn.classList.contains('rg-asg-renew')) {
                btn.disabled = true;
                post('renew/' + encodeURIComponent(id), {}).then(function (r) {
                    if (r.status === 0) { reloadWith('Access renewed for six months from today.'); return; }
                    btn.disabled = false;
                    say(asgMsg, r, true);
                });
                return;
            }
            confirmInRow(btn.parentNode, 'End this maker’s access?', 'Remove', function (restore) {
                post('remove/' + encodeURIComponent(id), {}).then(function (r) {
                    if (r.status === 0) { reloadWith('Assignment removed.'); return; }
                    restore();
                    say(asgMsg, r, true);
                });
            }, function () { return blockedByEdits(asgMsg); });
        });
    }

    if (!CAN_EDIT) return;

    /* ---------- The player's own editing ---------- */

    var saveBar = document.getElementById('rg-savebar');
    var status = document.getElementById('rg-status');
    var saveBtn = document.getElementById('rg-save');
    var discardBtn = document.getElementById('rg-discard');
    var busy = false;

    /** The current value of every field, one entry per key. */
    function current() {
        var out = {};
        $all('.rg-input').forEach(function (el) {
            var k = el.getAttribute('data-key');
            if (!(k in out)) out[k] = { value: el.value, orig: el.getAttribute('data-orig') || '', el: el };
        });
        $all('.rg-choice').forEach(function (fs) {
            var k = fs.getAttribute('data-key');
            var checked = fs.querySelector('.rg-choice-input:checked');
            out[k] = { value: checked ? checked.value : '', orig: fs.getAttribute('data-orig') || '', el: fs };
        });
        return out;
    }

    function normalise(kind, v) {
        if (kind === 'length') return v.trim().replace(',', '.');
        return v;
    }

    /** 62.50 typed over a stored 62.5 is no change. Only plain numbers compare. */
    function sameNumber(a, b) {
        var re = /^\d+(\.\d+)?$/;
        return re.test(a) && re.test(b) && Number(a) === Number(b);
    }

    function changed() {
        var all = current();
        var out = {};
        Object.keys(all).forEach(function (k) {
            var f = all[k];
            var kind = f.el.getAttribute('data-kind');
            var v = normalise(kind, f.value);
            if (v === f.orig || (kind === 'length' && sameNumber(v, f.orig))) return;
            out[k] = { value: v, el: f.el, kind: kind };
        });
        return out;
    }

    pendingEdits = function () { return Object.keys(changed()).length > 0; };

    /** After edits are stored: they are the new baseline, so they are not sent again. */
    function markSaved(edits) {
        Object.keys(edits).forEach(function (k) {
            $all('.rg-input[data-key="' + cssKey(k) + '"]').forEach(function (el) {
                el.setAttribute('data-orig', edits[k].value);
                el.value = edits[k].value;
            });
            $all('.rg-choice[data-key="' + cssKey(k) + '"]').forEach(function (fs) { fs.setAttribute('data-orig', edits[k].value); });
        });
    }

    function refreshBar() {
        var n = Object.keys(changed()).length;
        saveBar.hidden = n === 0 && !status.classList.contains('is-error');
        if (!busy && !status.classList.contains('is-error')) {
            status.textContent = n === 1 ? 'You have 1 unsaved change.' : 'You have ' + n + ' unsaved changes.';
        }
    }

    function clearErrors() {
        $all('.rg-input.is-invalid').forEach(function (el) { el.classList.remove('is-invalid'); el.removeAttribute('aria-invalid'); });
        $all('.rg-field-error').forEach(function (el) { el.hidden = true; el.textContent = ''; });
        $all('.rg-mlabel.has-error').forEach(function (el) { el.classList.remove('has-error'); });
        status.classList.remove('is-error');
    }

    function fieldLabel(key) {
        var l = document.querySelector('.rg-mlabel[data-key="' + cssKey(key) + '"]');
        if (l) return l.getAttribute('data-label');
        var s = document.querySelector('[data-key="' + cssKey(key) + '"]');
        var sf = s ? s.closest('.rg-sfield') : null;
        var lab = sf ? sf.querySelector('.rg-sfield-label') : null;
        return lab ? lab.textContent : key;
    }

    /** Marks one field wrong, shows its piece, and says so in the save bar. */
    function fieldError(key, msg) {
        var k = cssKey(key);
        var input = null;
        $all('.rg-input[data-key="' + k + '"]').forEach(function (el) {
            el.classList.add('is-invalid');
            el.setAttribute('aria-invalid', 'true');
            if (!input || el.closest('.is-active')) input = el;
        });
        $all('.rg-field-error[data-key="' + k + '"]').forEach(function (el) {
            el.textContent = msg;
            el.hidden = false;
            var box = el.closest('.rg-mlabel');
            if (box) box.classList.add('has-error');
        });
        var holder = input ? input.closest('[data-garment]') : null;
        if (holder && !holder.classList.contains('is-active') && holder.closest('#rg-area')) {
            activate(holder.getAttribute('data-garment'));
            input = document.querySelector('.rg-labels.is-active .rg-input[data-key="' + k + '"]') || input;
        }
        status.textContent = fieldLabel(key) + ': ' + msg;
        status.classList.add('is-error');
        saveBar.hidden = false;
        if (input) input.focus();
    }

    var LENGTH_RE = { in: /^\d{1,3}(\.\d{1,3})?$/, cm: /^\d{1,3}(\.\d{1,2})?$/ };
    var LENGTH_MSG = {
        in: 'Use a number above zero with up to three decimals, like 62.5.',
        cm: 'Use a number above zero with up to two decimals, like 158.75.'
    };

    /** Checks the changed lengths in the unit they were typed in; true when all are fine. */
    function validate(edits, unit) {
        var keys = Object.keys(edits);
        for (var i = 0; i < keys.length; i++) {
            var e = edits[keys[i]];
            if (e.kind === 'length' && e.value !== '' && (!LENGTH_RE[unit].test(e.value) || parseFloat(e.value) <= 0)) {
                fieldError(keys[i], LENGTH_MSG[unit]);
                return false;
            }
        }
        return true;
    }

    /** Saves the changed fields (plus extra form fields); resolves to the envelope. */
    function saveChanges(edits, extra) {
        var fields = {};
        Object.keys(edits).forEach(function (k) { fields['Fields[' + k + ']'] = edits[k].value; });
        Object.keys(extra || {}).forEach(function (k) { fields[k] = extra[k]; });
        return post('save/' + encodeURIComponent(PID), fields);
    }

    function showSaveError(r) {
        if (r.field && r.field !== 'Fields' && r.field !== 'Unit' && r.field !== 'Silhouette' && document.querySelector('[data-key="' + cssKey(r.field) + '"]')) {
            fieldError(r.field, errorOf(r));
            return;
        }
        say(status, r, true);
        saveBar.hidden = false;
    }

    function setBusy(on) {
        busy = on;
        saveBtn.disabled = on;
        discardBtn.disabled = on;
        $all('input[name="rg-unit"], input[name="rg-silhouette"]').forEach(function (el) { el.disabled = on; });
    }

    page.addEventListener('input', function (e) {
        var el = e.target;
        if (!el.classList || !el.classList.contains('rg-input')) return;
        var k = el.getAttribute('data-key');
        // A measurement shared by two pieces has one input on each tab.
        $all('.rg-input[data-key="' + cssKey(k) + '"]').forEach(function (other) {
            if (other !== el) other.value = el.value;
        });
        if (el.classList.contains('is-invalid')) {
            $all('.rg-input[data-key="' + cssKey(k) + '"]').forEach(function (o) { o.classList.remove('is-invalid'); o.removeAttribute('aria-invalid'); });
            $all('.rg-field-error[data-key="' + cssKey(k) + '"]').forEach(function (m) {
                m.hidden = true;
                var box = m.closest('.rg-mlabel');
                if (box) box.classList.remove('has-error');
            });
            status.classList.remove('is-error');
        }
        refreshBar();
    });
    page.addEventListener('change', function (e) {
        if (e.target.classList && e.target.classList.contains('rg-choice-input')) refreshBar();
    });

    saveBtn.addEventListener('click', function () {
        if (busy) return;
        clearErrors();
        var edits = changed();
        if (!Object.keys(edits).length) { refreshBar(); return; }
        if (!validate(edits, UNIT)) return;
        setBusy(true);
        status.textContent = 'Saving…';
        saveChanges(edits).then(function (r) {
            if (r.status === 0) { reloadWith('Saved.'); return; }
            setBusy(false);
            showSaveError(r);
        });
    });

    discardBtn.addEventListener('click', function () {
        clearErrors();
        $all('.rg-input').forEach(function (el) { el.value = el.getAttribute('data-orig') || ''; });
        $all('.rg-choice').forEach(function (fs) {
            var orig = fs.getAttribute('data-orig') || '';
            $all('.rg-choice-input', fs).forEach(function (r) { r.checked = r.value === orig; });
        });
        refreshBar();
    });

    /* Silhouette: saves on its own (only that field) and redraws at once. */
    var shownShape = page.getAttribute('data-silhouette');
    function showShape(shape) {
        $all('.rg-figure').forEach(function (svg) {
            svg.classList.toggle('is-current', svg.getAttribute('data-silhouette') === shape);
        });
        var focusedLabel = document.querySelector('.rg-labels.is-active .rg-mlabel.is-focus');
        highlight(focusedLabel ? focusedLabel.getAttribute('data-key') : '');
    }
    $all('input[name="rg-silhouette"]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            if (!radio.checked || busy) return;
            var prev = shownShape;
            shownShape = radio.value;
            showShape(radio.value);
            post('save/' + encodeURIComponent(PID), { Silhouette: radio.value }).then(function (r) {
                if (r.status === 0) {
                    page.setAttribute('data-silhouette', radio.value);
                    toast('Silhouette saved.');
                    return;
                }
                shownShape = prev;
                var back = document.getElementById('rg-shape-' + cssKey(prev));
                if (back) back.checked = true;
                showShape(prev);
                toast(errorOf(r), true);
            });
        });
    });

    /*
     * Units: any unsaved edits are saved first, in the unit they were typed
     * in; then the unit is saved and the page redraws from the server.
     */
    $all('input[name="rg-unit"]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            if (!radio.checked || busy) return;
            var revert = function () {
                var back = document.getElementById('rg-unit-' + UNIT);
                if (back) back.checked = true;
            };
            clearErrors();
            var edits = changed();
            if (!validate(edits, UNIT)) { revert(); return; }
            setBusy(true);
            var first = Object.keys(edits).length ? saveChanges(edits) : Promise.resolve({ status: 0 });
            first.then(function (r) {
                if (r.status !== 0) { setBusy(false); revert(); showSaveError(r); return null; }
                markSaved(edits);
                return post('save/' + encodeURIComponent(PID), { Unit: radio.value });
            }).then(function (r) {
                if (!r) return;
                if (r.status === 0) { reloadWith(radio.value === 'cm' ? 'Now showing centimetres.' : 'Now showing inches.'); return; }
                setBusy(false);
                revert();
                toast(errorOf(r), true);
                refreshBar();
            });
        });
    });
})();
