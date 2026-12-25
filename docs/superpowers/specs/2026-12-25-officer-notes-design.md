# Officer Notes — Design

Date: 2026-12-25 · Status: draft, not built

## Intent

One notes system for players, awards, recommendations and attendance, with
officer-only levels. It replaces `ork_mundane_note`, which holds only player
notes and shows every one of them to the player.

## Decisions

| Topic | Decision | Source |
|---|---|---|
| Subjects | Player, award, recommendation, attendance | Agreed |
| Levels | Officer-only at park, kingdom and ORK Admin; park and kingdom notes roll up; ORK Admin notes appear nowhere below | Agreed |
| Moving | Notes follow the player across parks and kingdoms and show where they came from | Agreed |
| Origin's access | The park or kingdom that wrote a note keeps seeing it after the player leaves | Proposed |
| Changing a note | Officers of the origin, and ORK admins. Officers who received it by a move may read it and add their own, not alter it | Proposed |
| Subject | Never sees an officer-only note about themselves, whatever office they hold, ORK Admin included | Proposed |
| Own notes | Nobody edits or deletes a note about themselves, except closing out historical imports | Proposed |
| Level choice | Any level up to the author's own authority over the player | Proposed |
| Delete | Soft delete, audited | Proposed |

## Who can read a note

"Home" is the player's park and kingdom now. "Origin" is the park and kingdom
the note was written from. Parent-kingdom officers count for a principality.

| Level | Readers |
|---|---|
| Shared | The player, plus everyone on the park row |
| Park | Officers of the home park, home kingdom, origin park and origin kingdom; ORK admins |
| Kingdom | Officers of the home kingdom and origin kingdom; ORK admins |
| ORK Admin | ORK admins |

The subject exclusion is checked first. An unknown level reads as ORK Admin, so
bad data can only hide a note. Someone who cannot read a note gets no count,
placeholder or other hint of it.

Example: Park A (Kingdom X) writes a park note, then the player moves to Park B
(Kingdom Y). Park B and Kingdom Y now see it, marked "From Park A, Kingdom X".
Park A and Kingdom X still see it, and only they or an ORK admin can change it.

## Data model

`ork_note`: `note_id`, `subject_type`, `subject_id`, `mundane_id` (who it is
about), `level`, `origin_park_id`, `origin_kingdom_id`, `author_id` (0 = none
recorded), `title`, `body`, `note_date`, `is_import`, `created`, `modified`,
`deleted_at`, `deleted_by`.

- Origin is fixed when the note is written and never changes on a move. A
  kingdom note has no origin park; an ORK Admin note has neither.
- Home is read live from `ork_mundane`, so a move needs no write to notes.
- Merging players re-points `mundane_id`, and `subject_id` on player notes.
- `ork_mundane_note` rows migrate as Shared, which is what players see today.
  They recorded no origin, so they show "Imported" or "Origin not recorded"
  rather than a guess from the player's current park.

## Enforcement

One domain class owns the read and write rules, and pages, the JSON API, counts
and exports all go through it. `RecommendationVisibility` is the model. A note on
a Monarchy Only recommendation also requires permission to see that
recommendation. Public award notes and recommendation reasons stay where they are.

## Build order

1. Table, permission class, migration, and player notes with levels and origin.
2. Awards and recommendations.
3. Attendance. Its rows are hard-deleted, so decide then whether a note on a
   deleted row goes with it or stays on the player.

## Risk to accept

A move widens who can read a note: the new officers see everything at their
level, including candid notes written for a different audience. The note form
should say so where the officer picks a level.
