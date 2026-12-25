-- Who conducted a disciplinary action (class.DisciplinaryAuthority.php), as 'park,althing',
-- and anyone else in words. For officers only, like the conduct_* columns beside them.
-- Run after 2026-12-30-suspension-conduct.sql.
ALTER TABLE ork_suspension
    ADD COLUMN IF NOT EXISTS authority_bodies VARCHAR(80) NOT NULL DEFAULT '' AFTER conduct_other,
    ADD COLUMN IF NOT EXISTS authority_other VARCHAR(400) NOT NULL DEFAULT '' AFTER authority_bodies;
ALTER TABLE ork_discipline
    ADD COLUMN IF NOT EXISTS authority_bodies VARCHAR(80) NOT NULL DEFAULT '' AFTER conduct_other,
    ADD COLUMN IF NOT EXISTS authority_other VARCHAR(400) NOT NULL DEFAULT '' AFTER authority_bodies;
