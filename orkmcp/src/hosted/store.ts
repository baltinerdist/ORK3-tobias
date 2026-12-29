import { DatabaseSync } from 'node:sqlite';
import { randomToken, sha256, type Vault } from './crypto.ts';

/** One player's permission for one app. */
export interface Grant {
  id: string;
  clientId: string;
  playerId: number;
  writes: boolean;
  /** The player's ORK session token. */
  session: string;
}

type Kind = 'code' | 'access' | 'refresh';

export interface Found {
  grant: Grant;
  expires: number;
  /** When it was first redeemed, in seconds, or null. */
  used: number | null;
  /** What a code was issued for. */
  bound: Record<string, string>;
}

const LIFETIME: Record<Kind, number> = {
  code: 60,
  access: 3600,
  // The ORK drops a session after 30 days without use, so a longer one would outlive it.
  refresh: 30 * 86400,
};

export const ACCESS_SECONDS = LIFETIME.access;

const seconds = () => Math.floor(Date.now() / 1000);

/** Grants and tokens in one SQLite file. Tokens are kept as digests, ORK sessions encrypted. */
export class Store {
  readonly #db: DatabaseSync;
  readonly #vault: Vault;
  readonly #now: () => number;

  constructor(path: string, vault: Vault, now = seconds) {
    this.#vault = vault;
    this.#now = now;
    this.#db = new DatabaseSync(path);
    this.#db.exec(`
      PRAGMA journal_mode = WAL;
      PRAGMA foreign_keys = ON;
      PRAGMA secure_delete = ON;
      PRAGMA busy_timeout = 5000;
      CREATE TABLE IF NOT EXISTS grants (
        id TEXT PRIMARY KEY, client_id TEXT NOT NULL, player_id INTEGER NOT NULL, writes INTEGER NOT NULL,
        session TEXT NOT NULL, created INTEGER NOT NULL
      ) STRICT;
      CREATE TABLE IF NOT EXISTS tokens (
        digest TEXT PRIMARY KEY, grant_id TEXT NOT NULL REFERENCES grants (id) ON DELETE CASCADE, kind TEXT NOT NULL,
        expires INTEGER NOT NULL, used INTEGER, bound TEXT NOT NULL
      ) STRICT;
      CREATE INDEX IF NOT EXISTS tokens_grant ON tokens (grant_id);
    `);
  }

  addGrant(grant: Omit<Grant, 'id'>): string {
    const id = randomToken();
    this.#db
      .prepare('INSERT INTO grants (id, client_id, player_id, writes, session, created) VALUES (?, ?, ?, ?, ?, ?)')
      .run(id, grant.clientId, grant.playerId, grant.writes ? 1 : 0, this.#vault.seal(`session ${id}`, grant.session), this.#now());
    return id;
  }

  issue(kind: Kind, grantId: string, bound: Record<string, string> = {}): string {
    const token = randomToken();
    this.#db
      .prepare('INSERT INTO tokens (digest, grant_id, kind, expires, bound) VALUES (?, ?, ?, ?, ?)')
      .run(sha256(token), grantId, kind, this.#now() + LIFETIME[kind], JSON.stringify(bound));
    return token;
  }

  /** An unexpired token of that kind, redeemed or not. */
  find(kind: Kind, token: string): Found | undefined {
    const row = this.#db
      .prepare(
        `SELECT t.expires, t.used, t.bound, g.id, g.client_id, g.player_id, g.writes, g.session
           FROM tokens t JOIN grants g ON g.id = t.grant_id WHERE t.digest = ? AND t.kind = ? AND t.expires > ?`,
      )
      .get(sha256(token), kind, this.#now()) as Record<string, string | number | null> | undefined;
    if (!row) return undefined;
    const session = this.#vault.open<string>(`session ${row.id}`, row.session as string);
    // MCP_SECRET has changed: nothing here can be used any more.
    if (session === undefined) return undefined;
    return {
      grant: { id: row.id as string, clientId: row.client_id as string, playerId: row.player_id as number, writes: row.writes === 1, session },
      expires: row.expires as number,
      used: row.used as number | null,
      bound: JSON.parse(row.bound as string) as Record<string, string>,
    };
  }

  /** False when it had been redeemed already. */
  redeem(token: string): boolean {
    return this.#db.prepare('UPDATE tokens SET used = ? WHERE digest = ? AND used IS NULL').run(this.#now(), sha256(token)).changes === 1;
  }

  secondsSince(moment: number): number {
    return this.#now() - moment;
  }

  /** Forgets a grant and its tokens. True when it was still there. */
  drop(grantId: string): boolean {
    return this.#db.prepare('DELETE FROM grants WHERE id = ?').run(grantId).changes === 1;
  }

  /** Drops expired tokens and the grants they leave without any; returns the ORK sessions to end. */
  sweep(): string[] {
    this.#db.prepare('DELETE FROM tokens WHERE expires <= ?').run(this.#now());
    const dead = this.#db.prepare('SELECT id, session FROM grants WHERE id NOT IN (SELECT grant_id FROM tokens)').all() as { id: string; session: string }[];
    return dead.flatMap(({ id, session }) => {
      this.drop(id);
      return this.#vault.open<string>(`session ${id}`, session) ?? [];
    });
  }

  close(): void {
    this.#db.close();
  }
}
