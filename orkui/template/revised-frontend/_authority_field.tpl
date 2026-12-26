<?php
/* Disciplinary Authority: a box per body, the officers to name under park and kingdom, plus
   Other. $authorityForm is DisciplinaryAuthority::form(), or null until a player is chosen;
   conduct-field.js draws the officers from it. $authorityHint is help text. Needs the same
   styles and script as _conduct_field.tpl. */
$authorityForm ??= ['items' => [], 'other' => '', 'officers' => [], 'seats' => [], 'places' => []];
?>
<fieldset class="dr-code" data-cites="authority" data-uir="<?= htmlspecialchars(UIR, ENT_QUOTES, 'UTF-8') ?>" data-form="<?= htmlspecialchars((string) json_encode($authorityForm, JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8') ?>">
	<legend>Disciplinary Authority</legend>
	<p class="ork-note-hint">Who decided on and carried out the disciplinary action: the officers, vote or board? Choose all that apply. <?= htmlspecialchars($authorityHint ?? '', ENT_QUOTES, 'UTF-8') ?></p>
	<?php foreach (DisciplinaryAuthority::BODIES as $_key => $_label): ?>
	<label class="dr-check"><input type="checkbox" name="AuthorityBodies[]" value="<?= $_key ?>"<?= in_array($_key, $authorityForm['items'], true) ? ' checked' : '' ?>><span><?= $_label ?></span></label>
	<?php if (in_array($_key, DisciplinaryAuthority::NAMED, true)): ?><div class="dr-officers" data-body="<?= $_key ?>" data-roles="<?= htmlspecialchars((string) json_encode(DisciplinaryAuthority::ROLES), ENT_QUOTES, 'UTF-8') ?>" role="group" aria-label="<?= $_label ?>" hidden></div><?php endif; ?>
	<?php endforeach; ?>
	<label class="dr-check"><input type="checkbox" class="dr-other-box"<?= $authorityForm['other'] !== '' ? ' checked' : '' ?>><span>Other</span></label>
	<input type="text" name="AuthorityOther" maxlength="400" aria-label="Other: who conducted it" placeholder="Who conducted it" value="<?= htmlspecialchars($authorityForm['other'], ENT_QUOTES, 'UTF-8') ?>"<?= $authorityForm['other'] !== '' ? '' : ' hidden disabled' ?>>
</fieldset>
