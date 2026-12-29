import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { READ_ONLY_POSTS } from '../src/catalog.ts';
import { catalog } from './helpers.ts';

const operations = [...catalog.operations.values()];

test('the read-only POST list is the API\'s own', () => {
  const php = readFileSync(new URL('../../orkservice/Api/src/Policy/PolicySupport.php', import.meta.url), 'utf8');
  const list = /READ_ONLY_OPERATIONS = \[(.*?)\n    \];/s.exec(php)![1]!;
  assert.deepEqual([...list.matchAll(/^\s+'(\w+)' =>/gm)].map((m) => m[1]).sort(), [...READ_ONLY_POSTS].sort());
});

test('path and query parameters never share a name, since tools take them in one object', () => {
  for (const op of operations) {
    const names = op.params.filter((p) => p.in !== 'header').map((p) => p.name);
    assert.equal(new Set(names).size, names.length, op.id);
  }
});

test('every path placeholder has a parameter', () => {
  for (const op of operations) {
    const inPath = op.params.filter((p) => p.in === 'path').map((p) => p.name).sort();
    assert.deepEqual([...op.path.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort(), inPath, op.id);
  }
});

test('credentials, sessions, administration, uploads and survey answers are out of reach', () => {
  for (const id of [
    'createSession', 'listMySessions', 'setPlayerCredentials', 'setMyEmail', 'createPlayer', 'createSelfRegistration',
    'setPlayerBan', 'createKingdom', 'createIdpClaim', 'setHeraldry', 'createSurveyResponse', 'createReportsPopulationExport',
  ]) {
    assert.ok(catalog.get(id).blocked, id);
  }
  assert.equal(operations.filter((op) => op.scopes.some((s) => s === 'admin:write' || s === 'idp:integration') && !op.blocked).length, 0);
});

test('ordinary reads and writes stay in reach', () => {
  for (const id of ['getPlayer', 'listOfficers', 'getRecommendationsExportCsv', 'createRecommendation', 'setPlayerWaiver', 'queryReportsAwards']) {
    assert.equal(catalog.get(id).blocked, undefined, id);
  }
});

test('every operation can be described, with references filled in and no ORK extensions', () => {
  for (const op of operations) {
    const text = JSON.stringify(catalog.describe(op));
    assert.doesNotMatch(text, /"\$ref"|"x-ork-/, op.id);
    assert.doesNotMatch(text, /\]\(op:/, op.id);
  }
});

test('search finds the obvious operation', () => {
  const top = (query: string, n = 3) => catalog.search(query, { writes: true }, n).map((op) => op.id);
  assert.ok(top('recommend a player for an award').includes('createRecommendation'));
  assert.ok(top('who is eligible to vote').includes('listReportsVotingEligible'));
  assert.ok(top('weekly recap').includes('getRecap'));
  assert.ok(top('dues paid').includes('listReportsRostersDuesPaid'));
});

test('search leaves out writes unless asked, and always what is blocked', () => {
  assert.ok(catalog.search('recommendation', { writes: false }, 50).every((op) => op.readOnly));
  assert.ok(catalog.search('player password credentials', { writes: true }, 50).every((op) => !op.blocked));
});
