<?php
/*
 * A player's Regalia page: measurements drawn on a body silhouette, style per
 * piece and for all pieces, and who can see it. Data from
 * Controller_Regalia::profile (see that method for what each variable holds).
 *
 * The player edits; everyone else reads text only, limited to the pieces
 * their access covers. Officers and coordinators also manage assignments.
 * Everything user-supplied (names, values) is escaped here and in regalia.js.
 */
$h = fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$rgCssV = filemtime(__DIR__ . '/style/regalia.css');
$rgJsV = filemtime(__DIR__ . '/script/regalia.js');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(__DIR__ . '/style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/regalia.css?v=<?= $rgCssV ?>">
<?php if (!empty($Error) || empty($Regalia)): ?>
<div class="rg-page">
	<div class="rg-refusal" role="alert">
		<i class="fas fa-lock" aria-hidden="true"></i>
		<p><?= $h(!empty($Error) ? $Error : 'This regalia profile could not be shown.') ?></p>
	</div>
</div>
<?php return; endif; ?>
<?php
$rgAccess = $Regalia['Access'];
$rgCanEdit = !empty($rgAccess['CanEdit']);
$rgPlayer = $Regalia['Player'];
$rgPid = (int) $rgPlayer['MundaneId'];
$rgUnit = $Regalia['Unit'] === 'cm' ? 'cm' : 'in';
$rgShape = isset($Silhouettes[$Regalia['Silhouette']]) ? $Regalia['Silhouette'] : 'straight';
$rgValues = is_array($Regalia['Values']) ? $Regalia['Values'] : [];
$rgGarmentKeys = array_values(array_filter(array_keys($Garments), fn ($g) => in_array($g, $rgAccess['Garments'], true)));
$rgFirst = $rgGarmentKeys[0] ?? '';

// Fields this viewer may see: all for full access, else the assigned pieces' and the all-pieces ones.
$rgVisible = [];
foreach ($Fields as $rgKey => $rgF) {
    if (!$rgF['garments'] || array_intersect($rgF['garments'], $rgGarmentKeys)) {
        $rgVisible[$rgKey] = $rgF;
    }
}
$rgByGarment = [];   // garment => ['length' => keys, 'style' => keys]
foreach ($rgGarmentKeys as $rgG) {
    $rgByGarment[$rgG] = ['length' => [], 'style' => []];
    foreach ($rgVisible as $rgKey => $rgF) {
        if (in_array($rgG, $rgF['garments'], true)) {
            $rgByGarment[$rgG][$rgF['kind'] === 'length' ? 'length' : 'style'][] = $rgKey;
        }
    }
}
$rgAllPieces = array_keys(array_filter($rgVisible, fn ($f) => !$f['garments']));

include __DIR__ . '/_regalia_figure.tpl';   // defines the geometry helpers
$rgLayout = rg_fig_layout(array_map(fn ($g) => $g['length'], $rgByGarment));

$rgUnitLabel = ['in' => 'in', 'cm' => 'cm'];
$rgVal = fn (string $key): string => isset($rgValues[$key]) ? (string) $rgValues[$key]['Value'] : '';
$rgMonth = function (string $key) use ($rgValues): string {
    if (empty($rgValues[$key]['UpdatedAt'])) {
        return '';
    }
    $t = strtotime($rgValues[$key]['UpdatedAt']);
    return $t ? 'Updated ' . date('M Y', $t) : '';
};
// Read-only: a length in the player's unit, with the other unit beside it.
$rgLength = function (string $key) use ($rgValues, $rgUnit, $h): string {
    if (!isset($rgValues[$key])) {
        return '<span class="rg-empty">Not given</span>';
    }
    $v = $rgValues[$key];
    $cm = (float) ($v['Cm'] ?? 0);
    $other = $rgUnit === 'in'
        ? rtrim(rtrim(number_format($cm, 2, '.', ''), '0'), '.') . ' cm'
        : rtrim(rtrim(number_format($cm / 2.54, 2, '.', ''), '0'), '.') . ' in';
    return '<strong>' . $h($v['Value']) . ' ' . $rgUnit . '</strong>'
        . ($cm > 0 ? ' <span class="rg-other-unit">(' . $h($other) . ')</span>' : '');
};
$rgText = function (string $key, array $f) use ($rgValues, $h): string {
    if (!isset($rgValues[$key]) || $rgValues[$key]['Value'] === '') {
        return '<span class="rg-empty">Not given</span>';
    }
    $v = (string) $rgValues[$key]['Value'];
    if ($f['kind'] === 'choice') {
        return $h($f['choices'][$v] ?? $v);
    }
    return $h($v);
};
$rgVia = [
    'officer'     => 'You can see this as an officer over this player’s park or kingdom.',
    'coordinator' => 'You can see this as a regalia coordinator for this player’s kingdom.',
    'maker'       => 'You can see this because this player picked you as one of their makers.',
    'assignment'  => 'You can see the pieces you are assigned to make for this player.',
][$rgAccess['Via']] ?? '';
$rgNotice = 'Amtgard acknowledges that regalia may fit differently on different body types, including limb differences, users of mobility devices, etc. Please enter the best approximation of measurements as necessary and specify any special handling in the notes. Please do not enter private health information into the ORK.';

/** One style field (text or choice), editable or read-only. */
$rgStyleField = function (string $key, array $f, string $idPrefix) use ($rgCanEdit, $rgVal, $rgMonth, $rgText, $MaxTextChars, $h): string {
    $id = $idPrefix . '-' . $key;
    $month = $rgMonth($key);
    $updated = '<div class="rg-updated" data-key="' . $h($key) . '">' . $h($month) . '</div>';
    if (!$rgCanEdit) {
        return '<div class="rg-sfield rg-sfield-ro"><div class="rg-sfield-label">' . $h($f['label']) . '</div>'
            . '<div class="rg-value rg-value-text" data-key="' . $h($key) . '">' . $rgText($key, $f) . '</div>' . $updated . '</div>';
    }
    $cur = $rgVal($key);
    if ($f['kind'] === 'choice') {
        $out = '<fieldset class="rg-sfield rg-choice" data-key="' . $h($key) . '" data-orig="' . $h($cur) . '"><legend class="rg-sfield-label">' . $h($f['label']) . '</legend><div class="rg-seg">';
        $opts = ['' => 'No preference'] + $f['choices'];
        foreach ($opts as $ck => $cl) {
            $oid = $id . '-' . ($ck === '' ? 'none' : $ck);
            $out .= '<input type="radio" class="rg-choice-input" id="' . $h($oid) . '" name="' . $h($id) . '" value="' . $h($ck) . '" data-key="' . $h($key) . '"' . ((string) $ck === $cur ? ' checked' : '') . '>'
                . '<label for="' . $h($oid) . '">' . $h($cl) . '</label>';
        }
        return $out . '</div>' . $updated . '</fieldset>';
    }
    $isNotes = substr($key, -6) === '_notes';
    $attrs = 'id="' . $h($id) . '" class="rg-input rg-text" data-key="' . $h($key) . '" data-kind="text" data-orig="' . $h($cur) . '" maxlength="' . (int) $MaxTextChars . '"';
    $control = $isNotes
        // The parser drops one newline right after <textarea>; this one, not the value's.
        ? '<textarea ' . $attrs . ' rows="3">' . "\n" . $h($cur) . '</textarea>'
        : '<input type="text" ' . $attrs . ' autocomplete="off" value="' . $h($cur) . '">';
    return '<div class="rg-sfield' . ($isNotes ? ' rg-sfield-wide' : '') . '"><label class="rg-sfield-label" for="' . $h($id) . '">' . $h($f['label']) . '</label>'
        . $control . '<div class="rg-field-error" data-key="' . $h($key) . '" hidden></div>' . $updated . '</div>';
};
?>
<div class="rg-page" id="rg-page"
	data-uir="<?= $h(UIR) ?>"
	data-player="<?= $rgPid ?>"
	data-kingdom="<?= (int) ($rgPlayer['KingdomId'] ?? 0) ?>"
	data-unit="<?= $h($rgUnit) ?>"
	data-silhouette="<?= $h($rgShape) ?>"
	data-can-edit="<?= $rgCanEdit ? '1' : '0' ?>">

	<header class="rg-head">
		<div class="rg-head-text">
			<?php if (in_array($rgAccess['Via'], ['assignment', 'maker'], true)): ?>
			<a class="rg-back" href="<?= UIR ?>Regalia/work"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to regalia work</a>
			<?php else: ?>
			<a class="rg-back" href="<?= UIR ?>Player/profile/<?= $rgPid ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to profile</a>
			<?php endif; ?>
			<div class="rg-eyebrow">Regalia</div>
			<h1 class="rg-title"><?= $h($rgPlayer['Persona']) ?></h1>
			<p class="rg-lede"><?= $rgCanEdit
                ? 'Measurements and style for the people who make your regalia. Everything here is optional, and you can change it at any time.'
                : $h($rgVia) . ' Read only.' ?></p>
		</div>
		<div class="rg-head-actions">
			<?php if ($rgCanEdit): ?>
				<a class="rg-btn rg-btn-ghost" href="<?= UIR ?>Regalia/work"><i class="fas fa-scissors" aria-hidden="true"></i> My regalia work</a>
			<?php else: ?>
				<button type="button" class="rg-btn rg-btn-ghost" id="rg-print"><i class="fas fa-print" aria-hidden="true"></i> Print</button>
			<?php endif; ?>
		</div>
	</header>

	<div class="rg-notice" role="note"><?= $h($rgNotice) ?></div>

	<div id="rg-profile">
	<section class="rg-card rg-shape" aria-labelledby="rg-shape-h">
		<?php if ($rgCanEdit): ?>
		<div class="rg-shape-row">
			<fieldset class="rg-shapes">
				<legend id="rg-shape-h" class="rg-h">Silhouette</legend>
				<p class="rg-hint">Pick the shape closest to yours. It only changes the drawing, never your numbers.</p>
				<div class="rg-shape-opts">
				<?php foreach ($Silhouettes as $rgSk => $rgSl): $rgBodyThumb = rg_fig_body($rgSk); ?>
					<input type="radio" class="rg-shape-input" name="rg-silhouette" id="rg-shape-<?= $h($rgSk) ?>" value="<?= $h($rgSk) ?>"<?= $rgSk === $rgShape ? ' checked' : '' ?>>
					<label class="rg-shape-opt" for="rg-shape-<?= $h($rgSk) ?>">
						<svg viewBox="8 0 104 256" aria-hidden="true" class="rg-thumb">
							<?php foreach ($rgBodyThumb['arms'] as $rgArm): ?><path d="<?= $rgArm ?>"/><?php endforeach; ?>
							<path d="<?= $rgBodyThumb['torso'] ?>"/><ellipse cx="60" cy="21" rx="12" ry="14.5"/>
						</svg>
						<span><?= $h($rgSl) ?></span>
					</label>
				<?php endforeach; ?>
				</div>
			</fieldset>
			<fieldset class="rg-units">
				<legend class="rg-h">Units</legend>
				<p class="rg-hint">For every measurement.</p>
				<div class="rg-seg">
					<input type="radio" name="rg-unit" id="rg-unit-in" value="in"<?= $rgUnit === 'in' ? ' checked' : '' ?>><label for="rg-unit-in">Inches</label>
					<input type="radio" name="rg-unit" id="rg-unit-cm" value="cm"<?= $rgUnit === 'cm' ? ' checked' : '' ?>><label for="rg-unit-cm">Centimetres</label>
				</div>
			</fieldset>
		</div>
		<?php else: ?>
		<h2 id="rg-shape-h" class="rg-h rg-sr">Silhouette and units</h2>
		<p class="rg-shape-ro"><span>Silhouette: <strong><?= $h($Silhouettes[$rgShape]) ?></strong></span> <span>Units: <strong><?= $rgUnit === 'cm' ? 'centimetres' : 'inches' ?></strong></span></p>
		<?php endif; ?>
	</section>

	<?php if ($rgGarmentKeys): ?>
	<div class="rg-tabs" role="tablist" aria-label="Pieces">
		<?php foreach ($rgGarmentKeys as $rgG): ?>
			<button type="button" role="tab" class="rg-tab<?= $rgG === $rgFirst ? ' is-active' : '' ?>" id="rg-tab-<?= $h($rgG) ?>" data-garment="<?= $h($rgG) ?>" aria-selected="<?= $rgG === $rgFirst ? 'true' : 'false' ?>" aria-controls="rg-area"><?= $h($Garments[$rgG]) ?></button>
		<?php endforeach; ?>
	</div>

	<section class="rg-card rg-garment-area" id="rg-area" role="tabpanel" aria-labelledby="rg-tab-<?= $h($rgFirst) ?>" data-garment="<?= $h($rgFirst) ?>">
		<div class="rg-area-grid">
		<div class="rg-fit">
			<div class="rg-stage">
				<div class="rg-figwrap">
				<?php
                $rgFigLayout = $rgLayout;
$rgFigCurrent = $rgShape;
$rgFigGarment = $rgFirst;
foreach (($rgCanEdit ? array_keys($Silhouettes) : [$rgShape]) as $rgFigShape) {
    $rgFigLabel = $Silhouettes[$rgFigShape];
    include __DIR__ . '/_regalia_figure.tpl';
}
$rgFigShape = null;
?>
				</div>
				<?php foreach ($rgLayout as $rgG => $rgItems): ?>
				<div class="rg-labels<?= $rgG === $rgFirst ? ' is-active' : '' ?>" data-garment="<?= $h($rgG) ?>">
					<h3 class="rg-print-title"><?= $h($Garments[$rgG]) ?></h3>
					<?php if (!$rgItems): ?><p class="rg-nolines">No measurements for this piece.</p><?php endif; ?>
					<?php foreach ($rgItems as $rgIt): $rgKey = $rgIt['key']; $rgF = $Fields[$rgKey]; $rgId = 'rg-f-' . $rgG . '-' . $rgKey; ?>
					<div class="rg-mlabel rg-side-<?= $rgIt['side'] === 'L' ? 'l' : 'r' ?>" data-key="<?= $h($rgKey) ?>" data-howto="<?= $h($rgF['howto'] ?? '') ?>" data-label="<?= $h($rgF['label']) ?>" style="--x:<?= (int) $rgIt['x'] ?>px;--y:<?= (int) round($rgIt['y']) ?>px">
						<?php if ($rgCanEdit): ?>
						<label class="rg-mlabel-title" for="<?= $h($rgId) ?>"><span class="rg-num"><?= (int) $rgIt['n'] ?></span><span><?= $h($rgF['label']) ?></span></label>
						<div class="rg-mlabel-input">
							<input type="text" id="<?= $h($rgId) ?>" class="rg-input rg-length" data-key="<?= $h($rgKey) ?>" data-kind="length" data-orig="<?= $h($rgVal($rgKey)) ?>" value="<?= $h($rgVal($rgKey)) ?>" inputmode="decimal" autocomplete="off" spellcheck="false" aria-describedby="rg-howto">
							<span class="rg-unit"><?= $rgUnitLabel[$rgUnit] ?></span>
						</div>
						<div class="rg-field-error" data-key="<?= $h($rgKey) ?>" hidden></div>
						<?php else: ?>
						<div class="rg-mlabel-title"><span class="rg-num"><?= (int) $rgIt['n'] ?></span><span><?= $h($rgF['label']) ?></span></div>
						<div class="rg-value" data-key="<?= $h($rgKey) ?>"><?= $rgLength($rgKey) ?></div>
						<?php endif; ?>
						<div class="rg-updated" data-key="<?= $h($rgKey) ?>"><?= $h($rgMonth($rgKey)) ?></div>
					</div>
					<?php endforeach; ?>
				</div>
				<?php endforeach; ?>
			</div>
			<?php
            $rgHowFirst = $rgLayout[$rgFirst][0]['key'] ?? '';
?>
			<div class="rg-howto" id="rg-howto" aria-live="polite"<?= $rgHowFirst === '' ? ' hidden' : '' ?>>
				<div class="rg-howto-title"><i class="fas fa-ruler" aria-hidden="true"></i> How to measure: <span id="rg-howto-label"><?= $rgHowFirst !== '' ? $h($Fields[$rgHowFirst]['label']) : '' ?></span></div>
				<p id="rg-howto-text"><?= $rgHowFirst !== '' ? $h($Fields[$rgHowFirst]['howto'] ?? '') : '' ?></p>
				<p class="rg-legend"><span class="rg-legend-solid" aria-hidden="true"></span> In front <span class="rg-legend-dashed" aria-hidden="true"></span> Around or behind you</p>
			</div>
		</div>

		<div class="rg-gstyles">
		<?php foreach ($rgByGarment as $rgG => $rgSet): ?>
			<div class="rg-gstyle<?= $rgG === $rgFirst ? ' is-active' : '' ?>" data-garment="<?= $h($rgG) ?>">
				<h3 class="rg-h"><?= $h($Garments[$rgG]) ?>: style</h3>
				<?php if (!$rgSet['style']): ?><p class="rg-hint">No style choices for this piece.</p><?php endif; ?>
				<div class="rg-sfields">
				<?php foreach ($rgSet['style'] as $rgKey) {
                    echo $rgStyleField($rgKey, $Fields[$rgKey], 'rg-s-' . $rgG);
                } ?>
				</div>
			</div>
		<?php endforeach; ?>
		</div>
		</div>
	</section>
	<?php endif; ?>

	<?php if ($rgAllPieces): ?>
	<section class="rg-card rg-allpieces" aria-labelledby="rg-all-h">
		<h2 class="rg-h" id="rg-all-h">Style for all pieces</h2>
		<p class="rg-hint"><?= $rgCanEdit ? 'Colors, materials and the look you like, for anything made for you.' : 'Colors, materials and the look this player likes, for anything made for them.' ?></p>
		<div class="rg-sfields rg-sfields-2">
		<?php foreach ($rgAllPieces as $rgKey) {
            echo $rgStyleField($rgKey, $Fields[$rgKey], 'rg-a');
        } ?>
		</div>
	</section>
	<?php endif; ?>
	</div>

	<?php if ($rgCanEdit && isset($Makers)): ?>
	<section class="rg-card rg-who" aria-labelledby="rg-who-h">
		<h2 class="rg-h" id="rg-who-h"><i class="fas fa-eye" aria-hidden="true"></i> Who can see this</h2>
		<p>Your park and kingdom officers, your kingdom's regalia coordinators, and makers assigned to make something for you can see this. You can also let other makers see everything here; only you can change this list.</p>
		<ul class="rg-makers" id="rg-makers">
			<?php foreach ($Makers as $rgM): ?>
			<li class="rg-maker" data-maker-id="<?= (int) $rgM['MundaneId'] ?>">
				<a href="<?= UIR ?>Player/profile/<?= (int) $rgM['MundaneId'] ?>"><?= $h($rgM['Persona']) ?></a>
				<span class="rg-row-actions">
					<button type="button" class="rg-btn rg-btn-small rg-btn-ghost rg-maker-remove">Remove</button>
				</span>
			</li>
			<?php endforeach; ?>
		</ul>
		<p class="rg-hint rg-makers-empty"<?= $Makers ? ' hidden' : '' ?>>You have not added any makers.</p>
		<div class="rg-add">
			<label class="rg-sfield-label" for="rg-maker-search">Add a maker</label>
			<div class="rg-add-row">
				<div class="rg-ac">
					<input type="text" id="rg-maker-search" class="rg-search" placeholder="Search any player by name" autocomplete="off">
					<input type="hidden" id="rg-maker-id" value="">
					<div class="kn-ac-results" id="rg-maker-results" role="listbox"></div>
				</div>
				<button type="button" class="rg-btn rg-btn-primary" id="rg-maker-add" disabled>Add maker</button>
			</div>
			<div class="rg-inline-msg" id="rg-maker-msg" role="status"></div>
		</div>
	</section>
	<?php endif; ?>

	<?php if (isset($Assignments)): ?>
	<section class="rg-card rg-asg" id="rg-assignments" aria-labelledby="rg-asg-h">
		<h2 class="rg-h" id="rg-asg-h"><i class="fas fa-scissors" aria-hidden="true"></i> Regalia assignments</h2>
		<p class="rg-hint">A maker assigned to a piece can see that piece and the style for all pieces for six months. <?= $h($rgPlayer['Persona']) ?> is not told.</p>
		<div class="rg-table-area">
			<table class="rg-table display" id="rg-asg-table">
				<thead><tr><th>Maker</th><th>Piece</th><th>Access ends</th><th class="rg-col-actions">Actions</th></tr></thead>
				<tbody>
				<?php foreach ($Assignments as $rgA): $rgExp = strtotime((string) $rgA['ExpiresAt']); ?>
					<tr data-assignment-id="<?= (int) $rgA['AssignmentId'] ?>">
						<td data-label="Maker"><a href="<?= UIR ?>Player/profile/<?= (int) $rgA['MakerId'] ?>"><?= $h($rgA['MakerPersona']) ?></a></td>
						<td data-label="Piece"><?= $h($Garments[$rgA['Garment']] ?? $rgA['Garment']) ?></td>
						<td data-label="Access ends" data-order="<?= (int) $rgExp ?>"><?= $rgExp ? $h(date('M j, Y', $rgExp)) : '' ?><?php if (!empty($rgA['Expired'])): ?> <span class="rg-pill rg-pill-expired">Expired</span><?php endif; ?></td>
						<td class="rg-col-actions">
							<span class="rg-row-actions">
								<button type="button" class="rg-btn rg-btn-small rg-btn-ghost rg-asg-renew" data-tip="Six more months from today">Renew</button>
								<button type="button" class="rg-btn rg-btn-small rg-btn-ghost rg-asg-remove">Remove</button>
							</span>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<div class="rg-add">
			<div class="rg-sfield-label">Assign a maker</div>
			<div class="rg-add-row">
				<div class="rg-ac">
					<label class="rg-sr" for="rg-assign-search">Maker</label>
					<input type="text" id="rg-assign-search" class="rg-search" placeholder="Search any player by name" autocomplete="off">
					<input type="hidden" id="rg-assign-maker" value="">
					<div class="kn-ac-results" id="rg-assign-results" role="listbox"></div>
				</div>
				<label class="rg-sr" for="rg-assign-garment">Piece</label>
				<select id="rg-assign-garment" class="rg-select">
					<?php foreach ($Garments as $rgGk => $rgGl): ?><option value="<?= $h($rgGk) ?>"><?= $h($rgGl) ?></option><?php endforeach; ?>
				</select>
				<button type="button" class="rg-btn rg-btn-primary" id="rg-assign-btn" disabled>Assign</button>
			</div>
			<div class="rg-inline-msg" id="rg-assign-msg" role="status"></div>
		</div>
	</section>
	<?php endif; ?>

	<?php if ($rgCanEdit): ?>
	<div class="rg-savebar" id="rg-savebar" hidden>
		<div class="rg-savebar-inner">
			<div class="rg-status" id="rg-status" role="status" aria-live="polite">You have unsaved changes.</div>
			<div class="rg-savebar-actions">
				<button type="button" class="rg-btn rg-btn-ghost" id="rg-discard">Discard</button>
				<button type="button" class="rg-btn rg-btn-primary" id="rg-save">Save changes</button>
			</div>
		</div>
	</div>
	<?php endif; ?>
	<div class="rg-toast" id="rg-toast" role="status" aria-live="polite" hidden></div>
</div>
<?php if (isset($Assignments)): ?>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/ork-datatables.css?v=<?= filemtime(__DIR__ . '/style/ork-datatables.css') ?>">
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<?php endif; ?>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/regalia.js?v=<?= $rgJsV ?>"></script>
