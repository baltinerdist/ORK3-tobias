# Disciplinary Records — Design

Date: 2026-12-25 · Status: draft, not started; open questions below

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

## Open questions

1. Can park officers read and write these, or kingdom officers and up only?
   Proposed: park officers write and read their own park's; kingdom reads all of
   its parks'; a kingdom-only choice hides one from the park.
2. When the player moves, does the new kingdom see the records? Proposed: they see
   that records exist and which kingdom holds them, and that kingdom shares the
   detail. The alternative is to follow the player in full, as notes do.
3. How long are records kept, and can one be removed as unfounded? Proposed: no
   expiry; only an ORK admin can remove one, and the removal is audited.
4. Should an officer who is involved but not the subject, such as the person who
   complained, be shut out of a matter? Proposed: name them on it and hide it.
