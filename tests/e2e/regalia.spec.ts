/**
 * Regalia Preferences: the player's Regalia page, end to end (local docker only).
 *
 * Accounts (password "password"), created by additive SQL in the local `ork`
 * database; never the user's own accounts:
 *   regalia_e2e_owner     the player (park 7, kingdom 1)
 *   regalia_e2e_officer   park edit authority over park 7
 *   regalia_e2e_stranger  a player of another kingdom
 *   regalia_e2e_maker     a player of another kingdom, the maker to assign
 * Override the usernames with ORK3_REGALIA_OWNER etc. if needed.
 *
 * Run: ORK3_E2E_BASE_URL=http://127.0.0.1:19081/orkui/ npx --no-install playwright test tests/e2e/regalia.spec.ts --project=chromium
 * Layout sweep with screenshots: add ORK3_REGALIA_SHOTS=<dir>.
 */
import { test, expect, Browser, Page } from '@playwright/test';
import * as fs from 'fs';
import * as path from 'path';

test.describe.configure({ mode: 'serial' });
test.setTimeout(180_000);

const PASS = process.env.ORK3_REGALIA_PASSWORD || 'password';
const U = {
  owner: process.env.ORK3_REGALIA_OWNER || 'regalia_e2e_owner',
  officer: process.env.ORK3_REGALIA_OFFICER || 'regalia_e2e_officer',
  stranger: process.env.ORK3_REGALIA_STRANGER || 'regalia_e2e_stranger',
  maker: process.env.ORK3_REGALIA_MAKER || 'regalia_e2e_maker',
};
const MAKER_PERSONA = 'Regalia E2E Maker';
const SHOTS = process.env.ORK3_REGALIA_SHOTS || '';

const NOTICE = 'Amtgard acknowledges that regalia may fit differently on different body types, including limb differences, users of mobility devices, etc. Please enter the best approximation of measurements as necessary and specify any special handling in the notes. Please do not enter private health information into the ORK.';
const WHO_CAN_SEE = "Your park and kingdom officers, your kingdom's regalia coordinators, and makers assigned to make something for you can see this.";

let ownerId = 0;

async function login(browser: Browser, user: string, opts: { width?: number; height?: number; dark?: boolean } = {}) {
  const ctx = await browser.newContext({ viewport: { width: opts.width ?? 1280, height: opts.height ?? 900 } });
  await ctx.addInitScript((dark) => {
    try { localStorage.setItem('ork_theme', dark ? 'dark' : 'light'); } catch (e) { /* storage blocked */ }
    // The test accounts have no email: "Skip for now" on the recovery-email prompt.
    try { sessionStorage.setItem('emp_skipped', '1'); } catch (e) { /* storage blocked */ }
  }, !!opts.dark);
  const page = await ctx.newPage();
  await page.goto('./index.php?Route=Login');
  await page.fill('input[name="username"]', user);
  await page.fill('input[name="password"]', PASS);
  await page.click('button[type="submit"], input[type="submit"]');
  await page.waitForURL(/Route=Player\/profile\/\d+/, { timeout: 20_000 });
  const id = parseInt(page.url().match(/Player\/profile\/(\d+)/)![1], 10);
  await dismissWhatsNew(page);
  return { ctx, page, id };
}

async function dismissWhatsNew(page: Page) {
  const overlay = page.locator('#wn-overlay.wn-open');
  if (await overlay.count()) {
    await page.evaluate(() => { const w = window as any; if (typeof w.wnDismiss === 'function') { w.wnDismiss(); } });
    await expect(overlay).toHaveCount(0);
  }
}

async function openRegalia(page: Page, id: number) {
  await page.goto(`./index.php?Route=Regalia/profile/${id}`);
  await dismissWhatsNew(page);
}

/** The visible input for a field (shared measurements appear on more than one tab). */
function field(page: Page, key: string) {
  return page.locator(`.rg-input[data-key="${key}"]:visible`).first();
}

async function ensureUnit(page: Page, unit: 'in' | 'cm') {
  const radio = page.locator(`input[name="rg-unit"][value="${unit}"]`);
  if (!(await radio.isChecked())) {
    await Promise.all([page.waitForEvent('load'), page.locator(`label[for="rg-unit-${unit}"]`).click()]);
    await expect(page.locator(`input[name="rg-unit"][value="${unit}"]`)).toBeChecked();
  }
}

/** Choose a silhouette as the owner and wait for its save. */
async function pickShape(page: Page, shape: string) {
  const input = page.locator(`input[name="rg-silhouette"][value="${shape}"]`);
  if (await input.isChecked()) return;
  const saved = page.waitForResponse((r) => r.url().includes('RegaliaAjax/save'));
  await page.locator(`label[for="rg-shape-${shape}"]`).click();
  expect((await (await saved).json()).status).toBe(0);
  await expect(page.locator(`.rg-figure[data-silhouette="${shape}"]`)).toBeVisible();
}

test('the player edits their own profile on the figure', async ({ browser }) => {
  const { ctx, page, id } = await login(browser, U.owner);
  ownerId = id;
  // The page's own reloads (save, unit switch) must never ask about leaving.
  const dialogs: string[] = [];
  page.on('dialog', (d) => { dialogs.push(d.type()); d.dismiss().catch(() => {}); });

  // The entry on the player profile.
  const entry = page.locator('#pn-regalia-btn');
  await expect(entry).toBeVisible();
  await Promise.all([page.waitForURL(/Route=Regalia\/profile\/\d+/), entry.click()]);
  await dismissWhatsNew(page);

  await expect(page.locator('.rg-notice')).toHaveText(NOTICE);
  await expect(page.locator('.rg-who')).toContainText(WHO_CAN_SEE);

  // Four standing silhouettes only.
  const shapes = page.locator('input[name="rg-silhouette"]');
  await expect(shapes).toHaveCount(4);
  expect(await shapes.evaluateAll((els) => els.map((e) => (e as HTMLInputElement).value))).toEqual(['tapered', 'straight', 'curved', 'full']);
  await expect(page.locator('#rg-page')).not.toContainText(/seated|wheelchair/i);

  await ensureUnit(page, 'in');

  // Start from an empty sash loop: clearing a field deletes it.
  await page.locator('.rg-tab[data-garment="sash"]').click();
  if (await field(page, 'sash_loop').inputValue() !== '') {
    await field(page, 'sash_loop').fill('');
    await Promise.all([page.waitForEvent('load'), page.locator('#rg-save').click()]);
    await page.locator('.rg-tab[data-garment="sash"]').click();
    await expect(field(page, 'sash_loop')).toHaveValue('');
  }

  // Pick Curved: it saves on its own and redraws the figure.
  if (await page.locator('input[name="rg-silhouette"][value="curved"]').isChecked()) {
    await pickShape(page, 'straight');
  }
  const shapeSave = page.waitForRequest((r) => r.url().includes('RegaliaAjax/save') && r.method() === 'POST');
  await page.locator('label[for="rg-shape-curved"]').click();
  const shapeBody = (await shapeSave).postData() || '';
  expect(new URLSearchParams(shapeBody).get('Silhouette')).toBe('curved');
  await expect(page.locator('.rg-figure[data-silhouette="curved"]')).toBeVisible();

  // Sash tab, then type on the figure. Only the edited field is sent.
  await page.locator('.rg-tab[data-garment="sash"]').click();
  await expect(page.locator('.rg-line[data-key="sash_loop"]:visible').first()).toBeVisible();
  await field(page, 'sash_loop').fill('62.5');
  await expect(page.locator('#rg-savebar')).toBeVisible();
  const saveReq = page.waitForRequest((r) => r.url().includes('RegaliaAjax/save') && r.method() === 'POST');
  await Promise.all([page.waitForEvent('load'), page.locator('#rg-save').click()]);
  const params = new URLSearchParams((await saveReq).postData() || '');
  expect([...params.keys()]).toEqual(['Fields[sash_loop]']);
  expect(params.get('Fields[sash_loop]')).toBe('62.5');

  // After the reload: the value, its month, the silhouette.
  await page.reload();
  await page.locator('.rg-tab[data-garment="sash"]').click();
  await expect(field(page, 'sash_loop')).toHaveValue('62.5');
  await expect(page.locator('.rg-updated[data-key="sash_loop"]:visible').first()).toContainText(/Updated [A-Z][a-z]{2} \d{4}/);
  await expect(page.locator('input[name="rg-silhouette"][value="curved"]')).toBeChecked();

  // Centimetres: the unit saves first, then the page redraws from the server.
  await ensureUnit(page, 'cm');
  await page.locator('.rg-tab[data-garment="sash"]').click();
  await expect(field(page, 'sash_loop')).toHaveValue('158.75');
  await ensureUnit(page, 'in');
  await page.locator('.rg-tab[data-garment="sash"]').click();
  await expect(field(page, 'sash_loop')).toHaveValue('62.5');

  // A bad value is caught before it is sent.
  await field(page, 'sash_loop').fill('62.5555');
  await page.locator('#rg-save').click();
  await expect(page.locator('#rg-status')).toContainText(/three decimals|decimal/i);
  await page.locator('#rg-discard').click();
  await expect(field(page, 'sash_loop')).toHaveValue('62.5');
  expect(dialogs).toEqual([]);
  await ctx.close();
});

test('unsaved edits are not lost to a reload or by leaving', async ({ browser }) => {
  const { ctx, page, id } = await login(browser, U.owner);
  await openRegalia(page, id);
  await page.locator('.rg-tab[data-garment="belt"]').click();
  const before = await field(page, 'belt_tail').inputValue();
  const typed = before === '8.5' ? '8.75' : '8.5';
  await field(page, 'belt_tail').fill(typed);

  // Adding a maker reloads the page, so it waits for the edit to be saved or discarded.
  const sent: string[] = [];
  page.on('request', (r) => { if (r.url().includes('RegaliaAjax/')) sent.push(r.url()); });
  await page.locator('#rg-maker-search').click();
  await page.locator('#rg-maker-search').pressSequentially('Regalia E2E Mak', { delay: 30 });
  await page.locator('#rg-maker-results .kn-ac-item', { hasText: MAKER_PERSONA }).first().click();
  await page.locator('#rg-maker-add').click();
  await expect(page.locator('#rg-maker-msg')).toContainText('Save or discard');
  expect(sent).toEqual([]);
  await expect(field(page, 'belt_tail')).toHaveValue(typed);

  // Leaving the page asks first.
  const asked = new Promise<string>((resolve) => page.once('dialog', (d) => { resolve(d.type()); d.dismiss().catch(() => {}); }));
  await page.close({ runBeforeUnload: true });
  expect(await asked).toBe('beforeunload');
  await ctx.close();
});

test('edits saved before a failed unit switch are not sent again', async ({ browser }) => {
  const { ctx, page, id } = await login(browser, U.owner);
  await openRegalia(page, id);
  await page.locator('.rg-tab[data-garment="belt"]').click();
  const before = await field(page, 'belt_tail').inputValue();
  const typed = before === '7.5' ? '7.25' : '7.5';
  await field(page, 'belt_tail').fill(typed);

  // The edits save; the unit save then fails.
  const bodies: string[] = [];
  await page.route(/RegaliaAjax\/save\//, (route) => {
    const body = route.request().postData() || '';
    bodies.push(body);
    if (new URLSearchParams(body).has('Unit')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ status: 1, error: 'Please choose inches or centimetres.', field: 'Unit' }) });
    }
    return route.continue();
  });
  await page.locator('label[for="rg-unit-cm"]').click();
  await expect(page.locator('#rg-toast')).toContainText('inches or centimetres');
  await expect(page.locator('input[name="rg-unit"][value="in"]')).toBeChecked();
  expect(bodies.map((b) => [...new URLSearchParams(b).keys()])).toEqual([['Fields[belt_tail]'], ['Unit']]);
  await expect(page.locator('#rg-savebar')).toBeHidden();
  await expect(field(page, 'belt_tail')).toHaveValue(typed);
  expect(await field(page, 'belt_tail').getAttribute('data-orig')).toBe(typed);
  await ctx.close();
});

test('a replaced session is reported, not thrown', async ({ browser }) => {
  const { ctx, page, id } = await login(browser, U.owner);
  await openRegalia(page, id);
  await page.route(/RegaliaAjax\/save\//, (route) => route.fulfill({ status: 200, contentType: 'text/html', body: '<!DOCTYPE html><html><body>Login</body></html>' }));
  await page.locator('.rg-tab[data-garment="belt"]').click();
  const before = await field(page, 'belt_tail').inputValue();
  await field(page, 'belt_tail').fill(before === '9.25' ? '9.5' : '9.25');
  await page.locator('#rg-save').click();
  await expect(page.locator('#rg-status')).toContainText(/sign in again/i);
  // Nothing reloaded, and the typed value is still there to save later.
  await expect(page.locator('#rg-savebar')).toBeVisible();
  await ctx.close();
});

test('a stranger is refused and sees no entry', async ({ browser }) => {
  const { ctx, page } = await login(browser, U.stranger);
  await page.goto(`./index.php?Route=Player/profile/${ownerId}`);
  await dismissWhatsNew(page);
  await expect(page.locator('#pn-regalia-btn')).toHaveCount(0);
  await openRegalia(page, ownerId);
  await expect(page.locator('body')).toContainText('You do not have access to this regalia profile.');
  await expect(page.locator('.rg-input')).toHaveCount(0);
  await ctx.close();
});

test('an officer reads the profile and assigns a maker', async ({ browser }) => {
  const { ctx, page } = await login(browser, U.officer);
  await page.goto(`./index.php?Route=Player/profile/${ownerId}`);
  await dismissWhatsNew(page);
  await expect(page.locator('#pn-regalia-btn')).toBeVisible();
  await openRegalia(page, ownerId);

  // Read only: the value as text, no inputs in the profile, a Print button.
  await page.locator('.rg-tab[data-garment="sash"]').click();
  await expect(page.locator('.rg-value[data-key="sash_loop"]:visible').first()).toContainText('62.5 in');
  await expect(page.locator('#rg-profile input, #rg-profile textarea, #rg-profile select')).toHaveCount(0);
  await expect(page.locator('#rg-print')).toBeVisible();
  await expect(page.locator('.rg-who')).toHaveCount(0);

  // Assign the maker to the sash through the global search.
  const card = page.locator('#rg-assignments');
  await expect(card).toBeVisible();
  await card.locator('#rg-assign-search').click();
  await card.locator('#rg-assign-search').pressSequentially('Regalia E2E Mak', { delay: 30 });
  const item = card.locator('.kn-ac-item', { hasText: MAKER_PERSONA }).first();
  await expect(item).toBeVisible({ timeout: 10_000 });
  await item.click();
  await card.locator('#rg-assign-garment').selectOption('sash');
  await Promise.all([page.waitForEvent('load'), card.locator('#rg-assign-btn').click()]);
  await expect(page.locator('#rg-assignments tr[data-assignment-id]', { hasText: MAKER_PERSONA })).toHaveCount(1);
  if (SHOTS) {
    fs.mkdirSync(SHOTS, { recursive: true });
    await page.locator('.rg-tab[data-garment="sash"]').click();
    await page.screenshot({ path: path.join(SHOTS, 'officer-1280-light.png'), fullPage: true });
    const narrow = await login(browser, U.officer, { width: 360, dark: true });
    await openRegalia(narrow.page, ownerId);
    const scroll = await narrow.page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(scroll).toBeLessThanOrEqual(1);
    await narrow.page.screenshot({ path: path.join(SHOTS, 'officer-360-dark.png'), fullPage: true });
    await narrow.ctx.close();
  }
  await ctx.close();
});

test("the recipient's own page lists no assignments", async ({ browser }) => {
  const { ctx, page } = await login(browser, U.owner);
  await openRegalia(page, ownerId);
  await expect(page.locator('#rg-assignments')).toHaveCount(0);
  await expect(page.locator('#rg-page')).not.toContainText(MAKER_PERSONA);
  await ctx.close();
});

test('the officer removes the assignment after an in-page confirmation', async ({ browser }) => {
  const { ctx, page } = await login(browser, U.officer);
  await openRegalia(page, ownerId);
  const row = page.locator('#rg-assignments tr[data-assignment-id]', { hasText: MAKER_PERSONA }).first();
  await row.locator('.rg-asg-remove').click();
  await expect(row.locator('.rg-confirm')).toBeVisible();
  await Promise.all([page.waitForEvent('load'), row.locator('.rg-confirm-yes').click()]);
  await expect(page.locator('#rg-assignments tr[data-assignment-id]', { hasText: MAKER_PERSONA })).toHaveCount(0);
  await ctx.close();
});

/**
 * Every silhouette and garment at desktop and phone width, light and dark:
 * no sideways scroll, no two line labels overlapping, every label inside the
 * page. Screenshots go to ORK3_REGALIA_SHOTS when it is set.
 */
for (const width of [1280, 360]) {
  for (const dark of [false, true]) {
    test(`layout at ${width}px, ${dark ? 'dark' : 'light'}`, async ({ browser }) => {
      const { ctx, page, id } = await login(browser, U.owner, { width, height: 900, dark });
      // The Regalia entry on the player's own profile reads as a button in both themes.
      const entry = page.locator('#pn-regalia-btn');
      await expect(entry).toBeVisible();
      const look = await entry.evaluate((el) => { const cs = getComputedStyle(el); return { color: cs.color, bg: cs.backgroundColor }; });
      expect(look.color).not.toBe(look.bg);
      expect(look.color).not.toBe('rgb(99, 179, 237)'); // the global dark link color
      if (SHOTS && width === 1280) {
        fs.mkdirSync(SHOTS, { recursive: true });
        await page.locator('.pn-hero').screenshot({ path: path.join(SHOTS, `profile-hero-${dark ? 'dark' : 'light'}.png`) });
      }
      await openRegalia(page, id);
      if (SHOTS) fs.mkdirSync(SHOTS, { recursive: true });
      for (const shape of ['tapered', 'straight', 'curved', 'full']) {
        await pickShape(page, shape);
        for (const garment of ['head', 'hood', 'sash', 'belt', 'surcoat']) {
          await page.locator(`.rg-tab[data-garment="${garment}"]`).click();
          const problems = await page.evaluate(() => {
            const out: string[] = [];
            const doc = document.documentElement;
            if (doc.scrollWidth > window.innerWidth + 1) out.push(`scrollWidth ${doc.scrollWidth} > ${window.innerWidth}`);
            const labels = Array.from(document.querySelectorAll('.rg-labels.is-active .rg-mlabel')) as HTMLElement[];
            if (!labels.length) out.push('no labels found');
            const rects = labels.filter((l) => l.offsetParent !== null).map((l) => ({ k: l.dataset.key, r: l.getBoundingClientRect() }));
            for (let i = 0; i < rects.length; i++) {
              const a = rects[i].r;
              const box = document.getElementById('rg-area')!.getBoundingClientRect();
              if (a.left < box.left || a.right > box.right || a.right > window.innerWidth) out.push(`${rects[i].k} outside its card`);
              for (let j = i + 1; j < rects.length; j++) {
                const b = rects[j].r;
                if (a.left < b.right - 1 && b.left < a.right - 1 && a.top < b.bottom - 1 && b.top < a.bottom - 1) out.push(`${rects[i].k} overlaps ${rects[j].k}`);
              }
            }
            return out;
          });
          expect(problems, `${shape}/${garment}`).toEqual([]);
          if (SHOTS) {
            await page.locator('.rg-garment-area').screenshot({ path: path.join(SHOTS, `${width}-${dark ? 'dark' : 'light'}-${shape}-${garment}.png`) });
          }
        }
      }
      if (SHOTS) await page.screenshot({ path: path.join(SHOTS, `${width}-${dark ? 'dark' : 'light'}-page.png`), fullPage: true });
      // Leave the profile as the first test set it.
      await pickShape(page, 'curved');
      await ctx.close();
    });
  }
}
