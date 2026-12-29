import type { McpServer } from '@modelcontextprotocol/server';
import * as z from 'zod';
import { CallError } from './client.ts';
import { matchPlayer, type Player, regulars } from './players.ts';
import { answer, day, fetchData, id, named, type Row, Steps, type Toolkit, WRITE } from './toolkit.ts';

interface Entry {
  said: string;
  player?: Player;
  classId?: number;
  className: string;
  credits: number;
  problem?: string;
}

export function registerAttendance(server: McpServer, kit: Toolkit): void {
  server.registerTool(
    'ork_sign_in',
    {
      title: 'Take attendance',
      description:
        'Sign players in at a park day or an event, several at once, by persona and class: "sign in Andy as Barbarian and Tobi as Warrior". Pass the names as heard. Nothing is recorded until every name and class is certain; otherwise the answer lists who each name may be. Read that list to the user, then call again with the player_id of those they confirm. A player already signed in that day is skipped.',
      inputSchema: z.object({
        park_id: id('Park').optional().describe('The park whose day it is. For an event, give event_id and occurrence_id instead'),
        event_id: id('Event').optional(),
        occurrence_id: id('Event occurrence').optional(),
        date: day('The day').optional().describe('YYYY-MM-DD. Today if left out'),
        credits: z.number().positive().max(99.99).default(1).describe('Credits for each player; an ordinary day is 1'),
        sign_ins: z
          .array(
            z.object({
              player: z.string().min(1).max(100).describe('Persona, as heard'),
              player_id: id('Player').optional().describe('Only once the user has confirmed who is meant'),
              class: z.string().min(1).describe('Class played, such as Warrior or Color'),
              credits: z.number().positive().max(99.99).optional().describe('Only if this player earns a different amount'),
            }),
          )
          .min(1)
          .max(100),
        allow_second: z.boolean().default(false).describe('Also record players who already have a sign-in that day'),
      }),
      annotations: WRITE,
    },
    (input) =>
      answer(async () => {
        const { park_id, event_id, occurrence_id } = input;
        const atEvent = event_id !== undefined && occurrence_id !== undefined;
        if (atEvent === (park_id !== undefined) || (!atEvent && (event_id ?? occurrence_id) !== undefined)) {
          throw new CallError('Give either park_id, or both event_id and occurrence_id.');
        }
        const date = input.date ?? today();

        let place: string;
        let hostPark = park_id;
        if (atEvent) {
          const event = await fetchData(kit, 'getEventOccurrence', { params: { event_id, occurrence_id } });
          place = event.event.name;
          hostPark = event.occurrence.at_park_id ?? event.event.park_id ?? undefined;
        } else {
          place = (await fetchData(kit, 'getPark', { params: { park_id: park_id! } })).name;
        }

        const [classes, known, present] = await Promise.all([
          fetchData<{ class_id: number; name: string }[]>(kit, 'listAttendanceClasses'),
          hostPark ? regulars(kit, hostPark) : [],
          atEvent
            ? fetchData<Row[]>(kit, 'listEventOccurrenceAttendance', { params: { event_id, occurrence_id } })
            : fetchData<Row[]>(kit, 'listParkAttendance', { params: { park_id: park_id!, date } }),
        ]);

        const entries: Entry[] = [];
        for (const item of input.sign_ins) {
          const [found, ...others] = named(classes, item.class);
          const entry: Entry = {
            said: item.player,
            className: found?.name ?? item.class,
            classId: others.length ? undefined : found?.class_id,
            credits: item.credits ?? input.credits,
          };
          if (item.player_id) {
            const profile = await fetchData(kit, 'getPlayer', { params: { player_id: item.player_id } });
            entry.player = { player_id: item.player_id, persona: profile.persona, about: '' };
          } else {
            const match = await matchPlayer(kit, item.player, known, hostPark);
            entry.player = match.player;
            if (!match.player) {
              entry.problem = match.candidates.length
                ? `may be ${match.candidates.map((c) => `${c.persona} (player_id ${c.player_id}; ${c.about})`).join(', or ')}`
                : 'no player found. Ask for the persona again, or how it is spelt';
            }
          }
          entries.push(entry);
        }

        const twice = entries.filter((e) => e.player && entries.some((o) => o !== e && o.player?.player_id === e.player!.player_id));
        for (const entry of twice) entry.problem = `${entry.player!.persona} is named more than once`;
        if (entries.some((entry) => entry.problem || !entry.classId)) return unsettled(entries, classes.map((c) => c.name));

        const steps = new Steps();
        const done: string[] = [];
        const skipped: string[] = [];
        for (const { player, classId, className, credits } of entries) {
          const who = `${player!.persona} (player_id ${player!.player_id})`;
          const before = present.find((row) => row.player_id === player!.player_id && row.date === date);
          if (before && !input.allow_second) {
            skipped.push(`${who}: already signed in as ${before.class_name}, ${creditText(before.credits)}, attendance_id ${before.attendance_id}`);
            continue;
          }
          const row = await steps.run(who, () =>
            fetchData(kit, 'createAttendance', {
              body: { ...(atEvent ? { occurrence_id } : { park_id }), player_id: player!.player_id, class_id: classId, credits, date },
            }),
          );
          if (row) done.push(`${who}: ${className}, ${creditText(credits)}, attendance_id ${row.attendance_id}`);
        }
        const text = [
          section(`Signed in at ${place} on ${date}`, done),
          section('Skipped', skipped),
          section('Not signed in', steps.failures),
          steps.failures.length ? 'It is safe to repeat the call: whoever is already signed in is skipped.' : '',
        ].filter(Boolean);
        if (!done.length && !skipped.length) throw new CallError(text.join('\n\n'));
        return text.join('\n\n');
      }),
  );
}

function unsettled(entries: Entry[], classes: string[]): string {
  const lines = entries.map((entry) => {
    const who = entry.problem ? `"${entry.said}": ${entry.problem}` : `"${entry.said}": ${entry.player!.persona}, player_id ${entry.player!.player_id}`;
    return `- ${who}; ${entry.classId ? entry.className : `no class "${entry.className}"`}`;
  });
  const list = entries.some((entry) => !entry.classId) ? `\nClasses: ${classes.join(', ')}.` : '';
  return `Nobody has been signed in yet. Settle these with the user, then send the whole list again:\n${lines.join('\n')}${list}`;
}

function section(title: string, lines: string[]): string {
  return lines.length ? `${title}:\n${lines.map((line) => `- ${line}`).join('\n')}` : '';
}

function creditText(credits: number): string {
  return `${credits} ${credits === 1 ? 'credit' : 'credits'}`;
}

/** Today where this program runs, which is where the user is. */
function today(): string {
  const now = new Date();
  return [now.getFullYear(), now.getMonth() + 1, now.getDate()].map((n) => String(n).padStart(2, '0')).join('-');
}
