import type { McpServer } from '@modelcontextprotocol/server';
import * as z from 'zod';
import { CallError } from './client.ts';
import type { Identity } from './identity.ts';
import { render } from './render.ts';
import { answer, day, defined, fetchData, fold, id, named, READ, type Row, skipRowsInput, type Toolkit } from './toolkit.ts';

/** The most grants the Award Explorer gives in one run. */
const RUN = 5000;
const MAX_RUNS = 6;

const METRICS = {
  sign_ins: 'total_sign_ins',
  players: 'unique_players',
  members: 'unique_members',
} as const;

export function registerReports(server: McpServer, kit: Toolkit, identity: Identity): void {
  server.registerTool(
    'ork_list_award_holders',
    {
      title: 'List who holds an award',
      description:
        'Everyone who holds an award, by its name: "everyone with a Paragon Color", "Order of the Rose 8 and up in Emerald Hills". One row per player, with the highest rank and when it was given. Covers all of Amtgard unless given a kingdom or park, by where the player belongs today. Includes players who no longer play. Revoked awards are left out.',
      inputSchema: z.object({
        award: z.string().min(2).describe('Name of the award'),
        kingdom_id: id('Kingdom').optional().describe('Only players of this kingdom. Needed for an award only one kingdom has'),
        park_id: id('Park').optional().describe('Only players of this park'),
        min_rank: z.number().int().min(1).max(99).optional().describe('For a ladder award'),
        given_from: day('Given on or after').optional(),
        given_to: day('Given on or before').optional(),
        skip_rows: skipRowsInput(),
      }),
      annotations: READ,
    },
    ({ award, kingdom_id, park_id, min_rank, given_from, given_to, skip_rows }) =>
      answer(async () => {
        const which = await findAward(kit, award, kingdom_id);
        const rules: [string, string, string[]][] = [[which.field, 'in', which.values]];
        if (kingdom_id) rules.push(['home_kingdom', 'in', [String(kingdom_id)]]);
        if (park_id) rules.push(['home_park', 'in', [String(park_id)]]);
        if (min_rank) rules.push(['rank', 'gte', [String(min_rank)]]);
        if (given_from) rules.push(['date', 'gte', [given_from]]);
        if (given_to) rules.push(['date', 'lte', [given_to]]);
        const criteria = rules.map(([field, operator, values], i) => ({ node_id: i + 1, kind: 'leaf', field, operator, values }));

        const holders = new Map<number, Record<string, string | null>>();
        let offset: number | null = 0;
        let runs = 0;
        for (; offset !== null && runs < MAX_RUNS; runs++) {
          const page: Row = await fetchData(kit, 'queryReportsAwards', {
            body: {
              criteria,
              columns: ['date', 'recipient', 'recipient_park', 'recipient_kingdom', 'award_name', 'rank'],
              limit: RUN,
              offset,
            },
          });
          const keys = page.columns.map((column: Row) => column.key);
          for (const { player_id, cells } of page.rows) {
            if (!player_id) continue; // Given to a unit, or to a player record that is gone.
            const row = Object.fromEntries(keys.map((key: string, i: number) => [key, cells[i]]));
            const before = holders.get(player_id);
            if (!before || Number(row.rank) > Number(before.rank)) holders.set(player_id, row);
          }
          offset = page.next_offset;
        }

        const rows = [...holders].sort(([, a], [, b]) => (a.recipient ?? '').localeCompare(b.recipient ?? ''));
        return render(
          {
            meta: {
              award: which.name,
              players: rows.length,
              columns: ['player_id', 'persona', 'park', 'kingdom', 'award', 'rank', 'given'],
              ...(offset !== null ? { incomplete: 'Too many to read them all. Narrow it by kingdom, park, rank or date.' } : {}),
            },
            data: rows.map(([player_id, r]) => [player_id, r.recipient, r.recipient_park, r.recipient_kingdom, r.award_name, r.rank, r.date]),
          },
          kit.config.maxChars,
          skip_rows,
        );
      }),
  );

  server.registerTool(
    'ork_attendance_by_park',
    {
      title: 'Attendance by park and period',
      description:
        'A table of attendance for every active park of a kingdom, with a column per month (or week, quarter or year): "sign-ins per park per month for the last year". One kingdom at a time, at most 366 days. Use whole months, or the first and last will be partial. Parks with no sign-ins in the whole window are not listed. Public: needs no key when kingdom_id is given.',
      inputSchema: z.object({
        kingdom_id: id('Kingdom').optional().describe('The user\'s own if left out'),
        from: day('First day'),
        to: day('Last day'),
        period: z.enum(['weekly', 'monthly', 'quarterly', 'annually']).default('monthly'),
        count: z
          .enum(['sign_ins', 'players', 'members'])
          .default('sign_ins')
          .describe('sign_ins: every sign-in. players: different people. members: different people whose home park it is'),
        attendance_type: z.enum(['all', 'in_person', 'online']).default('all'),
        skip_rows: skipRowsInput(),
      }),
      annotations: READ,
    },
    ({ count, skip_rows, ...params }) =>
      answer(async () => {
        const kingdom_id = await identity.home('kingdom', params.kingdom_id);
        const report = await fetchData(kit, 'getReportsParkAttendance', { params: defined({ ...params, kingdom_id }) });
        const periods = [...new Set<string>(report.parks.map((row: Row) => row.period))].sort();
        const parks = new Map<number, { name: string; counts: number[] }>();
        for (const row of report.parks) {
          if (!parks.has(row.park_id)) parks.set(row.park_id, { name: row.name, counts: periods.map(() => 0) });
          parks.get(row.park_id)!.counts[periods.indexOf(row.period)] = row[METRICS[count]];
        }
        // People who came in two months would count twice in a total, so only sign-ins have one.
        const additive = count === 'sign_ins';
        const sum = (list: number[]) => list.reduce((a, b) => a + b, 0);
        const table = [...parks].map(([park_id, { name, counts }]) => [park_id, name, ...counts, ...(additive ? [sum(counts)] : [])]);
        const totals = periods.map((_, i) => sum([...parks.values()].map((park) => park.counts[i]!)));
        return render(
          {
            meta: {
              kingdom_id,
              counting: count,
              columns: ['park_id', 'park', ...periods, ...(additive ? ['total'] : [])],
              ...(additive ? { all_parks: Object.fromEntries([...periods.map((period, i) => [period, totals[i]]), ['total', sum(totals)]]) } : {}),
              different_players_in_window: report.unique_players,
            },
            data: table,
          },
          kit.config.maxChars,
          skip_rows,
        );
      }),
  );
}

/** The Award Explorer rule for an award name: the shared catalogue first, then the kingdom's own awards. */
async function findAward(kit: Toolkit, wanted: string, kingdomId?: number): Promise<{ field: string; values: string[]; name: string }> {
  const registry = await fetchData(kit, 'getReportsAwardsRegistry');
  const shared: { value: string; name: string }[] = registry.options.filter((option: Row) => option.set === 'award');
  const found = named(shared, wanted);
  if (found.length) return { field: 'base_award', values: found.map((option) => option.value), name: found[0]!.name };

  let own: { kingdom_award_id: number; name: string }[] = [];
  if (kingdomId) {
    const groups = await fetchData<Row[]>(kit, 'listKingdomAwardOptions', { params: { kingdom_id: kingdomId } });
    own = groups.flatMap((group) => group.items);
    const local = named(own, wanted);
    if (local.length) return { field: 'award', values: local.map((option) => String(option.kingdom_award_id)), name: local[0]!.name };
  }
  // Any shared word, so that "Color Paragon" still leads to "Paragon Color".
  const words = fold(wanted).split(' ').filter((word) => word.length > 2 && word !== 'the');
  const score = (name: string) => words.filter((word) => fold(name).includes(word)).length;
  const near = [...new Set([...shared, ...own].map((option) => option.name))]
    .filter((name) => score(name) > 0)
    .sort((a, b) => score(b) - score(a))
    .slice(0, 10);
  const where = kingdomId ? '' : ' If only one kingdom gives it, add kingdom_id.';
  throw new CallError(`No award is named "${wanted}".${near.length ? ` Close: ${near.join(', ')}.` : ''}${where}`);
}
