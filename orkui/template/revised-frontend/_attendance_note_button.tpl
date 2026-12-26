<?php
// The officer notes button on a row of an attendance list, or '' where this viewer gets none.
// Included by: Attendance_kingdom.tpl, Attendance_park.tpl, Eventnew_index.tpl. The page also
// needs _note_dialog.tpl. Safe to include more than once per request.
if (!function_exists('ork_attendance_note_button')) {
    /**
     * @param array|null $counts  attendance id => notes, from Note::attendanceButtons; 0 still gets a button
     * @param string     $date    used when the row has none
     * @param string     $tipAttr 'title', or 'data-tip' on a page that draws its own tooltips
     */
    function ork_attendance_note_button(array $row, ?array $counts, string $date, string $tipAttr = 'title'): string
    {
        $id = (int) $row['AttendanceId'];
        if (!isset($counts[$id])) {
            return '';
        }
        $persona = htmlspecialchars((string) $row['Persona'], ENT_QUOTES);

        return '<button type="button" class="ork-note-plain ork-note-btn" data-note-subject="attendance" data-note-id="' . $id
            . '" data-note-name="' . $persona . ' — ' . htmlspecialchars((string) ($row['Date'] ?? $date), ENT_QUOTES) . '" ' . $tipAttr . '="Officer notes"'
            . ' aria-label="Officer notes for ' . $persona . '"><i class="fas fa-sticky-note" aria-hidden="true"></i><span class="ork-note-n">'
            . ($counts[$id] ?: '') . '</span></button>';
    }
}
