-- Brings the two backfills in line with what changed on the old code after they first ran.
-- The backfills only add rows, so a suspension lifted, or a note edited or deleted, between
-- their first run and the deploy keeps its old copy.
--
-- Run once the new code is live, after running these two again:
--   2026-12-26b-officer-notes-backfill.sql
--   2026-12-29b-suspension-history-backfill.sql
-- Re-runnable. The new code keeps history in step and never writes ork_mundane_note, so
-- later runs change nothing.
SET @ork_catch_up_sql_mode = @@SESSION.sql_mode;
SET SESSION sql_mode = '';

-- 1. Suspensions that are over: the player is no longer suspended, or was merged away.
-- The old code did not record when it was lifted, so that is given as today.
UPDATE ork_suspension s
  LEFT JOIN ork_mundane m ON m.mundane_id = s.mundane_id
   SET s.ended_on  = IF(m.mundane_id IS NOT NULL AND s.planned_until < CURDATE(), s.planned_until, CURDATE()),
       s.ended_how = IF(m.mundane_id IS NULL, 'merged', IF(s.planned_until < CURDATE(), 'expired', 'lifted'))
 WHERE s.ended_how = '' AND (m.mundane_id IS NULL OR m.suspended = 0);

-- 2. Suspensions edited since.
UPDATE ork_suspension s
  JOIN ork_mundane m ON m.mundane_id = s.mundane_id AND m.suspended = 1
   SET s.reason        = IFNULL(m.suspension, ''),
       s.started_on    = IF(YEAR(m.suspended_at) = 0, NULL, m.suspended_at),
       s.planned_until = IF(YEAR(m.suspended_until) = 0, NULL, m.suspended_until),
       s.propagates    = IFNULL(m.suspension_propagates, 1),
       s.imposed_by_id = IFNULL(m.suspended_by_id, 0)
 WHERE s.ended_how = '';

-- 3. Copied notes nobody has touched here: take the old table's current wording, dates and player.
UPDATE ork_note o
  JOIN ork_mundane_note n ON n.mundane_note_id = o.legacy_note_id
   SET o.subject_id    = n.mundane_id,
       o.mundane_id    = n.mundane_id,
       o.title         = n.note,
       o.body          = n.description,
       o.note_date     = IF(YEAR(n.date) = 0 OR n.date = '1969-12-31', NULL, n.date),
       o.date_complete = IF(YEAR(n.date_complete) = 0 OR n.date_complete = '1969-12-31', NULL, n.date_complete)
 WHERE o.subject_type = 'player' AND o.editor_id = 0 AND o.deleted_at IS NULL;

-- 4. And those deleted from the old table. Skipped if that table has been emptied, which
-- would otherwise take every copied note with it.
UPDATE ork_note o
  LEFT JOIN ork_mundane_note n ON n.mundane_note_id = o.legacy_note_id
   SET o.deleted_at = NOW()
 WHERE o.legacy_note_id IS NOT NULL AND n.mundane_note_id IS NULL
   AND o.editor_id = 0 AND o.deleted_at IS NULL
   AND (SELECT COUNT(*) FROM ork_mundane_note) > 0;

SET SESSION sql_mode = @ork_catch_up_sql_mode;

-- Verification: must return 0.
-- SELECT COUNT(*) FROM ork_suspension s LEFT JOIN ork_mundane m ON m.mundane_id = s.mundane_id WHERE s.ended_how = '' AND IFNULL(m.suspended, 0) = 0;
