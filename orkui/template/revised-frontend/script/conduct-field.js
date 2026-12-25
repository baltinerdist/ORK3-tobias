/* The tick-all-that-apply fields for disciplinary matters, wherever a form has them:
   _conduct_field.tpl and _authority_field.tpl. Each is a .dr-code fieldset with one list
   of boxes, an Other box and the text it opens. */
window.orkConduct = (function () {
	'use strict';
	function parts(field) {
		return { boxes: field.querySelectorAll('input[type=checkbox][name]:not([name="AuthorityOfficers[]"])'), other: field.querySelector('.dr-other-box'), text: field.querySelector('input[type=text]') };
	}
	function fields(form) { return Array.from(form.querySelectorAll('.dr-code')); }

	document.addEventListener('change', function (e) {
		if (e.target.name === 'AuthorityBodies[]') { showOfficers(e.target.closest('fieldset')); }
		if (!e.target.classList || !e.target.classList.contains('dr-other-box')) { return; }
		var text = parts(e.target.closest('fieldset')).text;
		text.hidden = !e.target.checked;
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
	function drawOfficers(field, form) {
		field.querySelectorAll('.dr-officers').forEach(function (box) {
			var mine = function (o) { return o.value.indexOf(box.dataset.body + ':') === 0; };
			var chosen = form.officers.filter(mine), values = chosen.map(function (o) { return o.value; });
			var places = form.places.filter(mine);
			box.textContent = '';
			if (!places.length && !chosen.length) {
				box.append(el('p', { className: 'ork-note-hint', textContent: 'Choose the player first.' }));
				return;
			}
			chosen.forEach(function (o) { box.append(officerBox(o, true)); });
			form.seats.filter(mine).forEach(function (o) { if (values.indexOf(o.value) === -1) { box.append(officerBox(o, false)); } });
			if (places.length) { box.append(formerOfficer(field, box, places)); }
		});
		showOfficers(field);
	}
	/* Name someone who held an office at the time but is not in it now. */
	function formerOfficer(field, box, places) {
		var more = el('details'), office = el('select'), who = el('input', { type: 'search', placeholder: 'Search players', autocomplete: 'off' }), results = el('div', { className: 'dr-results' });
		var timer = 0, asked = 0;
		office.setAttribute('aria-label', 'Office they held');
		who.setAttribute('aria-label', 'Who held it');
		places.forEach(function (p) {
			JSON.parse(box.dataset.roles).forEach(function (role) { office.append(el('option', { value: p.value + ':' + role, textContent: p.label + ' ' + role })); });
		});
		more.append(el('summary', { textContent: 'Add someone who held an office at the time' }), office, who, results);
		function pick(p) {
			var value = office.value + ':' + Number(p.MundaneId);
			var there = Array.from(box.querySelectorAll('input[type=checkbox]')).filter(function (i) { return i.value === value; })[0];
			if (there) { there.checked = true; } else { box.insertBefore(officerBox({ value: value, label: p.Persona + ' (' + office.selectedOptions[0].textContent + ')' }, true), more); }
			who.value = '';
			results.textContent = '';
			more.open = false;
		}
		// Enter would otherwise submit the form half written.
		who.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
		who.addEventListener('input', function () {
			var q = who.value.trim(), mine = ++asked;
			clearTimeout(timer);
			if (q.length < 2) { results.textContent = ''; return; }
			timer = setTimeout(function () {
				fetch(field.dataset.uir + 'KingdomAjax/playersearch/0&scope=all&include_inactive=1&include_suspended=1&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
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
		return more;
	}
	function start() { document.querySelectorAll('.dr-code[data-form]').forEach(function (f) { drawOfficers(f, JSON.parse(f.dataset.form)); }); }
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }

	function set(field, items, other, form) {
		var p = parts(field);
		p.boxes.forEach(function (b) { b.checked = items.indexOf(b.value) !== -1; });
		p.other.checked = other !== '';
		p.text.value = other;
		p.text.hidden = other === '';
		if (field.dataset.form) { drawOfficers(field, form && form.places ? form : { officers: [], seats: [], places: [] }); }
	}

	/* Put what is chosen in form into data. Returns a message when an Other is ticked and empty. */
	function read(form, data) {
		var problem = '';
		fields(form).forEach(function (field) {
			var p = parts(field), text = p.other.checked ? p.text.value.trim() : '';
			data.delete(p.boxes[0].name);
			p.boxes.forEach(function (b) { if (b.checked) { data.append(b.name, b.value); } });
			data.set(p.text.name, text);
			if (field.dataset.form) {
				data.delete('AuthorityOfficers[]');
				field.querySelectorAll('.dr-officers:not([hidden])').forEach(function (box) {
					var chosen = box.querySelectorAll('input[type=checkbox]:checked');
					chosen.forEach(function (b) { data.append(b.name, b.value); });
					if (!chosen.length) { problem = problem || 'Choose which ' + box.dataset.body + ' officers conducted this action.'; }
				});
			}
			if (p.other.checked && !text) {
				problem = problem || field.querySelector('legend').textContent + ': fill in Other, or untick it.';
			}
		});
		return problem;
	}

	/* Show what a player's running suspension has. Hidden when the player is the viewer. */
	function load(form, uir, player, viewer) {
		var asked = form.dataset.citesPlayer = String(player || '');
		var own = Number(player) === Number(viewer), wait = asked !== '' && !own;
		fields(form).forEach(function (field) {
			set(field, [], '');
			field.hidden = own;
			field.disabled = wait;
		});
		if (!wait) { return; }
		function current() { return form.dataset.citesPlayer === asked; }
		fetch(uir + 'DisciplineAjax/suspension_cites/' + Number(player), { credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (r) {
				if (!current() || r.status !== 0) { return; }
				fields(form).forEach(function (field) { set(field, r[field.dataset.cites].items, r[field.dataset.cites].other, r[field.dataset.cites]); });
			})
			.catch(function () { /* the server refuses to blank what it holds */ })
			.then(function () { if (current()) { fields(form).forEach(function (field) { field.disabled = false; }); } });
	}

	return { read: read, load: load };
})();
