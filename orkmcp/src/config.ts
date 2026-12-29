export interface Config {
  /** Address the document's paths are appended to, with no trailing slash: https://ork.amtgard.com/api */
  baseUrl: string;
  apiKey?: string;
  sessionToken?: string;
  writes: boolean;
  /** Why this server does not write, for the model to pass on. */
  readOnlyBecause: string;
  /** Set when a hosted server serves many players, who cannot change its settings. */
  hosted?: boolean;
  /** Called when the ORK no longer accepts the session. */
  onSignedOut?: () => void;
  timeoutMs: number;
  /** Longest tool answer, in characters. */
  maxChars: number;
}

export const DEFAULT_BASE_URL = 'https://ork.amtgard.com/api';

const LOCAL_HOSTS = new Set(['localhost', '127.0.0.1', '[::1]']);

export function loadConfig(env: Record<string, string | undefined>): Config {
  const text = (name: string) => env[name]?.trim() || undefined;

  const baseUrl = secureUrl('ORK_API_BASE_URL', text('ORK_API_BASE_URL') ?? DEFAULT_BASE_URL);
  const apiKey = text('ORK_API_KEY');
  const sessionToken = text('ORK_SESSION_TOKEN');
  // Never quote the value: this message ends up in client logs.
  if (apiKey && !/^ork_(sk|pk)_\S+$/.test(apiKey)) {
    throw new Error('ORK_API_KEY is not an ORK application key (it should start with ork_sk_ or ork_pk_).');
  }
  if (sessionToken && !apiKey) {
    throw new Error('ORK_SESSION_TOKEN needs ORK_API_KEY as well: the API takes a session token only beside a key.');
  }

  return {
    baseUrl,
    apiKey,
    sessionToken,
    writes: flag('ORK_MCP_ENABLE_WRITES', text('ORK_MCP_ENABLE_WRITES')),
    readOnlyBecause: 'ORK_MCP_ENABLE_WRITES is not set',
    timeoutMs: positiveInt('ORK_MCP_TIMEOUT_MS', text('ORK_MCP_TIMEOUT_MS'), 30_000),
    maxChars: positiveInt('ORK_MCP_MAX_CHARS', text('ORK_MCP_MAX_CHARS'), 40_000),
  };
}

/** An address that credentials may be sent to, with no trailing slash. */
export function secureUrl(name: string, value: string): string {
  if (!URL.canParse(value)) throw new Error(`${name} is not a URL.`);
  const url = new URL(value);
  if (url.protocol !== 'https:' && !(url.protocol === 'http:' && LOCAL_HOSTS.has(url.hostname))) {
    throw new Error(`${name} must be https (http is accepted for localhost only): credentials are sent to it.`);
  }
  if (url.username || url.password || url.search || url.hash) {
    throw new Error(`${name} must not hold credentials, a query or a fragment.`);
  }
  return url.href.replace(/\/+$/, '');
}

function flag(name: string, value: string | undefined): boolean {
  if (value === undefined || value === '0' || value === 'false') return false;
  if (value === '1' || value === 'true') return true;
  throw new Error(`${name} must be 1 or 0.`);
}

export function positiveInt(name: string, value: string | undefined, fallback: number): number {
  if (value === undefined) return fallback;
  const n = Number(value);
  if (!Number.isInteger(n) || n < 1) throw new Error(`${name} must be a positive whole number.`);
  return n;
}
