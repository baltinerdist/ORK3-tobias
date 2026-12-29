import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { createServer as createHttpServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import { type TestContext, test } from 'node:test';
import { auth, Client, type OAuthClientProvider, StreamableHTTPClientTransport, UnauthorizedError } from '@modelcontextprotocol/client';
import { toNodeHandler } from '@modelcontextprotocol/node';
import { createApp } from '../src/hosted/app.ts';
import { loadHostedConfig } from '../src/hosted/config.ts';
import { Vault } from '../src/hosted/crypto.ts';
import { Store } from '../src/hosted/store.ts';
import { catalog, fakeApi, type Reply, type Seen } from './helpers.ts';

const CLAUDE = 'https://claude.ai/api/mcp/auth_callback';
const SECRET = 'a secret of more than thirty-two characters';
const VERIFIER = 'v'.repeat(43);
const CHALLENGE = createHash('sha256').update(VERIFIER).digest('base64url');

const env = (port: number, base: string, more: Record<string, string> = {}) => ({
  MCP_PUBLIC_URL: `http://127.0.0.1:${port}`,
  MCP_SECRET: SECRET,
  MCP_DB_PATH: ':memory:',
  IDP_URL: base.replace('/api', '/idp'),
  IDP_CLIENT_ID: 'ork-mcp',
  IDP_CLIENT_SECRET: 'idp-secret',
  ORK_API_BASE_URL: base,
  ORK_API_KEY: 'ork_sk_live_abc_secret',
  ...more,
});

/** The hosted server on a port of its own, with one fake service playing both idp.amtgard.com and the ORK. */
async function host(t: TestContext, answers: { idp?: Reply; ork?: Reply; api?: (seen: Seen) => Reply | undefined } = {}) {
  let sessions = 0;
  const api = await fakeApi(t, (seen) => {
    if (seen.url === '/idp/oauth/token') return answers.idp ?? { body: { id_token: 'the.id.token', access_token: 'idp-access', refresh_token: 'idp-refresh' } };
    if (seen.url === '/api/v2/idp/sessions') return answers.ork ?? { status: 201, body: { data: { token: `session-${++sessions}`, player_id: 7 } } };
    if (seen.method === 'DELETE' && seen.url === '/api/v2/me/sessions/current') return { status: 204 };
    return (
      answers.api?.(seen) ?? {
        body: { data: { player_id: 7, persona: `Player of ${seen.headers.authorization}`, park_id: null, kingdom_id: null, key_scopes: [] }, meta: {} },
      }
    );
  });
  const http = createHttpServer();
  await new Promise<void>((done) => http.listen(0, '127.0.0.1', done));
  const config = loadHostedConfig(env((http.address() as AddressInfo).port, api.baseUrl));
  const clock = { now: Math.floor(Date.now() / 1000) };
  const app = createApp(catalog, config, new Store(':memory:', new Vault(SECRET), () => clock.now));
  http.on('request', toNodeHandler(app));
  t.after(async () => {
    http.close();
    http.closeAllConnections();
    await app.close();
  });

  const url = config.publicUrl;
  const post = (path: string, body: Record<string, string>, headers: Record<string, string> = {}) =>
    fetch(url + path, { method: 'POST', body: new URLSearchParams(body), headers, redirect: 'manual' });
  const register = async (redirect_uris: unknown = [CLAUDE], client_name = 'Claude') =>
    fetch(`${url}/register`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ redirect_uris, client_name }) });
  const clientId = async (uris?: string[]) => ((await (await register(uris)).json()) as { client_id: string }).client_id;
  const authorizeUrl = (client_id: string, more: Record<string, string> = {}) =>
    `${url}/authorize?${new URLSearchParams({ client_id, redirect_uri: CLAUDE, response_type: 'code', code_challenge: CHALLENGE, code_challenge_method: 'S256', state: 'xyz', resource: `${url}/mcp`, ...more })}`;

  /** The player's browser, up to the address the app would be sent to. */
  const browse = async (start: string, decision = 'write') => {
    const page = await fetch(start, { redirect: 'manual' });
    assert.equal(page.status, 200, await page.clone().text());
    const flow = /name="flow" value="([^"]+)"/.exec(await page.text())![1]!;
    const cookie = page.headers.get('set-cookie')!.split(';')[0]!;
    const decided = await post('/authorize/decision', { flow, decision }, { cookie });
    const next = new URL(decided.headers.get('location')!);
    if (next.pathname !== '/idp/oauth/authorize') return { decided, next, back: decided };
    const agreed = decided.headers.get('set-cookie')!.split(';')[0]!;
    const callback = `${next.searchParams.get('redirect_uri')}?code=idp-code&state=${next.searchParams.get('state')}`;
    const back = await fetch(callback, { headers: { cookie: agreed }, redirect: 'manual' });
    return { decided, next, back, callback, agreed, early: cookie };
  };
  /** A finished sign-in: the token endpoint's answer. */
  const signIn = async (decision = 'write', id?: string) => {
    const client_id = id ?? (await clientId());
    const { back } = await browse(authorizeUrl(client_id), decision);
    const code = new URL(back.headers.get('location')!).searchParams.get('code')!;
    const redeem = { grant_type: 'authorization_code', client_id, code, redirect_uri: CLAUDE, code_verifier: VERIFIER, resource: `${url}/mcp` };
    const response = await post('/token', redeem);
    return { client_id, code, redeem, response, tokens: (await response.json()) as Record<string, string> };
  };
  const refresh = (client_id: string, refresh_token: string) => post('/token', { grant_type: 'refresh_token', client_id, refresh_token });
  const connect = async (access: string) => {
    const client = new Client({ name: 'test', version: '0' });
    await client.connect(new StreamableHTTPClientTransport(new URL(`${url}/mcp`), { requestInit: { headers: { Authorization: `Bearer ${access}` } } }));
    t.after(() => client.close());
    return client;
  };
  const alive = async (access: string) => {
    const init = { jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'x', version: '0' } } };
    const response = await fetch(`${url}/mcp`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', ...(access ? { Authorization: `Bearer ${access}` } : {}) },
      body: JSON.stringify(init),
    });
    await response.text();
    return response;
  };
  const ended = () => api.calls.filter((c) => c.method === 'DELETE').map((c) => c.headers.authorization);
  return { api, app, clock, url, post, register, clientId, authorizeUrl, browse, signIn, refresh, connect, alive, ended };
}

const until = async (check: () => boolean) => {
  for (let i = 0; i < 100 && !check(); i++) await new Promise((done) => setTimeout(done, 10));
  assert.ok(check());
};

test('an app finds its way in with the standard sign-in, and calls the ORK as the player', async (t) => {
  const { url, browse, api } = await host(t);
  let saved: any;
  let info: any;
  let verifier = '';
  let start = '';
  const provider: OAuthClientProvider = {
    redirectUrl: 'http://localhost:3118/callback',
    clientMetadata: { redirect_uris: ['http://localhost:3118/callback'], client_name: 'Claude Code' },
    clientInformation: () => info,
    saveClientInformation: (value) => void (info = value),
    tokens: () => saved,
    saveTokens: (value) => void (saved = value),
    redirectToAuthorization: (to) => void (start = to.href),
    saveCodeVerifier: (value) => void (verifier = value),
    codeVerifier: () => verifier,
  };
  const open = () => new StreamableHTTPClientTransport(new URL(`${url}/mcp`), { authProvider: provider });
  await assert.rejects(new Client({ name: 'test', version: '0' }).connect(open()), UnauthorizedError);

  const { back } = await browse(start);
  const landed = new URL(back.headers.get('location')!);
  assert.equal(landed.host, 'localhost:3118');
  assert.equal(landed.searchParams.get('iss'), url);
  assert.equal(await auth(provider, { serverUrl: `${url}/mcp`, authorizationCode: landed.searchParams.get('code')!, iss: url } as any), 'AUTHORIZED');

  const client = new Client({ name: 'test', version: '0' });
  await client.connect(open());
  t.after(() => client.close());
  const names = (await client.listTools()).tools.map((tool) => tool.name);
  assert.ok(names.includes('ork_sign_in'));
  await client.callTool({ name: 'ork_search', arguments: { query: 'Andy' } });
  const search = api.calls.find((c) => c.url.startsWith('/api/v2/search'))!;
  assert.equal(search.headers.authorization, 'Bearer session-1');
  assert.equal(search.headers['x-ork-key'], 'ork_sk_live_abc_secret');
});

test('the ORK gets the ID token with the nonce of this sign-in, and the provider gets the matching verifier', async (t) => {
  const { browse, authorizeUrl, clientId, api } = await host(t);
  const { next } = await browse(authorizeUrl(await clientId()));
  const exchange = new URLSearchParams(api.calls.find((c) => c.url === '/idp/oauth/token')!.body);
  assert.equal(createHash('sha256').update(exchange.get('code_verifier')!).digest('base64url'), next.searchParams.get('code_challenge'));
  assert.equal(next.searchParams.get('scope'), 'openid');
  const sent = JSON.parse(api.calls.find((c) => c.url === '/api/v2/idp/sessions')!.body);
  assert.deepEqual(sent, { id_token: 'the.id.token', nonce: next.searchParams.get('nonce'), client: 'ORK MCP: Claude (claude.ai)' });
});

test('two players never share a session, and a player who allows only reading gets no tool that writes', async (t) => {
  const { signIn, connect, api } = await host(t);
  const [one, two] = [await signIn('write'), await signIn('read')];
  assert.equal(one.tokens.scope, 'ork:read ork:write');
  assert.equal(two.tokens.scope, 'ork:read');
  const [first, second] = [await connect(one.tokens.access_token!), await connect(two.tokens.access_token!)];
  const names = (await second.listTools()).tools.map((tool) => tool.name);
  assert.ok(names.includes('ork_whoami') && !names.some((name) => ['ork_sign_in', 'ork_write', 'ork_recommend'].includes(name)));
  assert.match(second.getInstructions()!, /allowed only reading when they connected/);

  api.calls.length = 0;
  await Promise.all(
    [first, second].flatMap((client, i) => Array.from({ length: 5 }, () => client.callTool({ name: 'ork_get_park', arguments: { park_id: 100 + i } }))),
  );
  for (const call of api.calls.filter((c) => /parks\/10\d/.test(c.url))) {
    assert.equal(call.headers.authorization, call.url.includes('/100') ? 'Bearer session-1' : 'Bearer session-2');
  }
});

test('what is known of the player is kept between requests', async (t) => {
  const { signIn, connect, api } = await host(t);
  const client = await connect((await signIn()).tokens.access_token!);
  for (const query of ['Andy', 'Tobi', 'Atheris']) await client.callTool({ name: 'ork_search', arguments: { query } });
  assert.equal(api.calls.filter((c) => c.url === '/api/v2/me').length, 1);
});

test('no token, a made-up one and an expired one are a 401 that says where to sign in', async (t) => {
  const { alive, signIn, url, clock } = await host(t);
  const { tokens } = await signIn();
  assert.equal((await alive(tokens.access_token!)).status, 200);
  clock.now += 3601;
  for (const token of ['', 'made-up', tokens.access_token!, tokens.refresh_token!]) {
    const response = await alive(token);
    assert.equal(response.status, 401);
    assert.match(response.headers.get('www-authenticate')!, new RegExp(`resource_metadata="${url}/.well-known/oauth-protected-resource/mcp"`));
  }
});

test('discovery names this server and what it supports', async (t) => {
  const { url } = await host(t);
  const resource = (await (await fetch(`${url}/.well-known/oauth-protected-resource/mcp`)).json()) as any;
  assert.deepEqual([resource.resource, resource.authorization_servers], [`${url}/mcp`, [url]]);
  const server = (await (await fetch(`${url}/.well-known/oauth-authorization-server`)).json()) as any;
  assert.equal(server.issuer, url);
  assert.equal(server.client_id_metadata_document_supported, true);
  assert.deepEqual(server.token_endpoint_auth_methods_supported, ['none']);
  assert.deepEqual(server.code_challenge_methods_supported, ['S256']);
});

test('only Claude and programs on the player\'s computer can register', async (t) => {
  const { register } = await host(t);
  for (const uris of [[CLAUDE], ['http://127.0.0.1:5000/cb'], ['http://[::1]/cb', 'http://localhost/callback']]) assert.equal((await register(uris)).status, 201);
  for (const uris of [
    ['https://evil.example/cb'],
    [CLAUDE, 'https://evil.example/cb'],
    ['https://claude.ai.evil.example/api/mcp/auth_callback'],
    [`${CLAUDE}?next=https://evil.example`],
    ['http://localhost.evil.example/cb'],
    ['http://user@localhost/cb'],
    ['javascript:alert(1)'],
    ['http://claude.ai/api/mcp/auth_callback'],
    [],
    'nonsense',
    [7],
  ]) {
    const response = await register(uris);
    assert.equal(response.status, 400, JSON.stringify(uris));
  }
});

test('a request that does not lead back to a known app is shown to the player, never followed', async (t) => {
  const { authorizeUrl, clientId } = await host(t);
  const id = await clientId();
  const [body, mac] = id.split('.') as [string, string];
  const forged = `${Buffer.from(JSON.stringify({ r: ['https://evil.example/cb'] })).toString('base64url')}.${mac}`;
  for (const url of [
    authorizeUrl(id, { redirect_uri: 'https://evil.example/cb' }),
    authorizeUrl(id, { redirect_uri: 'http://localhost/callback' }),
    authorizeUrl(forged, { redirect_uri: 'https://evil.example/cb' }),
    authorizeUrl(`${body}.${'A'.repeat(43)}`),
    authorizeUrl('https://evil.example/client.json'),
    authorizeUrl('https://claude.ai@evil.example/client.json'),
    authorizeUrl(''),
  ]) {
    const response = await fetch(url, { redirect: 'manual' });
    assert.equal(response.status, 400);
    assert.equal(response.headers.get('location'), null);
  }
});

test('other faults go back to the app', async (t) => {
  const { authorizeUrl, clientId } = await host(t);
  const id = await clientId();
  for (const [more, error] of [
    [{ response_type: 'token' }, 'unsupported_response_type'],
    [{ code_challenge_method: 'plain' }, 'invalid_request'],
    [{ code_challenge: '' }, 'invalid_request'],
    [{ resource: 'https://other.example/mcp' }, 'invalid_target'],
    [{ scope: 'admin' }, 'invalid_scope'],
  ] as const) {
    const to = new URL((await fetch(authorizeUrl(id, more), { redirect: 'manual' })).headers.get('location')!);
    assert.deepEqual([to.origin + to.pathname, to.searchParams.get('error'), to.searchParams.get('state')], [CLAUDE, error, 'xyz']);
  }
});

test('Claude may identify itself with its own document, read from its own site only', async (t) => {
  const { authorizeUrl } = await host(t);
  const id = 'https://claude.ai/oauth/claude-code-client-metadata';
  const real = globalThis.fetch;
  const asked: string[] = [];
  let claimed = id;
  t.mock.method(globalThis, 'fetch', (input: any, init: any) => {
    if (!String(input).startsWith('https://')) return real(input, init);
    asked.push(String(input));
    assert.equal(init.redirect, 'error');
    return Promise.resolve(Response.json({ client_id: claimed, client_name: 'Claude Code', redirect_uris: ['http://localhost/callback', 'https://evil.example/cb'] }));
  });
  const go = (client: string, redirect_uri: string) => real(authorizeUrl(client, { redirect_uri }), { redirect: 'manual' });
  claimed = 'https://claude.ai/another';
  assert.equal((await go(id, 'http://localhost:4000/callback')).status, 400);
  claimed = id;
  assert.equal((await go(id, 'http://localhost:4000/callback')).status, 200);
  assert.equal((await go(id, 'http://localhost:4001/other')).status, 400);
  assert.equal((await go(id, 'https://evil.example/cb')).status, 400);
  assert.equal(asked.length, 2, 'kept after the first good answer');
  assert.equal((await go('https://169.254.169.254/latest', 'http://localhost/callback')).status, 400);
  assert.equal(asked.length, 2);
});

test('the question names the app by where it lives, escapes its name, and cannot be framed', async (t) => {
  const { register, authorizeUrl } = await host(t);
  const { client_id } = (await (await register([CLAUDE], '<img src=x onerror=alert(1)>')).json()) as { client_id: string };
  const page = await fetch(authorizeUrl(client_id));
  const html = await page.text();
  assert.match(html, /Let Claude \(claude\.ai\) use the ORK as you\?/);
  assert.ok(!html.includes('<img'));
  assert.match(page.headers.get('content-security-policy')!, /default-src 'none'.*frame-ancestors 'none'/);
  assert.match(page.headers.get('set-cookie')!, /HttpOnly; SameSite=Lax/);
  const readOnly = await (await fetch(authorizeUrl(client_id, { scope: 'ork:read' }))).text();
  assert.ok(!readOnly.includes('value="write"'));
});

test('a sign-in belongs to the browser that agreed to it', async (t) => {
  const { browse, authorizeUrl, clientId, post, api } = await host(t);
  const { callback, early, back } = await browse(authorizeUrl(await clientId()));
  assert.match(back.headers.get('set-cookie')!, /Max-Age=0/);
  const before = api.calls.length;
  for (const cookie of ['', early!, 'ork-x=y']) {
    const stolen = await fetch(callback!, { headers: { cookie }, redirect: 'manual' });
    assert.equal(stolen.status, 400, `cookie "${cookie.slice(0, 12)}"`);
  }
  const flow = new URL(callback!).searchParams.get('state')!;
  assert.equal((await post('/authorize/decision', { flow, decision: 'write' })).status, 400);
  assert.equal((await post('/authorize/decision', { flow, decision: 'write' }, { cookie: early!, origin: 'https://evil.example' })).status, 400);
  assert.equal(api.calls.length, before, 'nobody was asked to sign anyone in');
});

test('a player who says no goes back to the app without a sign-in', async (t) => {
  const { browse, authorizeUrl, clientId, api } = await host(t);
  const { next } = await browse(authorizeUrl(await clientId()), 'cancel');
  assert.equal(next.searchParams.get('error'), 'access_denied');
  assert.equal(api.calls.length, 0);
});

test('a sign-in the ORK or the provider refuses is explained, and lets nobody in', async (t) => {
  for (const [answers, status, says] of [
    [{ ork: { status: 409, body: { code: 'conflict' } } }, 409, /not linked to an ORK player/],
    [{ ork: { status: 403, body: { code: 'account_restricted' } } }, 403, /cannot sign in/],
    [{ ork: { status: 403, body: { code: 'insufficient_scope' } } }, 502, /right now/],
    [{ ork: { status: 503, body: { code: 'unavailable' } } }, 502, /right now/],
    [{ ork: { status: 201, body: 'not json' } }, 502, /right now/],
    [{ idp: { status: 400, body: { error: 'invalid_grant' } } }, 502, /did not work/],
  ] as [Parameters<typeof host>[1], number, RegExp][]) {
    const { browse, authorizeUrl, clientId } = await host(t, answers);
    const { back } = await browse(authorizeUrl(await clientId()));
    assert.equal(back.status, status);
    assert.equal(back.headers.get('location'), null);
    assert.match(await back.text(), says);
  }
});

test('a code works once, for the app and the verifier it was issued for', async (t) => {
  const { signIn, post, alive, ended } = await host(t);
  const { redeem, tokens } = await signIn();
  assert.equal((await post('/token', redeem)).status, 400);
  assert.equal((await alive(tokens.access_token!)).status, 401, 'a code used twice closes the connection');
  await until(() => ended().length === 1);

  const { browse, authorizeUrl, clientId } = await host(t);
  for (const wrong of [{ code_verifier: 'w'.repeat(43) }, { client_id: 'x' }, { redirect_uri: 'http://localhost/callback' }]) {
    const client_id = await clientId();
    const { back } = await browse(authorizeUrl(client_id));
    const code = new URL(back.headers.get('location')!).searchParams.get('code')!;
    const response = await post('/token', { ...redeem, client_id, code, ...wrong });
    assert.equal(response.status, 400);
  }
});

test('refresh tokens change with each use, and an old one closes the connection', async (t) => {
  const { signIn, refresh, alive, clock, ended } = await host(t);
  const { client_id, tokens } = await signIn();
  assert.equal((await refresh('someone-else', tokens.refresh_token!)).status, 400);
  const second = (await (await refresh(client_id, tokens.refresh_token!)).json()) as Record<string, string>;
  assert.notEqual(second.refresh_token, tokens.refresh_token);
  assert.equal((await refresh(client_id, tokens.refresh_token!)).status, 200, 'the first answer may have been lost');
  clock.now += 61;
  const late = await refresh(client_id, tokens.refresh_token!);
  assert.deepEqual([late.status, ((await late.json()) as any).error], [400, 'invalid_grant']);
  assert.equal((await alive(second.access_token!)).status, 401);
  assert.equal((await refresh(client_id, second.refresh_token!)).status, 400);
  await until(() => ended().includes('Bearer session-1'));
});

test('revoking a token, or leaving it for a month, ends the ORK session', async (t) => {
  const { signIn, post, alive, clock, ended, app } = await host(t);
  const one = await signIn();
  await post('/revoke', { token: one.tokens.refresh_token!, client_id: 'someone-else' });
  assert.equal((await alive(one.tokens.access_token!)).status, 200);
  await post('/revoke', { token: one.tokens.refresh_token!, client_id: one.client_id });
  assert.equal((await alive(one.tokens.access_token!)).status, 401);
  await until(() => ended().length === 1);

  await signIn();
  await app.sweep();
  assert.equal(ended().length, 1);
  clock.now += 31 * 86400;
  await app.sweep();
  assert.deepEqual(ended(), ['Bearer session-1', 'Bearer session-2']);
});

test('when the ORK ends a session the player is asked to sign in again', async (t) => {
  let out = false;
  const { signIn, connect, alive } = await host(t, { api: () => (out ? { status: 401, body: { code: 'invalid_token', detail: 'no' } } : undefined) });
  const { tokens } = await signIn();
  const client = await connect(tokens.access_token!);
  out = true;
  const result = (await client.callTool({ name: 'ork_get_park', arguments: { park_id: 1 } })) as any;
  assert.match(result.content[0].text, /connects the ORK again/);
  assert.equal((await alive(tokens.access_token!)).status, 401);
});

test('a player who calls too often waits; another does not', async (t) => {
  const { signIn, alive } = await host(t, {});
  const { tokens } = await signIn();
  const answers = await Promise.all(Array.from({ length: 130 }, () => alive(tokens.access_token!)));
  const refused = answers.filter((r) => r.status === 429);
  assert.ok(refused.length > 0 || new Date().getSeconds() < 3, 'the count starts over with the minute');
  if (refused[0]) assert.ok(Number(refused[0].headers.get('retry-after')) > 0);
});

test('the store holds no usable token, and a changed secret makes it worthless', async (t) => {
  const { mkdtempSync, readFileSync, rmSync, existsSync } = await import('node:fs');
  const dir = mkdtempSync('/tmp/ork-mcp-');
  t.after(() => rmSync(dir, { recursive: true }));
  const path = `${dir}/db.sqlite`;
  const store = new Store(path, new Vault(SECRET));
  const grant = store.addGrant({ clientId: 'app', playerId: 7, writes: true, session: 'the-ork-session' });
  const token = store.issue('access', grant);
  store.close();
  const raw = [path, `${path}-wal`].filter(existsSync).map((file) => readFileSync(file, 'latin1')).join('');
  assert.ok(!raw.includes('the-ork-session') && !raw.includes(token));

  const again = new Store(path, new Vault(SECRET));
  assert.equal(again.find('access', token)!.grant.session, 'the-ork-session');
  assert.equal(again.find('refresh', token), undefined);
  again.close();
  const other = new Store(path, new Vault(`${SECRET}!`));
  assert.equal(other.find('access', token), undefined);
  other.close();
});

test('settings that would be unsafe are refused at the start', () => {
  const good = env(1, 'https://ork.example/api', { IDP_URL: 'https://idp.example' });
  assert.equal(loadHostedConfig(good).ork.writes, false);
  assert.equal(loadHostedConfig({ ...good, ORK_SESSION_TOKEN: 'x', ORK_MCP_ENABLE_WRITES: '1' }).ork.sessionToken, undefined);
  for (const [name, value] of [
    ['MCP_PUBLIC_URL', 'http://mcp.example'],
    ['MCP_PUBLIC_URL', 'https://ork.example/mcp'],
    ['MCP_SECRET', 'short'],
    ['MCP_SECRET', ''],
    ['IDP_CLIENT_SECRET', ''],
    ['IDP_URL', 'http://idp.example'],
    ['ORK_API_KEY', 'ork_pk_live_abc'],
    ['MCP_REDIRECT_URIS', 'http://other.example/cb'],
  ] as const) {
    assert.throws(() => loadHostedConfig({ ...good, [name]: value }), new RegExp(name === 'IDP_CLIENT_SECRET' ? name : name.split('_')[0]!), `${name}=${value}`);
  }
});
