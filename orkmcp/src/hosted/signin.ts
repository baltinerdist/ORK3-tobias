import { VERSION } from '../client.ts';
import type { HostedConfig } from './config.ts';

/** A sign-in that did not work, worded for the player. */
export class SignInError extends Error {
  readonly title: string;
  readonly status: number;

  constructor(title: string, text: string, status: number) {
    super(text);
    this.title = title;
    this.status = status;
  }
}

const NAMES = { 'User-Agent': `ORK-MCP/${VERSION}`, 'X-ORK-Client': `ORK-MCP/${VERSION} (hosted)`, Accept: 'application/json' };

/** The two services behind a sign-in: idp.amtgard.com says who the player is, and the ORK opens a session for them. */
export class SignIn {
  readonly #config: HostedConfig;

  constructor(config: HostedConfig) {
    this.#config = config;
  }

  get #callback(): string {
    return `${this.#config.publicUrl}/callback`;
  }

  /** Where the player goes to sign in. */
  start(state: string, nonce: string, challenge: string): string {
    const query = new URLSearchParams({
      response_type: 'code',
      client_id: this.#config.idpClientId,
      redirect_uri: this.#callback,
      scope: 'openid',
      state,
      nonce,
      code_challenge: challenge,
      code_challenge_method: 'S256',
    });
    return `${this.#config.idpUrl}/oauth/authorize?${query}`;
  }

  /** Turns what the sign-in service sent back into an ORK session. The ID token is checked by the ORK, and kept by nobody. */
  async finish(code: string, nonce: string, verifier: string, app: string): Promise<{ playerId: number; session: string }> {
    const { idpUrl, idpClientId, idpClientSecret, ork } = this.#config;
    const tokens = await this.#post('idp', `${idpUrl}/oauth/token`, {
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({
        grant_type: 'authorization_code',
        client_id: idpClientId,
        client_secret: idpClientSecret,
        code,
        redirect_uri: this.#callback,
        code_verifier: verifier,
      }).toString(),
    });
    if (tokens.status !== 200 || typeof tokens.body.id_token !== 'string') {
      console.error(`sign-in: the identity provider answered ${tokens.status} ${tokens.body.error ?? 'without an id_token'}`);
      throw new SignInError('That sign-in did not work', 'Go back to your app and connect the ORK again.', 502);
    }

    const session = await this.#post('ork', `${ork.baseUrl}/v2/idp/sessions`, {
      headers: { 'Content-Type': 'application/json', 'X-Ork-Key': ork.apiKey! },
      body: JSON.stringify({ id_token: tokens.body.id_token, nonce, client: `ORK MCP: ${app}` }),
    });
    const { token, player_id } = session.body.data ?? {};
    if (session.status === 201 && token && player_id) return { playerId: player_id, session: token };
    if (session.status === 409) {
      throw new SignInError(
        'Your Amtgard account is not linked to an ORK player yet',
        'Sign in once on the ORK website with your Amtgard account. Then go back to your app and connect the ORK again.',
        409,
      );
    }
    if (session.status === 403 && session.body.code === 'account_restricted') {
      throw new SignInError('This ORK account cannot sign in', 'It is suspended or otherwise restricted. Your kingdom\'s officers can tell you more.', 403);
    }
    console.error(`sign-in: the ORK answered ${session.status} ${session.body.code ?? ''} ${session.body.request_id ?? ''}`);
    throw new SignInError('The ORK cannot sign you in right now', 'Try again in a few minutes.', 502);
  }

  /** Ends an ORK session that nobody holds any more. If it fails the session expires by itself. */
  async end(session: string): Promise<void> {
    const { ork } = this.#config;
    await fetch(`${ork.baseUrl}/v2/me/sessions/current`, {
      method: 'DELETE',
      headers: { ...NAMES, 'X-Ork-Key': ork.apiKey!, Authorization: `Bearer ${session}` },
      redirect: 'manual',
      signal: AbortSignal.timeout(10_000),
    })
      .then((response) => response.body?.cancel())
      .catch((error: unknown) => console.error(`sign-out: ${error instanceof Error ? error.message : error}`));
  }

  async #post(who: string, url: string, init: { headers: Record<string, string>; body: string }): Promise<{ status: number; body: Record<string, any> }> {
    let status = 0;
    try {
      // A followed redirect would carry the secrets along.
      const response = await fetch(url, { method: 'POST', headers: { ...NAMES, ...init.headers }, body: init.body, redirect: 'manual', signal: AbortSignal.timeout(10_000) });
      status = response.status;
      return { status, body: ((await response.json()) as Record<string, any> | null) ?? {} };
    } catch (error) {
      console.error(`sign-in: no usable answer from ${who} (${status || (error instanceof Error ? error.message : error)})`);
      return { status, body: {} };
    }
  }
}
