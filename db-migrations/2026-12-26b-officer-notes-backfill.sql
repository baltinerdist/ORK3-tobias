-- Copies ork_mundane_note into ork_note. Run after 2026-12-26-officer-notes.sql.
--
-- Every old note was visible to its player, so each lands as level 0 (Shared).
-- Origin and office were never recorded and are left blank, not guessed.
-- A blank or '0' given_by marks a historical import (the importer never set it).
-- 1969-12-31 and zero dates mean "no date" and become NULL, so
-- 2026-08-07-repair-epoch-note-dates.sql is not needed first.
--
-- Re-runnable: rows already copied are skipped, including any deleted since.
-- Run it once with the deploy and again right after, to pick up notes added in
-- between. ork_mundane_note is left in place, unread, as a backup.
SET @ork_note_sql_mode = @@SESSION.sql_mode;
SET SESSION sql_mode = '';

INSERT INTO ork_note
    (subject_type, subject_id, mundane_id, level, author_id, author_name, title, body,
     note_date, date_complete, is_import, legacy_note_id)
SELECT 'player', n.mundane_id, n.mundane_id, 0,
       IFNULL(a.mundane_id, 0),
       IF(a.mundane_id IS NULL AND TRIM(n.given_by) NOT IN ('', '0'), TRIM(n.given_by), ''),
       n.note, n.description,
       IF(YEAR(n.date) = 0 OR n.date = '1969-12-31', NULL, n.date),
       IF(YEAR(n.date_complete) = 0 OR n.date_complete = '1969-12-31', NULL, n.date_complete),
       TRIM(n.given_by) IN ('', '0'),
       n.mundane_note_id
  FROM ork_mundane_note n
  LEFT JOIN ork_mundane a
         ON TRIM(n.given_by) REGEXP '^[0-9]+$' AND a.mundane_id = CAST(TRIM(n.given_by) AS UNSIGNED)
  LEFT JOIN ork_note done ON done.legacy_note_id = n.mundane_note_id
 WHERE done.note_id IS NULL
 ORDER BY n.mundane_note_id;

SET SESSION sql_mode = @ork_note_sql_mode;

-- Verification: must return 0.
-- SELECT COUNT(*) FROM ork_mundane_note n LEFT JOIN ork_note o ON o.legacy_note_id = n.mundane_note_id WHERE o.note_id IS NULL;
