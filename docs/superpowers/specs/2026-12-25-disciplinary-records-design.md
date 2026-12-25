# Disciplinary Records — Design

Date: 2026-12-25 · Status: built

## Intent

A private paper trail about a player's conduct, for officers. A record may belong
to a suspension or stand alone. It is separate from officer notes: its own table,
domain class, page and permissions, with no Shared level to pick by mistake.

## Decisions

| Topic | Decision | Source |
|---|---|---|
| Audience | Officers only | Agreed |
| Subject | Never shown to the person it is about | Agreed |
| Suspension | Optional. A record can follow one or exist without one | Agreed |
| Separate system | Not a kind of note; not listed on the Notes tab | Agreed |
| Park officers | May write records and read their own park's | Agreed |
| Moving | Records follow the player in full, so moving is no way out of them | Agreed |
| Removal | Kingdom officers may remove a record; every removal is logged | Agreed |
| Involved officers | An officer involved in a matter is blocked from it | Agreed |
| Code of Conduct | Every record cites at least one item of the Code, or Other in words | Agreed |
| History | Append-only: corrections are added, never written over | Built as proposed |
| Entered By | Author and office frozen at the time, as for notes | Built as proposed |

## Never shown to the subject

This holds whatever office they have, ORK Admin included, and covers hints as well
as text: no count, tab, badge, notification, search hit, export or API field, and
no error that differs from "nothing there". The audit log leaves out rows about
the admin who is looking, as it does for notes. A subject who is an officer would
otherwise notice, so officers viewing the page are not told who else can see it.
A player merge carries records over; if either account is the viewer's own, they
stay hidden.

## Code of Conduct

`class.CodeOfConduct.php` holds the seven items word for word from the Rules of Play
V8.7 (July 26, 2025). The form shows them with a box each, plus Other with a text
field; at least one is required. A record stores the item numbers and the version they
came from, so it keeps the wording it cited. When the Code changes, add a version and
never edit an old one. Changing a record's items is written into it as an entry.

The form also quotes the rule that kingdom bans for items 1 through 5 and 7 extend to
every kingdom. Nothing enforces it: `suspension_propagates` is still set by hand.

**On suspensions.** The three suspension forms ask the same question, and a new
suspension must answer it. One from before this can be edited without answering. The
items are stored on `ork_suspension`, not `ork_mundane`, whose suspension columns are
public. Officers with authority over the player see them on the Disciplinary Records
page. The player never does: an officer editing their own suspension gets no such field
and anything sent is ignored, and the change is audited as `Suspension::Cite` under the
suspension, which the audit log hides from them. An API caller that sends no items
leaves them as they are. Someone blocked from a record as involved still sees the items
on a suspension, since a kingdom officer has to be able to impose one.

## Disciplinary Authority

Who conducted the action: any combination of park officers, kingdom officers, a vote of
the Althing, the Board of Directors and a Disciplinary Committee, or Other in words
(`class.DisciplinaryAuthority.php`). It is not who typed it in, nor "Suspended by", which
stays one person, the one answerable for it. Suspension forms require it, with the same exception for old ones and
the same visibility as the Code of Conduct items. A record requires it only when linked
to a suspension that does not already say; if the record has none of its own, its page
shows the suspension's.

Park officers and kingdom officers are named one by one, at least one for each body
chosen. ORK keeps only who holds an office now, so the officer's name, office and place are
copied when they are chosen (`authority_officers`) and never refreshed, not by a change of
office, a new persona or a later edit. The form offers who is in office now, and can add
someone who held an office at the time; that is taken on the word of the officer entering
it. A record also offers officers of the park and kingdom that opened it.

## Suspensions before this work

Read from the code on 2026-12-25:

- A suspension is a set of columns on `ork_mundane`, not a record. Lifting it, or
  its end date passing, blanks the reason, dates and who imposed it.
- **The reason is public.** It is printed on the player's profile, and
  `Player::GetPlayer` returns it to any caller. The player can read it.
- Imposing one takes kingdom edit authority or ORK admin. Park officers cannot.

So the reason field cannot hold disciplinary detail. It stays the public wording, the
forms say so, and the detail goes in a record.

## Data model

- `ork_suspension`: one row per suspension, with how and when it ended. The columns on
  `ork_mundane` stay the source for "is suspended now"; `class.Suspension.php` keeps
  the two in step when one is set, edited, lifted, runs out or is merged.
- `ork_discipline`: one row per record, with status, level, origin, the Code of Conduct
  items, an optional `suspension_id` and the soft delete.
- `ork_discipline_entry`: dated entries with a frozen author. `change` entries are
  written by the system when a record's details change.
- `ork_discipline_involved`: the people blocked from a record.

The backfill opens a row for each suspension in force. Ones that ended earlier were
blanked at the time and are not recovered. `2026-12-31c-notes-suspensions-catch-up.sql`,
run once after the deploy, ends or updates what the old code changed in the meantime.

**Merges.** A merge used to drop a suspension on the account merged away. It now moves
to the account that is kept, unless that one has its own. Records and blocks move too,
all before the old account goes, and the merge stops if any of it cannot be moved. When
parks merge, the surviving park takes over the park-level records the old one opened;
kingdom-level records stay with the kingdom that opened them.

## Who can read and write

Home and origin mean the same as for officer notes, and home is read live.

- **Park officers** write records on their park's players and read those of the
  home and origin park. **Kingdom officers** do the same for every park in the
  kingdom, and may mark a matter kingdom-only, which hides it from
  park officers. ORK admins read everything.
- **After a move** the new park and kingdom see each matter in full at its level,
  marked with where it came from. The old ones keep their access. The new officers
  can add entries. A kingdom-only matter reaches the new kingdom, not the new park.
- **Removal** takes a matter off every page and needs a reason. It is a soft delete
  with an audit row holding who, when, why and the prior text. Only officers of the
  origin kingdom, or an ORK admin, may do it: if the new kingdom could,
  a move would again be a way out. Park officers cannot remove.
- **Involved officers** are named on the matter, for example the person who
  complained. They are treated like the subject: no read, write or removal, and no
  hint that it exists, whatever office they hold, ORK Admin included. The author
  names them; naming someone later cuts off access they already had. An author
  cannot name themselves, so an officer who is involved asks another to write it.
- The page tells officers that records can include unproven complaints. Status and
  entry type are always shown beside the text.

## Risk to accept

Records follow in full, so a one-sided or unproven complaint does too. Status,
corrections and logged removal are the remedies.
