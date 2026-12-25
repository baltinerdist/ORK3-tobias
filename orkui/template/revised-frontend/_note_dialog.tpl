<?php
/* =============================================
   Officer notes on an award, recommendation, attendance record, park or company:
   the dialog, plus the panel script and styles. Opened by any .ork-note-btn[data-note-subject][data-note-id]; the
   Award Info modal mounts the same panel inside itself. Included by
   _award_info_modal.tpl, so it is on every page that has that modal, and by the
   attendance, event and company pages. Uses only
   global --ork-* tokens: the Recommendations Manager does not load revised.css.
   ============================================= */
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/note-panel.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/note-panel.css') ?>">
<div class="ork-note-overlay" id="ork-note-overlay" data-keep-focus role="dialog" aria-modal="true" aria-labelledby="ork-note-title" data-uir="<?= htmlspecialchars(UIR, ENT_QUOTES) ?>" hidden>
	<div class="ork-note-box">
		<div class="ork-note-head">
			<h3 id="ork-note-title">Officer Notes <span id="ork-note-name"></span></h3>
			<button type="button" class="ork-note-close" id="ork-note-close" aria-label="Close">&times;</button>
		</div>
		<div class="ork-note-body" id="ork-note-body"></div>
	</div>
</div>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/dialog-focus.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/dialog-focus.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/note-panel.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/note-panel.js') ?>"></script>
