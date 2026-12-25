<?php
/* The Code of Conduct with a box per item, plus Other. $conductItems (item => anything) and
   $conductOther are what is chosen already; $conductHint is optional extra help. The page
   also needs note-panel.css, discipline.css and script/conduct-field.js. */
$_code = CodeOfConduct::version();
$_e    = fn ($text) => htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
?>
<fieldset class="dr-code" data-cites="conduct">
	<legend>Which parts of the Code of Conduct are involved?</legend>
	<?php if (!empty($conductHint)): ?><p class="ork-note-hint"><strong><?= $_e($conductHint) ?></strong></p><?php endif; ?>
	<p class="ork-note-hint"><?= $_e($_code['Intro']) ?></p>
	<?php foreach ($_code['Items'] as $_n => $_text): ?>
	<label class="dr-check"><input type="checkbox" name="ConductItems[]" value="<?= $_n ?>"<?= isset($conductItems[$_n]) ? ' checked' : '' ?>><span><strong><?= $_n ?>.</strong> <?= $_e($_text) ?></span></label>
	<?php endforeach; ?>
	<label class="dr-check"><input type="checkbox" class="dr-other-box"<?= $conductOther !== '' ? ' checked' : '' ?>><span><strong>Other</strong></span></label>
	<input type="text" name="ConductOther" maxlength="400" aria-label="Other: what it involves" placeholder="What it involves, such as a kingdom rule or policy" value="<?= $_e($conductOther) ?>"<?= $conductOther !== '' ? '' : ' hidden' ?>>
	<p class="ork-note-hint" style="margin:8px 0 0"><?= $_e($_code['Extends']) ?> <em><?= $_e($_code['Source']) ?></em></p>
</fieldset>
