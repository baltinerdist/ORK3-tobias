import type { McpServer } from '@modelcontextprotocol/server';
import * as z from 'zod';
import { CallError } from './client.ts';
import { render } from './render.ts';
import { answer, day, defined, fetchData, fold, id, named, READ, type Row, skipRowsInput, Steps, type Toolkit, WRITE } from './toolkit.ts';

/** 200 is the most the API gives in one page. */
const PAGE = 200;
const MAX_PAGES = 5;
const MAX_REASON = 200;

interface Award {
  kingdom_award_id: number;
  name: string;
  is_ladder: boolean;
}

const agendaItem = z.object({
  kind: z.enum(['award', 'note']).describe('note: an announcement or reminder between awards'),
  recommendation_id: id('Recommendation').optional().describe('award: the recommendation it grants. It supplies the recipient, award and rank'),
  recipient_id: id('Player').optional().describe('award without a recommendation: who receives it'),
  award: z.string().optional().describe('award without a recommendation: its name in this kingdom'),
  rank: z.number().int().min(1).max(100).optional().describe('award without a recommendation: the rank, for a ladder award'),
  citation: z.string().max(2000).optional().describe('award: the text to publish. Without it the recommendation\'s reason is used'),
  planning_notes: z.string().max(5000).optional().describe('award: private notes for the officers'),
  title: z.string().max(150).optional().describe('note: its title'),
  details: z.string().max(20000).optional().describe('note: longer text'),
});

type Item = z.infer<typeof agendaItem>;

export function registerCourts(server: McpServer, kit: Toolkit): void {
  server.registerTool(
    'ork_list_recommendations',
    {
      title: 'List award recommendations',
      description:
        'The open award recommendations of a kingdom or park, one row per player, award and rank: how many people support it beside the first, since when it has waited, the reasons given, and whether it is on a court already. The starting point for a court plan. Leaves out what the player already holds and what the Crown has snoozed. monarchy_only recommendations are confidential: never quote them in a citation.',
      inputSchema: z.object({
        kingdom_id: id('Kingdom').optional(),
        park_id: id('Park').optional(),
        award: z.string().optional().describe('Only awards with this in their name'),
        skip_rows: skipRowsInput(),
      }),
      annotations: READ,
    },
    ({ kingdom_id, park_id, award, skip_rows }) =>
      answer(async () => {
        if ((kingdom_id === undefined) === (park_id === undefined)) throw new CallError('Give either kingdom_id or park_id.');
        const groups: Row[] = [];
        let cursor: string | undefined;
        for (let page = 0; page < MAX_PAGES; page++) {
          const { body } = await kit.client.call(kit.catalog.get('listRecommendations'), {
            params: defined({ kingdom_id, park_id, limit: PAGE, cursor }),
          });
          const { data, meta } = body as { data: Row[]; meta: { next_cursor: string | null } };
          groups.push(...data);
          cursor = meta.next_cursor ?? undefined;
          if (!cursor) break;
        }
        const open = groups.filter((g) => !g.already_has && !g.covered_by_master && !g.is_legend && !g.is_snoozed && !g.is_dismissed);
        const rows = open.filter((g) => !award || fold(g.award_name ?? '').includes(fold(award)));
        return render(
          {
            meta: {
              columns: ['recommendation_id', 'player_id', 'persona', 'award', 'rank', 'others_in_support', 'waiting_since', 'on_court', 'passed_to_local', 'monarchy_only', 'reasons'],
              open: open.length,
              left_out: groups.length - open.length,
              ...(cursor ? { incomplete: `Only the first ${groups.length} were read. Ask for one park at a time.` } : {}),
            },
            data: rows.map((g) => [
              g.recommendation_ids[0],
              g.player_id,
              g.persona,
              g.award_name,
              g.rank,
              g.support_count,
              g.oldest_date,
              g.members.some((m: Row) => m.is_on_court),
              g.passed_to_local,
              g.monarchy_only !== 'public',
              g.members.map((m: Row) => clip(m.reason ?? '')).filter(Boolean),
            ]),
          },
          kit.config.maxChars,
          skip_rows,
        );
      }),
  );

  if (!kit.config.writes) return;
  server.registerTool(
    'ork_plan_court',
    {
      title: 'Plan a court',
      description:
        'Create a draft court with its whole running order, or add to the end of a court that exists (court_id). Awards and notes keep the order given. It grants nothing: awards are recorded only when the court is run. Agree the plan with the user first. To change one afterwards use ork_read with getCourt, then ork_write with updateCourtLine, deleteCourtLine or reorderCourtLines.',
      inputSchema: z.object({
        court_id: id('Court').optional().describe('Add to this court. Otherwise give a name and a kingdom or park'),
        kingdom_id: id('Kingdom').optional().describe('For a kingdom court'),
        park_id: id('Park').optional().describe('For a park court'),
        name: z.string().trim().min(1).max(100).optional(),
        court_date: day('Date of the court').optional(),
        occurrence_id: id('Event occurrence').optional().describe('The event it is held at'),
        agenda: z.array(agendaItem).min(1).max(100).describe('Top to bottom'),
      }),
      annotations: { ...WRITE, destructiveHint: false },
    },
    ({ court_id, agenda, ...header }) =>
      answer(async () => {
        const { kingdom_id, park_id, name } = header;
        if (court_id ? Object.values(header).some((v) => v !== undefined) : !name || (kingdom_id === undefined) === (park_id === undefined)) {
          throw new CallError('Give court_id alone, or for a new court a name and either kingdom_id or park_id.');
        }
        const existing = court_id ? await fetchData(kit, 'getCourt', { params: { court_id } }) : undefined;
        const kingdom: number =
          existing?.kingdom_id ?? kingdom_id ?? (await fetchData(kit, 'getPark', { params: { park_id: park_id! } })).kingdom_id;
        const groups = agenda.some((item) => item.award)
          ? await fetchData<{ items: Award[] }[]>(kit, 'listKingdomAwardOptions', { params: { kingdom_id: kingdom } })
          : [];
        const awards = groups.flatMap((group) => group.items);

        const problems: string[] = [];
        const bodies: Record<string, unknown>[] = [];
        for (const [i, item] of agenda.entries()) {
          const body = await resolve(kit, item, awards);
          if (typeof body === 'string') problems.push(`${i + 1}. ${body}`);
          else bodies.push(body);
        }
        if (problems.length) throw new CallError(`Nothing was saved. Fix these first:\n${problems.join('\n')}`);

        const court: Row = existing ?? (await fetchData(kit, 'createCourt', { body: { ...defined(header), mode: 'plan' } }));
        const params = { court_id: court.court_id };
        const steps = new Steps();
        const outline: string[] = [];
        for (const [i, item] of agenda.entries()) {
          const row = await steps.run(`Item ${i + 1}`, () =>
            fetchData(kit, item.kind === 'note' ? 'createCourtNote' : 'createCourtLine', { params, body: bodies[i] }),
          );
          if (!row) continue;
          outline.push(
            item.kind === 'note'
              ? `${i + 1}. ${row.title} [note ${row.court_note_id}]`
              : `${i + 1}. ${row.recipient_persona}: ${row.award_name}${row.rank ? ` ${row.rank}` : ''} [line ${row.line_id}]`,
          );
        }
        const site = kit.config.baseUrl.replace(/\/api$/, '');
        return [
          `${existing ? 'Added to' : 'Draft'} court "${court.name}", court_id ${court.court_id}. No award has been granted.`,
          `Review and edit it: ${site}/orkui/index.php?Route=Court/detail/${court.court_id}`,
          outline.join('\n'),
          steps.failures.length
            ? `These are missing. Add only them, with court_id ${court.court_id}:\n${steps.failures.map((f) => `- ${f}`).join('\n')}`
            : '',
        ]
          .filter(Boolean)
          .join('\n\n');
      }),
  );
}

/** The API body of an agenda item, or what is wrong with it. */
async function resolve(kit: Toolkit, item: Item, awards: Award[]): Promise<Record<string, unknown> | string> {
  if (item.kind === 'note') {
    return item.title?.trim() ? defined({ title: item.title, details: item.details }) : 'A note needs a title.';
  }
  const texts = defined({ public_comment: item.citation, notes: item.planning_notes });
  if (item.recommendation_id) {
    if (item.recipient_id || item.award || item.rank) return 'Give recommendation_id alone, or recipient_id with award and rank.';
    try {
      const rec = await fetchData(kit, 'getRecommendation', { params: { recommendation_id: item.recommendation_id } });
      if (rec.already_has) return `${rec.persona} already holds ${rec.award_name}${rec.rank ? ` ${rec.rank}` : ''}.`;
      return {
        recipient_id: rec.player_id,
        kingdom_award_id: rec.kingdom_award_id,
        rank: rec.rank ?? 0,
        recommendation_id: item.recommendation_id,
        ...texts,
      };
    } catch (error) {
      if (error instanceof CallError && error.status === 404) return `There is no recommendation ${item.recommendation_id} that you may see.`;
      throw error;
    }
  }
  if (!item.recipient_id || !item.award) return 'An award needs a recommendation_id, or a recipient_id and an award.';
  const [award, ...others] = named(awards, item.award);
  if (!award) {
    const near = awards.filter((a) => fold(a.name).includes(fold(item.award!))).map((a) => a.name);
    return `This kingdom has no award "${item.award}".${near.length ? ` Close: ${near.slice(0, 10).join(', ')}.` : ' listKingdomAwardOptions lists them.'}`;
  }
  if (others.length) return `This kingdom has ${others.length + 1} awards named "${award.name}". Use ork_write with createCourtLine and a kingdom_award_id.`;
  if (award.is_ladder && !item.rank) return `${award.name} is a ladder award: say which rank.`;
  return { recipient_id: item.recipient_id, kingdom_award_id: award.kingdom_award_id, rank: item.rank ?? 0, ...texts };
}

function clip(reason: string): string {
  return reason.length <= MAX_REASON ? reason : `${reason.slice(0, MAX_REASON)}…`;
}
