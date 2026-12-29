import { createServer as createHttpServer, type IncomingHttpHeaders } from 'node:http';
import type { AddressInfo } from 'node:net';
import type { TestContext } from 'node:test';
import { Client, InMemoryTransport } from '@modelcontextprotocol/client';
import { Catalog } from '../src/catalog.ts';
import { loadConfig } from '../src/config.ts';
import { createServer } from '../src/server.ts';

export const catalog = Catalog.load();
export const KEY = 'ork_sk_live_abc_secret';

export interface Seen {
  method: string;
  url: string;
  headers: IncomingHttpHeaders;
  body: string;
}

export interface Reply {
  status?: number;
  body?: unknown;
  headers?: Record<string, string>;
}

/** A stand-in for the ORK API that records what reached it. */
export async function fakeApi(t: TestContext, reply: (seen: Seen) => Reply) {
  const calls: Seen[] = [];
  const http = createHttpServer(async (req, res) => {
    let body = '';
    for await (const chunk of req) body += chunk;
    const seen = { method: req.method!, url: req.url!, headers: req.headers, body };
    calls.push(seen);
    const { status = 200, body: out, headers } = reply(seen);
    res.writeHead(status, { 'Content-Type': status < 400 ? 'application/json' : 'application/problem+json', ...headers });
    res.end(out === undefined ? '' : typeof out === 'string' ? out : JSON.stringify(out));
  });
  await new Promise<void>((done) => http.listen(0, '127.0.0.1', done));
  t.after(() => http.close());
  return { calls, baseUrl: `http://127.0.0.1:${(http.address() as AddressInfo).port}/api` };
}

/** An MCP client connected to the server under test. */
export async function connect(t: TestContext, env: Record<string, string>) {
  const server = createServer(catalog, loadConfig(env));
  const client = new Client({ name: 'test', version: '0' });
  const [near, far] = InMemoryTransport.createLinkedPair();
  await server.connect(far);
  await client.connect(near);
  t.after(() => client.close());
  return {
    client,
    async call(name: string, args: Record<string, unknown> = {}) {
      const result = await client.callTool({ name, arguments: args });
      const [content] = result.content as { type: string; text: string }[];
      return { text: content!.text, isError: result.isError ?? false };
    },
  };
}
