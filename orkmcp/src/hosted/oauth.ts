import { type AuthInfo, OAuthError, OAuthErrorCode } from '@modelcontextprotocol/server';
import { Clients, destination } from './clients.ts';
import type { HostedConfig } from './config.ts';
import { randomToken, sha256, type Vault } from './crypto.ts';
import { consent, message } from './pages.ts';
import { SignIn, SignInError } from './signin.ts';
import { ACCESS_SECONDS, type Grant, type Store } from './store.ts';

export const READ_SCOPE = 'ork:read';
export const WRITE_SCOPE = 'ork:write';
const SCOPES = [READ_SCOPE, WRITE_SCOPE];

const FLOW_SECONDS = 600;
/** An app may ask twice with one refresh token when the first answer got lost. Later than this, somebody copied it. */
const REFRESH_AGAIN_SECONDS = 60;

/** One sign-in under way. It lives in a sealed cookie, which also ties it to the browser it began in. */
interface Flow {
  id: string;
  until: number;
  clientId: string;
  redirectUri: string;
  state?: string;
  challenge: string;
  mayWrite: boolean;
  /** Set once the player has agreed. */
  agreed?: { writes: boolean; nonce: string; verifier: string };
}

/**
 * The sign-in that apps expect of a remote MCP server. The app gets tokens of this server's own; who the player is comes
 * from idp.amtgard.com, whose tokens go no further than this process. Because that service knows this server as one app,
 * the player is asked here, for each connection, which app they are letting in.
 */
export class OAuth {
  readonly #config: HostedConfig;
  readonly #store: Store;
  readonly #vault: Vault;
  readonly #clients: Clients;
  readonly #signIn: SignIn;
  readonly metadata;

  constructor(config: HostedConfig, store: Store, vault: Vault) {
    this.#config = config;
    this.#store = store;
    this.#vault = vault;
    this.#clients = new Clients(config, vault);
    this.#signIn = new SignIn(config);
    const at = (path: string) => `${config.publicUrl}${path}`;
    this.metadata = {
      issuer: config.publicUrl,
      authorization_endpoint: at('/authorize'),
      token_endpoint: at('/token'),
      registration_endpoint: at('/register'),
      revocation_endpoint: at('/revoke'),
      response_types_supported: ['code'],
      response_modes_supported: ['query'],
      grant_types_supported: ['authorization_code', 'refresh_token'],
      code_challenge_methods_supported: ['S256'],
      token_endpoint_auth_methods_supported: ['none'],
      revocation_endpoint_auth_methods_supported: ['none'],
      scopes_supported: SCOPES,
      client_id_metadata_document_supported: true,
      authorization_response_iss_parameter_supported: true,
    };
  }

  // -- the player's browser --------------------------------------------------------------------------------------------

  async authorize(query: URLSearchParams): Promise<Response> {
    const clientId = query.get('client_id') ?? '';
    const redirectUri = query.get('redirect_uri') ?? '';
    const app = await this.#clients.find(clientId);
    // Until both are known to be good, nothing may be sent to the address in the request.
    if (!app) return message('This app is not known here', 'Remove the ORK from your app and add it again.');
    if (!this.#clients.accepts(app, redirectUri)) return message('This link does not lead back to the right app', 'Go back to your app and connect the ORK again.');

    const state = query.get('state') ?? undefined;
    const back = (error: string, description: string) => this.#toApp(redirectUri, { error, error_description: description, state });
    if (query.get('response_type') !== 'code') return back('unsupported_response_type', 'Only response_type=code is supported.');
    const challenge = query.get('code_challenge') ?? '';
    if (query.get('code_challenge_method') !== 'S256' || !/^[\w-]{43}$/.test(challenge)) return back('invalid_request', 'PKCE with S256 is required.');
    if (!this.#isThisServer(query)) return back('invalid_target', `The resource is ${this.#config.mcpUrl}.`);
    const asked = words(query.get('scope'));
    if (asked.length && !asked.some((scope) => SCOPES.includes(scope))) return back('invalid_scope', `The scopes are ${SCOPES.join(' and ')}.`);
    if ((state?.length ?? 0) > 1000 || clientId.length + redirectUri.length > 1500) return back('invalid_request', 'The request is too long.');

    const flow: Flow = {
      id: randomToken(),
      until: Date.now() + FLOW_SECONDS * 1000,
      clientId,
      redirectUri,
      state,
      challenge,
      mayWrite: !asked.length || asked.includes(WRITE_SCOPE),
    };
    return consent({ to: destination(redirectUri), name: app.name?.slice(0, 80), flow: flow.id, writes: flow.mayWrite, cookie: this.#cookie(flow) });
  }

  decide(form: URLSearchParams, request: Request): Response {
    const flow = this.#flow(form.get('flow'), request);
    const origin = request.headers.get('origin');
    if (!flow || (origin && origin !== 'null' && origin !== this.#config.publicUrl)) return expired();
    const decision = form.get('decision');
    if (decision !== 'read' && !(decision === 'write' && flow.mayWrite)) {
      return this.#toApp(flow.redirectUri, { error: 'access_denied', error_description: 'The player said no.', state: flow.state }, this.#cookie(flow, true));
    }
    const agreed = { writes: decision === 'write', nonce: randomToken(), verifier: randomToken() };
    return redirect(this.#signIn.start(flow.id, agreed.nonce, sha256(agreed.verifier)), this.#cookie({ ...flow, agreed }));
  }

  /** Back from idp.amtgard.com. */
  async callback(query: URLSearchParams, request: Request): Promise<Response> {
    const flow = this.#flow(query.get('state'), request);
    if (!flow?.agreed) return expired();
    const done = this.#cookie(flow, true);
    const code = query.get('code');
    if (!code) {
      console.error(`sign-in: the identity provider sent the player back with ${JSON.stringify(query.get('error')?.slice(0, 60) ?? 'nothing')}`);
      return this.#toApp(flow.redirectUri, { error: 'access_denied', error_description: 'The Amtgard sign-in was not completed.', state: flow.state }, done);
    }
    const { writes, nonce, verifier } = flow.agreed;
    let player;
    try {
      player = await this.#signIn.finish(code, nonce, verifier, destination(flow.redirectUri));
    } catch (error) {
      if (!(error instanceof SignInError)) throw error;
      return message(error.title, error.message, error.status);
    }
    const grantId = this.#store.addGrant({ clientId: flow.clientId, playerId: player.playerId, writes, session: player.session });
    const ours = this.#store.issue('code', grantId, { redirectUri: flow.redirectUri, challenge: flow.challenge });
    console.error(`sign-in: player ${player.playerId}, ${writes ? 'reading and changes' : 'reading only'}, for ${destination(flow.redirectUri)}`);
    return this.#toApp(flow.redirectUri, { code: ours, state: flow.state }, done);
  }

  // -- the app ----------------------------------------------------------------------------------------------------------

  async register(request: Request): Promise<Response> {
    const body = (await request.json().catch(() => null)) as Record<string, unknown> | null;
    const redirectUris = Array.isArray(body?.redirect_uris) ? body.redirect_uris : [];
    const good = redirectUris.length > 0 && redirectUris.length <= 5 && redirectUris.every((uri) => typeof uri === 'string' && uri.length <= 300 && this.#clients.mayReturnTo(uri));
    if (!good) {
      return refuse('invalid_redirect_uri', 'This server signs players in for Claude and for programs on their own computer. Ask its operator to add another address.');
    }
    const name = typeof body?.client_name === 'string' ? body.client_name.slice(0, 80) : undefined;
    return json(
      {
        client_id: this.#clients.register({ redirectUris, name }),
        client_id_issued_at: Math.floor(Date.now() / 1000),
        client_name: name,
        redirect_uris: redirectUris,
        grant_types: ['authorization_code', 'refresh_token'],
        response_types: ['code'],
        token_endpoint_auth_method: 'none',
      },
      201,
    );
  }

  token(form: URLSearchParams): Response {
    if (!this.#isThisServer(form)) return refuse('invalid_target', `The resource is ${this.#config.mcpUrl}.`);
    switch (form.get('grant_type')) {
      case 'authorization_code':
        return this.#redeemCode(form);
      case 'refresh_token':
        return this.#refresh(form);
      default:
        return refuse('unsupported_grant_type', 'Use authorization_code or refresh_token.');
    }
  }

  #redeemCode(form: URLSearchParams): Response {
    const code = form.get('code') ?? '';
    const found = this.#store.find('code', code);
    if (!found) return refuse('invalid_grant', 'The code is not valid.');
    if (!this.#store.redeem(code)) {
      this.end(found.grant);
      return refuse('invalid_grant', 'The code was used before.');
    }
    const { grant, bound } = found;
    const right =
      form.get('client_id') === grant.clientId && form.get('redirect_uri') === bound.redirectUri && sha256(form.get('code_verifier') ?? '') === bound.challenge;
    if (!right) {
      this.end(grant);
      return refuse('invalid_grant', 'The code was issued for another request.');
    }
    return this.#tokens(grant);
  }

  #refresh(form: URLSearchParams): Response {
    const token = form.get('refresh_token') ?? '';
    const found = this.#store.find('refresh', token);
    if (!found || form.get('client_id') !== found.grant.clientId) return refuse('invalid_grant', 'The refresh token is not valid.');
    if (!this.#store.redeem(token) && this.#store.secondsSince(found.used ?? 0) > REFRESH_AGAIN_SECONDS) {
      console.error(`sign-in: an old refresh token of player ${found.grant.playerId} came back; their connection is closed`);
      this.end(found.grant);
      return refuse('invalid_grant', 'The refresh token was used before.');
    }
    return this.#tokens(found.grant);
  }

  #tokens(grant: Grant): Response {
    return json({
      access_token: this.#store.issue('access', grant.id),
      token_type: 'Bearer',
      expires_in: ACCESS_SECONDS,
      refresh_token: this.#store.issue('refresh', grant.id),
      scope: scopesOf(grant).join(' '),
    });
  }

  /** RFC 7009: the answer is the same whether or not there was anything to revoke. */
  revoke(form: URLSearchParams): Response {
    const token = form.get('token') ?? '';
    const found = this.#store.find('refresh', token) ?? this.#store.find('access', token);
    if (found && form.get('client_id') === found.grant.clientId) this.end(found.grant);
    return json({});
  }

  /** For the SDK's bearer check. */
  async verifyAccessToken(token: string): Promise<AuthInfo> {
    const found = this.#store.find('access', token);
    if (!found) throw new OAuthError(OAuthErrorCode.InvalidToken, 'The access token is not valid.');
    return {
      token,
      clientId: found.grant.clientId,
      scopes: scopesOf(found.grant),
      expiresAt: found.expires,
      resource: new URL(this.#config.mcpUrl),
      extra: { grant: found.grant },
    };
  }

  /** Closes a player's connection here and in the ORK. */
  end(grant: Grant): void {
    if (this.#store.drop(grant.id)) void this.#signIn.end(grant.session);
  }

  async sweep(): Promise<void> {
    for (const session of this.#store.sweep()) await this.#signIn.end(session);
  }

  // -- pieces -----------------------------------------------------------------------------------------------------------

  #isThisServer(params: URLSearchParams): boolean {
    return params.getAll('resource').every((resource) => resource.replace(/\/$/, '') === this.#config.mcpUrl);
  }

  #toApp(redirectUri: string, params: Record<string, string | undefined>, cookie?: string): Response {
    const url = new URL(redirectUri);
    for (const [name, value] of Object.entries({ ...params, iss: this.#config.publicUrl })) {
      if (value !== undefined) url.searchParams.set(name, value);
    }
    return redirect(url.href, cookie);
  }

  #cookieName(id: string): string {
    // Browsers accept the __Host- prefix over https only, and refuse such a cookie from any other host name.
    return `${this.#config.publicUrl.startsWith('https:') ? '__Host-' : ''}ork-${id.slice(0, 16)}`;
  }

  /** Lax, because the player comes back from another site. */
  #cookie(flow: Flow, done = false): string {
    const secure = this.#config.publicUrl.startsWith('https:') ? '; Secure' : '';
    const [value, age] = done ? ['', 0] : [this.#vault.seal('flow', flow), FLOW_SECONDS];
    return `${this.#cookieName(flow.id)}=${value}; Path=/; HttpOnly; SameSite=Lax; Max-Age=${age}${secure}`;
  }

  #flow(id: string | null, request: Request): Flow | undefined {
    if (!id || !/^[\w-]{43}$/.test(id)) return undefined;
    const name = `${this.#cookieName(id)}=`;
    const sealed = request.headers.get('cookie')?.split(/; */).find((cookie) => cookie.startsWith(name))?.slice(name.length);
    const flow = sealed ? this.#vault.open<Flow>('flow', sealed) : undefined;
    return flow?.id === id && flow.until > Date.now() ? flow : undefined;
  }
}

const scopesOf = (grant: Grant) => (grant.writes ? SCOPES : [READ_SCOPE]);
const words = (text: string | null) => text?.split(' ').filter(Boolean) ?? [];
const expired = () => message('This sign-in has expired', 'Go back to your app and connect the ORK again.');

function redirect(to: string, cookie?: string): Response {
  return new Response(null, {
    status: 303,
    headers: { Location: to, 'Cache-Control': 'no-store', 'Referrer-Policy': 'no-referrer', ...(cookie ? { 'Set-Cookie': cookie } : {}) },
  });
}

export function json(body: unknown, status = 200, headers: Record<string, string> = {}): Response {
  return Response.json(body, { status, headers: { 'Cache-Control': 'no-store', ...headers } });
}

function refuse(error: string, description: string): Response {
  return json({ error, error_description: description }, 400);
}
