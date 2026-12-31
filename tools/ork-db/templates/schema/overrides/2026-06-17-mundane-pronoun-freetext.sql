-- Schema-only excerpt from 2026-06-17-mundane-pronoun-freetext.sql (backfill excluded).

ALTER TABLE `ork_mundane`
    ADD COLUMN IF NOT EXISTS `pronoun_freetext` VARCHAR(64) NOT NULL DEFAULT '';
