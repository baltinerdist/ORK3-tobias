import assert from 'node:assert/strict';
import { test } from 'node:test';
import { DEFAULT_BASE_URL, loadConfig } from '../src/config.ts';

test('defaults to production, without a key and read-only', () => {
  const config = loadConfig({ ORK_API_KEY: '' });
  assert.equal(config.baseUrl, DEFAULT_BASE_URL);
  assert.equal(config.apiKey, undefined);
  assert.equal(config.writes, false);
});

test('sends credentials over https only, except to this machine', () => {
  assert.throws(() => loadConfig({ ORK_API_BASE_URL: 'http://ork.amtgard.com/api' }), /https/);
  assert.throws(() => loadConfig({ ORK_API_BASE_URL: 'http://localhost.example.com/api' }), /https/);
  assert.equal(loadConfig({ ORK_API_BASE_URL: 'http://localhost:19080/api/' }).baseUrl, 'http://localhost:19080/api');
});

test('refuses a malformed key without repeating it', () => {
  assert.throws(
    () => loadConfig({ ORK_API_KEY: 'hunter2' }),
    (error: Error) => /ORK_API_KEY/.test(error.message) && !error.message.includes('hunter2'),
  );
});

test('refuses a session token without a key, and an unclear writes switch', () => {
  assert.throws(() => loadConfig({ ORK_SESSION_TOKEN: 'abc' }), /ORK_API_KEY/);
  assert.throws(() => loadConfig({ ORK_MCP_ENABLE_WRITES: 'yes please' }), /ORK_MCP_ENABLE_WRITES/);
});
