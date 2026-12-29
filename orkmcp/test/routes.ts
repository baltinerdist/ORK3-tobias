import type { TestContext } from 'node:test';
import { connect, fakeApi, KEY, type Reply, type Seen } from './helpers.ts';

type Routes = Record<string, unknown | ((seen: Seen) => Reply)>;

/** A server with writes on, over an API that answers `METHOD /path` with that data. */
export async function withApi(t: TestContext, routes: Routes, env: Record<string, string> = {}) {
  const api = await fakeApi(t, (seen) => {
    const route = `${seen.method} ${seen.url.split('?')[0]!.replace('/api/v2', '')}`;
    const found = routes[route];
    if (typeof found === 'function') return found(seen);
    return found === undefined ? { status: 404, body: { code: 'not_found', detail: route } } : { body: { data: found, meta: { next_cursor: null } } };
  });
  const { call, client } = await connect(t, { ORK_API_BASE_URL: api.baseUrl, ORK_API_KEY: KEY, ORK_MCP_ENABLE_WRITES: '1', ...env });
  const sent = (route: string) =>
    api.calls.filter((c) => `${c.method} ${c.url.split('?')[0]!.replace('/api/v2', '')}` === route).map((c) => (c.body ? JSON.parse(c.body) : null));
  const writes = () => api.calls.filter((c) => c.method !== 'GET').length;
  return { call, client, calls: api.calls, sent, writes };
}
