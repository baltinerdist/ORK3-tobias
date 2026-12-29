import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { Reply } from './helpers.ts';
import { withApi } from './routes.ts';

const me = {
  player_id: 1, persona: 'Olive', park_id: 7, park_name: 'Glen', kingdom_id: 3, kingdom_name: 'Emerald',
  key_scopes: ['account', 'attendance:read', 'attendance:write', 'players:read', 'recommendations:read', 'recommendations:write'],
};
const authority = (...held: string[]) => ({ body }: { body: string }): Reply => {
  const asked = JSON.parse(body);
  return { body: { data: { authorized: held.includes(`${asked.type} ${asked.id ?? ''} ${asked.role}`.replace('  ', ' ')) } } };
};
const grant = (scope_id: number, scope_name: string) => ({ role: 'create', scope_type: 'park', scope_id, scope_name });
const parkDay = (id: number, name: string) => ({
  [`GET /parks/${id}`]: { name, kingdom_id: 3 },
  [`GET /parks/${id}/attendance`]: [],
  [`GET /parks/${id}/attendance/recent-attendees`]: [{ player_id: 10, persona: 'Andy' }],
});
const signIn = { sign_ins: [{ player: 'Andy', class: 'Color' }] };
const common = { 'GET /me': me, 'GET /reference/attendance-classes': [{ class_id: 2, name: 'Color' }], 'POST /attendance': { attendance_id: 1 } };

test('whoami joins home, offices, authority, grants and what the key allows', async (t) => {
  const { call } = await withApi(t, {
    ...common,
    'GET /me/authorizations': [grant(9, 'Vale')],
    'GET /officers/park/7': [{ role: 'regent', player_id: 1 }, { role: 'monarch', player_id: 2 }],
    'GET /officers/kingdom/3': [],
    'POST /me/authorization-checks': authority('park 7 edit'),
  });
  const who = JSON.parse((await call('ork_whoami')).text);
  assert.deepEqual(who.home_park, { park_id: 7, name: 'Glen', my_offices: ['regent'], may_edit: true, may_create: false });
  assert.equal(who.home_kingdom.may_edit, false);
  assert.equal(who.ork_admin, false);
  assert.deepEqual(who.grants, [grant(9, 'Vale')]);
  assert.equal(who.key_allows['take attendance'], 'yes');
  assert.match(who.key_allows['plan courts'], /lacks courts:read, courts:write/);
});

test('attendance goes to the home park, or else to the one park the player is an officer of', async (t) => {
  const home = await withApi(t, { ...common, ...parkDay(7, 'Glen'), 'POST /me/authorization-checks': authority('park 7 edit') });
  assert.match((await home.call('ork_sign_in', signIn)).text, /Signed in at Glen/);
  assert.equal(home.sent('POST /attendance')[0].park_id, 7);

  const away = await withApi(t, {
    ...common, ...parkDay(9, 'Vale'), 'POST /me/authorization-checks': authority(), 'GET /me/authorizations': [grant(9, 'Vale')],
  });
  assert.match((await away.call('ork_sign_in', signIn)).text, /Signed in at Vale/);

  const unclear = await withApi(t, {
    ...common, 'POST /me/authorization-checks': authority(), 'GET /me/authorizations': [grant(9, 'Vale'), grant(8, 'Moor')],
  });
  const { text, isError } = await unclear.call('ork_sign_in', signIn);
  assert.equal(isError, true);
  assert.match(text, /Which park\?.*Vale \(park_id 9\), Moor \(park_id 8\)/);
  assert.deepEqual(unclear.sent('POST /attendance'), []);
});

test('searches rank the player\'s own park and kingdom first, unless another is named', async (t) => {
  const { call, calls } = await withApi(t, { ...common, 'GET /search': [] });
  await call('ork_search', { query: 'Andy' });
  await call('ork_search', { query: 'Andy', kingdom_id: 5 });
  const urls = calls.filter((c) => c.url.includes('/search')).map((c) => c.url);
  assert.match(urls[0]!, /kingdom_id=3&park_id=7/);
  assert.match(urls[1]!, /kingdom_id=5$/);
  assert.equal(calls.filter((c) => c.url.endsWith('/me')).length, 1);
});

test('without knowing the player, a search still works and "my park" is a question', async (t) => {
  const { call } = await withApi(t, { 'GET /me': () => ({ status: 403, body: { code: 'insufficient_scope' } }), 'GET /search': [] });
  assert.equal((await call('ork_search', { query: 'Andy' })).isError, false);
  assert.match((await call('ork_get_park')).text, /Which park\? Give park_id/);
  assert.match((await call('ork_sign_in', signIn)).text, /Which park\? Give park_id/);
});

const recommending = {
  ...common,
  ...parkDay(7, 'Glen'),
  'GET /players/10': { persona: 'Andy', kingdom_id: 4 },
  'GET /players': [{ player_id: 11, persona: 'Tobias', park_name: 'Glen', kingdom_name: 'Emerald' }],
  'GET /kingdoms/4': { parent_kingdom_id: 3 },
  'GET /kingdoms/4/award-options': [{ items: [{ kingdom_award_id: 40, award_id: 1, name: 'Order of the Rose', is_ladder: true }] }],
  'GET /kingdoms/3/award-options': [{ items: [{ kingdom_award_id: 30, award_id: 1, name: 'Order of the Rose', is_ladder: true }, { kingdom_award_id: 31, award_id: 2, name: 'Paragon Color', is_ladder: false }] }],
  'GET /players/10/ladder-progress': [{ award_id: 1, rank: 3, max_rank: 10, has_master: false, approximate: false }],
  'GET /recommendations/peers': [],
  'POST /recommendations': { recommendation_id: 77 },
};

test('recommendations wait for a sure name, award and rank', async (t) => {
  const { call, sent } = await withApi(t, recommending);
  const { text } = await call('ork_recommend', {
    recommendations: [
      { player: 'Andy', award: 'order of the rose', reason: 'Feast' },
      { player: 'Tobi', award: 'Paragon Color', reason: 'Garb' },
      { player: 'Andy', award: 'Color', reason: 'Garb' },
      { player: 'Andy', award: 'Paragon Color', rank: 2, reason: 'Garb' },
      { player: 'Andy', award: 'Paragon Color', reason: 'Garb' },
    ],
  });
  for (const wanted of [/^Nothing has been recommended/, /holds rank 3, so 4 is next/, /"Tobi".*may be Tobias \(player_id 11/, /Close: Paragon Color/, /has no ranks/, /"Andy": Andy \(player_id 10\) for Paragon Color/]) {
    assert.match(text, wanted);
  }
  assert.deepEqual(sent('POST /recommendations'), []);
});

test('a sure recommendation is sent as asked, with an award of the kingdom or its parent', async (t) => {
  const { call, sent } = await withApi(t, recommending);
  const { text } = await call('ork_recommend', {
    anonymous: true,
    recommendations: [{ player: 'andy', award: 'Order of the Rose', rank: 4, reason: 'Feast' }, { player: 'Andy', award: 'paragon color', reason: 'Garb' }],
  });
  assert.deepEqual(sent('POST /recommendations'), [
    { player_id: 10, kingdom_award_id: 40, rank: 4, reason: 'Feast', anonymous: true, monarchy_only: false },
    { player_id: 10, kingdom_award_id: 31, reason: 'Garb', anonymous: true, monarchy_only: false },
  ]);
  assert.match(text, /Recommended anonymously:\n- Andy .*Rose 4, recommendation_id 77/);
});

test('what someone else has recommended is sent only on the user\'s word', async (t) => {
  const { call, sent } = await withApi(t, { ...recommending, 'GET /recommendations/peers': [{ recommended_by_persona: 'Bob', date_recommended: '2026-12-01' }] });
  const args = { recommendations: [{ player: 'Andy', award: 'Paragon Color', reason: 'Garb' }] };
  assert.match((await call('ork_recommend', args)).text, /already recommended by Bob on 2026-12-01/);
  assert.deepEqual(sent('POST /recommendations'), []);
  await call('ork_recommend', { ...args, even_if_recommended: true });
  assert.equal(sent('POST /recommendations').length, 1);
});
