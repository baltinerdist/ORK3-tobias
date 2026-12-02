<?php // Placeholder: the player's Regalia page is built on the data Controller_Regalia::profile passes. ?>
<?php if (!empty($Error)) { ?>
	<h1><?= htmlspecialchars($Error) ?></h1>
<?php } else { ?>
	<h1>Regalia: <?= htmlspecialchars($Regalia['Player']['Persona']) ?></h1>
<?php } ?>
