import { randomToken } from './crypto.ts';

const escape = (text: string) => text.replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);

const STYLE = `
:root{color-scheme:light dark;--line:#8886;--accent:#7a1f1f}
body{font:16px/1.5 system-ui,sans-serif;margin:0;display:grid;place-items:center;min-height:100vh}
main{max-width:28rem;padding:2rem 1.25rem}
h1{font-size:1.4rem;line-height:1.25;text-wrap:balance}
button{font:inherit;display:block;width:100%;padding:.75rem;margin:.6rem 0;border:1px solid var(--line);border-radius:.5rem;background:transparent;color:inherit;cursor:pointer}
button.main{background:var(--accent);border-color:var(--accent);color:#fff}
button:focus-visible{outline:3px solid Highlight;outline-offset:2px}
small{opacity:.8}`;

/** `body` is markup: escape whatever goes into it. */
function page(title: string, body: string, status = 200, headers: Record<string, string> = {}): Response {
  const nonce = randomToken();
  return new Response(
    `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>${escape(title)}</title><style nonce="${nonce}">${STYLE}</style><main><h1>${escape(title)}</h1>${body}</main></html>`,
    {
      status,
      headers: {
        'Content-Type': 'text/html; charset=utf-8',
        'Cache-Control': 'no-store',
        // No form-action: browsers apply it to the whole chain of redirects after the form, which ends at the app.
        'Content-Security-Policy': `default-src 'none'; style-src 'nonce-${nonce}'; frame-ancestors 'none'; base-uri 'none'`,
        'X-Frame-Options': 'DENY',
        'X-Content-Type-Options': 'nosniff',
        'Referrer-Policy': 'no-referrer',
        ...headers,
      },
    },
  );
}

export function message(title: string, text: string, status = 400): Response {
  return page(title, `<p>${escape(text)}</p>`, status);
}

export function consent(o: { to: string; name?: string; flow: string; writes: boolean; cookie: string }): Response {
  const button = (value: string, label: string, main = false) =>
    `<button name="decision" value="${value}"${main ? ' class="main"' : ''}>${label}</button>`;
  return page(
    `Let ${o.to} use the ORK as you?`,
    `${o.name ? `<p>It calls itself “${escape(o.name)}”.</p>` : ''}
<p>It will see what you can see when signed in to the ORK.${
      o.writes ? ' If you allow changes, it can also do what you can do there: recommend players and, if you are an officer, take attendance, plan courts and change records.' : ''
    }</p>
<form method="post" action="/authorize/decision"><input type="hidden" name="flow" value="${escape(o.flow)}">
${o.writes ? button('write', 'Allow reading and changes', true) + button('read', 'Allow reading only') : button('read', 'Allow reading', true)}
${button('cancel', 'Cancel')}</form>
<p><small>Next you sign in with your Amtgard account. This site never sees your password. Continue only if you started this yourself, in that app.</small></p>`,
    200,
    { 'Set-Cookie': o.cookie },
  );
}
