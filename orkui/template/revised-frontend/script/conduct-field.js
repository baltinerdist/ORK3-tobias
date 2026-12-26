/* The tick-all-that-apply fields for disciplinary matters, wherever a form has them:
   _conduct_field.tpl and _authority_field.tpl. Each is a .dr-code fieldset with one list
   of boxes, an Other box and the text it opens. */
window.orkConduct = (function () {
	'use strict';
	function parts(field) {
		return { boxes: field.querySelectorAll('input[type=checkbox][name]:not([name="AuthorityOfficers[]"])'), other: field.querySelector('.dr-other-box'), text: field.querySelector('input[type=text]') };
	}
	/* p is what parts() gives. */
	function anyTicked(p) { return p.other.checked || Array.from(p.boxes).some(function (b) { return b.checked; }); }
	/* DisciplinaryAuthority::form() with no one to offer. */
	var NOBODY = { officers: [], seats: [], places: [] };
	function fields(form) { return Array.from(form.querySelectorAll('.dr-code')); }

	document.addEventListener('change', function (e) {
		if (e.target.name === 'AuthorityBodies[]') { showOfficers(e.target.closest('fieldset')); }
		if (!e.target.classList || !e.target.classList.contains('dr-other-box')) { return; }
		var text = parts(e.target.closest('fieldset')).text;
		// Disabled too, or a plain form post would still send what is hidden.
		text.hidden = text.disabled = !e.target.checked;
		if (e.target.checked) { text.focus(); }
	});

	/* ---- The officers under Park officers and Kingdom officers ---- */
	function el(tag, props) { return Object.assign(document.createElement(tag), props || {}); }
	function officerBox(o, on) {
		var label = el('label', { className: 'dr-check' });
		label.append(el('input', { type: 'checkbox', name: 'AuthorityOfficers[]', value: o.value, checked: on }), el('span', { textContent: o.label }));
		return label;
	}
	/* Only those of a body that is ticked are shown, or sent by a plain form post. */
	function showOfficers(field) {
		field.querySelectorAll('.dr-officers').forEach(function (box) {
			var on = field.querySelector('[name="AuthorityBodies[]"][value="' + box.dataset.body + '"]').checked;
			box.hidden = !on;
			box.querySelectorAll('input, select').forEach(function (i) { i.disabled = !on; });
		});
	}
	/* form is DisciplinaryAuthority::form(): those chosen, as stored, then who else is in office now. */
	function drawOfficers(field, form, none) {
		field.querySelectorAll('.dr-officers').forEach(function (box) {
			var mine = function (o) { return o.value.indexOf(box.dataset.body + ':') === 0; };
			var chosen = form.officers.filter(mine), values = chosen.map(function (o) { return o.value; });
			var places = form.places.filter(mine);
			box.textContent = '';
			if (!places.length && !chosen.length) {
				box.append(el('p', { className: 'ork-note-hint', textContent: none || 'Choose the player first.' }));
				return;
			}
			chosen.forEach(function (o) { box.append(officerBox(o, true)); });
			form.seats.filter(mine).forEach(function (o) { if (values.indexOf(o.value) === -1) { box.append(officerBox(o, false)); } });
			if (places.length) { box.append(formerOfficer(field, box, places)); }
		});
		showOfficers(field);
	}
	/* Offer players in results as input is typed in; pick is given the one chosen. Those of
	   kingdom are listed first (0 for none). */
	function searchPlayers(input, results, uir, kingdom, pick) {
		var timer = 0, asked = 0;
		// Enter would otherwise submit the form half written.
		input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
		input.addEventListener('input', function () {
			var q = input.value.trim(), mine = ++asked;
			clearTimeout(timer);
			if (q.length < 2) { results.textContent = ''; return; }
			timer = setTimeout(function () {
				fetch(uir + 'KingdomAjax/playersearch/' + kingdom + '&scope=all&include_inactive=1&include_suspended=1&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
					.then(function (r) { return r.json(); })
					.then(function (list) {
						if (mine !== asked) { return; }
						results.textContent = list.length ? '' : 'No players found.';
						list.slice(0, 10).forEach(function (p) {
							var b = el('button', { type: 'button', textContent: p.Persona + ' (' + [p.KAbbr, p.PAbbr].filter(Boolean).join(':') + ')' });
							b.addEventListener('click', function () { pick(p); });
							results.append(b);
						});
					})
					.catch(function () { results.textContent = 'Search is not working right now.'; });
			}, 250);
		});
	}
	var formers = 0;
	/* Name someone who held an office at the time but is not in it now. */
	function formerOfficer(field, box, places) {
		var more = el('details'), office = el('select'), who = el('input', { type: 'search', placeholder: 'Search players', autocomplete: 'off' }), results = el('div', { className: 'dr-results' });
		// The same fields are on a page more than once.
		var id = 'dr-former-' + (++formers);
		office.id = id + '-office';
		who.id = id + '-who';
		places.forEach(function (p) {
			JSON.parse(box.dataset.roles).forEach(function (role) { office.append(el('option', { value: p.value + ':' + role, textContent: p.label + ' ' + role })); });
		});
		more.append(el('summary', { textContent: 'Add someone who held an office at the time' }),
			el('label', { htmlFor: office.id, textContent: 'Office they held' }), office,
			el('label', { htmlFor: who.id, textContent: 'Who held it' }), who, results);
		function pick(p) {
			var value = office.value + ':' + Number(p.MundaneId);
			var there = Array.from(box.querySelectorAll('input[type=checkbox]')).filter(function (i) { return i.value === value; })[0];
			if (!there) {
				var added = officerBox({ value: value, label: p.Persona + ' (' + office.selectedOptions[0].textContent + ')' }, true);
				box.insertBefore(added, more);
				there = added.querySelector('input');
			}
			there.checked = true;
			who.value = '';
			results.textContent = '';
			more.open = false;
			there.focus();
		}
		searchPlayers(who, results, field.dataset.uir, 0, pick);
		return more;
	}
	/* ---- Messages, each beside the field it is about ---- */
	function clearErrors(form) { form.querySelectorAll('.dr-field-error').forEach(function (p) { p.remove(); }); }
	/* Put message after the field at, bring it into view and move there. */
	function showError(at, message) {
		var p = el('p', { className: 'ork-note-error dr-field-error', textContent: message });
		p.setAttribute('role', 'alert');
		at.after(p);
		if (at.closest('form, .dr-modal-body').querySelector('.dr-field-error') !== p) { return; }
		var control = at.matches('input, select, textarea') ? at : at.querySelector('input:not([hidden]):not(:disabled)');
		if (control) { control.focus({ preventScroll: true }); }
		(at.offsetHeight > 200 ? p : at).scrollIntoView({ block: 'center' });
	}
	/* Show a refusal from the server beside the field it is about. False when it is about neither. */
	function place(form, message) {
		var about = /Code of Conduct/.test(message) ? 'conduct' : (/Disciplinary Authority|officers? (who )?conducted|at most \d+ officers|find that office/.test(message) ? 'authority' : '');
		var field = about && form.querySelector('.dr-code[data-cites=' + about + ']:not([hidden])');
		if (field) { showError(field, message); }
		return Boolean(field);
	}

	/* ---- The full wording of the Code ---- */
	document.addEventListener('click', function (e) {
		var b = e.target.closest && e.target.closest('.dr-wording');
		if (!b) { return; }
		var open = b.closest('fieldset').classList.toggle('dr-full');
		b.setAttribute('aria-expanded', open);
		b.textContent = open ? 'Hide the full wording' : 'Show the full wording';
	});

	function start() { document.querySelectorAll('.dr-code[data-form]').forEach(function (f) { drawOfficers(f, JSON.parse(f.dataset.form)); }); }
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }

	function set(field, items, other, form) {
		var p = parts(field);
		p.boxes.forEach(function (b) { b.checked = items.indexOf(b.value) !== -1; });
		p.other.checked = other !== '';
		p.text.value = other;
		p.text.hidden = p.text.disabled = other === '';
		if (field.dataset.form) { drawOfficers(field, form && form.places ? form : NOBODY); }
	}

	/* Put what is chosen in form into data. Shows what is missing beside its field and
	   returns a message for beside the button, or '' when all is well. */
	function read(form, data) {
		var wrong = false;
		clearErrors(form);
		function no(field, message) { showError(field, message); wrong = true; }
		fields(form).forEach(function (field) {
			var problem = '';
			var p = parts(field), text = p.other.checked ? p.text.value.trim() : '';
			data.delete(p.boxes[0].name);
			p.boxes.forEach(function (b) { if (b.checked) { data.append(b.name, b.value); } });
			data.set(p.text.name, text);
			if (field.hidden) { return; }
			if (field.disabled) {
				if (field.dataset.cites === 'conduct') { no(field, 'This has not loaded yet. Wait a moment, or try again.'); }
				return;
			}
			if (field.dataset.form) {
				data.delete('AuthorityOfficers[]');
				field.querySelectorAll('.dr-officers:not([hidden])').forEach(function (box) {
					var chosen = box.querySelectorAll('input[type=checkbox]:checked');
					chosen.forEach(function (b) { data.append(b.name, b.value); });
					if (!chosen.length) { problem = problem || 'Choose which ' + box.dataset.body + ' officers conducted this action.'; }
				});
			}
			if (p.other.checked && !text) {
				problem = problem || 'Fill in Other, or untick it.';
			}
			if (field.dataset.required && !anyTicked(p)) {
				problem = field.dataset.cites === 'conduct' ? 'Choose which part of the Code of Conduct this involves, or choose Other and say what.' : 'Choose who conducted this action, or choose Other and say who.';
			}
			if (problem) { no(field, problem); }
		});
		return wrong ? 'Not saved yet. See what is marked in red above.' : '';
	}

	function chosenOfficers(field) {
		return Array.from(field.querySelectorAll('[name="AuthorityOfficers[]"]:checked')).map(function (b) { return { value: b.value, label: b.nextSibling.textContent }; });
	}
	function notice(form, message, retry) {
		var old = form.querySelector('.dr-notice');
		if (old) { old.remove(); }
		if (!message) { return; }
		var box = el('div', { className: 'dr-notice' + (retry ? ' dr-notice-bad' : '') });
		box.setAttribute('role', retry ? 'alert' : 'status');
		box.append(el('span', { textContent: message }));
		if (retry) {
			var b = el('button', { type: 'button', textContent: 'Try again' });
			b.addEventListener('click', retry);
			box.append(b);
		}
		fields(form)[0].before(box);
	}

	/* Empty the fields, for a form that is opened again. */
	function reset(form) {
		clearErrors(form);
		notice(form, '');
		form.dataset.fromSaved = '';
		fields(form).forEach(function (field) { field.keptOfficers = []; set(field, [], ''); });
	}

	/* The player was chosen, or changed. One who is suspended already brings what that
	   suspension says. Otherwise what the officer has chosen so far is kept, except officers
	   of a place the new player does not belong to. Hidden when the player is the viewer. */
	function load(form, uir, player, viewer) {
		var asked = form.dataset.citesPlayer = String(player || '');
		var own = Number(player) === Number(viewer), wait = asked !== '' && !own;
		clearErrors(form);
		notice(form, '');
		// What is there now came from the last player's suspension, not from the officer.
		if (form.dataset.fromSaved) { reset(form); }
		fields(form).forEach(function (field) {
			if (field.dataset.form) {
				var now = chosenOfficers(field);
				if (now.length) { field.keptOfficers = now; }
				drawOfficers(field, NOBODY, wait ? 'Loading\u2026' : '');
			}
			field.hidden = own;
			field.disabled = wait;
		});
		if (!wait) { return; }
		function current() { return form.dataset.citesPlayer === asked; }
		fetch(uir + 'DisciplineAjax/suspension_cites/' + Number(player), { credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (r) {
				if (!current()) { return; }
				if (r.status !== 0) { throw new Error(r.error); }
				var lost = [], replaced = false, fromSaved = false;
				fields(form).forEach(function (field) {
					var saved = r[field.dataset.cites], has = saved.items.length > 0 || saved.other !== '', p = parts(field);
					var had = anyTicked(p);
					// The server lets these stay blank only on a suspension from before they were asked for.
					field.dataset.required = !r.running || has ? '1' : '';
					field.disabled = false;
					if (r.running && has) {
						fromSaved = true;
						replaced = replaced || had;
						set(field, saved.items, saved.other, saved);
					} else if (field.dataset.form) {
						var kept = (field.keptOfficers || []).filter(function (o) {
							return Number(o.value.split(':')[3]) !== Number(player) && saved.places.some(function (place) { return o.value.indexOf(place.value + ':') === 0; });
						});
						lost = (field.keptOfficers || []).filter(function (o) { return kept.indexOf(o) === -1; }).map(function (o) { return o.label; });
						drawOfficers(field, { officers: kept, seats: saved.seats, places: saved.places });
					}
					field.keptOfficers = [];
				});
				form.dataset.fromSaved = fromSaved ? '1' : '';
				if (replaced) {
					notice(form, 'This player is already suspended, so what you chose was replaced with what that suspension says.');
				} else if (lost.length) {
					notice(form, 'You changed the player. Your choices were kept, except officers who do not go with this player: ' + lost.join(', ') + '.');
				}
			})
			.catch(function () {
				if (!current()) { return; }
				// Left disabled: a blank form would look as if nothing had been saved.
				fields(form).forEach(function (field) { if (field.dataset.form) { drawOfficers(field, NOBODY, 'Not loaded.'); } });
				notice(form, 'The Code of Conduct and Disciplinary Authority could not be loaded. If this keeps happening, log in again.', function () { load(form, uir, player, viewer); });
			});
	}

	return { read: read, load: load, reset: reset, showError: showError, clearErrors: clearErrors, place: place, searchPlayers: searchPlayers };
})();
