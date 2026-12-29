import type { McpServer } from '@modelcontextprotocol/server';
import * as z from 'zod';
import { CallError } from './client.ts';
import { answer, fetchData, fold, id, type Row, Steps, type Toolkit, WRITE } from './toolkit.ts';

const CHOICES = ['single', 'multi', 'dropdown', 'yesno', 'ranking', 'pairwise'] as const;
const CONDITION_SOURCES = ['single', 'multi', 'dropdown', 'yesno'];
const MAX_QUESTIONS = 100;

const localTime = (what: string) =>
  z.string().regex(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/).optional().describe(`${what}, ORK time: 2027-01-31T23:59`);
const label = z.string().trim().min(1).max(255);

const showIf = z
  .object({ key: z.string().describe('key of the earlier question'), answer: z.string().describe('The choice that must be selected') })
  .optional();

const question = z.object({
  type: z
    .enum([...CHOICES, 'rating', 'nps', 'matrix', 'short_text', 'paragraph', 'number', 'date', 'section'])
    .describe('single, multi, dropdown, yesno, ranking and pairwise take choices; matrix takes rows and columns; section is a heading with no answer'),
  prompt: z.string().trim().min(1).max(5000),
  help: z.string().max(20000).optional().describe('Help text under the question, Markdown'),
  required: z.boolean().default(false),
  choices: z
    .array(
      z.union([
        label,
        z.object({
          label,
          is_other: z.boolean().optional().describe('"Other", with a write-in'),
          is_exclusive: z.boolean().optional().describe('multi: cannot be combined with other choices'),
        }),
      ]),
    )
    .max(200)
    .optional(),
  rows: z.array(label).max(200).optional(),
  columns: z.array(label).max(200).optional(),
  settings: z
    .record(z.string(), z.union([z.string(), z.number(), z.boolean()]))
    .optional()
    .describe(
      'By type. rating: scale_min, scale_max, min_label, max_label, icon (star or number). nps: min_label, max_label. multi: min_select, max_select. single, multi, ranking: randomize. ranking: rank_all. matrix: require_all_rows. short_text, paragraph: max_length, placeholder. number: number_min, number_max, step, unit. date: date_min, date_max',
    ),
  key: z.string().optional().describe('A name of your own, so that a later show_if can refer to this question'),
  show_if: showIf.describe('Show only when an earlier choice question, itself without a show_if, has this answer'),
});

const page = z.object({
  title: z.string().max(200).optional(),
  intro: z.string().max(20000).optional().describe('Markdown'),
  show_if: showIf.describe('Show only when a choice question on an earlier page has this answer'),
  questions: z.array(question).min(1),
});

type Question = z.infer<typeof question>;
type Page = z.infer<typeof page>;

export function registerSurveys(server: McpServer, kit: Toolkit): void {
  server.registerTool(
    'ork_create_survey',
    {
      title: 'Create a survey',
      description:
        'Create a survey with all its pages and questions, as a draft that nobody can answer yet. Agree the questions with the user first. The user reviews the draft on the website; opening it (ork_write with setSurveyStatus) locks its structure for good, so do that only when they ask. listSurveyScopes names the kingdoms and parks they may run a survey for.',
      inputSchema: z.object({
        scope_type: z.enum(['ork', 'kingdom', 'park']).describe('Who runs it: all of Amtgard, a kingdom or a park'),
        scope_id: id('Kingdom or park').optional(),
        title: z.string().trim().min(1).max(200),
        description: z.string().max(20000).optional().describe('Short text for cards and link previews'),
        welcome: z.string().max(20000).optional().describe('Welcome page, Markdown'),
        thanks: z.string().max(20000).optional().describe('Thank-you page, Markdown'),
        open_at: localTime('Scheduled opening'),
        close_at: localTime('Scheduled close'),
        pages: z.array(page).min(1).max(30),
      }),
      annotations: { ...WRITE, destructiveHint: false },
    },
    ({ scope_type, scope_id, title, pages, ...rest }) =>
      answer(async () => {
        const problems = check(pages);
        if ((scope_type === 'ork') !== (scope_id === undefined)) problems.unshift('scope_id goes with a kingdom or park, and only then');
        if (problems.length) throw new CallError(`Nothing was created. Fix these first:\n${problems.map((p) => `- ${p}`).join('\n')}`);

        const survey = await fetchData(kit, 'createSurvey', { body: { scope_type, scope_id: scope_id ?? null, title } });
        const steps = new Steps();
        const params = { survey_id: survey.survey_id };
        const settings = without({
          description: rest.description,
          welcome_md: rest.welcome,
          thanks_md: rest.thanks,
          open_at: rest.open_at,
          close_at: rest.close_at,
        });
        if (Object.keys(settings).length) await steps.run('Texts and schedule', () => fetchData(kit, 'updateSurvey', { params, body: settings }));

        const asked = new Map<string, Row>();
        const outline: string[] = [];
        for (const [p, spec] of pages.entries()) {
          const where = `Page ${p + 1}`;
          const made = p === 0 ? survey.pages[0] : await steps.run(where, () => fetchData(kit, 'createSurveyPage', { params }));
          if (!made) continue;
          outline.push(`${where}${spec.title ? `: ${spec.title}` : ''} (survey_page_id ${made.survey_page_id})`);
          const body = without({ title: spec.title, description_md: spec.intro });
          await steps.run(`${where}, heading and condition`, async () => {
            Object.assign(body, condition(spec.show_if, asked));
            if (Object.keys(body).length) await fetchData(kit, 'updateSurveyPage', { params: { survey_page_id: made.survey_page_id }, body });
          });
          for (const [q, item] of spec.questions.entries()) {
            const name = `${where}, question ${q + 1}`;
            const row = await steps.run(name, () =>
              fetchData(kit, 'createSurveyQuestion', { params: { survey_page_id: made.survey_page_id }, body: { type: item.type } }),
            );
            if (!row) continue;
            outline.push(`  ${q + 1}. ${item.prompt} [${item.type}${item.required ? ', required' : ''}] (survey_question_id ${row.survey_question_id})`);
            await fill(kit, steps, name, row, item, asked);
          }
        }

        const site = kit.config.baseUrl.replace(/\/api$/, '');
        return [
          `Draft "${title}" created for ${survey.scope_name}: survey_id ${survey.survey_id}. Nobody can answer it until it is opened.`,
          `Review and edit it: ${site}/orkui/index.php?Route=Survey/build/${survey.survey_id}`,
          outline.join('\n'),
          steps.failures.length
            ? `Incomplete. These parts are missing; do not create the survey again, finish this one:\n${steps.failures.map((f) => `- ${f}`).join('\n')}`
            : '',
        ]
          .filter(Boolean)
          .join('\n\n');
      }),
  );
}

/** Gives a new question its text, settings, condition and options, in place of the API's starter ones. */
async function fill(kit: Toolkit, steps: Steps, name: string, row: Row, item: Question, asked: Map<string, Row>): Promise<void> {
  const params = { survey_question_id: row.survey_question_id };
  await steps.run(name, () =>
    fetchData(kit, 'updateSurveyQuestion', {
      params,
      body: { prompt: item.prompt, ...without({ help_md: item.help }), required: item.required && item.type !== 'section' },
    }),
  );
  // On their own, so that a setting the type does not take cannot cost the question its text.
  if (item.settings) {
    await steps.run(`${name}, settings`, () => fetchData(kit, 'updateSurveyQuestion', { params, body: { settings: item.settings } }));
  }
  let options: Row[] = row.options;
  for (const [role, list] of Object.entries({ choice: item.choices, row: item.rows, column: item.columns })) {
    if (!list) continue;
    const saved = await steps.run(`${name}, ${role}s`, () =>
      fetchData<Row[]>(kit, 'setSurveyQuestionOptions', {
        params: { ...params, option_role: role },
        body: {
          options: list.map((entry, i) => ({
            ...(typeof entry === 'string' ? { label: entry } : entry),
            // A yes/no question keeps its two options; elsewhere the starter ones go.
            ...(item.type === 'yesno' ? { option_id: row.options[i]?.option_id } : {}),
          })),
        },
      }),
    );
    if (saved) options = saved;
  }
  if (item.key) asked.set(item.key, { survey_question_id: row.survey_question_id, options });
  if (item.show_if) {
    await steps.run(`${name}, condition`, () => fetchData(kit, 'updateSurveyQuestion', { params, body: condition(item.show_if, asked) }));
  }
}

function condition(rule: Question['show_if'], asked: Map<string, Row>): Record<string, unknown> {
  if (!rule) return {};
  const source = asked.get(rule.key);
  const option = source?.options.find((o: Row) => fold(o.label) === fold(rule.answer));
  if (!source || !option) throw new CallError(`the question "${rule.key}" it depends on was not saved`);
  return { show_if_question_id: source.survey_question_id, show_if_option_id: option.option_id };
}

/** What the API would refuse halfway through, found before anything is created. */
function check(pages: Page[]): string[] {
  const problems: string[] = [];
  const total = pages.reduce((n, p) => n + p.questions.length, 0);
  if (total > MAX_QUESTIONS) problems.push(`${total} questions; at most ${MAX_QUESTIONS} in one call`);

  const sources = new Map<string, { labels: string[]; usable: boolean }>();
  const checkRule = (where: string, rule: Question['show_if']) => {
    if (!rule) return;
    const source = sources.get(rule.key);
    if (!source) problems.push(`${where}: show_if names "${rule.key}", which is not the key of an earlier question`);
    else if (!source.usable) problems.push(`${where}: show_if needs a ${CONDITION_SOURCES.join(', ')} question that has no show_if itself`);
    else if (!source.labels.includes(fold(rule.answer))) problems.push(`${where}: "${rule.answer}" is not a choice of "${rule.key}"`);
  };

  for (const [p, spec] of pages.entries()) {
    checkRule(`Page ${p + 1}`, spec.show_if);
    for (const [q, item] of spec.questions.entries()) {
      const where = `Page ${p + 1}, question ${q + 1}`;
      const labels = (item.choices ?? (item.type === 'yesno' ? ['Yes', 'No'] : [])).map((c) => (typeof c === 'string' ? c : c.label));
      const least = item.type === 'pairwise' ? 3 : 2;
      if (!(CHOICES as readonly string[]).includes(item.type)) {
        if (item.choices) problems.push(`${where}: ${item.type} takes no choices`);
      } else if (labels.length < least) problems.push(`${where}: ${item.type} needs at least ${least} choices`);
      else if (item.type === 'yesno' && labels.length !== 2) problems.push(`${where}: yesno has exactly 2 choices`);
      if (item.type === 'matrix') {
        if (!item.rows?.length || (item.columns?.length ?? 0) < 2) problems.push(`${where}: matrix needs rows, and at least 2 columns`);
      } else if (item.rows || item.columns) problems.push(`${where}: only matrix takes rows and columns`);
      checkRule(where, item.show_if);
      if (item.key) {
        if (sources.has(item.key)) problems.push(`${where}: the key "${item.key}" is used twice`);
        sources.set(item.key, { labels: labels.map(fold), usable: CONDITION_SOURCES.includes(item.type) && !item.show_if });
      }
    }
  }
  return problems;
}

function without(values: Record<string, unknown>): Record<string, unknown> {
  return Object.fromEntries(Object.entries(values).filter(([, value]) => value !== undefined));
}
