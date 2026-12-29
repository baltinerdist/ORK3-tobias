#!/usr/bin/env node
import { serveStdio } from '@modelcontextprotocol/server/stdio';
import { Catalog } from './catalog.ts';
import { loadConfig } from './config.ts';
import { createServer } from './server.ts';

// Standard output carries the protocol; anything for a person goes to standard error.
try {
  const config = loadConfig(process.env);
  const catalog = Catalog.load();
  serveStdio(() => createServer(catalog, config), { onerror: (error) => console.error(`ork-mcp: ${error.message}`) });
  console.error(`ork-mcp: ${config.baseUrl}, ${config.apiKey ? 'with a key' : 'no key'}, writes ${config.writes ? 'on' : 'off'}`);
} catch (error) {
  console.error(`ork-mcp: ${error instanceof Error ? error.message : error}`);
  process.exitCode = 1;
}
