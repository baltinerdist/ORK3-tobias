-- Officer notes: one table for notes on players and (later phases) awards,
-- recommendations and attendance. Replaces ork_mundane_note.
-- Design: docs/superpowers/specs/2026-12-25-officer-notes-design.md
--
-- level: 0 shared with the player, 1 park officers, 2 kingdom officers,
--        3 ORK Admin. class.Note.php owns who may read or change each one.
-- origin_*: where the player was when the note was written. Never updated when
--        the player moves; 0 = not recorded (notes older than this table).
-- author_office_label / editor_office_label: the office held at the time, as
--        text. ork_officer keeps only current holders, so it cannot be looked
--        up later.
-- author_name: free-text "given by" carried over from ork_mundane_note when it
--        was not a player id. New notes leave it blank.
-- legacy_note_id: the ork_mundane_note row this came from.
CREATE TABLE IF NOT EXISTS ork_note (
    note_id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
    subject_type              ENUM('player','award','recommendation','attendance') NOT NULL DEFAULT 'player',
    subject_id                INT UNSIGNED NOT NULL,
    mundane_id                INT UNSIGNED NOT NULL,
    level                     TINYINT UNSIGNED NOT NULL DEFAULT 3,
    origin_park_id            INT UNSIGNED NOT NULL DEFAULT 0,
    origin_kingdom_id         INT UNSIGNED NOT NULL DEFAULT 0,
    author_id                 INT UNSIGNED NOT NULL DEFAULT 0,
    author_name               VARCHAR(200) NOT NULL DEFAULT '',
    author_office_role        VARCHAR(40) NOT NULL DEFAULT '',
    author_office_park_id     INT UNSIGNED NOT NULL DEFAULT 0,
    author_office_kingdom_id  INT UNSIGNED NOT NULL DEFAULT 0,
    author_office_label       VARCHAR(160) NOT NULL DEFAULT '',
    editor_id                 INT UNSIGNED NOT NULL DEFAULT 0,
    editor_office_role        VARCHAR(40) NOT NULL DEFAULT '',
    editor_office_park_id     INT UNSIGNED NOT NULL DEFAULT 0,
    editor_office_kingdom_id  INT UNSIGNED NOT NULL DEFAULT 0,
    editor_office_label       VARCHAR(160) NOT NULL DEFAULT '',
    title                     VARCHAR(400) NOT NULL DEFAULT '',
    body                      MEDIUMTEXT NULL DEFAULT NULL,
    note_date                 DATE NULL DEFAULT NULL,
    date_complete             DATE NULL DEFAULT NULL,
    is_import                 TINYINT(1) NOT NULL DEFAULT 0,
    legacy_note_id            INT UNSIGNED NULL DEFAULT NULL,
    created                   DATETIME NULL DEFAULT NULL,
    modified                  DATETIME NULL DEFAULT NULL,
    deleted_at                DATETIME NULL DEFAULT NULL,
    deleted_by                INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (note_id),
    UNIQUE KEY uq_legacy_note (legacy_note_id),
    KEY idx_mundane (mundane_id, subject_type, deleted_at),
    KEY idx_subject (subject_type, subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
