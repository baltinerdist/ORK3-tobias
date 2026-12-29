import { type Config, loadConfig, positiveInt, secureUrl } from '../config.ts';

export interface HostedConfig {
  /** Where players and their apps reach this server, with no trailing slash. Also the OAuth issuer. */
  publicUrl: string;
  /** The address a player gives their app: the OAuth resource. */
  mcpUrl: string;
  port: number;
  /** Keys for the store, cookies and client ids are derived from it. */
  secret: string;
  dbPath: string;
  idpUrl: string;
  idpClientId: string;
  idpClientSecret: string;
  /** Where a sign-in may return to, besides a program on the player's own computer. */
  redirectUris: string[];
  /** What every player's calls have in common: no session, and no writes until a player allows them. */
  ork: Config;
}

const CLAUDE_CALLBACKS = ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'];

export function loadHostedConfig(env: Record<string, string | undefined>): HostedConfig {
  const need = (name: string) => {
    const value = env[name]?.trim();
    if (!value) throw new Error(`${name} is not set.`);
    return value;
  };
  // A player's credentials come from their own sign-in, and so does leave to write.
  const { ORK_SESSION_TOKEN: _token, ORK_MCP_ENABLE_WRITES: _writes, ...rest } = env;
  const ork = loadConfig(rest);
  if (!ork.apiKey?.startsWith('ork_sk_')) throw new Error('ORK_API_KEY must be a secret key (ork_sk_) with the idp:sign_in scope.');

  const publicUrl = secureUrl('MCP_PUBLIC_URL', need('MCP_PUBLIC_URL'));
  if (new URL(publicUrl).pathname !== '/') throw new Error('MCP_PUBLIC_URL must have no path: the server needs a host name of its own.');
  const secret = need('MCP_SECRET');
  if (secret.length < 32) throw new Error('MCP_SECRET must be at least 32 characters (openssl rand -base64 48).');

  return {
    publicUrl,
    mcpUrl: `${publicUrl}/mcp`,
    port: positiveInt('PORT', env.PORT?.trim() || undefined, 8080),
    secret,
    dbPath: env.MCP_DB_PATH?.trim() || '/data/ork-mcp.sqlite',
    idpUrl: secureUrl('IDP_URL', env.IDP_URL?.trim() || 'https://idp.amtgard.com'),
    idpClientId: need('IDP_CLIENT_ID'),
    idpClientSecret: need('IDP_CLIENT_SECRET'),
    redirectUris: [
      ...CLAUDE_CALLBACKS,
      ...(env.MCP_REDIRECT_URIS ?? '').split(',').map((uri) => uri.trim()).filter(Boolean).map((uri) => secureUrl('MCP_REDIRECT_URIS', uri)),
    ],
    ork: {
      ...ork,
      readOnlyBecause: 'the player allowed only reading when they connected; to allow changes they disconnect the ORK in their app and connect it again',
      hosted: true,
    },
  };
}
