-- Disciplinary records: a private paper trail on a player, for officers only.
-- Design: docs/superpowers/specs/2026-12-25-disciplinary-records-design.md
-- class.Discipline.php owns who may read or change a record; class.Suspension.php owns
-- the suspension history. Neither is ever shown to the player it is about.

-- One row per suspension. ork_mundane still says who is suspended now; its columns are
-- blanked when a suspension ends, and these rows are not.
CREATE TABLE IF NOT EXISTS ork_suspension (
    suspension_id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
    mundane_id      INT UNSIGNED NOT NULL,
    kingdom_id      INT UNSIGNED NOT NULL DEFAULT 0,
    reason          VARCHAR(100) NOT NULL DEFAULT '',
    started_on      DATE NULL DEFAULT NULL,
    planned_until   DATE NULL DEFAULT NULL,
    propagates      TINYINT(1) NOT NULL DEFAULT 1,
    imposed_by_id   INT UNSIGNED NOT NULL DEFAULT 0,
    ended_on        DATE NULL DEFAULT NULL,
    ended_how       ENUM('','lifted','expired','merged') NOT NULL DEFAULT '',
    ended_by_id     INT UNSIGNED NOT NULL DEFAULT 0,
    created         DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (suspension_id),
    KEY idx_mundane (mundane_id, ended_how)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- level: 1 park officers and up, 2 kingdom officers and up. origin_*: where the player
-- was when it was opened; never updated when they move. removed_*: a soft delete.
-- conduct_*: the Code of Conduct items cited, as '1,6', of the version in
-- class.CodeOfConduct.php they were chosen from, and anything outside it.
CREATE TABLE IF NOT EXISTS ork_discipline (
    discipline_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
    mundane_id          INT UNSIGNED NOT NULL,
    title               VARCHAR(200) NOT NULL DEFAULT '',
    status              ENUM('open','closed') NOT NULL DEFAULT 'open',
    level               TINYINT UNSIGNED NOT NULL DEFAULT 2,
    origin_park_id      INT UNSIGNED NOT NULL DEFAULT 0,
    origin_kingdom_id   INT UNSIGNED NOT NULL DEFAULT 0,
    suspension_id       INT UNSIGNED NOT NULL DEFAULT 0,
    conduct_version     VARCHAR(20) NOT NULL DEFAULT '',
    conduct_items       VARCHAR(60) NOT NULL DEFAULT '',
    conduct_other       VARCHAR(400) NOT NULL DEFAULT '',
    created             DATETIME NULL DEFAULT NULL,
    modified            DATETIME NULL DEFAULT NULL,
    removed_at          DATETIME NULL DEFAULT NULL,
    removed_by          INT UNSIGNED NOT NULL DEFAULT 0,
    removed_reason      VARCHAR(400) NOT NULL DEFAULT '',
    PRIMARY KEY (discipline_id),
    KEY idx_mundane (mundane_id, removed_at),
    KEY idx_origin (origin_kingdom_id, origin_park_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Entries are only ever added. 'change' rows are written by the system.
CREATE TABLE IF NOT EXISTS ork_discipline_entry (
    discipline_entry_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    discipline_id       INT UNSIGNED NOT NULL,
    kind                ENUM('incident','warning','conversation','decision','correction','change') NOT NULL,
    happened_on         DATE NULL DEFAULT NULL,
    body                TEXT NOT NULL,
    author_id           INT UNSIGNED NOT NULL DEFAULT 0,
    author_office_label VARCHAR(160) NOT NULL DEFAULT '',
    created             DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (discipline_entry_id),
    KEY idx_discipline (discipline_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- People involved who are not the subject. They cannot see the record.
CREATE TABLE IF NOT EXISTS ork_discipline_involved (
    discipline_id   INT UNSIGNED NOT NULL,
    mundane_id      INT UNSIGNED NOT NULL,
    added_by        INT UNSIGNED NOT NULL DEFAULT 0,
    created         DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (discipline_id, mundane_id),
    KEY idx_mundane (mundane_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
