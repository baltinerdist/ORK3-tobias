<?php
include __DIR__ . '/_discipline_shell.tpl';
if (!empty($Error)) { return; }
$D     = $Discipline;
$today = date('Y-m-d');
// The officer's day can be ahead of the server's; Discipline::entryFrom() allows for it too.
$latest = date('Y-m-d', strtotime('+1 day'));
$susLabel = function ($s) {
    return 'Suspended ' . (drDate($s['StartedOn']) ?: 'on an unrecorded date') . ($s['Reason'] !== '' ? ': ' . $s['Reason'] : '');
};
$susById = array_column($D['Suspensions'], null, 'SuspensionId');

// The suspension running now, which a new record is most likely about.
$running   = (int)(array_column($D['Suspensions'], 'SuspensionId', 'EndedHow')[''] ?? 0);
$codeField = function (array $conductItems, string $conductOther) {
    $conductRequired = true;
    include __DIR__ . '/_conduct_field.tpl';
};
$byField = function (?array $authorityForm) use ($D) {
    $authorityHint = $D['Suspensions'] === [] ? 'Leave blank if there was none.' : 'Leave blank to use the one on the suspension it belongs to, if that has one.';
    include __DIR__ . '/_authority_field.tpl';
};
$entryFields = function (string $id) use ($today, $latest) { ?>
	<div class="dr-two">
		<div><label for="<?= $id ?>-kind">Type of entry</label>
			<select id="<?= $id ?>-kind" name="Kind"><?php foreach (Discipline::KINDS as $k => $label): ?><option value="<?= $k ?>"><?= $label ?></option><?php endforeach; ?></select></div>
		<div><label for="<?= $id ?>-date">Date it happened</label><input type="date" id="<?= $id ?>-date" name="HappenedOn" value="<?= $today ?>" max="<?= $latest ?>" required></div>
	</div>
	<label for="<?= $id ?>-body">What happened</label>
	<textarea id="<?= $id ?>-body" name="Body" rows="5" maxlength="10000" required></textarea>
<?php };
$susField = function (string $id, int $chosen) use ($D, $susLabel) {
    if ($D['Suspensions'] === []) { return; } ?>
	<label for="<?= $id ?>-sus">Suspension it belongs to</label>
	<select id="<?= $id ?>-sus" name="SuspensionId" style="margin-bottom:12px"><option value="0">None</option>
	<?php foreach ($D['Suspensions'] as $s): ?><option value="<?= $s['SuspensionId'] ?>"<?= $s['SuspensionId'] === $chosen ? ' selected' : '' ?>><?= drE($susLabel($s)) ?></option><?php endforeach; ?></select>
<?php };
$foot = function (string $save) { ?>
	<p class="ork-note-error" role="alert"></p>
	<div class="ork-note-btns"><button type="button" class="dr-cancel">Cancel</button><button type="submit" class="ork-note-primary"><?= $save ?></button></div>
<?php };
?>
<div class="rp-root"><div class="dr-wrap" id="dr-root" data-uir="<?= drE(UIR) ?>" data-kingdom="<?= (int)$D['KingdomId'] ?>">
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title"><i class="fas fa-clipboard-list rp-header-icon"></i><h1 class="rp-header-title">Disciplinary Records</h1></div>
			<div class="rp-header-scope"><a class="rp-scope-chip" href="<?= UIR ?>Player/profile/<?= $D['MundaneId'] ?>"><i class="fas fa-user"></i> <?= drE($D['Persona']) ?></a></div>
		</div>
	</div>
	<div class="rp-context"><i class="fas fa-user-shield rp-context-icon"></i><span>For officers only, and never shown to this player. Records can include complaints that have not been proven, so read each one's status and entry types. Entries cannot be edited; add a correction instead.</span></div>

	<?php if ($D['CanCreate']): ?>
	<button type="button" class="dr-open" data-open="dr-new"><i class="fas fa-plus"></i> Open a record</button>
	<form class="dr-form dr-card ork-note-form" id="dr-new" data-action="create" hidden>
		<input type="hidden" name="MundaneId" value="<?= $D['MundaneId'] ?>">
		<label for="dr-new-title">Title</label>
		<input type="text" id="dr-new-title" name="Title" maxlength="200" required>
		<?php $codeField([], ''); $entryFields('dr-new'); $susField('dr-new', $running); $byField($D['NewForm']); ?>
		<label for="dr-new-level">Who can see it</label>
		<select id="dr-new-level" name="Level" style="margin-bottom:12px"><?php foreach ($D['Levels'] as $l => $label): ?><option value="<?= $l ?>"><?= drE($label) ?></option><?php endforeach; ?></select>
		<label for="dr-new-who">Others involved (optional)</label>
		<div class="dr-people"></div>
		<input type="search" id="dr-new-who" class="dr-search" autocomplete="off" placeholder="Search players">
		<div class="dr-results"></div>
		<p class="ork-note-hint">Anyone named here is blocked from this record, whatever office they hold. If you are involved, ask another officer to write it.</p>
		<?php $foot('Open record'); ?>
	</form>
	<?php endif; ?>

	<div class="dr-top dr-log-head">
		<h2>Records</h2>
		<?php if (count($D['Records']) > 1): ?><div class="dr-acts"><button type="button" data-all="1">Expand all</button><button type="button" data-all="0">Collapse all</button></div><?php endif; ?>
	</div>
	<?php if ($D['Records'] === []): ?><div class="dr-card">No records.</div><?php endif; ?>
	<?php foreach ($D['Records'] as $r): $id = 'dr-' . $r['DisciplineId']; $canEdit = $r['CanManage'] && $D['CanAdd']; $canRemove = $r['CanRemove'] && $D['CanAdd']; $closed = $r['Status'] === 'closed'; $n = count($r['Entries']); ?>
	<section class="dr-card" id="record-<?= $r['DisciplineId'] ?>">
		<?php /* A closed matter starts collapsed; discipline.js opens the one a link points at. */ ?>
		<details class="dr-record"<?= $closed ? '' : ' open' ?>>
		<summary class="dr-top">
			<h3><span class="dr-date"><?= drDate($r['Date']) ?></span><?= drE($r['Title']) ?><span class="dr-count"><?= $n . ($n === 1 ? ' entry' : ' entries') ?></span></h3>
			<div class="dr-tags"><span class="dr-tag<?= $closed ? '' : ' dr-tag-open' ?>"><?= $closed ? 'Closed' : 'Open' ?></span><span class="dr-tag<?= $r['Level'] === Discipline::LEVEL_KINGDOM ? ' dr-tag-kingdom' : '' ?>"><?= drE($r['LevelLabel']) ?></span></div>
		</summary>
		<div class="dr-meta">Opened <?= drDate($r['Created']) ?> in <?= drE($r['Origin']) ?>
			<?php if ($r['SuspensionId'] > 0 && isset($susById[$r['SuspensionId']])): ?><br><?= drE($susLabel($susById[$r['SuspensionId']])) ?><?php endif; ?>
			<?php
			// The record's own, or else the one on the suspension it belongs to.
			$by = DisciplinaryAuthority::label($r['Authority']) ?: DisciplinaryAuthority::label($susById[$r['SuspensionId']]['Authority'] ?? null);
			if ($by !== ''): ?><br><strong>Disciplinary Authority:</strong> <?= drE($by) ?><?php endif; ?>
			<?php if ($r['Involved'] !== []): ?><br>Also involved, and blocked from this record: <?= drE(implode(', ', $r['Involved'])) ?><?php endif; ?>
		</div>
		<ul class="dr-conduct" title="<?= drE($r['Conduct']['Source']) ?>">
			<?php foreach ($r['Conduct']['Items'] as $n => $text): ?><li><strong>Code of Conduct <?= $n ?>.</strong> <?= drE($text) ?></li><?php endforeach; ?>
			<?php if ($r['Conduct']['Other'] !== ''): ?><li><strong>Other:</strong> <?= drE($r['Conduct']['Other']) ?></li><?php endif; ?>
		</ul>
		<ol class="dr-entries">
			<?php foreach ($r['Entries'] as $e): ?>
			<li class="dr-entry-<?= drE($e['Kind']) ?>">
				<h4><span class="dr-date"><?= drDate($e['HappenedOn'] ?: $e['Created']) ?></span><?= drE($e['KindLabel']) ?></h4>
				<div class="dr-body"><?= drE($e['Body']) ?></div>
				<div class="dr-meta">Entered by <a href="<?= UIR ?>Player/profile/<?= $e['AuthorId'] ?>"><?= drE($e['Author'] !== '' ? $e['Author'] : 'Unknown') ?></a><?= $e['Office'] !== '' ? ' (' . drE($e['Office']) . ')' : '' ?> on <?= drDate($e['Created']) ?></div>
			</li>
			<?php endforeach; ?>
		</ol>
		<?php if ($D['CanAdd']): ?>
		<div class="dr-acts">
			<button type="button" data-open="<?= $id ?>-entry">Add entry</button>
			<?php if ($canEdit): ?>
			<button type="button" data-open="<?= $id ?>-edit">Edit details</button>
			<button type="button" data-open="<?= $id ?>-people">Others involved</button>
			<button type="button" data-post="update" data-fields="<?= drE(json_encode(['DisciplineId' => $r['DisciplineId'], 'RecordStatus' => $closed ? 'open' : 'closed'])) ?>"><?= $closed ? 'Reopen' : 'Close' ?> record</button>
			<?php endif; ?>
			<?php if ($canRemove): ?><button type="button" class="dr-danger" data-open="<?= $id ?>-remove">Remove</button><?php endif; ?>
		</div>
		<p class="ork-note-error" role="alert"></p>
		<?php endif; ?>
		<?php if ($D['CanAdd']): ?>
		<form class="dr-form ork-note-form" id="<?= $id ?>-entry" data-action="entry" hidden>
			<input type="hidden" name="DisciplineId" value="<?= $r['DisciplineId'] ?>">
			<?php $entryFields($id); $foot('Add entry'); ?>
		</form>
		<?php endif; ?>
		<?php if ($canEdit): ?>
		<form class="dr-form ork-note-form" id="<?= $id ?>-edit" data-action="update" hidden>
			<input type="hidden" name="DisciplineId" value="<?= $r['DisciplineId'] ?>">
			<?php $codeField($r['Conduct']['Items'], $r['Conduct']['Other']); $susField($id, $r['SuspensionId']); $byField($r['Form']); ?>
			<?php if ($r['CanRemove']): ?>
			<label for="<?= $id ?>-level">Who can see it</label>
			<select id="<?= $id ?>-level" name="Level" style="margin-bottom:12px"><?php foreach (Discipline::LEVELS as $l => $label): ?><option value="<?= $l ?>"<?= $l === $r['Level'] ? ' selected' : '' ?>><?= drE($label) ?></option><?php endforeach; ?></select>
			<?php endif; ?>
			<p class="ork-note-hint">Changes are written into the record.</p>
			<?php $foot('Save'); ?>
		</form>
		<div class="dr-form ork-note-form" id="<?= $id ?>-people" data-record="<?= $r['DisciplineId'] ?>" hidden>
			<div class="dr-people"><?php foreach ($r['Involved'] as $who => $name): ?><span class="dr-person"><?= drE($name) ?><?php if ($r['CanRemove']): ?> <button type="button" aria-label="Unblock <?= drE($name) ?>" data-post="involve" data-confirm="Let <?= drE($name) ?> see this record if their office allows?" data-fields="<?= drE(json_encode(['DisciplineId' => $r['DisciplineId'], 'InvolvedId' => $who, 'Remove' => 1])) ?>">&times;</button><?php endif; ?></span><?php endforeach; ?></div>
			<label for="<?= $id ?>-who">Name someone as involved</label>
			<input type="search" id="<?= $id ?>-who" class="dr-search" autocomplete="off" placeholder="Search players">
			<div class="dr-results"></div>
			<p class="ork-note-hint">They are blocked from this record at once, whatever office they hold. Only kingdom officers can undo it.</p>
			<p class="ork-note-error" role="alert"></p>
			<div class="ork-note-btns"><button type="button" class="dr-cancel">Done</button></div>
		</div>
		<?php endif; ?>
		<?php if ($canRemove): ?>
		<form class="dr-form ork-note-form" id="<?= $id ?>-remove" data-action="remove" hidden>
			<input type="hidden" name="DisciplineId" value="<?= $r['DisciplineId'] ?>">
			<label for="<?= $id ?>-reason">Why is this record being removed?</label>
			<input type="text" id="<?= $id ?>-reason" name="Reason" maxlength="400" required>
			<p class="ork-note-hint">It comes off every page. The audit log keeps its text, your name and this reason.</p>
			<?php $foot('Remove record'); ?>
		</form>
		<?php endif; ?>
		</details>
	</section>
	<?php endforeach; ?>

	<?php if ($D['Suspensions'] !== []): ?>
	<h2>Suspensions</h2>
	<div class="dr-card dr-table"><table class="ork-cards">
		<thead><tr><th>Started</th><th>Planned end</th><th>Public reason</th><th>Code of Conduct</th><th>Disciplinary Authority</th><th>Suspended by</th><th>Outcome</th></tr></thead>
		<tbody><?php foreach ($D['Suspensions'] as $s): $how = ['lifted' => 'Lifted', 'expired' => 'Ran out', 'merged' => 'Ended by a player merge'][$s['EndedHow']] ?? 'Active'; ?>
			<tr><td data-label="Started"><?= drDate($s['StartedOn']) ?></td><td data-label="Planned end"><?= drDate($s['PlannedUntil']) ?: 'Indefinite' ?></td><td data-label="Public reason"><?= drE($s['Reason']) ?></td><td data-label="Code of Conduct"><?php foreach ($s['Conduct']['Items'] as $n => $text): ?><span title="<?= drE($text) ?>"><?= $n ?>. <?= drE($s['Conduct']['Short'][$n]) ?></span><br><?php endforeach; ?><?= $s['Conduct']['Other'] !== '' ? 'Other: ' . drE($s['Conduct']['Other']) : '' ?></td><td data-label="Disciplinary Authority"><?= drE(DisciplinaryAuthority::label($s['Authority'])) ?></td><td data-label="Suspended by"><?= drE($s['ImposedBy']) ?><div class="dr-meta"><?= drE($s['Kingdom']) ?></div></td>
			<td data-label="Outcome"><?= $how . ($s['EndedOn'] !== '' ? ', ' . drDate($s['EndedOn']) : '') . ($s['EndedBy'] !== '' ? ' by ' . drE($s['EndedBy']) : '') ?></td></tr>
		<?php endforeach; ?></tbody>
	</table></div>
	<p class="dr-meta"><strong>Suspended by</strong> is the one person answerable for the suspension. <strong>Disciplinary Authority</strong> is who decided on it, such as a vote or a group of officers.</p>
	<p class="dr-meta">Suspensions that ended before this page existed were not kept.</p>
	<?php endif; ?>
</div></div>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/conduct-field.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/conduct-field.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/discipline.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/discipline.js') ?>"></script>
