-- Which officers acted, when the Disciplinary Authority is park or kingdom officers: a JSON
-- list of name, office and place as they were when chosen (class.DisciplinaryAuthority.php),
-- because ork_officer only holds who is in office now. For officers only.
-- Run after 2026-12-31-disciplinary-authority.sql.
ALTER TABLE ork_suspension
    ADD COLUMN IF NOT EXISTS authority_officers TEXT NOT NULL DEFAULT '' AFTER authority_bodies;
ALTER TABLE ork_discipline
    ADD COLUMN IF NOT EXISTS authority_officers TEXT NOT NULL DEFAULT '' AFTER authority_bodies;
