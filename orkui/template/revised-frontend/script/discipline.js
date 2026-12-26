/* Disciplinary records page (Discipline_player.tpl): opens its forms, posts them to
   DisciplineAjax and reloads. The server decides everything; nothing here is a check. */
(function () {
	'use strict';
	var root = document.getElementById('dr-root');
	if (!root) { return; }
	var uir = root.dataset.uir;

	function post(action, data, box, done) {
		var error = box.querySelector('.ork-note-error:not(.dr-field-error)');
		var buttons = box.querySelectorAll('button');
		var from = document.activeElement;
		function busy(on) { buttons.forEach(function (b) { b.disabled = on; }); }
		error.textContent = '';
		busy(true);
		fetch(uir + 'DisciplineAjax/' + action, { method: 'POST', body: data, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (r) {
				if (r.status !== 0) { throw new Error(r.error || 'That could not be saved.'); }
				done(r);
			})
			.catch(function (e) {
				busy(false);
				var message = e instanceof SyntaxError || e instanceof TypeError ? 'That could not be saved. Check your connection and try again.' : e.message;
				var placed = box.matches('form') && window.orkConduct.place(box, message);
				error.textContent = placed ? 'Not saved yet. See what is marked in red above.' : message;
				// The button that had focus was disabled, which drops it.
				if (!placed && box.contains(from)) { from.focus(); }
			});
	}
	function reloadAt(id) {
		if (id) { history.replaceState(null, '', '#record-' + id); }
		location.reload();
	}
	function recordOf(el) {
		var section = el.closest('section');
		return section ? section.id.replace('record-', '') : '';
	}

	function records() { return Array.from(root.querySelectorAll('.dr-record')); }
	// Links here, and every save, name the record they are about: show it open.
	function showLinked() {
		var section = /^#record-\d+$/.test(location.hash) && document.getElementById(location.hash.slice(1));
		if (!section) { return; }
		section.querySelector('.dr-record').open = true;
		section.scrollIntoView();
	}
	showLinked();
	window.addEventListener('hashchange', showLinked);

	root.addEventListener('click', function (e) {
		var b = e.target.closest('button');
		if (!b) { return; }
		if (b.dataset.all) {
			records().forEach(function (d) { d.open = b.dataset.all === '1'; });
		} else if (b.dataset.open) {
			var form = document.getElementById(b.dataset.open);
			form.hidden = !form.hidden;
			if (!form.hidden) { form.querySelector('input:not([type=hidden]), select, textarea').focus(); }
		} else if (b.classList.contains('dr-cancel')) {
			var shut = b.closest('.dr-form');
			shut.hidden = true;
			root.querySelector('[data-open="' + shut.id + '"]').focus();
		} else if (b.dataset.post) {
			if (b.dataset.confirm && !window.confirm(b.dataset.confirm)) { return; }
			var data = new FormData(), fields = JSON.parse(b.dataset.fields);
			Object.keys(fields).forEach(function (k) { data.append(k, fields[k]); });
			post(b.dataset.post, data, b.closest('.dr-form') || b.closest('section'), function () { reloadAt(recordOf(b)); });
		}
	});

	// From "Open a disciplinary record" after a suspension was saved.
	if (location.hash === '#new-record' && document.getElementById('dr-new')) {
		history.replaceState(null, '', location.pathname + location.search);
		root.querySelector('[data-open=dr-new]').click();
	}

	root.addEventListener('submit', function (e) {
		e.preventDefault();
		var form = e.target, data = new FormData(form);
		var problem = window.orkConduct.read(form, data);
		if (problem) {
			form.querySelector('.ork-note-error:not(.dr-field-error)').textContent = problem;
			return;
		}
		post(form.dataset.action, data, form, function (r) {
			reloadAt(form.dataset.action === 'remove' ? '' : (r.id || recordOf(form)));
		});
	});

	root.querySelectorAll('.dr-search').forEach(function (input) {
		var box = input.closest('.dr-form'), results = box.querySelector('.dr-results'), people = box.querySelector('.dr-people');
		var timer = 0, asked = 0;
		function pick(p) {
			results.textContent = '';
			input.value = '';
			if (box.dataset.record) {
				var data = new FormData();
				data.append('DisciplineId', box.dataset.record);
				data.append('InvolvedId', p.MundaneId);
				post('involve', data, box, function () { reloadAt(box.dataset.record); });
				return;
			}
			if (people.querySelector('input[value="' + Number(p.MundaneId) + '"]')) { return; }
			var chip = document.createElement('span'), hidden = document.createElement('input'), x = document.createElement('button');
			chip.className = 'dr-person';
			chip.textContent = p.Persona;
			hidden.type = 'hidden';
			hidden.name = 'Involved[]';
			hidden.value = Number(p.MundaneId);
			x.type = 'button';
			x.textContent = '\u00d7';
			x.setAttribute('aria-label', 'Remove ' + p.Persona);
			x.addEventListener('click', function () { chip.remove(); });
			chip.append(hidden, x);
			people.append(chip);
		}
		// Enter would otherwise submit the form half written.
		input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
		input.addEventListener('input', function () {
			var q = input.value.trim(), mine = ++asked;
			clearTimeout(timer);
			if (q.length < 2) { results.textContent = ''; return; }
			timer = setTimeout(function () {
				fetch(uir + 'KingdomAjax/playersearch/' + root.dataset.kingdom + '&scope=all&include_inactive=1&include_suspended=1&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
					.then(function (r) { return r.json(); })
					.then(function (list) {
						if (mine !== asked) { return; }
						results.textContent = '';
						list.slice(0, 10).forEach(function (p) {
							var b = document.createElement('button');
							b.type = 'button';
							b.textContent = p.Persona + ' (' + [p.KAbbr, p.PAbbr].filter(Boolean).join(':') + ')';
							b.addEventListener('click', function () { pick(p); });
							results.append(b);
						});
						if (!list.length) { results.textContent = 'No players found.'; }
					})
					.catch(function () { results.textContent = 'Search is not working right now.'; });
			}, 250);
		});
	});
})();
