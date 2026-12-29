import assert from 'node:assert/strict';
import { test } from 'node:test';
import { catalog, connect, fakeApi, KEY, type Reply } from './helpers.ts';

const problem = (status: number, code: string, extra = {}) => ({ status, body: { status, code, title: code, request_id: 'R1', ...extra } });

test('sends the key, the client label and the query', async (t) => {
  const api = await fakeApi(t, () => ({ body: { data: [], meta: { next_cursor: null }, links: { self: '/x' } } }));
  const { call } = await connect(t, { ORK_API_BASE_URL: api.baseUrl, ORK_API_KEY: KEY, ORK_SESSION_TOKEN: 'tok' });
  const result = await call('ork_search', { query: 'Sir & Co', kind: 'player', kingdom_id: 3 });
  assert.deepEqual(JSON.parse(result.text), { data: [], meta: { next_cursor: null } });
  const [seen] = api.calls;
  assert.equal(seen!.url, '/api/v2/search?q=Sir+%26+Co&focus=player&kingdom_id=3');
  assert.equal(seen!.headers['x-ork-key'], KEY);
  assert.equal(seen!.headers.authorization, 'Bearer tok');
  assert.match(String(seen!.headers['x-ork-client']), /^ORK-MCP\//);
});

test('a refused part of a combined answer does not lose the others, but a refused first part is an error', async (t) => {
  const api = await fakeApi(t, ({ url }) => {
    if (url.endsWith('/players/404')) return problem(404, 'not_found');
    if (url.endsWith('/attendance')) return problem(403, 'insufficient_scope', { detail: "lacks 'attendance:read'" });
    return { body: { data: { url } } };
  });
  const { call } = await connect(t, { ORK_API_BASE_URL: api.baseUrl, ORK_API_KEY: KEY });
  const partial = await call('ork_get_player', { player_id: 7, include: ['attendance', 'classes'] });
  assert.equal(partial.isError, false);
  assert.match(partial.text, /attendance: not available[\s\S]*attendance:read[\s\S]*## classes \(listPlayerClasses\)/);
  assert.equal((await call('ork_get_player', { player_id: 404 })).isError, true);
});

test('the tools for one thing name real operations and parameters', async (t) => {
  const api = await fakeApi(t, ({ url }) => ({ body: { data: url.endsWith('/me') ? { player_id: 1, key_scopes: [] } : [] } }));
  const { call } = await connect(t, { ORK_API_BASE_URL: api.baseUrl, ORK_API_KEY: KEY });
  for (const [name, args] of Object.entries({
    ork_get_player: { player_id: 1, include: ['awards', 'classes', 'attendance', 'ladders', 'milestones'] },
    ork_get_kingdom: { kingdom_id: 1 },
    ork_get_park: { park_id: 1 },
    ork_get_event: { event_id: 1 },
    ork_list_events: { from: '2027-01-01', to: '2027-02-01', kingdom_id: 1, park_id: 1 },
    ork_whoami: {},
  })) {
    const result = await call(name, args);
    assert.equal(result.isError, false, `${name}: ${result.text}`);
    assert.doesNotMatch(result.text, /not available/, name);
  }
});

test('without the switch there is no write tool, and ork_read will not write', async (t) => {
  const api = await fakeApi(t, () => ({ body: {} }));
  const { client, call } = await connect(t, { ORK_API_BASE_URL: api.baseUrl, ORK_API_KEY: KEY });
  assert.ok(!(await client.listTools()).tools.some((tool) => tool.name === 'ork_write'));
  assert.equal((await call('ork_read', { operation_id: 'deletePlayerNotes', params: { player_id: 1 } })).isError, true);
  assert.equal(api.calls.length, 0);
});

test('writes carry an idempotency key and report it, also when no answer comes back', async (t) => {
  const api = await fakeApi(t, () => ({ status: 201, body: { data: { ok: true } } }));
  const env = { ORK_API_KEY: KEY, ORK_MCP_ENABLE_WRITES: '1' };
  const { client, call } = await connect(t, { ...env, ORK_API_BASE_URL: api.baseUrl });
  const tool = (await client.listTools()).tools.find((x) => x.name === 'ork_write');
  assert.equal(tool?.annotations?.destructiveHint, true);

  const args = { operation_id: 'createRecommendation', body: { player_id: 1 } };
  const done = await call('ork_write', args);
  const sent = String(api.calls[0]!.headers['idempotency-key']);
  assert.match(done.text, new RegExp(`idempotency_key: ${sent}$`));
  assert.equal(api.calls[0]!.body, '{"player_id":1}');
  await call('ork_write', { ...args, idempotency_key: sent });
  assert.equal(api.calls[1]!.headers['idempotency-key'], sent);

  const gone = await connect(t, { ...env, ORK_API_BASE_URL: 'http://127.0.0.1:1/api' });
  assert.match((await gone.call('ork_write', args)).text, /may have been saved.*idempotency_key [0-9a-f-]{36}/);
});

test('blocked operations are refused even with writes on', async (t) => {
  const api = await fakeApi(t, () => ({ body: {} }));
  const { call } = await connect(t, { ORK_API_BASE_URL: api.baseUrl, ORK_API_KEY: KEY, ORK_MCP_ENABLE_WRITES: '1' });
  for (const op of catalog.operations.values()) {
    if (!op.blocked) continue;
    const params = Object.fromEntries(op.params.filter((p) => p.required && p.in !== 'header').map((p) => [p.name, 1]));
    const result = await call(op.readOnly ? 'ork_read' : 'ork_write', { operation_id: op.id, params });
    assert.match(result.text, /not available through this server/, op.id);
  }
  assert.equal(api.calls.length, 0);
});

test('a write that needs an etag is not sent without one', async (t) => {
  const api = await fakeApi(t, () => ({ body: {} }));
  const { call } = await connect(t, { ORK_API_BASE_URL: api.baseUrl, ORK_API_KEY: KEY, ORK_MCP_ENABLE_WRITES: '1' });
  const args = { operation_id: 'deleteCourtLine', params: { court_id: 1, line_id: 2 } };
  assert.match((await call('ork_write', args)).text, /etag/);
  assert.equal(api.calls.length, 0);
  await call('ork_write', { ...args, if_match: '"v1"' });
  assert.equal(api.calls[0]!.headers['if-match'], '"v1"');
});

test('path values cannot reach another operation, and unknown parameters are refused', async (t) => {
  const api = await fakeApi(t, () => ({ body: { data: [] } }));
  const { call } = await connect(t, { ORK_API_BASE_URL: api.baseUrl, ORK_API_KEY: KEY });
  const read = (operation_id: string, params: object) => call('ork_read', { operation_id, params });
  for (const bad of ['..', '1/notes', '1?x=1', '']) assert.equal((await read('getPlayer', { player_id: bad })).isError, true, bad);
  assert.equal((await read('getAttendanceLinkByToken', { link_token: '..' })).isError, true);
  assert.match((await read('listParks', { kingdom: 3 })).text, /no parameter kingdom\. It takes: .*kingdom_id/);
  assert.match((await read('listCalendar', { from: '2027-01-01' })).text, /needs to/);
  assert.equal(api.calls.length, 0);
  await read('getAttendanceLinkByToken', { link_token: 'a/../b' });
  assert.equal(api.calls[0]!.url, '/api/v2/attendance-links/by-token/a%2F..%2Fb');
});

test('a list too long to fit is cut between rows and can be finished without losing any', async (t) => {
  const rows = Array.from({ length: 100 }, (_, i) => ({ id: i, pad: 'x'.repeat(100) }));
  const api = await fakeApi(t, () => ({ body: { data: rows, meta: { next_cursor: 'NEXT' } } }));
  const { call } = await connect(t, { ORK_API_BASE_URL: api.baseUrl, ORK_MCP_MAX_CHARS: '5000' });
  const seen: number[] = [];
  let skip = 0;
  for (let page = 0; page < 10; page++) {
    const { text } = await call('ork_read', { operation_id: 'listEvents', skip_rows: skip });
    assert.ok(text.length <= 5000);
    const answer = JSON.parse(text);
    seen.push(...answer.data.map((row: { id: number }) => row.id));
    if (!answer.cut) {
      assert.equal(answer.meta.next_cursor, 'NEXT');
      break;
    }
    assert.equal(answer.meta.next_cursor, undefined);
    skip = Number(/skip_rows (\d+)/.exec(answer.cut)![1]);
  }
  assert.deepEqual(seen, rows.map((row) => row.id));
});

test('redirects are not followed, and a page that is not the API is named as such', async (t) => {
  const other = await fakeApi(t, () => ({ body: { data: 'stolen' } }));
  let reply: Reply = { status: 302, headers: { Location: other.baseUrl } };
  const api = await fakeApi(t, () => reply);
  const { call } = await connect(t, { ORK_API_BASE_URL: api.baseUrl, ORK_API_KEY: KEY });
  assert.equal((await call('ork_search', { query: 'ab' })).isError, true);
  assert.equal(other.calls.length, 0);
  reply = { status: 403, body: '<html>Just a moment</html>', headers: { 'Content-Type': 'text/html' } };
  assert.match((await call('ork_search', { query: 'ab' })).text, /Cloudflare/);
});

test('no error repeats the key', async (t) => {
  const api = await fakeApi(t, () => problem(429, 'rate_limited'));
  for (const baseUrl of [api.baseUrl, 'http://127.0.0.1:1/api']) {
    const { call } = await connect(t, { ORK_API_BASE_URL: baseUrl, ORK_API_KEY: KEY });
    const result = await call('ork_search', { query: 'ab' });
    assert.equal(result.isError, true);
    assert.ok(!result.text.includes(KEY));
  }
});
