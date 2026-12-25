# Disciplinary Records — Design

Date: 2026-12-25 · Status: designed, not started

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
| History | Append-only: corrections are added, never written over | Proposed |
| Entered By | Author and office frozen at the time, as for notes | Proposed |

## Never shown to the subject

This holds whatever office they have, ORK Admin included, and covers hints as well
as text: no count, tab, badge, notification, search hit, export or API field, and
no error that differs from "nothing there". The audit log leaves out rows about
the admin who is looking, as it does for notes. A subject who is an officer would
otherwise notice, so officers viewing the page are not told who else can see it.
A player merge carries records over; if either account is the viewer's own, they
stay hidden.

## Today's suspensions

Read from the code on 2026-12-25:

- A suspension is a set of columns on `ork_mundane`, not a record. Lifting it, or
  its end date passing, blanks the reason, dates and who imposed it.
- **The reason is public.** It is printed on the player's profile, and
  `Player::GetPlayer` returns it to any caller. The player can read it.
- Imposing one takes kingdom edit authority or ORK admin. Park officers cannot.

So the reason field cannot hold disciplinary detail. Proposed: keep it as the
public wording, label it that way on the form, and put the detail in a record.

## Data model (proposed)

- `ork_suspension`: one row per suspension: player, public reason, start, planned
  end, imposed by, how and when it ended, lifted by. Written alongside the existing
  columns, which stay the source for "is suspended now". Three places clear those
  columns: `Player::SetPlayerSuspension`, `Player::_ClearSuspensions` and the
  suspension report in `class.Report.php`. Each must close the row.
- `ork_discipline`: one row per matter: player, title, status (open, closed),
  origin park and kingdom, optional `suspension_id`.
- `ork_discipline_entry`: dated entries on a matter: type (incident, warning,
  conversation, decision, correction), date it happened, text, frozen author.

A matter can start with no suspension and be linked to one later. Past
suspensions can be backfilled only as far as the audit log recorded them.

## Who can read and write

Home and origin mean the same as for officer notes, and home is read live.

- **Park officers** write records on their park's players and read those of the
  home and origin park. **Kingdom officers** do the same for every park in the
  kingdom, and may mark a matter kingdom-only (proposed), which hides it from
  park officers. ORK admins read everything.
- **After a move** the new park and kingdom see each matter in full at its level,
  marked with where it came from. The old ones keep their access. The new officers
  can add entries. A kingdom-only matter reaches the new kingdom, not the new park.
- **Removal** takes a matter off every page and needs a reason. It is a soft delete
  with an audit row holding who, when, why and the prior text. Only officers of the
  origin kingdom, or an ORK admin, may do it (proposed): if the new kingdom could,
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
