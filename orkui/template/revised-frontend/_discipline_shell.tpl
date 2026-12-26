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
    /** For a table cell: what CodeOfConduct::cited() gives, by short name. '' when that is nothing, so a phone hides the cell. */
    function drConduct(array $conduct): string
    {
        $out = '';
        foreach ($conduct['Items'] as $n => $text) {
            $out .= '<div title="' . drE($text) . '">' . $n . '. ' . drE($conduct['Short'][$n]) . '</div>';
        }
        return $out . ($conduct['Other'] !== '' ? '<div>Other: ' . drE($conduct['Other']) . '</div>' : '');
    }
}
if (!empty($Error)): ?>
<div class="dr-wrap"><div class="dr-card"><?= drE($Error) ?></div></div>
<?php endif;
