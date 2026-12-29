import type { McpServer } from '@modelcontextprotocol/server';
import { CallError } from './client.ts';
import { answer, fetchData, READ, type Row, type Toolkit } from './toolkit.ts';

export interface Me {
  player_id: number;
  persona: string;
  park_id: number | null;
  park_name: string | null;
  kingdom_id: number | null;
  kingdom_name: string | null;
  key_scopes: string[];
}

const KEEP_MS = 5 * 60_000;

/** What each task needs of the key, besides the player's own authority. */
const TASKS: Record<string, { scopes: string[]; writes?: boolean }> = {
  'take attendance': { scopes: ['attendance:read', 'attendance:write', 'players:read'], writes: true },
  'recommend for awards': { scopes: ['players:read', 'recommendations:read', 'recommendations:write'], writes: true },
  'see recommendations': { scopes: ['recommendations:read'] },
  'plan courts': { scopes: ['courts:read', 'courts:write', 'recommendations:read'], writes: true },
  'create surveys': { scopes: ['surveys:read', 'surveys:write'], writes: true },
  'list award holders': { scopes: ['explorers:run'] },
};

/** The player this server acts for. Remembered for a few minutes: a move to another park should show. */
export class Identity {
  readonly #kit: Toolkit;
  #me?: Promise<Me | undefined>;
  #until = 0;

  constructor(kit: Toolkit) {
    this.#kit = kit;
  }

  /** Undefined when the credentials act for nobody, or may not say for whom. */
  me(): Promise<Me | undefined> {
    if (!this.#kit.config.apiKey) return Promise.resolve(undefined);
    if (!this.#me || Date.now() > this.#until) {
      this.#until = Date.now() + KEEP_MS;
      this.#me = fetchData<Me>(this.#kit, 'getMe').catch((error: unknown) => {
        if (error instanceof CallError && [401, 403].includes(error.status)) return undefined;
        this.#me = undefined;
        throw error;
      });
    }
    return this.#me;
  }

  /** The park or kingdom that was named, else the player's own. */
  async home(kind: 'park' | 'kingdom', given: number | undefined): Promise<number> {
    const id = given ?? (await this.me())?.[`${kind}_id`];
    if (!id) throw new CallError(`Which ${kind}? Give ${kind}_id: this server does not know a home ${kind} to use instead.`);
    return id;
  }

  /** The park the player keeps records for: their home park, or the only other one they are an officer of. */
  async workplace(): Promise<number> {
    const me = await this.me();
    if (!me) throw new CallError('Which park? Give park_id: this server does not know whom it acts for.');
    if (me.park_id && (await this.may('park', me.park_id, 'edit'))) return me.park_id;
    const grants = await fetchData<Row[]>(this.#kit, 'listMyAuthorizations');
    const parks = new Map(grants.filter((g) => g.scope_type === 'park').map((g) => [g.scope_id as number, g.scope_name]));
    if (parks.size === 1) return [...parks.keys()][0]!;
    const list = [...parks].map(([id, name]) => `${name} (park_id ${id})`).join(', ');
    throw new CallError(
      `Which park? Give park_id. ${me.persona} is not an officer of their home park${me.park_name ? `, ${me.park_name}` : ''}${list ? `, but is of: ${list}` : ''}.`,
    );
  }

  async may(type: 'park' | 'kingdom' | 'admin', id: number | undefined, role: 'edit' | 'create'): Promise<boolean> {
    const body = { type, role, ...(id ? { id } : {}) };
    return (await fetchData(this.#kit, 'createMyAuthorizationCheck', { body })).authorized;
  }

  /** Everything a caller needs to know what "my park" is and what they may do there. */
  async summary(): Promise<Row> {
    const me = await fetchData<Me>(this.#kit, 'getMe');
    this.#me = Promise.resolve(me);
    this.#until = Date.now() + KEEP_MS;

    const place = async (type: 'park' | 'kingdom', id: number | null, name: string | null) => {
      if (!id) return null;
      const [officers, edit, create] = await Promise.all([
        fetchData<Row[]>(this.#kit, 'listOfficers', { params: { org_type: type, org_id: id } }),
        this.may(type, id, 'edit'),
        this.may(type, id, 'create'),
      ]);
      const offices = officers.filter((officer) => officer.player_id === me.player_id).map((officer) => officer.role);
      return { [`${type}_id`]: id, name, my_offices: offices, may_edit: edit, may_create: create };
    };
    const [park, kingdom, grants, admin] = await Promise.all([
      place('park', me.park_id, me.park_name),
      place('kingdom', me.kingdom_id, me.kingdom_name),
      fetchData<Row[]>(this.#kit, 'listMyAuthorizations'),
      this.may('admin', undefined, 'edit'),
    ]);

    const tasks = Object.entries(TASKS).map(([task, { scopes, writes }]) => {
      const missing = scopes.filter((scope) => !me.key_scopes.includes(scope));
      const blocks = [
        ...(missing.length ? [`the key lacks ${missing.join(', ')}`] : []),
        ...(writes && !this.#kit.config.writes ? ['ORK_MCP_ENABLE_WRITES is not set'] : []),
      ];
      return [task, blocks.length ? `no: ${blocks.join('; ')}` : 'yes'];
    });
    return {
      player_id: me.player_id,
      persona: me.persona,
      home_park: park,
      home_kingdom: kingdom,
      ork_admin: admin,
      grants: grants.map(({ role, scope_type, scope_id, scope_name }) => ({ role, scope_type, scope_id, scope_name })),
      key_allows: Object.fromEntries(tasks),
      key_scopes: me.key_scopes,
    };
  }
}

export function registerIdentity(server: McpServer, kit: Toolkit, identity: Identity): void {
  server.registerTool(
    'ork_whoami',
    {
      title: 'Who am I',
      description:
        'The signed-in player this server acts for: their home park and kingdom, the offices they hold there, what they may change, their other officer grants, and which tasks the key allows (the player needs the authority as well). Call it first when the user says "I", "my park", "our kingdom" or "here", or before promising a change.',
      annotations: READ,
    },
    () => answer(async () => JSON.stringify(await identity.summary())),
  );
}
