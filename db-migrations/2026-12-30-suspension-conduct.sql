-- The Code of Conduct items a suspension was imposed for (class.CodeOfConduct.php), as on
-- ork_discipline. Kept here and not on ork_mundane, whose suspension columns are public:
-- these are for officers and are never shown to the player suspended.
-- Run after 2026-12-29-disciplinary-records.sql.
ALTER TABLE ork_suspension
    ADD COLUMN IF NOT EXISTS conduct_version VARCHAR(20) NOT NULL DEFAULT '' AFTER propagates,
    ADD COLUMN IF NOT EXISTS conduct_items VARCHAR(60) NOT NULL DEFAULT '' AFTER conduct_version,
    ADD COLUMN IF NOT EXISTS conduct_other VARCHAR(400) NOT NULL DEFAULT '' AFTER conduct_items;
