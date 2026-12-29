import { existsSync, readFileSync } from 'node:fs';

/** The parts of an OpenAPI 3.1 document this server reads. */
export interface Schema {
  $ref?: string;
  type?: string | string[];
  description?: string;
  properties?: Record<string, Schema>;
  required?: string[];
  items?: Schema;
  enum?: unknown[];
  format?: string;
  oneOf?: Schema[];
  allOf?: Schema[];
  additionalProperties?: boolean | Schema;
  [key: string]: unknown;
}

interface Param {
  $ref?: string;
  name: string;
  in: 'path' | 'query' | 'header';
  description?: string;
  required?: boolean;
  schema: Schema;
}

type Content = Record<string, { schema?: Schema; example?: unknown; examples?: Record<string, { value?: unknown }> }>;

interface RawOperation {
  operationId: string;
  summary: string;
  description: string;
  tags?: string[];
  parameters?: Param[];
  requestBody?: { required?: boolean; content: Content };
  responses: Record<string, { content?: Content }>;
  deprecated?: boolean;
  security: Record<string, unknown>[];
  'x-ork-scope': string | { by: string; when: Record<string, string> };
  'x-ork-cost': number;
  'x-ork-idempotent'?: 'required' | 'optional';
  'x-ork-if-match'?: boolean;
  'x-ork-audit'?: string;
}

export interface Document {
  paths: Record<string, Record<string, RawOperation>>;
  components: { schemas: Record<string, Schema>; parameters: Record<string, Param> };
}

export interface Operation {
  id: string;
  method: string;
  path: string;
  tag: string;
  summary: string;
  /** Every scope the operation may ask for: one, or one per entity type on the merged routes. */
  scopes: string[];
  /** 'none', 'key' (an application key) or 'player' (a key that acts for a player). */
  needs: 'none' | 'key' | 'player';
  params: Param[];
  readOnly: boolean;
  idempotent?: 'required' | 'optional';
  ifMatch: boolean;
  /** Why this server will not call it, or undefined when it will. */
  blocked?: string;
  raw: RawOperation;
}

/**
 * POST operations that change nothing. Same list as PolicySupport::READ_ONLY_OPERATIONS in the API, which the
 * document does not publish; test/catalog.test.ts fails when the two differ.
 */
export const READ_ONLY_POSTS = new Set([
  'createMyAuthorizationCheck',
  'queryReportsPopulation',
  'createReportsPopulationExport',
  'queryReportsAwards',
]);

const METHODS = ['get', 'post', 'put', 'patch', 'delete'];

export class Catalog {
  readonly operations: ReadonlyMap<string, Operation>;
  readonly #doc: Document;
  readonly #index: { op: Operation; strong: Set<string>; weak: Set<string> }[];

  constructor(doc: Document) {
    this.#doc = doc;
    const operations = new Map<string, Operation>();
    for (const [path, methods] of Object.entries(doc.paths)) {
      for (const method of METHODS) {
        const raw = methods[method];
        if (raw) operations.set(raw.operationId, this.#operation(path, method, raw));
      }
    }
    this.operations = operations;
    this.#index = [...operations.values()].map((op) => ({
      op,
      strong: new Set(words(`${op.id} ${op.summary} ${op.tag} ${op.path}`)),
      weak: new Set(words(op.raw.description)),
    }));
  }

  /** The document in build/, or the repository's when running from source. */
  static load(): Catalog {
    const found = ['./openapi.v2.json', '../../orkservice/Api/spec/openapi.v2.json']
      .map((path) => new URL(path, import.meta.url))
      .find((url) => existsSync(url));
    if (!found) throw new Error('openapi.v2.json not found: run "npm run build" in orkmcp/.');
    return new Catalog(JSON.parse(readFileSync(found, 'utf8')) as Document);
  }

  get tags(): string[] {
    return [...new Set([...this.operations.values()].map((op) => op.tag))];
  }

  /** For ids written in this server; ids from a caller go through `operations`. */
  get(id: string): Operation {
    const op = this.operations.get(id);
    if (!op) throw new Error(`The API document has no operation "${id}".`);
    return op;
  }

  /** Operations matching the words of a query, best first. Words that few operations use count for more. */
  search(query: string, filter: { tag?: string; writes: boolean }, limit: number): Operation[] {
    const pool = this.#index.filter(
      ({ op }) => !op.blocked && (filter.writes || op.readOnly) && (!filter.tag || op.tag === filter.tag),
    );
    const terms = [...new Set(words(query))].map((term) => {
      const uses = pool.filter((e) => e.strong.has(term) || e.weak.has(term)).length;
      return { term, weight: uses ? Math.log(1 + pool.length / uses) : 0 };
    });
    if (!terms.length) return pool.slice(0, limit).map((e) => e.op);
    return pool
      .map((e) => ({
        op: e.op,
        score: terms.reduce((sum, t) => sum + t.weight * (e.strong.has(t.term) ? 3 : e.weak.has(t.term) ? 1 : 0), 0),
      }))
      .filter((e) => e.score > 0)
      .sort((a, b) => b.score - a.score)
      .slice(0, limit)
      .map((e) => e.op);
  }

  describe(op: Operation): Record<string, unknown> {
    const body = op.raw.requestBody?.content['application/json'];
    const [status, response] = Object.entries(op.raw.responses).find(([code]) => code.startsWith('2')) ?? [];
    const answer = response?.content?.['application/json']?.schema;
    return {
      operation_id: op.id,
      call_with: op.blocked ? `not available here: ${op.blocked}` : op.readOnly ? 'ork_read' : 'ork_write',
      request: `${op.method.toUpperCase()} ${op.path}`,
      summary: op.summary,
      // Links between operations are written [text](op:operationId) in the document.
      description: op.raw.description.replace(/\[([^\]]+)\]\(op:(\w+)\)/g, '$1 ($2)'),
      ...(op.raw.deprecated && { deprecated: true }),
      params: Object.fromEntries(
        op.params
          .filter((p) => p.in !== 'header')
          .map((p) => [p.name, { in: p.in, required: p.required ?? false, description: p.description, ...this.#plain(p.schema) }]),
      ),
      ...(op.idempotent && { idempotency_key: op.idempotent }),
      ...(op.ifMatch && { if_match: 'required: the etag from a fresh read' }),
      ...(body?.schema && { body: this.#plain(body.schema) }),
      ...(body && { body_example: body.example ?? Object.values(body.examples ?? {})[0]?.value }),
      returns: answer ? { status, body: this.#shape(answer) } : { status, media_type: Object.keys(response?.content ?? {})[0] },
    };
  }

  #operation(path: string, method: string, raw: RawOperation): Operation {
    const scope = raw['x-ork-scope'];
    const scopes = typeof scope === 'string' ? [scope] : [...new Set(Object.values(scope.when))];
    const op: Operation = {
      id: raw.operationId,
      method,
      path,
      tag: raw.tags?.[0] ?? '',
      summary: raw.summary,
      scopes,
      needs: raw.security.some((s) => !Object.keys(s).length) ? 'none' : raw.security.some((s) => !('bearer' in s)) ? 'key' : 'player',
      params: (raw.parameters ?? []).map((p) => (p.$ref ? this.#doc.components.parameters[refName(p.$ref)]! : p)),
      readOnly: method === 'get' || READ_ONLY_POSTS.has(raw.operationId),
      idempotent: raw['x-ork-idempotent'],
      ifMatch: raw['x-ork-if-match'] ?? false,
      raw,
    };
    op.blocked = this.#blocked(op);
    return op;
  }

  /** What a language model should not do for a player, and what text tools cannot carry. */
  #blocked(op: Operation): string | undefined {
    if (op.scopes.includes('idp:integration')) return 'it belongs to the Amtgard identity provider';
    if (op.scopes.includes('admin:write')) return 'ORK administrator changes are made on the website';
    if (/^\/v2\/(me\/)?sessions(\/|$)/.test(op.path)) return 'sign-in sessions are managed outside this server';
    if (op.raw['x-ork-audit'] === 'respondent' && !op.readOnly) return 'survey answers are given by the player, on the website';
    const content = op.raw.requestBody?.content;
    if (content && !content['application/json']) return 'it uploads a file';
    const schema = content?.['application/json']?.schema;
    if (schema && this.#propertyNames(schema).some((name) => /password|secret/i.test(name))) return 'it takes a password';
    for (const [code, response] of Object.entries(op.raw.responses)) {
      const type = code.startsWith('2') ? Object.keys(response.content ?? {})[0] : undefined;
      if (type?.includes('openapi')) return 'use ork_describe_operation instead';
      if (type && type !== 'application/json' && !type.startsWith('text/')) return 'it returns a binary file';
    }
    return undefined;
  }

  #propertyNames(schema: Schema, seen = new Set<string>()): string[] {
    if (schema.$ref) {
      if (seen.has(schema.$ref)) return [];
      seen.add(schema.$ref);
    }
    const s = this.#resolve(schema);
    const children = [...Object.values(s.properties ?? {}), ...(s.items ? [s.items] : []), ...(s.oneOf ?? []), ...(s.allOf ?? [])];
    return [...Object.keys(s.properties ?? {}), ...children.flatMap((c) => this.#propertyNames(c, seen))];
  }

  #resolve(schema: Schema): Schema {
    return schema.$ref ? this.#doc.components.schemas[refName(schema.$ref)]! : schema;
  }

  /** The schema with references filled in and the ORK extensions left out. */
  #plain(schema: Schema, inside: string[] = []): Schema {
    if (schema.$ref) {
      return inside.includes(schema.$ref) ? { type: 'object' } : this.#plain(this.#resolve(schema), [...inside, schema.$ref]);
    }
    const out: Schema = {};
    for (const [key, value] of Object.entries(schema)) {
      if (key.startsWith('x-')) continue;
      if (key === 'properties') {
        out.properties = Object.fromEntries(
          Object.entries(schema.properties!).map(([name, child]) => [name, this.#plain(child, inside)]),
        );
      } else if (key === 'items') {
        out.items = this.#plain(schema.items!, inside);
      } else if (key === 'oneOf' || key === 'allOf') {
        out[key] = schema[key]!.map((child) => this.#plain(child, inside));
      } else {
        out[key] = value;
      }
    }
    return out;
  }

  /** A response schema as a short outline: each field with its type, and its values when they are fixed. */
  #shape(schema: Schema, inside: string[] = []): unknown {
    if (schema.$ref) {
      return inside.includes(schema.$ref) ? 'object' : this.#shape(this.#resolve(schema), [...inside, schema.$ref]);
    }
    if (schema.oneOf) {
      const real = schema.oneOf.find((s) => s.type !== 'null');
      return real ? this.#shape(real, inside) : 'null';
    }
    if (schema.allOf) {
      const parts = schema.allOf.map((s) => this.#shape(s, inside));
      return Object.assign({}, ...parts.filter((p) => typeof p === 'object'));
    }
    if (schema.properties) {
      return Object.fromEntries(
        Object.entries(schema.properties)
          .filter(([name]) => !(name === 'links' && inside.length === 1))
          .map(([name, child]) => [name, this.#shape(child, inside)]),
      );
    }
    if (schema.items) return [this.#shape(schema.items, inside)];
    const type = [schema.type ?? 'any'].flat().join('|');
    return schema.enum ? `${type}: ${schema.enum.join(', ')}` : schema.format ? `${type} (${schema.format})` : type;
  }
}

function refName(ref: string): string {
  return ref.slice(ref.lastIndexOf('/') + 1);
}

const STOP_WORDS = new Set('a an and are as at by do does find for from get how i in is it list me my of on or that the this to v2 what who with'.split(' '));

function words(text: string): string[] {
  return text
    .replace(/([a-z])([A-Z])/g, '$1 $2')
    .toLowerCase()
    .split(/[^a-z0-9]+/)
    .filter((w) => w.length > 1 && !STOP_WORDS.has(w))
    .map((w) => (w.length > 3 ? w.replace(/ies$/, 'y').replace(/([^s])s$/, '$1') : w));
}
