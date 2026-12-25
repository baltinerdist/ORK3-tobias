/* The Code of Conduct field (_conduct_field.tpl), wherever a form has one. */
window.orkConduct = (function () {
	'use strict';
	document.addEventListener('change', function (e) {
		if (!e.target.classList || !e.target.classList.contains('dr-other-box')) { return; }
		var text = e.target.closest('fieldset').querySelector('[name=ConductOther]');
		text.hidden = !e.target.checked;
		if (e.target.checked) { text.focus(); }
	});

	function set(field, items, other) {
		field.querySelectorAll('[name="ConductItems[]"]').forEach(function (b) { b.checked = items.indexOf(Number(b.value)) !== -1; });
		field.querySelector('.dr-other-box').checked = other !== '';
		var text = field.querySelector('[name=ConductOther]');
		text.value = other;
		text.hidden = other === '';
	}

	/* Put what is chosen into data. Returns a message when Other is ticked and empty. */
	function read(field, data) {
		data.delete('ConductItems[]');
		field.querySelectorAll('[name="ConductItems[]"]:checked').forEach(function (b) { data.append('ConductItems[]', b.value); });
		var ticked = field.querySelector('.dr-other-box').checked;
		var text = ticked ? field.querySelector('[name=ConductOther]').value.trim() : '';
		data.set('ConductOther', text);
		return ticked && !text ? 'Say what Other involves, or untick it.' : '';
	}

	/* Show what a player's running suspension cites. Hidden when the player is the viewer. */
	function load(field, uir, player, viewer) {
		var asked = field.dataset.player = String(player || '');
		set(field, [], '');
		field.hidden = Number(player) === Number(viewer);
		field.disabled = false;
		if (!asked || field.hidden) { return; }
		field.disabled = true;
		fetch(uir + 'DisciplineAjax/suspension_conduct/' + Number(player), { credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (r) {
				if (field.dataset.player === asked && r.status === 0) { set(field, r.items, r.other); }
			})
			.catch(function () { /* the server refuses to blank what it holds */ })
			.then(function () { if (field.dataset.player === asked) { field.disabled = false; } });
	}

	return { read: read, load: load };
})();
