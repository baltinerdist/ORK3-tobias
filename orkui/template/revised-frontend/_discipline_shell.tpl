<?php /* Shared by the Discipline pages: styles, and the refusal everyone without access gets. */ ?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(DIR_TEMPLATE . 'default/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/note-panel.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/note-panel.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/discipline.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/discipline.css') ?>">
<?php
if (!function_exists('drDate')) {
    function drDate($date)
    {
        $ts = (string)$date === '' || strpos((string)$date, '0000') === 0 ? false : strtotime((string)$date);
        return $ts === false ? '' : date('M j, Y', $ts);
    }
    function drE($text)
    {
        return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
    }
}
if (!empty($Error)): ?>
<div class="dr-wrap"><div class="dr-card"><?= drE($Error) ?></div></div>
<?php endif;
