-- Officer notes on awards and recommendations (ork_note.subject_type).
-- subject_label: what the note is about ("Order of the Rose 3"), as text. Pages
-- read the live name; this copy is for when the award has been deleted, since the
-- note stays with the player.
ALTER TABLE ork_note
    ADD COLUMN IF NOT EXISTS subject_label VARCHAR(160) NOT NULL DEFAULT '' AFTER subject_id;
