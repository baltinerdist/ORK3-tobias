<?php
// ── Pre-compute park location data server-side ──────────────────────────────
require_once(DIR_LIB . 'Parsedown.php');
if (!function_exists('at_map_markdown')) {
	function at_map_markdown(string $text): string {
		$clean = str_replace(['<br />', '<br/>', '<br>'], "\n", $text);
		$html  = (new Parsedown())->setSafeMode(true)->setBreaksEnabled(true)->text($clean);
		return preg_replace('/<img[^>]*>/i', '', $html);
	}
}
$atTargeting    = !empty($atTargeting); // set by Atlas_targeting.tpl
$atTargets      = $atTargeting ? (array)($Targets ?? []) : [];
$atParks        = [];
$atKingdomIds   = [];
foreach ((array)($Parks['Parks'] ?? []) as $details) {
	$loc = @json_decode(stripslashes((string)($details['Location'] ?? '')));
	if (!$loc) continue;
	$latlng = isset($loc->location) ? $loc->location
	        : (isset($loc->bounds->northeast) ? $loc->bounds->northeast : null);
	if (!$latlng || !is_numeric($latlng->lat) || !is_numeric($latlng->lng)) continue;
	if ((int)($details['KingdomId'] ?? 0) <= 0 || empty($details['KingdomName'])) continue;
	$_isTopKingdom = ((int)($details['ParentKingdomId'] ?? 0) === 0);
	$dirText  = at_map_markdown($details['Directions'] ?? '');
	$descText = at_map_markdown($details['Description'] ?? '');
	$city     = htmlspecialchars(trim($details['City'] ?? ''));
	$province = htmlspecialchars(trim($details['Province'] ?? ''));
	$atParks[] = [
		'name'     => ucwords($details['Name']),
		'lat'      => (float)$latlng->lat,
		'lng'      => (float)$latlng->lng,
		'id'       => (int)$details['ParkId'],
		'kid'      => (int)$details['KingdomId'],
		'color'    => ltrim($details['KingdomColor'] ?? '718096', '#'),
		'kname'    => htmlspecialchars($details['KingdomName'] ?? ''),
		'city'     => $city,
		'province' => $province,
		'heraldry' => $details['HasHeraldry']
			? HTTP_PARK_HERALDRY . Common::resolve_image_ext(DIR_PARK_HERALDRY, sprintf('%05d', $details['ParkId']))
			: '',
		'players'  => (int)($ParkPlayerCounts[(int)$details['ParkId']] ?? 0),
		'dir'      => $dirText,
		'desc'     => $descText,
	];
	$atKingdomIds[(int)$details['KingdomId']] = true;
}
$atParkCount    = count($atParks);
$atKingdomCount = count($atKingdomIds);
?>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" defer></script>
<script src="https://unpkg.com/leaflet.heat@0.2.0/dist/leaflet-heat.js" defer></script>

<style>
/* ── Atlas page ── all classes prefixed at- ─────────────────────────────── */

.at-page { display:flex; flex-direction:column; gap:12px; }

/* ── Header ── */
.at-header {
	display:flex; align-items:center; gap:12px;
	padding: 14px 0 6px;
}
.at-header-icon {
	width:42px; height:42px; border-radius:50%;
	background:#2b6cb0; color:#fff;
	display:flex; align-items:center; justify-content:center;
	font-size:18px; flex-shrink:0;
}
.at-header-title {
	font-size:22px; font-weight:700; color:#2d3748; margin:0;
	background:transparent; border:none; padding:0; border-radius:0;
	text-shadow:none;
}
html[data-theme="dark"] .at-header-title,
html:not([data-theme="light"]):not([data-theme="dark"]) .at-header-title {
	background:transparent; border:none; color:#e2e8f0; text-shadow:none;
}
.at-header-sub { font-size:13px; color:var(--ork-text-on-ground); margin-top:1px; }

/* ── Stats bar ── */
.at-stats-bar {
	display:flex; gap:0;
	background:var(--ork-card-bg); border:1px solid var(--ork-border); border-radius:8px;
	overflow:hidden; margin-bottom:4px;
}
.at-stat {
	flex:1; display:flex; flex-direction:column;
	align-items:center; justify-content:center;
	padding:10px 12px; gap:2px;
	border-right:1px solid var(--ork-divider);
}
.at-stat:last-child { border-right:none; }
.at-stat-value { font-size:22px; font-weight:700; color:#2d3748; line-height:1; }
.at-stat-label { font-size:11px; color:#718096; text-transform:uppercase; letter-spacing:.06em; }

/* ── Controls bar ── */
.at-controls {
	display:flex; align-items:center; gap:16px;
	background:var(--ork-card-bg); border:1px solid var(--ork-border); border-radius:8px;
	padding:10px 16px;
}
.at-toggle-wrap {
	display:flex; align-items:center; gap:8px;
	cursor:pointer; user-select:none;
}
.at-toggle-input { display:none; }
.at-toggle-track {
	width:36px; height:20px; border-radius:10px;
	background:#cbd5e0; position:relative;
	transition:background .2s; flex-shrink:0;
}
.at-toggle-thumb {
	position:absolute; top:3px; left:3px;
	width:14px; height:14px; border-radius:50%;
	background:#fff; transition:left .2s;
	box-shadow:0 1px 3px rgba(0,0,0,.2);
}
.at-toggle-input:checked + .at-toggle-track { background:#3182ce; }
.at-toggle-input:checked + .at-toggle-track .at-toggle-thumb { left:19px; }
.at-toggle-label { font-size:13px; color:#4a5568; font-weight:500; }

/* ── Map layout ── */
.at-map-outer {
	display:flex; flex-direction:column; gap:10px;
}
.at-map-loading {
	display:flex; align-items:center; justify-content:center;
	gap:10px; padding:60px 0; color:var(--ork-text-on-ground); font-size:14px;
}
.at-map-layout {
	display:flex; gap:14px; align-items:flex-start;
}
.at-map-wrap {
	flex:1 1 0; min-width:0;
}
#at-map {
	width:100%; height:72vh; min-height:400px;
	border-radius:8px; border:1px solid var(--ork-border);
	position:relative; z-index:0; /* keep Leaflet's panes under the site menus */
}

/* ── Pins ── */
.at-pin svg { display:block; filter:drop-shadow(0 1px 1px rgba(0,0,0,.35)); }
.at-pin:focus-visible { outline:2px solid #3182ce; outline-offset:2px; border-radius:4px; }
/* Density or gaps on: pins step back to small dots so the shading reads first. */
.at-density-on .at-pin svg, .at-gaps-on .at-pin svg, .at-park-dots .at-pin svg { display:none; }
.at-density-on .at-pin::after, .at-gaps-on .at-pin::after, .at-park-dots .at-pin::after {
	content:''; position:absolute; left:50%; bottom:-3px; width:6px; height:6px;
	margin-left:-4px; border-radius:50%; background:#1a202c; border:1px solid #fff;
}
html[data-theme="dark"] .at-density-on .at-pin::after,
html[data-theme="dark"] .at-gaps-on .at-pin::after,
html[data-theme="dark"] .at-park-dots .at-pin::after { background:#fff; border-color:#1a202c; }

.at-gaps-on .at-pin::after, .at-park-dots .at-pin::after { width:4px; height:4px; margin-left:-2px; bottom:-2px; border:0; } /* small, so the drive area shows round it */

/* ── Chapter Targeting ── */
.at-switch { margin-left:auto; font-size:13px; font-weight:600; color:#2b6cb0; }
html[data-theme="dark"] .at-switch { color:#63b3ed; }
.at-city svg { display:block; filter:drop-shadow(0 1px 1px rgba(0,0,0,.4)); }
.at-far .at-city svg { transform:scale(.55); transform-origin:50% 100%; }
.at-city:focus-visible { outline:2px solid #3182ce; outline-offset:2px; border-radius:4px; }
.at-city-head { padding:10px 14px; font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:#718096; border-bottom:1px solid var(--ork-divider); }
.at-city-list { list-style:none; margin:0; padding:0; }
.at-city-list li { margin:0; border-bottom:1px solid var(--ork-divider); }
.at-city-list button {
	display:flex; justify-content:space-between; gap:10px; width:100%;
	padding:8px 14px; border:0; background:none; cursor:pointer;
	font:inherit; font-size:13px; text-align:left; color:#2d3748;
}
.at-city-list button:hover, .at-city-list button:focus-visible { background:rgba(49,130,206,.12); }
.at-city-pop { font-variant-numeric:tabular-nums; color:#718096; }
html[data-theme="dark"] .at-city-list button { color:#e2e8f0; }
html[data-theme="dark"] .at-city-pop, html[data-theme="dark"] .at-city-head { color:#a0aec0; }

/* ── Density legend ── */
.at-legend {
	background:var(--ork-card-bg); border:1px solid var(--ork-border); border-radius:6px;
	padding:8px 10px; font-size:11px; line-height:1.4; color:#4a5568; max-width:200px;
}
.at-legend-title { font-weight:700; }
.at-legend-bar { height:10px; border-radius:3px; margin:5px 0 2px; }
.at-legend-key { display:inline-block; width:14px; height:10px; border-radius:2px; margin-right:5px; }
.at-gaps-canvas { pointer-events:none; }
.at-legend-ends { display:flex; justify-content:space-between; }
html[data-theme="dark"] .at-legend { color:#e2e8f0; }

/* ── Leaflet chrome in dark mode ── */
html[data-theme="dark"] #at-map { background:#1a202c; }
html[data-theme="dark"] #at-map .leaflet-bar a { background:#2d3748; color:#e2e8f0; border-bottom-color:#4a5568; }
html[data-theme="dark"] #at-map .leaflet-popup-content-wrapper,
html[data-theme="dark"] #at-map .leaflet-popup-tip { background:#2d3748; color:#e2e8f0; }
html[data-theme="dark"] #at-map .leaflet-control-attribution { background:rgba(26,32,44,.8); color:#a0aec0; }
html[data-theme="dark"] #at-map .leaflet-control-attribution a { color:#63b3ed; }
.at-tip-name { font-weight:700; }
#at-map .at-tip-name a { color:#2b6cb0; }
html[data-theme="dark"] #at-map .at-tip-name a { color:#63b3ed; }
.at-tip-sub { font-size:12px; color:#718096; margin-top:3px; }
html[data-theme="dark"] .at-tip-sub { color:#a0aec0; }
.at-sidebar-wrap {
	width:270px; flex-shrink:0;
}
.at-sidebar-card {
	background:var(--ork-card-bg); border:1px solid var(--ork-border); border-radius:8px;
	height:72vh; min-height:400px;
	overflow-y:auto; box-sizing:border-box;
	display:flex; flex-direction:column;
}

/* ── Sidebar: empty state ── */
.at-sidebar-empty {
	flex:1; display:flex; flex-direction:column;
	align-items:center; justify-content:center;
	gap:10px; padding:30px 20px; text-align:center;
}
.at-sidebar-empty-icon {
	width:52px; height:52px; border-radius:50%;
	background:#ebf4ff; color:#3182ce;
	display:flex; align-items:center; justify-content:center;
	font-size:20px;
}
.at-sidebar-empty p {
	font-size:13px; color:#a0aec0; font-style:italic; margin:0;
}

/* ── Sidebar: park hero ── */
.at-park-hero {
	border-radius:8px 8px 0 0;
	padding:24px 16px 16px;
	display:flex; flex-direction:column; align-items:center;
	gap:10px; text-align:center; flex-shrink:0;
}
.at-park-heraldry {
	width:84px; height:84px; border-radius:8px;
	object-fit:contain;
	background:transparent; border:2px solid rgba(255,255,255,.5);
	box-shadow:0 2px 8px rgba(0,0,0,.18);
}
.at-park-heraldry-placeholder {
	width:84px; height:84px; border-radius:8px;
	background:rgba(255,255,255,.18); border:2px solid rgba(255,255,255,.4);
	display:flex; align-items:center; justify-content:center;
	font-size:28px; color:rgba(255,255,255,.7);
}
.at-park-hero-name {
	font-size:16px; font-weight:700; color:#fff; margin:0;
	background:transparent; border:none; padding:0; border-radius:0; text-shadow:0 1px 3px rgba(0,0,0,.3);
	line-height:1.3;
}
.at-park-hero-location {
	font-size:12px; color:rgba(255,255,255,.85);
	display:flex; align-items:center; gap:4px; margin:0;
}
.at-park-kingdom-badge {
	display:inline-flex; align-items:center; gap:5px;
	background:rgba(255,255,255,.2); color:#fff;
	border:1px solid rgba(255,255,255,.35);
	font-size:11px; font-weight:600; padding:3px 9px;
	border-radius:20px; margin-top:2px;
}

/* ── Sidebar: park body ── */
.at-park-body {
	padding:14px 16px; flex:1; display:flex; flex-direction:column; gap:12px;
}
.at-park-section {}
.at-park-section-label {
	font-size:10px; font-weight:700; text-transform:uppercase;
	letter-spacing:.08em; color:#a0aec0; margin-bottom:4px;
}
.at-park-section-text {
	font-size:13px; color:#4a5568; line-height:1.55; margin:0;
}
.at-park-section-text p { margin:0 0 8px; }
.at-park-section-text p:last-child { margin-bottom:0; }
.at-park-section-text ul, .at-park-section-text ol { margin:0 0 8px; padding-left:18px; }
.at-park-section-text strong { font-weight:700; }
.at-park-section-text em { font-style:italic; }
.at-park-section-text a { color:#2b6cb0; }
.at-park-divider {
	border:none; border-top:1px solid var(--ork-divider); margin:0;
}
.at-park-profile-btn {
	display:block; text-align:center;
	background:#3182ce; color:#fff; font-size:13px; font-weight:600;
	padding:9px 16px; border-radius:6px; text-decoration:none;
	transition:background .15s; margin-top:auto;
}
.at-park-profile-btn:hover { background:#2b6cb0; color:#fff; text-decoration:none; }
.at-park-profile-btn i { margin-right:6px; }

/* ── Empty ── */
.at-empty {
	text-align:center; color:var(--ork-text-on-ground); font-style:italic;
	padding:40px 0; font-size:14px;
}

/* ── Mobile map hint ── */
.at-map-hint {
	display:none;
}
@media (max-width:768px) {
	.at-map-hint {
		display:flex; align-items:center; gap:8px;
		background:#ebf4ff; border:1px solid #bee3f8; border-radius:6px;
		padding:8px 12px; font-size:12px; color:#2b6cb0;
	}
	.at-map-hint i { font-size:14px; flex-shrink:0; }
}

/* ── Responsive ── */
@media (max-width:768px) {
	.at-map-layout { flex-direction:column; width:100%; }
	.at-map-wrap { width:100%; min-width:0; }
	.at-sidebar-wrap { width:100%; }
	.at-sidebar-card { height:auto; min-height:120px; }
	.at-city-list { max-height:360px; overflow-y:auto; }
	#at-map { width:100%; height:55vw; min-height:260px; max-height:60vh; }
	.at-controls { flex-wrap:wrap; gap:10px; }
	.at-legend { width:110px; font-size:10px; padding:6px 8px; }
	.at-legend-note { display:none; }
	.at-page { overflow-x:hidden; }
}
</style>

<div class="at-page">

	<!-- Header -->
	<div class="at-header">
		<div class="at-header-icon"><i class="fas fa-map-marked-alt"></i></div>
		<div>
			<?php if ($atTargeting): ?>
			<h1 class="at-header-title">Chapter Targeting</h1>
			<div class="at-header-sub">US and Canadian cities of over <?= number_format(ChapterTarget::MIN_POPULATION) ?> people with no park within a <?= DriveTime::MINUTES ?>-minute drive</div>
			<?php else: ?>
			<h1 class="at-header-title">Amtgard Map</h1>
			<div class="at-header-sub">All active park locations across the Amtgard world</div>
			<?php endif; ?>
		</div>
	</div>

	<!-- Stats -->
	<div class="at-stats-bar">
		<?php if ($atTargeting): ?>
		<div class="at-stat">
			<span class="at-stat-value"><?= number_format(count($atTargets)) ?></span>
			<span class="at-stat-label">Cities without a park</span>
		</div>
		<div class="at-stat">
			<span class="at-stat-value"><?= number_format(array_sum(array_column($atTargets, 'population')) / 1000000, 1) ?> million</span>
			<span class="at-stat-label">People in them</span>
		</div>
		<?php endif; ?>
		<div class="at-stat">
			<span class="at-stat-value"><?= number_format($atParkCount) ?></span>
			<span class="at-stat-label">Parks</span>
		</div>
		<div class="at-stat">
			<span class="at-stat-value"><?= number_format($atKingdomCount) ?></span>
			<span class="at-stat-label">Kingdoms &amp; Principalities</span>
		</div>
	</div>

	<!-- Controls -->
	<div class="at-controls">
		<label class="at-toggle-wrap" for="at-radius-toggle">
			<input type="checkbox" id="at-radius-toggle" class="at-toggle-input">
			<span class="at-toggle-track"><span class="at-toggle-thumb"></span></span>
			<span class="at-toggle-label"><i class="fas fa-circle-notch" style="margin-right:4px;color:#3182ce"></i>Show 25-Mile Park Radius</span>
		</label>
		<label class="at-toggle-wrap" for="at-density-toggle">
			<input type="checkbox" id="at-density-toggle" class="at-toggle-input">
			<span class="at-toggle-track"><span class="at-toggle-thumb"></span></span>
			<span class="at-toggle-label"><i class="fas fa-users" style="margin-right:4px;color:#3182ce"></i>Show Player Density</span>
		</label>
		<?php if (!empty($HasDriveTimes)): ?>
		<label class="at-toggle-wrap" for="at-gaps-toggle">
			<input type="checkbox" id="at-gaps-toggle" class="at-toggle-input"<?= $atTargeting ? ' checked' : '' ?>>
			<span class="at-toggle-track"><span class="at-toggle-thumb"></span></span>
			<span class="at-toggle-label"><i class="fas fa-car" style="margin-right:4px;color:#3182ce"></i>Show <?= DriveTime::MINUTES ?>-Minute Drive Gaps</span>
		</label>
		<a class="at-switch" href="<?= UIR ?>Atlas<?= $atTargeting ? '' : '/targeting' ?>"><?= $atTargeting ? 'Back to the Amtgard Map' : 'Chapter Targeting' ?></a>
		<?php endif; ?>
	</div>

	<!-- Map + Sidebar -->
	<div class="at-map-outer">
		<?php if ($atParkCount > 0): ?>
		<div id="at-map-loading" class="at-map-loading">
			<i class="fas fa-spinner fa-spin" style="font-size:20px"></i>
			Loading map&hellip;
		</div>
		<div id="at-map-container" style="display:none">
			<div class="at-map-layout">
				<div class="at-map-wrap">
					<div id="at-map"></div>
					<div class="at-map-hint">
						<i class="fas fa-hand-point-up"></i>
						Pinch to zoom in and out.
					</div>
				</div>
				<div class="at-sidebar-wrap">
					<?php if ($atTargeting): ?>
					<div class="at-sidebar-card">
						<div class="at-city-head">Largest first</div>
						<?php if (!$atTargets): ?>
						<div class="at-sidebar-empty"><p>No cities to show yet. Drive times have not been measured.</p></div>
						<?php endif; ?>
						<ol class="at-city-list" id="at-city-list">
							<?php foreach ($atTargets as $i => $city): ?>
							<li><button type="button" data-city="<?= $i ?>"><span><?= htmlspecialchars($city['name'] . ', ' . $city['region']) ?></span><span class="at-city-pop"><?= number_format($city['population']) ?></span></button></li>
							<?php endforeach; ?>
						</ol>
					</div>
					<?php else: ?>
					<div class="at-sidebar-card" id="at-sidebar-card">
						<div class="at-sidebar-empty" id="at-sidebar-empty">
							<div class="at-sidebar-empty-icon"><i class="fas fa-map-marker-alt"></i></div>
							<p>Click any park pin on the map to see details here.</p>
						</div>
						<div id="at-sidebar-park" style="display:none; flex-direction:column; flex:1;">
							<div class="at-park-hero" id="at-park-hero"></div>
							<div class="at-park-body" id="at-park-body"></div>
						</div>
					</div>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php else: ?>
		<div class="at-empty">No park location data available.</div>
		<?php endif; ?>
	</div>

</div><!-- /.at-page -->

<script>
var atMapLocations = <?= json_encode(array_values($atParks), JSON_HEX_TAG | JSON_HEX_AMP) ?>;

function atEsc(text) {
	var el = document.createElement('span');
	el.textContent = text;
	return el.innerHTML.replace(/"/g, '&quot;');
}

function atColorIsLight(hex) {
	// Returns true if the hex color (without #) is perceptually light
	var r = parseInt(hex.substring(0, 2), 16);
	var g = parseInt(hex.substring(2, 4), 16);
	var b = parseInt(hex.substring(4, 6), 16);
	// Relative luminance (WCAG formula)
	var luminance = (0.299 * r + 0.587 * g + 0.114 * b) / 255;
	return luminance > 0.55;
}

function atRenderSidebar(loc) {
	var hex     = (loc.color && loc.color.length === 6) ? loc.color : '718096';
	var color   = '#' + hex;
	var isLight = atColorIsLight(hex);
	var textColor      = isLight ? '#1a202c' : '#ffffff';
	var textColorMuted = isLight ? 'rgba(0,0,0,0.6)' : 'rgba(255,255,255,0.85)';
	var badgeBg        = isLight ? 'rgba(0,0,0,0.12)' : 'rgba(255,255,255,0.2)';
	var badgeBorder    = isLight ? 'rgba(0,0,0,0.2)'  : 'rgba(255,255,255,0.35)';
	var placeholderColor = isLight ? 'rgba(0,0,0,0.4)' : 'rgba(255,255,255,0.7)';
	var locLine = [loc.city, loc.province].filter(Boolean).join(', ');

	// Hero
	var heraldryHtml = loc.heraldry
		? '<img src="' + loc.heraldry + '" class="at-park-heraldry" alt="' + atEsc(loc.name) + ' heraldry">'
		: '<div class="at-park-heraldry-placeholder" style="color:' + placeholderColor + '"><i class="fas fa-shield-alt"></i></div>';
	var heroHtml = heraldryHtml
		+ '<div class="at-park-hero-name" style="color:' + textColor + ';text-shadow:' + (isLight ? 'none' : '0 1px 3px rgba(0,0,0,.3)') + '">' + atEsc(loc.name) + '</div>'
		+ (locLine ? '<div class="at-park-hero-location" style="color:' + textColorMuted + '"><i class="fas fa-map-marker-alt" style="font-size:10px"></i>' + locLine + '</div>' : '')
		+ (loc.kname ? '<div class="at-park-kingdom-badge" style="background:' + badgeBg + ';border-color:' + badgeBorder + ';color:' + textColor + '"><i class="fas fa-crown" style="font-size:9px"></i>' + loc.kname + '</div>' : '');

	// Body sections
	var bodyHtml = '';
	if (loc.players > 0) {
		bodyHtml += '<div class="at-park-section">'
			+ '<div class="at-park-section-label"><i class="fas fa-users" style="margin-right:4px"></i>Players</div>'
			+ '<div class="at-park-section-text">' + loc.players.toLocaleString() + ' signed in here in the last 12 months</div>'
			+ '</div>';
	}
	if (loc.dir) {
		if (bodyHtml) bodyHtml += '<hr class="at-park-divider">';
		bodyHtml += '<div class="at-park-section">'
			+ '<div class="at-park-section-label"><i class="fas fa-directions" style="margin-right:4px"></i>Directions</div>'
			+ '<div class="at-park-section-text">' + loc.dir + '</div>'
			+ '</div>';
	}
	if (loc.desc) {
		if (bodyHtml) bodyHtml += '<hr class="at-park-divider">';
		bodyHtml += '<div class="at-park-section">'
			+ '<div class="at-park-section-label"><i class="fas fa-info-circle" style="margin-right:4px"></i>About</div>'
			+ '<div class="at-park-section-text">' + loc.desc + '</div>'
			+ '</div>';
	}
	bodyHtml += '<a href="?Route=Park/profile/' + loc.id + '" class="at-park-profile-btn">'
		+ '<i class="fas fa-external-link-alt"></i>View Park Profile</a>';

	var heroEl = document.getElementById('at-park-hero');
	heroEl.innerHTML = heroHtml;
	heroEl.style.background = 'linear-gradient(135deg, #' + hex + 'dd, #' + hex + '99)';
	document.getElementById('at-park-body').innerHTML = bodyHtml;

	document.getElementById('at-sidebar-empty').style.display = 'none';
	var parkEl = document.getElementById('at-sidebar-park');
	parkEl.style.display = 'flex';
}

(function() {
	var CARTO_KEY  = <?= json_encode(CARTO_API_KEY) ?>;
	// The map data and tiles are licensed on condition of a visible credit.
	var MAP_CREDIT = '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors &copy; <a href="https://carto.com/attributions" target="_blank" rel="noopener">CARTO</a>';
	var DRIVE_CREDIT = '&copy; <a href="https://openrouteservice.org/" target="_blank" rel="noopener">openrouteservice.org</a> by HeiGIT';
	var GEONAMES_CREDIT = '<a href="https://www.geonames.org/" target="_blank" rel="noopener">GeoNames</a>';
	// Chapter Targeting only: cities with no park in reach.
	var TARGETING  = <?= json_encode($atTargeting) ?>;
	var targets    = <?= json_encode(array_values($atTargets), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
	var MILES_25   = 40233.6; // metres
	// Stand-in for a park with no measured drive area yet, so the map never
	// paints a gap on top of a park.
	var UNMEASURED_RADIUS = <?= DriveTime::UNMEASURED_MILES ?> * 1609.34; // metres
	var GAP_COLOR  = { light: '#c2410c', dark: '#fb923c' };
	// One hue, faint to strong. In dark mode the strong end is the light one.
	var DENSITY_RAMP = {
		light: { 0.1: '#9dc8f7', 0.4: '#338ced', 0.7: '#1b64be', 1: '#0e3d7e' },
		dark:  { 0.1: '#0f4a96', 0.4: '#257de0', 0.7: '#6aabf1', 1: '#cce3fd' }
	};

	var map, tiles, circles, heat, legend, busyParks, gaps, gapsLegend, gapsData;

	// Players within one blob that reach the strongest shade. Zoomed out, a
	// blob covers several parks, so the bar rises or every busy region maxes out.
	function densityFull() {
		return Math.max(200, Math.min(1600, 1600 / Math.pow(2, map.getZoom() - 3)));
	}

	// Rebuilt each time it is shown: leaflet.heat throws if it is restyled
	// while off the map.
	function drawDensity(on) {
		if (heat) map.removeLayer(heat);
		heat = on ? L.heatLayer(busyParks, {
			radius: 22, blur: 18, max: densityFull(), minOpacity: 0.15,
			gradient: DENSITY_RAMP[themeName()],
			maxZoom: 1 // below minZoom, so the plugin adds no zoom scaling of its own
		}).addTo(map) : null;
	}

	function themeName() {
		return document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
	}

	function applyTheme() {
		var url = 'https://{s}.basemaps.cartocdn.com/rastertiles/' + themeName() + '_all/{z}/{x}/{y}{r}.png?key=' + encodeURIComponent(CARTO_KEY);
		if (tiles) map.removeLayer(tiles);
		tiles = L.tileLayer(url, { maxZoom: 19, subdomains: 'abcd', attribution: MAP_CREDIT }).addTo(map);
		if (heat) drawDensity(true);
		if (gaps) gaps.redraw();
		paintLegend();
	}

	function paintLegend() {
		var bar = document.getElementById('at-legend-bar');
		if (!bar) return;
		var ramp = DENSITY_RAMP[themeName()];
		bar.style.background = 'linear-gradient(to right,' + Object.keys(ramp).sort().map(function(k) { return ramp[k]; }).join(',') + ')';
	}

	// Shades every piece of land outside the parks' drive areas. The areas
	// overlap heavily, so instead of merging polygons this paints the land and
	// then rubs each area out.
	function makeGapsLayer(land, areas) {
		var GapsLayer = L.Layer.extend({
			onAdd: function() {
				this._canvas = L.DomUtil.create('canvas', 'at-gaps-canvas leaflet-zoom-hide');
				this.getPane().appendChild(this._canvas);
				this.redraw();
			},
			onRemove: function() { this._canvas.remove(); },
			getEvents: function() { return { moveend: this.redraw, resize: this.redraw }; },
			getAttribution: function() { return DRIVE_CREDIT; },
			redraw: function() {
				// Half a screen of margin all round, so panning does not show an edge.
				var size  = this._map.getSize();
				var pad   = size.multiplyBy(0.5).round();
				var full  = size.add(pad.multiplyBy(2));
				var ratio = window.devicePixelRatio || 1;
				var c     = this._canvas;
				c.width  = full.x * ratio;
				c.height = full.y * ratio;
				c.style.width  = full.x + 'px';
				c.style.height = full.y + 'px';
				c.style.opacity = 0.38;
				L.DomUtil.setPosition(c, this._map.containerPointToLayerPoint(pad.multiplyBy(-1)));

				var ctx = c.getContext('2d');
				ctx.scale(ratio, ratio);
				ctx.translate(pad.x, pad.y);
				var m = this._map;
				function trace(ring, lngFirst) {
					for (var i = 0; i < ring.length; i++) {
						var p = m.latLngToContainerPoint(lngFirst ? [ring[i][1], ring[i][0]] : ring[i]);
						if (i) ctx.lineTo(p.x, p.y); else ctx.moveTo(p.x, p.y);
					}
					ctx.closePath();
				}

				ctx.fillStyle = GAP_COLOR[themeName()];
				ctx.beginPath();
				land.forEach(function(ring) { trace(ring, true); });
				ctx.fill('evenodd');

				ctx.globalCompositeOperation = 'destination-out';
				atMapLocations.forEach(function(loc) {
					ctx.beginPath();
					if (areas[loc.id]) {
						areas[loc.id].forEach(function(ring) { trace(ring, false); });
					} else {
						var at   = m.latLngToContainerPoint([loc.lat, loc.lng]);
						var edge = m.latLngToContainerPoint(L.latLng(loc.lat, loc.lng).toBounds(UNMEASURED_RADIUS * 2).getNorthWest());
						ctx.arc(at.x, at.y, at.y - edge.y, 0, 2 * Math.PI);
					}
					ctx.fill('evenodd');
				});
			}
		});
		return new GapsLayer();
	}

	function getJson(url) {
		return fetch(url).then(function(res) {
			if (!res.ok) throw new Error(url + ' answered ' + res.status);
			return res.json();
		});
	}

	function loadScript(src) {
		return new Promise(function(resolve, reject) {
			var s = document.createElement('script');
			s.src = src;
			s.onload = resolve;
			s.onerror = reject;
			document.head.appendChild(s);
		});
	}

	// Fetched on first use only: outlines of the world's land, and the areas.
	function loadGaps() {
		gapsData = gapsData || Promise.all([
			getJson('<?= UIR ?>Atlas/drivetimes'),
			getJson('https://unpkg.com/world-atlas@2.0.2/land-50m.json'),
			loadScript('https://unpkg.com/topojson-client@3.1.0/dist/topojson-client.min.js')
		]).then(function(got) {
			var rings = [];
			topojson.feature(got[1], got[1].objects.land).features.forEach(function(f) {
				var polys = f.geometry.type === 'Polygon' ? [f.geometry.coordinates] : f.geometry.coordinates;
				polys.forEach(function(poly) { rings = rings.concat(poly); });
			});
			return { land: rings, areas: got[0].areas };
		});
		gapsData.catch(function() { gapsData = null; }); // so the next try starts over
		return gapsData;
	}

	function pinIcon(loc) {
		var color = /^[0-9a-f]{6}$/i.test(loc.color) ? '#' + loc.color : '#718096';
		return L.divIcon({
			className: 'at-pin',
			iconSize: [18, 25], iconAnchor: [9, 25], popupAnchor: [0, -22],
			html: '<svg width="18" height="25" viewBox="0 0 18 25" aria-hidden="true">'
				+ '<path d="M9 24.5C9 24.5 17.5 14.6 17.5 9A8.5 8.5 0 0 0 .5 9C.5 14.6 9 24.5 9 24.5Z" fill="' + color + '" stroke="rgba(0,0,0,.45)"/>'
				+ '<circle cx="9" cy="9" r="3" fill="rgba(0,0,0,.4)"/></svg>'
		});
	}

	// One colour for every city, apart from the dark park dots and orange gaps.
	function addTargets() {
		var parks = {};
		atMapLocations.forEach(function(loc) { parks[loc.id] = loc; });
		map.attributionControl.addAttribution('Cities: ' + GEONAMES_CREDIT);
		map.getContainer().classList.add('at-park-dots');
		// Hundreds of full-size pins would hide a whole-continent view.
		function sizePins() { map.getContainer().classList.toggle('at-far', map.getZoom() < 6); }
		map.on('zoomend', sizePins);
		sizePins();

		var icon = L.divIcon({
			className: 'at-city',
			iconSize: [16, 22], iconAnchor: [8, 22], popupAnchor: [0, -20],
			html: '<svg width="16" height="22" viewBox="0 0 18 25" aria-hidden="true">'
				+ '<path d="M9 24.5C9 24.5 17.5 14.6 17.5 9A8.5 8.5 0 0 0 .5 9C.5 14.6 9 24.5 9 24.5Z" fill="#2b6cb0" stroke="#fff"/>'
				+ '<circle cx="9" cy="9" r="3" fill="#fff"/></svg>'
		});
		var pins = targets.map(function(city) {
			var label = city.name + ', ' + city.region;
			var park  = parks[city.park_id];
			return L.marker([city.lat, city.lng], { icon: icon, title: label, alt: label, zIndexOffset: 1000 + Math.round(city.population / 100) })
				.bindPopup('<div class="at-tip-name">' + atEsc(label) + '</div>'
					+ '<div class="at-tip-sub">' + city.population.toLocaleString() + ' people</div>'
					+ (park ? '<div class="at-tip-sub">Nearest park: <a href="?Route=Park/profile/' + park.id + '">' + atEsc(park.name) + '</a>, '
						+ city.miles.toLocaleString() + ' miles in a straight line</div>' : ''))
				.addTo(map);
		});
		document.getElementById('at-city-list').addEventListener('click', function(e) {
			var button = e.target.closest('button');
			if (!button) return;
			var pin = pins[button.dataset.city];
			map.setView(pin.getLatLng(), Math.max(map.getZoom(), 8), { animate: false });
			pin.openPopup();
			map.getContainer().scrollIntoView({ block: 'nearest' });
		});
	}

	function popupHtml(loc) {
		// city and province arrive already escaped; the name does not
		var place = [loc.city, loc.province].filter(Boolean).join(', ');
		return '<div class="at-tip-name"><a href="?Route=Park/profile/' + loc.id + '">' + atEsc(loc.name) + '</a></div>'
			+ (place ? '<div class="at-tip-sub"><i class="fas fa-map-marker-alt" style="font-size:10px;margin-right:3px"></i>' + place + '</div>' : '')
			+ (loc.players > 0 ? '<div class="at-tip-sub"><i class="fas fa-users" style="font-size:10px;margin-right:3px"></i>' + loc.players.toLocaleString() + ' players in 12 months</div>' : '');
	}

	function init() {
		var loadingEl   = document.getElementById('at-map-loading');
		var containerEl = document.getElementById('at-map-container');
		var radiusEl    = document.getElementById('at-radius-toggle');
		var densityEl   = document.getElementById('at-density-toggle');
		var gapsEl      = document.getElementById('at-gaps-toggle');
		if (!loadingEl || !containerEl) return;
		if (!window.L) {
			loadingEl.textContent = 'The map could not be loaded. Please refresh to try again.';
			return;
		}
		loadingEl.style.display   = 'none';
		containerEl.style.display = 'block';

		// The wheel scrolls the page until the map has been clicked or focused.
		map = L.map('at-map', { minZoom: 2, scrollWheelZoom: false, worldCopyJump: true })
			.setView([39, -98], window.innerWidth <= 768 ? 3 : 4);
		map.attributionControl.setPrefix(false);
		map.on('focus', function() { map.scrollWheelZoom.enable(); });
		map.on('blur',  function() { map.scrollWheelZoom.disable(); });

		// On a phone the credit line wraps across the whole bottom edge.
		var legendCorner = window.innerWidth <= 768 ? 'topright' : 'bottomleft';

		circles = L.layerGroup();
		atMapLocations.forEach(function(loc) {
			L.marker([loc.lat, loc.lng], { icon: pinIcon(loc), title: loc.name, alt: loc.name })
				.bindPopup(popupHtml(loc))
				.on('popupopen', function() { if (!TARGETING) atRenderSidebar(loc); }) // not 'click': Enter on a focused pin never fires it
				.addTo(map);

			// A pale Kingdom colour disappears against the basemap, so its ring
			// is drawn in a dark neutral instead.
			var hex  = /^[0-9a-f]{6}$/i.test(loc.color) ? loc.color : '718096';
			var ring = atColorIsLight(hex) ? '#1a202c' : '#' + hex;
			L.circle([loc.lat, loc.lng], {
				radius: MILES_25, interactive: false,
				color: ring, opacity: 0.7, weight: 1, fillColor: ring, fillOpacity: 0.07
			}).addTo(circles);
		});

		if (TARGETING) addTargets();

		busyParks = atMapLocations
			.filter(function(loc) { return loc.players > 0; })
			.map(function(loc) { return [loc.lat, loc.lng, loc.players]; });
		var hasDensity = !!L.heatLayer && busyParks.length > 0;
		if (hasDensity) {
			map.on('zoomend', function() { if (heat) heat.setOptions({ max: densityFull() }); });
			legend = L.control({ position: legendCorner });
			legend.onAdd = function() {
				var el = L.DomUtil.create('div', 'at-legend');
				el.innerHTML = '<div class="at-legend-title">Player density</div>'
					+ '<div class="at-legend-bar" id="at-legend-bar"></div>'
					+ '<div class="at-legend-ends"><span>Fewer</span><span>More</span></div>'
					+ '<div class="at-legend-note">Players signed in at each park, last 12 months. Shows where people play, not where they live.</div>';
				return el;
			};
		} else {
			densityEl.closest('label').style.display = 'none';
		}

		function syncRadius() {
			if (radiusEl.checked) circles.addTo(map); else map.removeLayer(circles);
		}
		function syncDensity() {
			if (!hasDensity) return;
			var on = densityEl.checked;
			drawDensity(on);
			if (on) legend.addTo(map); else legend.remove();
			paintLegend();
			map.getContainer().classList.toggle('at-density-on', on);
		}
		function syncGaps() {
			if (!gapsEl) return;
			if (!gapsEl.checked) {
				if (gaps) { map.removeLayer(gaps); gaps = null; }
				if (gapsLegend) gapsLegend.remove();
				map.getContainer().classList.remove('at-gaps-on');
				return;
			}
			loadGaps().then(function(data) {
				if (!gapsEl.checked || gaps) return; // switched off while loading
				var waiting = atMapLocations.filter(function(loc) { return !data.areas[loc.id]; }).length;
				gaps = makeGapsLayer(data.land, data.areas).addTo(map);
				gapsLegend = L.control({ position: legendCorner });
				gapsLegend.onAdd = function() {
					var el = L.DomUtil.create('div', 'at-legend');
					el.innerHTML = '<div class="at-legend-title"><span class="at-legend-key" style="background:#e07b39"></span>No park within a <?= DriveTime::MINUTES ?>-minute drive</div>'
						+ '<div class="at-legend-note">Estimated for light traffic. City rush hours take longer.'
						+ (waiting ? ' ' + waiting + (waiting === 1 ? ' park is' : ' parks are') + ' not measured yet and shown as a <?= DriveTime::UNMEASURED_MILES ?>-mile circle.' : '') + '</div>';
					return el;
				};
				gapsLegend.addTo(map);
				map.getContainer().classList.add('at-gaps-on');
			}).catch(function(err) {
				console.error('Drive gaps failed to load', err);
				gapsEl.checked = false;
				alert('The drive gaps could not be loaded. Please try again.');
			});
		}
		radiusEl.addEventListener('change', syncRadius);
		if (gapsEl) gapsEl.addEventListener('change', syncGaps);
		densityEl.addEventListener('change', syncDensity);

		applyTheme();
		// Browsers can restore a ticked box on reload or Back.
		syncRadius();
		syncDensity();
		syncGaps();
		new MutationObserver(applyTheme).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
	}

	// Deferred scripts (Leaflet) have run by DOMContentLoaded.
	document.addEventListener('DOMContentLoaded', init);
})();
</script>
