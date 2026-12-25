-- Officer notes on parks and on units (companies and households). These are about no
-- player, so mundane_id is 0 on them; subject_type and subject_id say what they are on.
ALTER TABLE ork_note
    MODIFY COLUMN subject_type ENUM('player','award','recommendation','attendance','park','unit') NOT NULL DEFAULT 'player';
