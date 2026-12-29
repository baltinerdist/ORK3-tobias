import { randomUUID } from 'node:crypto';
import type { Operation } from './catalog.ts';
import type { Config } from './config.ts';

export const VERSION = '0.1.0';

export type ParamValue = string | number | boolean | (string | number)[];

export interface Call {
  params?: Record<string, ParamValue>;
  body?: Record<string, unknown>;
  ifMatch?: string;
  idempotencyKey?: string;
}

export interface Answer {
  /** The envelope of a JSON answer, or the text of an export. Null when the API sends no body. */
  body: unknown;
  idempotencyKey?: string;
}

/** CallError.status when the ORK may or may not have done what was asked. */
export const NO_ANSWER = -1;

/** A refusal, worded for the model that made the call. */
export class CallError extends Error {
  /** The HTTP status of the ORK's refusal, 0 when this server refused, or NO_ANSWER. */
  readonly status: number;

  constructor(message: string, status = 0) {
    super(message);
    this.status = status;
  }
}

const HINTS: Record<string, string> = {
  key_required: 'Set ORK_API_KEY for this server. An ORK administrator issues keys.',
  actor_required:
    'This needs a signed-in player: use an acting key (one that acts as its owner), or set ORK_SESSION_TOKEN beside the key.',
  insufficient_scope: 'An ORK administrator can issue a key with that scope.',
  idempotency_outcome_unknown: 'The first attempt may have been saved. Read the record before sending it again with a new key.',
};

/** For players of a hosted server, who hold no key. */
const HOSTED_HINTS: Record<string, string> = {
  ...HINTS,
  insufficient_scope: 'This server is not set up for that.',
  invalid_token: 'The sign-in to the ORK has ended. The user connects the ORK again in their app, then asks once more.',
};
HOSTED_HINTS.token_expired = HOSTED_HINTS.invalid_token!;

export class OrkClient {
  readonly #config: Config;

  constructor(config: Config) {
    this.#config = config;
  }

  async call(op: Operation, call: Call = {}): Promise<Answer> {
    if (op.blocked) throw new CallError(`${op.id} is not available through this server: ${op.blocked}.`);
    if (!op.readOnly && !this.#config.writes) {
      throw new CallError(`${op.id} changes ORK records, and this server may only read (${this.#config.readOnlyBecause}).`);
    }

    const url = this.#config.baseUrl + buildPath(op, call.params ?? {});
    const headers: Record<string, string> = {
      Accept: 'application/json, application/problem+json, text/*',
      'X-ORK-Client': `ORK-MCP/${VERSION} (node)`,
    };
    if (this.#config.apiKey) headers['X-Ork-Key'] = this.#config.apiKey;
    if (this.#config.sessionToken) headers.Authorization = `Bearer ${this.#config.sessionToken}`;
    if (call.body) headers['Content-Type'] = 'application/json';
    if (op.ifMatch) {
      if (!call.ifMatch) throw new CallError(`${op.id} needs if_match: read the record and pass its etag.`);
      headers['If-Match'] = call.ifMatch;
    }
    const idempotencyKey = op.idempotent ? (call.idempotencyKey ?? randomUUID()) : undefined;
    if (idempotencyKey) headers['Idempotency-Key'] = idempotencyKey;

    let response: Response;
    let text: string;
    try {
      response = await fetch(url, {
        method: op.method.toUpperCase(),
        headers,
        body: call.body && JSON.stringify(call.body),
        // A followed redirect would carry X-Ork-Key to wherever it points.
        redirect: 'manual',
        signal: AbortSignal.timeout(this.#config.timeoutMs),
      });
      text = await response.text();
    } catch (error) {
      throw new CallError(noAnswer(op, error, idempotencyKey), NO_ANSWER);
    }
    if (!response.ok) {
      const { message, code } = refusal(op, response, text, this.#config.hosted ? HOSTED_HINTS : HINTS, idempotencyKey);
      if (response.status === 401 && ['invalid_token', 'token_expired'].includes(code)) this.#config.onSignedOut?.();
      throw new CallError(message, response.status);
    }

    if (!text) return { body: null, idempotencyKey };
    const json = response.headers.get('content-type')?.includes('json');
    try {
      return { body: json ? JSON.parse(text) : text, idempotencyKey };
    } catch {
      throw new CallError(`${op.id}: the ORK answered ${response.status} with a body that is not valid JSON.`);
    }
  }
}

/** Path and query for a call. Checks names here, so a misspelt filter is an error and not a wider answer. */
export function buildPath(op: Operation, params: Record<string, ParamValue>): string {
  const known = new Map(op.params.filter((p) => p.in !== 'header').map((p) => [p.name, p]));
  const unknown = Object.keys(params).filter((name) => !known.has(name));
  if (unknown.length) {
    throw new CallError(`${op.id} has no parameter ${unknown.join(', ')}. It takes: ${[...known.keys()].join(', ') || 'none'}.`);
  }
  const missing = [...known.values()].filter((p) => p.required && params[p.name] === undefined);
  if (missing.length) throw new CallError(`${op.id} needs ${missing.map((p) => p.name).join(', ')}.`);

  const path = op.path.replace(/\{(\w+)\}/g, (_, name: string) => {
    const value = String(params[name]);
    const integer = known.get(name)?.schema.type === 'integer';
    // URL parsers resolve "." and ".." segments even when encoded, which would reach another operation.
    if (value === '' || /^\.{1,2}$/.test(value) || (integer && !/^\d+$/.test(value))) {
      throw new CallError(`${op.id}: ${name} must be ${integer ? 'a whole number' : 'a plain value'}.`);
    }
    return encodeURIComponent(value);
  });

  const query = new URLSearchParams();
  for (const [name, value] of Object.entries(params)) {
    if (known.get(name)!.in === 'query') query.set(name, Array.isArray(value) ? value.join(',') : String(value));
  }
  return query.size ? `${path}?${query}` : path;
}

function noAnswer(op: Operation, error: unknown, idempotencyKey?: string): string {
  const cause = error instanceof Error && error.cause instanceof Error ? error.cause : error;
  const reason = cause instanceof Error ? cause.message : String(cause);
  const next = op.readOnly
    ? ''
    : idempotencyKey
      ? ` The change may have been saved. To retry safely, send the same call with idempotency_key ${idempotencyKey}.`
      : ' The change may have been saved: read the record before trying again.';
  return `${op.id}: no answer from the ORK (${reason}).${next}`;
}

function refusal(op: Operation, response: Response, text: string, hints: Record<string, string>, idempotencyKey?: string) {
  let problem: { code?: string; title?: string; detail?: string; errors?: unknown; request_id?: string } | undefined;
  try {
    problem = JSON.parse(text);
  } catch {
    // A proxy or a web page in front of the API; handled below.
  }
  if (!problem?.code) {
    const front = response.status === 403 ? ' Something in front of the API (such as Cloudflare) may be blocking this client.' : '';
    return { message: `${op.id}: ${response.status}, and not from the ORK API.${front} Check ORK_API_BASE_URL.`, code: '' };
  }

  const lines = [`${op.id}: ${response.status} ${problem.code}. ${problem.detail ?? problem.title ?? ''}`.trim()];
  if (problem.errors) lines.push(`Errors: ${JSON.stringify(problem.errors)}`);
  const hint = hints[problem.code];
  if (hint) lines.push(hint);
  const wait = response.headers.get('retry-after');
  if (wait) lines.push(`Retry after ${wait} seconds.${idempotencyKey ? ` Use idempotency_key ${idempotencyKey}.` : ''}`);
  if (problem.request_id) lines.push(`Request id: ${problem.request_id}`);
  return { message: lines.join('\n'), code: problem.code };
}
