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
	<div class="dr-card dr-table"><table>
		<thead><tr><th>Player</th><th>Record</th><th>Code of Conduct</th><th>Status</th><th>Opened by</th><th>Last entry</th></tr></thead>
		<tbody>
		<?php foreach ($Discipline['Records'] as $r): ?>
			<tr>
				<td><a href="<?= UIR ?>Discipline/player/<?= $r['MundaneId'] ?>"><?= drE($r['Persona']) ?></a><div class="dr-meta"><?= drE($r['Home']) ?></div></td>
				<td><a href="<?= UIR ?>Discipline/player/<?= $r['MundaneId'] ?>#record-<?= $r['DisciplineId'] ?>"><?= drE($r['Title']) ?></a></td>
				<td><?= drE(implode(', ', array_merge(array_keys($r['Conduct']['Items']), $r['Conduct']['Other'] !== '' ? ['Other'] : []))) ?></td>
				<td><?= $r['Status'] === 'closed' ? 'Closed' : 'Open' ?></td>
				<td><?= drE($r['Origin']) ?></td>
				<td><?= drDate($r['Modified']) ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
	<?php endif; ?>
</div></div>
