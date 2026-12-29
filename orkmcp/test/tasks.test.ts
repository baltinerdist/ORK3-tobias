import assert from 'node:assert/strict';
import { test, type TestContext } from 'node:test';
import { connect, fakeApi, KEY, type Reply, type Seen } from './helpers.ts';

type Routes = Record<string, unknown | ((seen: Seen) => Reply)>;

/** A server with writes on, over an API that answers `METHOD /path` with that data. */
async function withApi(t: TestContext, routes: Routes, env: Record<string, string> = {}) {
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
  return { call, client, sent, writes };
}

const seenHere = (player_id: number, persona: string) => ({ player_id, persona, last_class_name: 'Warrior', last_sign_in: '2026-12-01' });
const park = {
  'GET /parks/7': { name: 'Glen', kingdom_id: 3 },
  'GET /reference/attendance-classes': [{ class_id: 1, name: 'Barbarian' }, { class_id: 2, name: 'Color' }, { class_id: 3, name: 'Anti-Paladin' }],
  'GET /parks/7/attendance/recent-attendees': [seenHere(10, 'Andy'), seenHere(11, 'Ætheris Vale'), seenHere(12, 'Tobias'), seenHere(13, 'Bob'), seenHere(14, 'bob')],
  'GET /parks/7/attendance': [],
  'GET /players': [],
  'GET /players/11': { persona: 'Ætheris Vale' },
};
const day = { park_id: 7, date: '2026-12-20' };

test('sign-in records nobody while a name is a guess, and says who it may be', async (t) => {
  const { call, writes } = await withApi(t, park);
  const { text, isError } = await call('ork_sign_in', {
    ...day,
    sign_ins: [
      { player: 'andy', class: 'barbarian' },
      { player: 'Atheris', class: 'Color' },
      { player: 'Tobi', class: 'anti paladin' },
      { player: 'Bob', class: 'Color' },
      { player: 'Nobody', class: 'Juggler' },
    ],
  });
  assert.equal(isError, false);
  assert.match(text, /^Nobody has been signed in yet/);
  assert.match(text, /"andy": Andy, player_id 10; Barbarian/);
  assert.match(text, /"Atheris": may be Ætheris Vale \(player_id 11/);
  assert.match(text, /"Tobi": may be Tobias \(player_id 12.*Anti-Paladin/);
  assert.match(text, /"Bob": may be Bob \(player_id 13.*or bob \(player_id 14/);
  assert.match(text, /"Nobody": no player found.*no class "Juggler"\nClasses: Barbarian, Color, Anti-Paladin/);
  assert.equal(writes(), 0);
});

test('a stranger with exactly that name is still a guess', async (t) => {
  const { call, writes } = await withApi(t, { ...park, 'GET /players': [{ player_id: 99, persona: 'Zed', park_name: 'Far', kingdom_name: 'Away' }] });
  assert.match((await call('ork_sign_in', { ...day, sign_ins: [{ player: 'Zed', class: 'Color' }] })).text, /may be Zed \(player_id 99; Far, Away\)/);
  assert.equal(writes(), 0);
});

test('sign-in records the certain and the confirmed, and skips whoever is signed in already', async (t) => {
  const { call, sent } = await withApi(t, {
    ...park,
    'GET /parks/7/attendance': [{ player_id: 12, date: '2026-12-20', class_name: 'Color', credits: 1, attendance_id: 500 }],
    'POST /attendance': { attendance_id: 501 },
  });
  const sign_ins = [
    { player: 'Andy', class: 'Barbarian' },
    { player: 'Atheris', player_id: 11, class: 'Color', credits: 2 },
    { player: 'Tobias', class: 'Barbarian' },
  ];
  const { text } = await call('ork_sign_in', { ...day, sign_ins });
  assert.deepEqual(sent('POST /attendance'), [
    { park_id: 7, player_id: 10, class_id: 1, credits: 1, date: '2026-12-20' },
    { park_id: 7, player_id: 11, class_id: 2, credits: 2, date: '2026-12-20' },
  ]);
  assert.match(text, /Signed in at Glen on 2026-12-20:\n- Andy .*Barbarian, 1 credit,.*\n- Ætheris Vale .*2 credits/);
  assert.match(text, /Skipped:\n- Tobias .*already signed in as Color/);
  await call('ork_sign_in', { ...day, sign_ins, allow_second: true });
  assert.equal(sent('POST /attendance').length, 5);
});

test('one player cannot be signed in twice by one call', async (t) => {
  const { call, writes } = await withApi(t, park);
  const sign_ins = [{ player: 'Andy', class: 'Color' }, { player: 'ANDY', class: 'Barbarian' }];
  assert.match((await call('ork_sign_in', { ...day, sign_ins })).text, /named more than once/);
  assert.equal(writes(), 0);
});

test('one refused sign-in does not stop the rest, but a refusal of them all does', async (t) => {
  let status = 409;
  const { call, sent } = await withApi(t, {
    ...park,
    'POST /attendance': ({ body }: Seen): Reply =>
      JSON.parse(body).player_id === 10 ? { status, body: { code: 'refused' } } : { status: 201, body: { data: { attendance_id: 1 } } },
  });
  const args = { ...day, sign_ins: [{ player: 'Andy', class: 'Color' }, { player: 'Tobias', class: 'Color' }] };
  const partly = await call('ork_sign_in', args);
  assert.equal(partly.isError, false);
  assert.match(partly.text, /- Tobias[\s\S]*Not signed in:\n- Andy .*409 refused/);
  status = 403;
  const none = await call('ork_sign_in', args);
  assert.equal(none.isError, true);
  assert.match(none.text, /Tobias .*not tried/);
  assert.equal(sent('POST /attendance').length, 3);
});

test('a survey is checked before anything is created', async (t) => {
  const { call, writes } = await withApi(t, {});
  const { text, isError } = await call('ork_create_survey', {
    scope_type: 'park',
    title: 'S',
    pages: [
      {
        questions: [
          { type: 'single', prompt: 'a', choices: ['x'], key: 'a' },
          { type: 'yesno', prompt: 'b', key: 'b', show_if: { key: 'a', answer: 'nope' } },
          { type: 'date', prompt: 'c', show_if: { key: 'b', answer: 'Yes' }, choices: ['x', 'y'] },
          { type: 'matrix', prompt: 'd', rows: ['r'] },
        ],
      },
    ],
  });
  assert.equal(isError, true);
  for (const wanted of [/scope_id/, /question 1: single needs at least 2/, /"nope" is not a choice of "a"/, /question 3: show_if needs/, /date takes no choices/, /matrix needs rows/]) {
    assert.match(text, wanted);
  }
  assert.equal(writes(), 0);
});

test('a survey is built in order, with conditions, and a refused part is reported', async (t) => {
  let next = 100;
  const starter = [{ option_id: 1, label: 'Yes' }, { option_id: 2, label: 'No' }];
  const { call, sent } = await withApi(t, {
    'POST /surveys': { survey_id: 5, scope_name: 'Glen', pages: [{ survey_page_id: 20 }] },
    'POST /surveys/5/pages': { survey_page_id: 21 },
    'PATCH /survey-pages/21': {},
    'POST /survey-pages/20/questions': () => ({ body: { data: { survey_question_id: next++, options: starter } } }),
    'POST /survey-pages/21/questions': () => ({ body: { data: { survey_question_id: next++, options: starter } } }),
    'PATCH /survey-questions/100': {},
    'PATCH /survey-questions/101': ({ body }: Seen): Reply => (body.includes('bogus') ? { status: 422, body: { code: 'validation_failed' } } : { body: { data: {} } }),
    'PATCH /survey-questions/102': {},
    'PUT /survey-questions/102/options/choice': [],
  });
  const { text } = await call('ork_create_survey', {
    scope_type: 'park',
    scope_id: 7,
    title: 'S',
    pages: [
      { questions: [{ type: 'yesno', prompt: 'Play?', key: 'play', required: true }, { type: 'number', prompt: 'How long?', settings: { bogus: 1 } }] },
      { show_if: { key: 'play', answer: 'no' }, questions: [{ type: 'single', prompt: 'Why?', choices: ['Time', { label: 'Other', is_other: true }], show_if: { key: 'play', answer: 'No' } }] },
    ],
  });
  const rule = { show_if_question_id: 100, show_if_option_id: 2 };
  assert.deepEqual(sent('PATCH /survey-pages/21'), [rule]);
  assert.deepEqual(sent('PATCH /survey-questions/101')[0], { prompt: 'How long?', required: false });
  assert.deepEqual(sent('PATCH /survey-questions/102'), [{ prompt: 'Why?', required: false }, rule]);
  assert.deepEqual(sent('PUT /survey-questions/102/options/choice'), [{ options: [{ label: 'Time' }, { label: 'Other', is_other: true }] }]);
  assert.match(text, /survey_id 5[\s\S]*Survey\/build\/5[\s\S]*Incomplete[\s\S]*Page 1, question 2, settings: .*422/);
});

const kingdomAwards = [{ items: [{ kingdom_award_id: 60, name: 'Order of the Rose', is_ladder: true }, { kingdom_award_id: 61, name: 'Paragon Color', is_ladder: false }] }];
const recommendation = { player_id: 10, persona: 'Andy', kingdom_award_id: 60, award_name: 'Order of the Rose', rank: 4, already_has: false };

test('a court is planned in order, from recommendations and by award name', async (t) => {
  const { call, sent } = await withApi(t, {
    'GET /parks/7': { kingdom_id: 3 },
    'GET /kingdoms/3/award-options': kingdomAwards,
    'GET /recommendations/90': recommendation,
    'POST /courts': { court_id: 8, name: 'C', kingdom_id: 3 },
    'POST /courts/8/notes': { court_note_id: 1, title: 'Open' },
    'POST /courts/8/lines': { line_id: 2, recipient_persona: 'Andy', award_name: 'Order of the Rose', rank: 4 },
  });
  const { text } = await call('ork_plan_court', {
    park_id: 7,
    name: 'C',
    agenda: [{ kind: 'note', title: 'Open' }, { kind: 'award', recommendation_id: 90 }, { kind: 'award', recipient_id: 11, award: 'paragon color', citation: 'Garb' }],
  });
  assert.deepEqual(sent('POST /courts'), [{ park_id: 7, name: 'C', mode: 'plan' }]);
  assert.deepEqual(sent('POST /courts/8/lines'), [
    { recipient_id: 10, kingdom_award_id: 60, rank: 4, recommendation_id: 90 },
    { recipient_id: 11, kingdom_award_id: 61, rank: 0, public_comment: 'Garb' },
  ]);
  assert.match(text, /court_id 8\. No award has been granted[\s\S]*1\. Open \[note 1\]\n2\. Andy: Order of the Rose 4/);
});

test('a court with a mistake in its agenda is not created', async (t) => {
  const { call, writes } = await withApi(t, {
    'GET /kingdoms/3/award-options': kingdomAwards,
    'GET /recommendations/90': { ...recommendation, already_has: true },
  });
  const { text } = await call('ork_plan_court', {
    kingdom_id: 3,
    name: 'C',
    agenda: [
      { kind: 'award', recommendation_id: 90 },
      { kind: 'award', recommendation_id: 91 },
      { kind: 'award', recipient_id: 1, award: 'Order of the Rose' },
      { kind: 'award', recipient_id: 1, award: 'Rose' },
      { kind: 'note' },
    ],
  });
  for (const wanted of [/1\. Andy already holds/, /2\. There is no recommendation 91/, /3\. .*ladder award/, /4\. .*Close: Order of the Rose/, /5\. A note needs a title/]) {
    assert.match(text, wanted);
  }
  assert.equal(writes(), 0);
});

test('open recommendations leave out what is held or snoozed, and flag the confidential', async (t) => {
  const group = (id: number, extra = {}) => ({
    player_id: id, persona: `P${id}`, award_name: 'Order of the Rose', rank: 1, support_count: 2, oldest_date: '2026-01-01', passed_to_local: false,
    monarchy_only: 'public', recommendation_ids: [id], members: [{ reason: 'Good', is_on_court: false }], ...extra,
  });
  const { call } = await withApi(t, { 'GET /recommendations': [group(1), group(2, { already_has: true }), group(3, { is_snoozed: true }), group(4, { monarchy_only: 'kingdom' })] });
  const { data, meta } = JSON.parse((await call('ork_list_recommendations', { kingdom_id: 3 })).text);
  assert.deepEqual(data.map((row: unknown[]) => row[0]), [1, 4]);
  assert.deepEqual(data.map((row: unknown[]) => row[meta.columns.indexOf('monarchy_only')]), [false, true]);
  assert.equal(meta.left_out, 2);
  assert.ok(data.every((row: unknown[]) => row.length === meta.columns.length));
});

test('award holders: every page is read, one row a player, highest rank', async (t) => {
  const columns = ['date', 'recipient', 'recipient_park', 'recipient_kingdom', 'award_name', 'rank'].map((key) => ({ key }));
  const row = (player_id: number | null, persona: string, rank: string) => ({ player_id, cells: ['2026-01-01', persona, 'Glen', 'K', 'Order of the Rose', rank] });
  const { call, sent } = await withApi(t, {
    'GET /reports/awards/registry': { options: [{ set: 'award', value: '25', name: 'Order of the Rose' }, { set: 'park', value: '1', name: 'Order of the Rose' }] },
    'POST /reports/awards/query': ({ body }: Seen): Reply => ({
      body: {
        data: JSON.parse(body).offset
          ? { columns, rows: [row(1, 'Zed', '9')], next_offset: null }
          : { columns, rows: [row(1, 'Zed', '8'), row(2, 'Amy', '10'), row(null, 'Unit', '1')], next_offset: 3 },
      },
    }),
  });
  const answer = JSON.parse((await call('ork_list_award_holders', { award: 'order of the rose', park_id: 7, min_rank: 8 })).text);
  assert.deepEqual(answer.data.map((r: unknown[]) => [r[0], r[1], r[5]]), [[2, 'Amy', '10'], [1, 'Zed', '9']]);
  assert.deepEqual(sent('POST /reports/awards/query')[0].criteria.map((c: Record<string, unknown>) => [c.field, c.operator, c.values]), [
    ['base_award', 'in', ['25']],
    ['home_park', 'in', ['7']],
    ['rank', 'gte', ['8']],
  ]);
  assert.match((await call('ork_list_award_holders', { award: 'Rose Order' })).text, /Close: Order of the Rose/);
});

test('attendance by park is a full table, with totals only where they add up', async (t) => {
  const row = (park_id: number, name: string, period: string, n: number) => ({ park_id, name, period, total_sign_ins: n, unique_players: 1, unique_members: 1 });
  const { call } = await withApi(t, {
    'GET /reports/park-attendance': { unique_players: 2, parks: [row(1, 'A', '2026-02', 5), row(2, 'B', '2026-01', 3), row(2, 'B', '2026-02', 4)] },
  });
  const args = { kingdom_id: 3, from: '2026-01-01', to: '2026-02-28' };
  const signIns = JSON.parse((await call('ork_attendance_by_park', args)).text);
  assert.deepEqual(signIns.meta.columns, ['park_id', 'park', '2026-01', '2026-02', 'total']);
  assert.deepEqual(signIns.data, [[1, 'A', 0, 5, 5], [2, 'B', 3, 4, 7]]);
  assert.deepEqual(signIns.meta.all_parks, { '2026-01': 3, '2026-02': 9, total: 12 });
  const players = JSON.parse((await call('ork_attendance_by_park', { ...args, count: 'players' })).text);
  assert.deepEqual(players.data, [[1, 'A', 0, 1], [2, 'B', 1, 1]]);
  assert.equal(players.meta.all_parks, undefined);
});

test('a read-only server offers the lookups but none of the tools that change records', async (t) => {
  const { client } = await withApi(t, {}, { ORK_MCP_ENABLE_WRITES: '0' });
  const names = (await client.listTools()).tools.map((tool) => tool.name);
  for (const name of ['ork_sign_in', 'ork_create_survey', 'ork_plan_court', 'ork_write']) assert.ok(!names.includes(name), name);
  for (const name of ['ork_list_recommendations', 'ork_list_award_holders', 'ork_attendance_by_park']) assert.ok(names.includes(name), name);
});
