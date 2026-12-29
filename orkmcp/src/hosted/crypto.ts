import { createCipheriv, createDecipheriv, createHash, createHmac, hkdfSync, randomBytes, timingSafeEqual } from 'node:crypto';

export const randomToken = () => randomBytes(32).toString('base64url');
export const sha256 = (text: string) => createHash('sha256').update(text).digest('base64url');

/** Seals and signs what leaves this process: stored sessions, cookies and client ids. One key for each purpose. */
export class Vault {
  readonly #secret: string;

  constructor(secret: string) {
    this.#secret = secret;
  }

  #key(purpose: string): Buffer {
    return Buffer.from(hkdfSync('sha256', this.#secret, '', `ork-mcp ${purpose}`, 32));
  }

  seal(purpose: string, value: unknown): string {
    const iv = randomBytes(12);
    const cipher = createCipheriv('aes-256-gcm', this.#key(purpose), iv);
    const body = Buffer.concat([cipher.update(JSON.stringify(value), 'utf8'), cipher.final()]);
    return Buffer.concat([iv, cipher.getAuthTag(), body]).toString('base64url');
  }

  /** Undefined for anything this server did not seal for that purpose. */
  open<T>(purpose: string, sealed: string): T | undefined {
    try {
      const raw = Buffer.from(sealed, 'base64url');
      const decipher = createDecipheriv('aes-256-gcm', this.#key(purpose), raw.subarray(0, 12), { authTagLength: 16 });
      decipher.setAuthTag(raw.subarray(12, 28));
      return JSON.parse(Buffer.concat([decipher.update(raw.subarray(28)), decipher.final()]).toString('utf8')) as T;
    } catch {
      return undefined;
    }
  }

  sign(purpose: string, value: unknown): string {
    const body = Buffer.from(JSON.stringify(value)).toString('base64url');
    return `${body}.${this.#mac(purpose, body)}`;
  }

  verify<T>(purpose: string, signed: string): T | undefined {
    const [body, mac, more] = signed.split('.');
    if (!body || !mac || more !== undefined) return undefined;
    const good = Buffer.from(this.#mac(purpose, body));
    const given = Buffer.from(mac);
    if (good.length !== given.length || !timingSafeEqual(good, given)) return undefined;
    return JSON.parse(Buffer.from(body, 'base64url').toString('utf8')) as T;
  }

  #mac(purpose: string, body: string): string {
    return createHmac('sha256', this.#key(purpose)).update(body).digest('base64url');
  }
}
