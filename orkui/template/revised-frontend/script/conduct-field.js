/* The tick-all-that-apply fields for disciplinary matters, wherever a form has them:
   _conduct_field.tpl and _authority_field.tpl. Each is a .dr-code fieldset with one list
   of boxes, an Other box and the text it opens. */
window.orkConduct = (function () {
	'use strict';
	function parts(field) {
		return { boxes: field.querySelectorAll('input[type=checkbox][name]'), other: field.querySelector('.dr-other-box'), text: field.querySelector('input[type=text]') };
	}
	function fields(form) { return Array.from(form.querySelectorAll('.dr-code')); }

	document.addEventListener('change', function (e) {
		if (!e.target.classList || !e.target.classList.contains('dr-other-box')) { return; }
		var text = parts(e.target.closest('fieldset')).text;
		text.hidden = !e.target.checked;
		if (e.target.checked) { text.focus(); }
	});

	function set(field, items, other) {
		var p = parts(field);
		p.boxes.forEach(function (b) { b.checked = items.indexOf(b.value) !== -1; });
		p.other.checked = other !== '';
		p.text.value = other;
		p.text.hidden = other === '';
	}

	/* Put what is chosen in form into data. Returns a message when an Other is ticked and empty. */
	function read(form, data) {
		var problem = '';
		fields(form).forEach(function (field) {
			var p = parts(field), text = p.other.checked ? p.text.value.trim() : '';
			data.delete(p.boxes[0].name);
			p.boxes.forEach(function (b) { if (b.checked) { data.append(b.name, b.value); } });
			data.set(p.text.name, text);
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
				fields(form).forEach(function (field) { set(field, r[field.dataset.cites].items, r[field.dataset.cites].other); });
			})
			.catch(function () { /* the server refuses to blank what it holds */ })
			.then(function () { if (current()) { fields(form).forEach(function (field) { field.disabled = false; }); } });
	}

	return { read: read, load: load };
})();
