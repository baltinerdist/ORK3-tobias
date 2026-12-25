/* ===========================================================
 * Officer notes on one award, recommendation, attendance record, park or unit.
 *
 *   ornNotes.mount(element, 'award' | 'recommendation' | 'attendance' | 'park' | 'unit', id)
 *
 * renders the list and the add/edit form into element. Who may read, add or change
 * what is decided by the server (class.Note.php); this only draws the answer. Any
 * .ork-note-btn opens the same panel in the dialog from _note_dialog.tpl. Fires
 * 'ornnotes:changed' on document after a write. No jQuery and no page config: the
 * Recommendations Manager has neither.
 *
 *   ornNotes.mayClose(element)
 *
 * is false when a note is being written in element and the officer chose to keep it. Ask
 * before closing anything a panel is mounted in.
 * =========================================================== */
(function() {
    if (window.ornNotes) return;
    var ov = document.getElementById('ork-note-overlay');
    if (!ov) return;
    var uir = ov.getAttribute('data-uir');
    var uid = 0;

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function fmtDate(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s || '');
        return m ? esc(new Date(+m[1], +m[2] - 1, +m[3]).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' })) : '';
    }
    function today() {
        var d = new Date();
        return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2);
    }
    function by(id, name, office) {
        return (id ? '<a href="' + uir + 'Player/profile/' + (+id) + '">' + esc(name || 'Player #' + id) + '</a>' : esc(name)) + (office ? ' (' + esc(office) + ')' : '');
    }

    function mount(el, type, id, onCount) {
        var state = null;

        function load() {
            return fetch(uir + 'PlayerAjax/subject_notes/' + type + '/' + (+id), { credentials: 'same-origin' })
                .then(function(r) { return r.json(); })
                .then(function(d) {
                    if (d.status !== 0) throw new Error(d.error);
                    state = d;
                    list();
                    if (onCount) onCount(d.Notes.length);
                })
                .catch(function(e) { el.innerHTML = '<p class="ork-note-empty">' + esc(e.message || 'Unable to load notes.') + '</p>'; });
        }
        function post(action, fields) {
            var fd = new FormData();
            Object.keys(fields).forEach(function(k) { fd.append(k, fields[k]); });
            // A park or unit has no player to post to.
            var to = type === 'park' || type === 'unit' ? 'place_note/' + type + '/' + (+id) : 'player/' + state.MundaneId;
            return fetch(uir + 'PlayerAjax/' + to + '/' + action, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function(r) { return r.json(); })
                .then(function(d) { if (d.status !== 0) throw new Error(d.error || 'Could not save.'); })
                .then(function() {
                    return load().then(function() { settle(); document.dispatchEvent(new CustomEvent('ornnotes:changed')); });
                });
        }

        // Redrawing takes away the button that had focus, so say where it goes next.
        function settle() { var b = el.querySelector('[data-act=add], [data-act=edit]'); if (b) b.focus(); }
        function list() {
            var html = state.Notes.length ? '<ul class="ork-note-list">' : '<p class="ork-note-empty">No notes yet.</p>';
            state.Notes.forEach(function(n, i) {
                // Only an award's panel mixes kinds: its own notes and its recommendation's.
                var from = [n.Origin && n.Origin !== n.LevelLabel ? 'From ' + esc(n.Origin) : '', fmtDate(n.Date),
                    n.SubjectType !== type ? 'On the recommendation' : ''].filter(Boolean).join(' &middot; ');
                html += '<li class="ork-note"><div class="ork-note-top"><strong>' + esc(n.Note) + '</strong>'
                    + '<span class="ork-note-level ork-note-level-' + (+n.Level) + '">' + esc(n.LevelLabel) + '</span></div>'
                    + (n.Description ? '<div class="ork-note-text">' + esc(n.Description) + '</div>' : '')
                    + '<div class="ork-note-meta">Entered by ' + (by(n.EnteredById, n.EnteredBy, n.EnteredByOffice) || 'not recorded') + '<br>' + from
                    + (n.EditedById ? '<br>Edited by ' + by(n.EditedById, n.EditedBy, n.EditedByOffice) : '') + '</div>'
                    + (n.CanEdit ? '<div class="ork-note-acts" data-i="' + i + '"><button type="button" data-act="edit">Edit</button><button type="button" data-act="delete">Delete</button></div>' : '')
                    + '</li>';
            });
            if (state.Notes.length) html += '</ul>';
            if (state.CanAdd) html += '<button type="button" class="ork-note-primary" data-act="add"><i class="fas fa-plus" aria-hidden="true"></i> Add Note</button>';
            el.innerHTML = html;
        }

        function form(note) {
            var p = 'ork-note-f' + (++uid);
            var levels = note ? note.Levels : state.Levels;
            el.innerHTML = '<form class="ork-note-form">'
                + '<label for="' + p + 'l">Who can see this</label><select id="' + p + 'l" required>'
                // Who can read it is a deliberate choice, so a new note preselects nothing.
                + (note ? '' : '<option value="">Choose...</option>')
                + levels.map(function(l) {
                    return '<option value="' + l.Level + '" data-hint="' + esc(l.Hint) + '" data-park="' + (+l.ParkId || 0) + '" data-kingdom="' + (+l.KingdomId || 0) + '"' + (note && note.Level === l.Level ? ' selected' : '') + '>' + esc(l.Label) + '</option>';
                }).join('') + '</select><p class="ork-note-hint" aria-live="polite"></p>'
                + '<label for="' + p + 't">Note</label><input id="' + p + 't" type="text" maxlength="200" required value="' + esc(note ? note.Note : '') + '">'
                + '<label for="' + p + 'd">Details (optional)</label><textarea id="' + p + 'd" rows="3" maxlength="1000">' + esc(note ? note.Description : '') + '</textarea>'
                + (type === 'park' ? '' : '<p class="ork-note-hint">Warnings and complaints about a player belong in Disciplinary Records, not in a note.</p>')
                + '<p class="ork-note-error" role="alert"></p>'
                + '<div class="ork-note-btns"><button type="button" data-act="cancel">Cancel</button><button type="submit" class="ork-note-primary">' + (note ? 'Save Changes' : 'Add Note') + '</button></div></form>';
            var f = el.firstChild, sel = f.querySelector('select');
            var hint = function() { f.querySelector('.ork-note-hint').textContent = sel.options[sel.selectedIndex].getAttribute('data-hint') || ''; };
            sel.addEventListener('change', hint);
            hint();
            sel.focus();
            f.addEventListener('submit', function(e) {
                e.preventDefault();
                var save = f.querySelector('[type=submit]');
                save.disabled = true;
                var fields = { Level: sel.value, Note: f.querySelector('input').value, Description: f.querySelector('textarea').value };
                if (note) {
                    fields.NotesId = note.NoteId; fields.Date = note.Date; fields.DateComplete = note.DateComplete;
                } else {
                    fields.SubjectType = type; fields.SubjectId = id; fields.Date = today();
                    // A company can be written about from several places; the option says which.
                    var from = sel.options[sel.selectedIndex];
                    fields.OriginParkId = from.getAttribute('data-park'); fields.OriginKingdomId = from.getAttribute('data-kingdom');
                }
                post(note ? 'editnote' : 'addnote', fields).catch(function(err) {
                    save.disabled = false;
                    save.focus();
                    f.querySelector('.ork-note-error').textContent = err.message;
                });
            });
        }

        el.onclick = function(e) {
            var b = e.target.closest('[data-act]');
            if (!b) return;
            var acts = b.closest('.ork-note-acts');
            var note = acts ? state.Notes[+acts.getAttribute('data-i')] : null;
            var act = b.getAttribute('data-act');
            if (act === 'add') form(null);
            else if (act === 'edit') form(note);
            else if (act === 'cancel') { list(); settle(); }
            else if (act === 'delete') {
                acts.innerHTML = '<span>Delete this note for everyone who can see it?</span><button type="button" data-act="confirm" class="ork-note-danger">Delete</button><button type="button" data-act="cancel">Keep</button>';
                acts.querySelector('button:last-child').focus();
            } else if (act === 'confirm') {
                b.disabled = true;
                post('deletenote', { NotesId: note.NoteId }).catch(function(err) { acts.setAttribute('role', 'alert'); acts.textContent = err.message; });
            }
        };
        el.innerHTML = '<p class="ork-note-empty"><i class="fas fa-spinner fa-spin"></i> Loading&hellip;</p>';
        load();
    }

    // ---- Dialog ----
    var trigger = null, overflow = '';
    function mayClose(root) {
        var typed = Array.prototype.some.call(root.querySelectorAll('.ork-note-form input, .ork-note-form textarea'), function(i) {
            return i.value.trim() !== i.defaultValue.trim();
        });
        return !typed || window.confirm('You have not saved this note. Close and lose what you typed?');
    }
    function close() {
        if (ov.hidden || !mayClose(ov)) return;
        ov.hidden = true;
        document.body.style.overflow = overflow;
        if (trigger && document.body.contains(trigger)) trigger.focus();
    }
    document.addEventListener('click', function(e) {
        var btn = e.target.closest ? e.target.closest('.ork-note-btn') : null;
        if (!btn) return;
        e.preventDefault();
        trigger = btn;
        document.getElementById('ork-note-name').textContent = btn.getAttribute('data-note-name') || '';
        ov.hidden = false;
        overflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        // A fresh node each time, so a slow answer for the last row cannot land in this one.
        var host = document.createElement('div');
        document.getElementById('ork-note-body').replaceChildren(host);
        mount(host, btn.getAttribute('data-note-subject'), btn.getAttribute('data-note-id'), function(n) {
            btn.querySelector('.ork-note-n').textContent = n || '';
        });
        document.getElementById('ork-note-close').focus();
    });
    document.getElementById('ork-note-close').addEventListener('click', close);
    var downOnSelf = false;
    ov.addEventListener('mousedown', function(e) { downOnSelf = e.target === ov; });
    ov.addEventListener('click', function(e) { if (downOnSelf && e.target === ov) close(); });
    document.addEventListener('keydown', function(e) { if (e.key === 'Escape') close(); });

    window.ornNotes = { mount: mount, mayClose: mayClose };
})();
