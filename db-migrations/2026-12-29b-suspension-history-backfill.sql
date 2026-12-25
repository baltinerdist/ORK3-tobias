-- Opens a history row for everyone suspended now. Run after
-- 2026-12-29-disciplinary-records.sql, and again right after the deploy to pick up
-- suspensions set in between. Re-runnable: players with an open row are skipped.
-- Suspensions that ended before this were blanked at the time and are not recovered.
INSERT INTO ork_suspension
    (mundane_id, kingdom_id, reason, started_on, planned_until, propagates, imposed_by_id, created)
SELECT m.mundane_id, m.kingdom_id, IFNULL(m.suspension, ''),
       IF(YEAR(m.suspended_at) = 0, NULL, m.suspended_at),
       IF(YEAR(m.suspended_until) = 0, NULL, m.suspended_until),
       IFNULL(m.suspension_propagates, 1), IFNULL(m.suspended_by_id, 0), NOW()
  FROM ork_mundane m
  LEFT JOIN ork_suspension s ON s.mundane_id = m.mundane_id AND s.ended_how = ''
 WHERE m.suspended = 1 AND s.suspension_id IS NULL;
