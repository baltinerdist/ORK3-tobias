<?php
/* Disciplinary Authority: a box per body, plus Other. $authorityItems (key => anything) and
   $authorityOther are what is chosen already; $authorityHint is help text. Needs the same
   styles and script as _conduct_field.tpl. */
?>
<fieldset class="dr-code" data-cites="authority">
	<legend>Disciplinary Authority</legend>
	<p class="ork-note-hint">Who conducted the disciplinary action? Choose all that apply. <?= htmlspecialchars($authorityHint ?? '', ENT_QUOTES, 'UTF-8') ?></p>
	<?php foreach (DisciplinaryAuthority::BODIES as $_key => $_label): ?>
	<label class="dr-check"><input type="checkbox" name="AuthorityBodies[]" value="<?= $_key ?>"<?= isset($authorityItems[$_key]) ? ' checked' : '' ?>><span><?= $_label ?></span></label>
	<?php endforeach; ?>
	<label class="dr-check"><input type="checkbox" class="dr-other-box"<?= $authorityOther !== '' ? ' checked' : '' ?>><span>Other</span></label>
	<input type="text" name="AuthorityOther" maxlength="400" aria-label="Other: who conducted it" placeholder="Who conducted it" value="<?= htmlspecialchars($authorityOther, ENT_QUOTES, 'UTF-8') ?>"<?= $authorityOther !== '' ? '' : ' hidden' ?>>
</fieldset>
