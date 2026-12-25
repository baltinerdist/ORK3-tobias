/* Keyboard focus for dialogs. Mark an overlay data-keep-focus and Tab stays inside it while
   it is showing. orkDialog.open(overlay, element) moves focus in once it is shown, and
   orkDialog.close(overlay) gives focus back to whatever opened it. */
window.orkDialog = window.orkDialog || (function () {
	'use strict';
	var CAN = 'a[href], button, input, select, textarea, summary, [tabindex]:not([tabindex="-1"])';
	function shown(el) {
		return el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden';
	}
	/* Some overlays are only faded out when closed, and let clicks through. */
	function showing(ov) { return shown(ov) && getComputedStyle(ov).pointerEvents !== 'none'; }

	document.addEventListener('keydown', function (e) {
		if (e.key !== 'Tab' || e.defaultPrevented) { return; }
		var at = document.activeElement;
		var open = Array.from(document.querySelectorAll('[data-keep-focus]')).filter(showing);
		// The date picker is drawn outside the dialog it belongs to.
		if (!open.length || at.closest('.flatpickr-calendar')) { return; }
		var ov = open.filter(function (o) { return o.contains(at); })[0] || open[open.length - 1];
		var stops = Array.from(ov.querySelectorAll(CAN)).filter(function (el) { return !el.matches(':disabled') && el.tabIndex >= 0 && shown(el); });
		if (!stops.length) { return; }
		var first = stops[0], last = stops[stops.length - 1];
		if (!ov.contains(at) || at === (e.shiftKey ? first : last)) {
			e.preventDefault();
			(e.shiftKey ? last : first).focus();
		}
	});

	return {
		open: function (ov, el) {
			ov.orkOpener = document.activeElement;
			el.focus();
		},
		close: function (ov) {
			var back = ov.orkOpener;
			ov.orkOpener = null;
			if (back && document.contains(back)) { back.focus(); }
		}
	};
})();
