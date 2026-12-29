import type { McpServer } from '@modelcontextprotocol/server';
import * as z from 'zod';
import { CallError } from './client.ts';
import type { Identity } from './identity.ts';
import { type Player, regulars, resolvePlayer } from './players.ts';
import { answer, defined, fetchData, fold, id, named, type Row, Steps, type Toolkit, WRITE } from './toolkit.ts';

interface Award {
  kingdom_award_id: number;
  award_id: number | null;
  name: string;
  is_ladder: boolean;
}

export function registerRecommend(server: McpServer, kit: Toolkit, identity: Identity): void {
  server.registerTool(
    'ork_recommend',
    {
      title: 'Recommend players for awards',
      description:
        'Recommend one or more players for awards, in the name of the signed-in player: "recommend Andy for a Rose for running the feast". The reason is published under their name, so use what the user said and never invent one; ask if they gave none. Nothing is sent until every name, award and rank is certain; otherwise the answer says what to settle. Any player may recommend. To support a recommendation that exists, use ork_write with createRecommendationSecond.',
      inputSchema: z.object({
        recommendations: z
          .array(
            z.object({
              player: z.string().min(1).max(100).describe('Persona, as heard'),
              player_id: id('Player').optional().describe('Only once the user has confirmed who is meant'),
              award: z.string().min(2).describe('Name of the award, as in the player\'s kingdom'),
              rank: z.number().int().min(1).max(99).optional().describe('For a ladder award. Leave out if the user named none: the answer says which is next'),
              reason: z.string().trim().min(1).max(400).describe('Why they deserve it, from the user'),
            }),
          )
          .min(1)
          .max(25),
        anonymous: z.boolean().default(false).describe('Hide the recommender from everyone but ORK admins'),
        monarchy_only: z.boolean().default(false).describe('Only the officers it is meant for may see it. For officers of the player\'s park or kingdom'),
        even_if_recommended: z.boolean().default(false).describe('Also send those that someone else has already recommended, once the user has said so'),
      }),
      annotations: { ...WRITE, destructiveHint: false },
    },
    ({ recommendations, anonymous, monarchy_only, even_if_recommended }) =>
      answer(async () => {
        const known = await localPlayers(kit, identity);
        const parkId = (await identity.me())?.park_id ?? undefined;
        const awardsOf = new Map<number, Promise<Award[]>>();
        const awards = (kingdomId: number) => {
          if (!awardsOf.has(kingdomId)) awardsOf.set(kingdomId, kingdomAwards(kit, kingdomId));
          return awardsOf.get(kingdomId)!;
        };

        const lines: string[] = [];
        const ready: { what: string; body: Record<string, unknown> }[] = [];
        for (const item of recommendations) {
          const { player, problem } = await resolvePlayer(kit, item, known, parkId);
          const settled = player ? await settle(kit, player, item, awards, even_if_recommended) : problem!;
          if (typeof settled === 'string') lines.push(`"${item.player}" for ${item.award}: ${settled}`);
          else {
            lines.push(`"${item.player}": ${settled.what}`);
            ready.push({ what: settled.what, body: { ...settled.body, reason: item.reason, anonymous, monarchy_only } });
          }
        }
        if (ready.length < recommendations.length) {
          return `Nothing has been recommended yet. Settle these with the user, then send the whole list again:\n${lines.map((l) => `- ${l}`).join('\n')}`;
        }

        const steps = new Steps();
        const done: string[] = [];
        for (const { what, body } of ready) {
          const row = await steps.run(what, () => fetchData(kit, 'createRecommendation', { body }));
          if (row) done.push(`${what}, recommendation_id ${row.recommendation_id}`);
        }
        const text = [
          done.length ? `Recommended${anonymous ? ' anonymously' : ''}:\n${done.map((d) => `- ${d}`).join('\n')}` : '',
          steps.failures.length ? `Not recommended:\n${steps.failures.map((f) => `- ${f}`).join('\n')}` : '',
        ]
          .filter(Boolean)
          .join('\n\n');
        if (!done.length) throw new CallError(text);
        return text;
      }),
  );
}

/** Regulars of the user's own park: the people they most likely mean. Without the scope for it, every name is confirmed. */
async function localPlayers(kit: Toolkit, identity: Identity): Promise<Player[]> {
  const parkId = (await identity.me())?.park_id;
  if (!parkId) return [];
  try {
    return await regulars(kit, parkId);
  } catch (error) {
    if (error instanceof CallError && error.status === 403) return [];
    throw error;
  }
}

/** A player may be given their kingdom's awards or, in a principality, those of its parent kingdom. */
async function kingdomAwards(kit: Toolkit, kingdomId: number): Promise<Award[]> {
  const list = async (id: number) =>
    (await fetchData<{ items: Award[] }[]>(kit, 'listKingdomAwardOptions', { params: { kingdom_id: id } })).flatMap((group) => group.items);
  const { parent_kingdom_id } = await fetchData(kit, 'getKingdom', { params: { kingdom_id: kingdomId } });
  const own = await list(kingdomId);
  if (!parent_kingdom_id) return own;
  const names = new Set(own.map((award) => fold(award.name)));
  return [...own, ...(await list(parent_kingdom_id)).filter((award) => !names.has(fold(award.name)))];
}

async function settle(
  kit: Toolkit,
  player: Player,
  item: { award: string; rank?: number },
  awards: (kingdomId: number) => Promise<Award[]>,
  evenIfRecommended: boolean,
): Promise<{ what: string; body: Record<string, unknown> } | string> {
  const params = { player_id: player.player_id };
  const { kingdom_id } = await fetchData(kit, 'getPlayer', { params });
  if (!kingdom_id) return `${player.persona} (player_id ${player.player_id}) belongs to no kingdom, so has no awards to be recommended for`;
  const all = await awards(kingdom_id);
  const [award, ...others] = named(all, item.award);
  if (!award) {
    const near = all.filter((a) => fold(a.name).includes(fold(item.award))).map((a) => a.name);
    return `their kingdom has no award of that name. ${near.length ? `Close: ${near.slice(0, 10).join(', ')}` : 'Ask which award is meant'}`;
  }
  if (others.length) return `their kingdom has ${others.length + 1} awards of that name. Use ork_write with createRecommendation and a kingdom_award_id`;
  if (award.is_ladder && !item.rank) {
    const ladders = await fetchData<Row[]>(kit, 'listPlayerLadderProgress', { params });
    const held = ladders.find((ladder) => ladder.award_id === award.award_id);
    if (held?.has_master || (held && held.rank >= held.max_rank)) return `${player.persona} has completed ${award.name}`;
    return `which rank? ${player.persona} (player_id ${player.player_id}) holds ${held ? `${held.approximate ? 'about ' : ''}rank ${held.rank}` : 'none'}, so ${(held?.rank ?? 0) + 1} is next`;
  }
  if (!award.is_ladder && item.rank) return `${award.name} has no ranks`;

  const what = `${player.persona} (player_id ${player.player_id}) for ${award.name}${item.rank ? ` ${item.rank}` : ''}`;
  if (!evenIfRecommended) {
    const peers = await fetchData<Row[]>(kit, 'listRecommendationsPeers', {
      params: { ...params, ...defined({ kingdom_award_id: award.kingdom_award_id, rank: item.rank }) },
    });
    if (peers.length) {
      const who = peers.map((peer) => `${peer.recommended_by_persona ?? 'someone'}${peer.date_recommended ? ` on ${peer.date_recommended}` : ''}`).join(', ');
      return `already recommended by ${who}. Ask whether to second that one (its id is in ork_list_recommendations) or send this as well (even_if_recommended)`;
    }
  }
  return { what, body: defined({ ...params, kingdom_award_id: award.kingdom_award_id, rank: item.rank }) };
}
