<?php
include __DIR__ . '/_discipline_shell.tpl';
if (!empty($Error)) { return; }
$isPark = $Discipline['ParkId'] > 0;
?>
<div class="rp-root"><div class="dr-wrap">
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title"><i class="fas fa-clipboard-list rp-header-icon"></i><h1 class="rp-header-title">Disciplinary Records</h1></div>
			<div class="rp-header-scope">
				<a class="rp-scope-chip" href="<?= UIR . ($isPark ? 'Park/profile/' . $Discipline['ParkId'] : 'Kingdom/profile/' . $Discipline['KingdomId']) ?>"><i class="fas fa-<?= $isPark ? 'map-marker-alt' : 'crown' ?>"></i> <?= drE($Discipline['Name']) ?></a>
			</div>
		</div>
	</div>
	<div class="rp-context"><i class="fas fa-user-shield rp-context-icon"></i><span>For officers only. Lists players here now, and records opened here for players who have since moved. To open a record, go to the player's profile and choose Disciplinary Records.</span></div>
	<?php if ($Discipline['Records'] === []): ?>
	<div class="dr-card">No records.</div>
	<?php else: ?>
	<div class="dr-card ork-note-form dr-filters">
		<div><label for="dr-find">Search</label><input type="search" id="dr-find" autocomplete="off" placeholder="Player, title, Code of Conduct item or officer"></div>
		<div><label for="dr-status">Status</label><select id="dr-status"><option value="">All</option><option value="open">Open</option><option value="closed">Closed</option></select></div>
	</div>
	<p class="dr-meta" id="dr-count" role="status"></p>
	<div class="dr-card dr-table"><table class="ork-cards" id="dr-list">
		<thead><tr><th>Player</th><th>Record</th><th>Code of Conduct</th><th>Disciplinary Authority</th><th>Status</th><th>Last entry</th></tr></thead>
		<tbody>
		<?php foreach ($Discipline['Records'] as $r): ?>
			<tr data-status="<?= drE($r['Status']) ?>">
				<td class="ork-card-title"><a href="<?= UIR ?>Discipline/player/<?= $r['MundaneId'] ?>"><?= drE($r['Persona']) ?></a><div class="dr-meta"><?= drE($r['Home']) ?></div></td>
				<td data-label="Record"><a href="<?= UIR ?>Discipline/player/<?= $r['MundaneId'] ?>#record-<?= $r['DisciplineId'] ?>"><?= drE($r['Title']) ?></a><div class="dr-meta">Opened by <?= drE($r['Origin']) ?></div></td>
				<td data-label="Code of Conduct"><?php foreach ($r['Conduct']['Items'] as $n => $text): ?><div title="<?= drE($text) ?>"><?= $n ?>. <?= drE($r['Conduct']['Short'][$n]) ?></div><?php endforeach; ?><?php if ($r['Conduct']['Other'] !== ''): ?><div>Other: <?= drE($r['Conduct']['Other']) ?></div><?php endif; ?></td>
				<td data-label="Disciplinary Authority"><?= drE($r['AuthorityLabel']) ?></td>
				<td data-label="Status"><?= $r['Status'] === 'closed' ? 'Closed' : 'Open' ?></td>
				<td data-label="Last entry"><?= drDate($r['Modified']) ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
	<script>
	(function () {
		var find = document.getElementById('dr-find'), status = document.getElementById('dr-status'), count = document.getElementById('dr-count');
		var rows = Array.from(document.querySelectorAll('#dr-list tbody tr'));
		function show() {
			var words = find.value.toLowerCase().split(/\s+/).filter(Boolean), n = 0;
			rows.forEach(function (row) {
				var text = row.textContent.toLowerCase();
				row.hidden = (status.value !== '' && row.dataset.status !== status.value) || !words.every(function (w) { return text.indexOf(w) !== -1; });
				if (!row.hidden) { n++; }
			});
			count.textContent = n === rows.length ? n + (n === 1 ? ' record' : ' records') : (n ? n + ' of ' + rows.length + ' records' : 'No records match.');
		}
		find.addEventListener('input', show);
		status.addEventListener('change', show);
		show();
	})();
	</script>
	<?php endif; ?>
</div></div>
