import { createServer } from 'node:http';
import { toNodeHandler } from '@modelcontextprotocol/node';
import { Catalog } from '../catalog.ts';
import { createApp } from './app.ts';
import { loadHostedConfig } from './config.ts';

const SWEEP_MS = 10 * 60_000;

try {
  const config = loadHostedConfig(process.env);
  const app = createApp(Catalog.load(), config);
  const report = (error: unknown) => console.error(`ork-mcp: ${error instanceof Error ? error.message : error}`);
  const http = createServer(toNodeHandler(app, { maxRequestBodySize: 1_000_000, onerror: report }));
  http.listen(config.port, () => console.error(`ork-mcp: ${config.mcpUrl} on port ${config.port}, for ${config.ork.baseUrl}`));
  const sweeper = setInterval(() => void app.sweep().catch(report), SWEEP_MS);

  const stop = () => {
    clearInterval(sweeper);
    http.close(() => void app.close().finally(() => process.exit(0)));
    http.closeIdleConnections();
    setTimeout(() => process.exit(0), 8000).unref();
  };
  process.once('SIGTERM', stop);
  process.once('SIGINT', stop);
} catch (error) {
  console.error(`ork-mcp: ${error instanceof Error ? error.message : error}`);
  process.exitCode = 1;
}
