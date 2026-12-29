import { createMcpHandler, getOAuthProtectedResourceMetadataUrl, oauthMetadataResponse, originValidationResponse, requireBearerAuth } from '@modelcontextprotocol/server';
import type { Catalog } from '../catalog.ts';
import { OrkClient } from '../client.ts';
import type { Config } from '../config.ts';
import { Identity } from '../identity.ts';
import { createServer } from '../server.ts';
import type { HostedConfig } from './config.ts';
import { Vault } from './crypto.ts';
import { Limits } from './limits.ts';
import { json, OAuth, READ_SCOPE, WRITE_SCOPE } from './oauth.ts';
import { message } from './pages.ts';
import { type Grant, Store } from './store.ts';

const PLAYERS_KEPT = 500;

/** The whole server as a function from request to answer. */
export function createApp(catalog: Catalog, config: HostedConfig, store = new Store(config.dbPath, new Vault(config.secret))) {
  const oauth = new OAuth(config, store, new Vault(config.secret));
  const limits = new Limits();
  const mcpUrl = new URL(config.mcpUrl);
  const discovery = {
    oauthMetadata: oauth.metadata,
    resourceServerUrl: mcpUrl,
    scopesSupported: [READ_SCOPE, WRITE_SCOPE],
    resourceName: 'Amtgard ORK',
  };
  const gate = requireBearerAuth({ verifier: oauth, resourceMetadataUrl: getOAuthProtectedResourceMetadataUrl(mcpUrl), expectedResource: mcpUrl });

  // Each request gets a server of its own; what is known of the player is kept between them.
  const players = new Map<string, { config: Config; identity: Identity }>();
  const playerOf = (grant: Grant) => {
    const known = players.get(grant.id);
    if (known) return known;
    const own: Config = {
      ...config.ork,
      sessionToken: grant.session,
      writes: grant.writes,
      onSignedOut: () => {
        players.delete(grant.id);
        oauth.end(grant);
      },
    };
    const player = { config: own, identity: new Identity({ catalog, client: new OrkClient(own), config: own }) };
    if (players.size >= PLAYERS_KEPT) players.delete(players.keys().next().value!);
    players.set(grant.id, player);
    return player;
  };
  const mcp = createMcpHandler(
    ({ authInfo }) => {
      const player = playerOf(authInfo!.extra!.grant as Grant);
      return createServer(catalog, player.config, player.identity);
    },
    { onerror: (error) => console.error(`mcp: ${error.message}`) },
  );

  const serveMcp = async (request: Request): Promise<Response> => {
    const foreign = originValidationResponse(request, [mcpUrl.hostname, 'claude.ai', 'claude.com']);
    if (foreign) return foreign;
    const auth = await gate(request);
    if (auth instanceof Response) return auth;
    const wait = limits.hit(`player ${(auth.extra!.grant as Grant).playerId}`, 120);
    if (wait) return tooMany(wait);
    return mcp.fetch(request, { authInfo: auth });
  };

  const fetch = async (request: Request): Promise<Response> => {
    const { pathname, searchParams } = new URL(request.url);
    if (pathname === '/mcp') return serveMcp(request);
    if (pathname === '/healthz') return json({ ok: true });
    const document = oauthMetadataResponse(request, discovery);
    if (document) return document;

    // nginx sets the address; without it everyone shares one count. Apps call from few addresses, on behalf of many.
    const from = request.headers.get('x-real-ip') ?? '';
    const [perMinute, kind] = ['/token', '/revoke', '/register'].includes(pathname) ? [600, 'app'] : [60, 'browser'];
    const wait = limits.hit(`${kind} ${from}`, perMinute);
    if (wait) return tooMany(wait);

    switch (`${request.method} ${pathname}`) {
      case 'GET /authorize':
        return oauth.authorize(searchParams);
      case 'POST /authorize/decision':
        return oauth.decide(await form(request), request);
      case 'GET /callback':
        return oauth.callback(searchParams, request);
      case 'POST /register':
        return oauth.register(request);
      case 'POST /token':
        return oauth.token(await form(request));
      case 'POST /revoke':
        return oauth.revoke(await form(request));
      case 'GET /':
        return message('Amtgard ORK for AI assistants', `Add ${config.mcpUrl} as a connector in your app, then sign in with your Amtgard account.`, 200);
      default:
        return json({ error: 'not_found' }, 404);
    }
  };

  return {
    fetch,
    sweep: () => oauth.sweep(),
    close: async () => {
      await mcp.close();
      store.close();
    },
  };
}

const form = async (request: Request) => new URLSearchParams(await request.text());
const tooMany = (seconds: number) => json({ error: 'too_many_requests' }, 429, { 'Retry-After': String(seconds) });
