<?php
/* The Code of Conduct with a box per item, plus Other. Items go by a short name; one button
   shows the full wording of all of them. $conductItems (item => anything) and $conductOther
   are what is chosen already; $conductHint is optional extra help; $conductRequired when it
   must always be filled in. The page also needs note-panel.css, discipline.css and
   script/conduct-field.js. */
$_code = CodeOfConduct::version();
$_e    = fn ($text) => htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
?>
<fieldset class="dr-code" data-cites="conduct"<?= empty($conductRequired) ? '' : ' data-required="1"' ?>>
	<legend>Code of Conduct</legend>
	<p class="ork-note-hint">Which parts are involved? Choose all that apply. <?= $_e($conductHint ?? '') ?> <button type="button" class="dr-wording" aria-expanded="false">Show the full wording</button></p>
	<p class="ork-note-hint dr-when-full"><?= $_e($_code['Intro']) ?></p>
	<?php foreach ($_code['Items'] as $_n => $_text): ?>
	<label class="dr-check"><input type="checkbox" name="ConductItems[]" value="<?= $_n ?>"<?= isset($conductItems[$_n]) ? ' checked' : '' ?>><span><?= $_n ?>. <?= $_e($_code['Short'][$_n]) ?><span class="dr-when-full dr-text"><?= $_e($_text) ?></span></span></label>
	<?php endforeach; ?>
	<label class="dr-check"><input type="checkbox" class="dr-other-box"<?= $conductOther !== '' ? ' checked' : '' ?>><span>Other</span></label>
	<input type="text" name="ConductOther" maxlength="400" aria-label="Other: what it involves" placeholder="What it involves, such as a kingdom rule or policy" value="<?= $_e($conductOther) ?>"<?= $conductOther !== '' ? '' : ' hidden disabled' ?>>
	<p class="ork-note-hint dr-when-full" style="margin:8px 0 0"><?= $_e($_code['Extends']) ?> <em><?= $_e($_code['Source']) ?></em></p>
</fieldset>
