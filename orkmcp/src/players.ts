import { fetchData, fold, type Row, type Toolkit } from './toolkit.ts';

export interface Player {
  player_id: number;
  persona: string;
  /** What helps a person tell two of them apart. */
  about: string;
}

export interface Match {
  /** Set only when there is no doubt. */
  player?: Player;
  /** Who it may be, likeliest first. */
  candidates: Player[];
}

const MAX_CANDIDATES = 5;

/** Players seen at a park in the last 90 days: who a name said aloud at that park most likely means. */
export async function regulars(kit: Toolkit, parkId: number): Promise<Player[]> {
  const rows = await fetchData<Row[]>(kit, 'listParkRecentAttendees', { params: { park_id: parkId } });
  return rows
    .filter((row) => row.persona)
    .map((row) => ({ player_id: row.player_id, persona: row.persona, about: `last here ${row.last_sign_in}, as ${row.last_class_name}` }));
}

/**
 * Whom a spoken or typed name means. Certain only when exactly one regular has that persona: a nickname, a
 * misheard name or a stranger with the same name is a guess, and a guess would credit the wrong person.
 */
export async function matchPlayer(kit: Toolkit, name: string, known: Player[], parkId?: number): Promise<Match> {
  const wanted = fold(name);
  const exact = known.filter((player) => fold(player.persona) === wanted);
  if (wanted && exact.length === 1) return { player: exact[0], candidates: exact };

  const near = known
    .map((player) => ({ player, distance: likeness(wanted, fold(player.persona)) }))
    .filter(({ distance }) => distance < Infinity)
    .sort((a, b) => a.distance - b.distance)
    .map(({ player }) => player);
  if (near.length || name.trim().length < 2) return { candidates: near.slice(0, MAX_CANDIDATES) };

  const params = { q: name.trim(), limit: MAX_CANDIDATES, ...(parkId ? { park_id: parkId } : {}) };
  const rows = await fetchData<Row[]>(kit, 'listPlayers', { params });
  return {
    candidates: rows.map((row) => ({
      player_id: row.player_id,
      persona: row.persona,
      about: [row.park_name, row.kingdom_name].filter(Boolean).join(', ') || 'no home park',
    })),
  };
}

/** How far a persona is from a name: 0 for the same, Infinity for no likeness. Both folded. */
function likeness(wanted: string, persona: string): number {
  if (!wanted) return Infinity;
  if (persona === wanted) return 0;
  const words = persona.split(' ');
  if (` ${persona} `.includes(` ${wanted} `)) return 1;
  if (wanted.length >= 2 && words.some((word) => word.startsWith(wanted))) return 2;
  // Misheard or misspelt: about one letter in four.
  const allowed = Math.floor(wanted.length / 4);
  const distance = Math.min(...[persona, ...words].map((text) => editDistance(wanted, text)));
  return distance <= allowed ? 2 + distance : Infinity;
}

function editDistance(a: string, b: string): number {
  let row = Array.from({ length: b.length + 1 }, (_, j) => j);
  for (let i = 1; i <= a.length; i++) {
    const next = [i];
    for (let j = 1; j <= b.length; j++) {
      next.push(Math.min(row[j]! + 1, next[j - 1]! + 1, row[j - 1]! + (a[i - 1] === b[j - 1] ? 0 : 1)));
    }
    row = next;
  }
  return row[b.length]!;
}

/** The player a request names, by an id the user has confirmed or by a name that leaves no doubt; else what to ask. */
export async function resolvePlayer(
  kit: Toolkit,
  item: { player: string; player_id?: number },
  known: Player[],
  parkId?: number,
): Promise<{ player?: Player; problem?: string }> {
  if (item.player_id) {
    const { persona } = await fetchData(kit, 'getPlayer', { params: { player_id: item.player_id } });
    return { player: { player_id: item.player_id, persona, about: '' } };
  }
  const { player, candidates } = await matchPlayer(kit, item.player, known, parkId);
  if (player) return { player };
  return {
    problem: candidates.length
      ? `may be ${candidates.map((c) => `${c.persona} (player_id ${c.player_id}; ${c.about})`).join(', or ')}`
      : 'no player found. Ask for the persona again, or how it is spelt',
  };
}
