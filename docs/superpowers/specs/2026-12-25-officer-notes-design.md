# Officer Notes — Design

Date: 2026-12-25 · Status: all four phases built (player notes; awards and recommendations; attendance; parks and companies)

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
| Entered By | Each officer-written note names its author and the office they held when they wrote it, kept after they leave that office | Agreed |
| Origin's access | The park or kingdom that wrote a note keeps seeing it after the player leaves | Proposed |
| Changing a note | Officers of the origin, and ORK admins. Officers who received it by a move may read it and add their own, not alter it | Proposed |
| Subject | Never sees an officer-only note about themselves, whatever office they hold, ORK Admin included | Proposed |
| Own notes | Nobody writes, edits or deletes a note about themselves, except closing out historical imports | Proposed |
| Level choice | Any level up to the author's own authority over the player, or over the host for a note on attendance | Proposed |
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

## Entered By

    Entered By
    Tobias of Heraldsbridge (KCG Monarch)

`ork_officer` holds only the current officeholders and is overwritten when a
seat changes hands, so the office is copied onto the note when it is written.
The server works it out; it is never taken from the request.

- **Persona** is read live and links to the author's profile, so a persona
  change follows through. **Office** is frozen, including the kingdom
  abbreviation or park name as it read that day.
- Kingdom and principality offices use the abbreviation ("KCG Monarch"). Park
  offices use the park's name ("Park A Prime Minister"), because park
  abbreviations are not unique across kingdoms.
- **Several offices:** use one that gives authority over the player, preferring
  the note's own level (park office for a park note, kingdom office for a
  kingdom note), then Monarch, Regent, Prime Minister, Champion, GMR.
- **No office:** an ORK Admin note always reads "ORK Admin", even when its author
  also holds an office. An ORK admin with no office over the player also reads
  "ORK Admin". Anyone else who has edit access without a seat reads
  "KCG authorized editor" or the park equivalent.
- **Edits** never change Entered By. A later edit adds "Edited by" with that
  person's persona and office, frozen the same way.
- **Existing notes** show the persona when an author was recorded, with no
  office, since the office held then is unknown. Imports show "Imported".

## Data model

`ork_note`: `note_id`, `subject_type`, `subject_id`, `mundane_id` (who it is
about), `level`, `origin_park_id`, `origin_kingdom_id`, `author_id` (0 = none
recorded), `author_office_role`, `author_office_park_id`,
`author_office_kingdom_id`, `author_office_label`, the same five fields as
`editor_*`, `title`, `body`, `note_date`, `is_import`, `created`, `modified`,
`deleted_at`, `deleted_by`.

- Origin is fixed when the note is written and never changes on a move. Every
  level stores both ids, so a level can be corrected later; the label leaves the
  park off a kingdom note and reads "ORK Admin" on an ORK Admin note.
- A note with no recorded origin may be changed by the player's current officers.
- `date_complete`, `author_name` (free-text "given by") and `legacy_note_id` carry
  the rest of the old rows over.
- `author_office_label` is the text shown; the role and ids are kept so notes
  can be filtered by office later.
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

The audit log keeps note text and is open to ORK admins only, so its reader leaves
out note rows about the admin who is looking. A note somebody may not read is
answered exactly like one that does not exist. API clients that send no `Level`
write Shared notes, as before; the profile form makes the officer choose.

Closing out your own tab clears shared imports that no officer has edited.

## Awards and recommendations

- Officers open an award's notes from its details dialog, and a recommendation's
  from the Recommendations Manager or the profile's Recommendations tab. The
  player's Notes tab lists all of them too, with an About column.
- **A recommendation's note is never shown to the player**, who may not know the
  recommendation exists, so Shared is not offered. Its lowest level is the
  recommendation's own: a kingdom-level Monarchy Only one takes kingdom notes up.
- Recommendations of one player for the same award and rank share their notes,
  open or closed, because the Manager shows them as one row. A granted
  recommendation's notes also appear on the award.
- A note outlives its award. After a delete it stays on the Notes tab, named from
  `subject_label`, a copy of the award's name taken when the note was written.
- Clearing a player's notes in bulk leaves notes on awards and recommendations.

## Attendance

- Officers open notes from the park, kingdom and event attendance lists, or the
  profile's Attendance tab. The Notes tab lists them too.
- **The host may write.** Officers of the park or kingdom that hosted the
  attendance may put a note on that record when the player is from elsewhere. The
  note's origin is the host, so it reads "From" there, the player's home officers
  can read it, and only the host or an ORK admin can change it. Hosting gives no
  access to the player's other records, or to notes home officers put on this one.
- Officers of the player's home write from home, even on attendance elsewhere.
- **A note stays with the player.** Attendance rows are hard-deleted, reassigned to
  another player when entered wrongly, and dropped by a merge when both players
  have the same date. In each case the note stays on the Notes tab under the name
  it was written with, and never passes to the row's new owner.

## Parks and companies

Agreed: notes on parks and on companies, for officers. The rest is proposed.

- **Never Shared.** Levels are Park, Kingdom and ORK Admin only. "Officers" means
  park, kingdom and ORK officers, not a company's own leaders.
- **Parks.** The park is the subject and its own home. Park notes serve as a
  handover between officers of that park and roll up to its kingdom; Kingdom notes
  are hidden from the park. After a transfer the new kingdom reads them all, and can
  change the park's own notes, since the park now answers to it, but not the old
  kingdom's. A park merge re-points the notes to the surviving park, and hands it
  those the old park wrote elsewhere: its officers are gone, so without that nobody
  at park level could change them. Kingdom notes stay with the kingdom that wrote them.
- **Companies and households.** A unit has no park or kingdom, so a note belongs
  to the place it was written from: its origin's officers, and those above them,
  read it at its level. It does not spread to every park with a member. An author
  must be an officer somewhere the roster sits, as `HasUnitOfficerAuthority`
  decides today, and picks the place and level together ("Park officers of
  Heraldsbridge").
- **Members cannot see notes on their own company**, whatever office they hold,
  nor write them. This is the subject rule applied to a group. It covers active
  members and anyone holding manager access, and the audit log follows it. Someone
  who leaves the company is no longer covered.
- A unit merge hard-deletes the old unit, so it must re-point the notes first,
  in the same transaction.
- Schema: `subject_type` has `park` and `unit`; `mundane_id` is 0 on these rows, which
  are read by subject rather than by player. Disciplinary matters about a
  person do not belong here; see `2026-12-25-disciplinary-records-design.md`.

## Build order

1. Table, permission class, migration, and player notes with levels and origin.
2. Awards and recommendations.
3. Attendance.
4. Parks and companies.

## Risk to accept

A move widens who can read a note: the new officers see everything at their
level, including candid notes written for a different audience. The note form
should say so where the officer picks a level.
