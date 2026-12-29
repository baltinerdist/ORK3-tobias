import type { HostedConfig } from './config.ts';
import type { Vault } from './crypto.ts';

/** An app that wants to act for players. */
export interface ClientApp {
  redirectUris: string[];
  /** What it calls itself: never proof of anything. */
  name?: string;
}

/** Hosts whose client metadata documents are read. A fixed list, so nobody can point this server at an address of their choice. */
const DOCUMENT_HOSTS = new Set(['claude.ai', 'claude.com']);
const DOCUMENT_BYTES = 20_000;
const KEEP_MS = 3600_000;
const LOOPBACK = new Set(['localhost', '127.0.0.1', '[::1]']);

function loopback(uri: string): URL | undefined {
  const url = URL.canParse(uri) ? new URL(uri) : undefined;
  return url?.protocol === 'http:' && LOOPBACK.has(url.hostname) && !url.username && !url.password && !url.hash ? url : undefined;
}

/** What to call the place a sign-in returns to. */
export function destination(redirectUri: string): string {
  if (loopback(redirectUri)) return 'an app on this computer';
  const { hostname } = new URL(redirectUri);
  return ['claude.ai', 'claude.com'].includes(hostname) ? `Claude (${hostname})` : hostname;
}

export class Clients {
  readonly #config: HostedConfig;
  readonly #vault: Vault;
  readonly #documents = new Map<string, { app: ClientApp; until: number }>();

  constructor(config: HostedConfig, vault: Vault) {
    this.#config = config;
    this.#vault = vault;
  }

  /** A program on the player's own computer, or one of the addresses this server was told to trust. */
  mayReturnTo(uri: string): boolean {
    return this.#config.redirectUris.includes(uri) || loopback(uri) !== undefined;
  }

  /** The app's id is its registration, signed, so that anyone may register and nothing has to be stored. */
  register(app: ClientApp): string {
    return this.#vault.sign('client', { r: app.redirectUris, n: app.name });
  }

  async find(id: string): Promise<ClientApp | undefined> {
    if (id.startsWith('https://')) return this.#document(id);
    const found = this.#vault.verify<{ r: string[]; n?: string }>('client', id);
    return found && { redirectUris: found.r, name: found.n };
  }

  /** The registered address a request names. The port of a loopback address differs from run to run. */
  accepts(app: ClientApp, uri: string): boolean {
    if (!this.mayReturnTo(uri)) return false;
    const plain = (value: string) => {
      const url = loopback(value);
      if (url) url.port = '';
      return url ? url.href : value;
    };
    return app.redirectUris.some((known) => plain(known) === plain(uri));
  }

  async #document(id: string): Promise<ClientApp | undefined> {
    const url = URL.canParse(id) ? new URL(id) : undefined;
    if (!url || url.href !== id || !DOCUMENT_HOSTS.has(url.host) || url.username || url.password || url.hash || url.pathname === '/') return undefined;
    const kept = this.#documents.get(id);
    if (kept && kept.until > Date.now()) return kept.app;
    try {
      const response = await fetch(id, { redirect: 'error', headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(5000) });
      const text = response.ok ? await response.text() : '';
      if (!text || text.length > DOCUMENT_BYTES) return undefined;
      const { client_id, redirect_uris, client_name } = JSON.parse(text) as Record<string, unknown>;
      if (client_id !== id || !Array.isArray(redirect_uris)) return undefined;
      const app = { redirectUris: redirect_uris.filter((uri) => typeof uri === 'string'), name: typeof client_name === 'string' ? client_name : undefined };
      if (this.#documents.size > 100) this.#documents.clear();
      this.#documents.set(id, { app, until: Date.now() + KEEP_MS });
      return app;
    } catch {
      return undefined;
    }
  }
}
