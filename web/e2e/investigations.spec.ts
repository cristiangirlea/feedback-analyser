import { expect, test, type Page } from '@playwright/test';
import { reviewer } from './seed_investigations';
import { STORED_MARKER, WEB_ORIGIN, UNREACHABLE_WEB_ORIGIN } from './support';

const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true });
const change = (page: Page) => page.getByLabel(/^What changed/);
const narrow = async (page: Page) => expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

test('queue pages keep their status, waiting count and links at 320 pixels', async ({ page }) => {
  const r = await reviewer(page);
  await page.setViewportSize({ width: 320, height: 800 });
  await page.goto('/');
  await page.getByRole('link', { name: 'Investigations', exact: true }).click();
  await expect(page.getByRole('link', { name: '3 waiting' })).toBeVisible();
  const rows = page.locator('main li');
  await expect(rows).toHaveCount(2);
  await expect(rows.first()).toContainText(`Investigation ${r.rows[0].id}`);
  await expect(rows.first()).toContainText('failed because it ran out of time');
  await expect(rows.first()).toContainText(`Started by ${r.starter}`);
  await expect(rows.last()).toContainText(`Approved by ${r.starter}`);
  await expect(rows.first().getByRole('link', { name: 'Umbrellas 1' })).toHaveAttribute('href', `/themes/${r.rows[0].theme.id}`);
  await narrow(page);
  await page.getByRole('link', { name: 'Stopped', exact: true }).click();
  await expect(rows).toHaveCount(1);
  await expect(rows).toContainText('reached the tool call limit');
  await expect(page.getByRole('link', { name: '3 awaiting approval' })).toBeVisible();
  await page.getByRole('link', { name: 'Awaiting approval', exact: true }).click();
  await expect(page).toHaveURL(/status=awaiting_approval$/);
  await page.getByRole('link', { name: 'Next investigations' }).click();
  await expect(page).toHaveURL(/status=awaiting_approval&cursor=/);
  await expect(rows).toHaveCount(1);
  const address = page.url();
  await rows.getByRole('link', { name: /^Investigation / }).click();
  await page.getByRole('link', { name: 'Back to the queue' }).click();
  await expect(page).toHaveURL(address);
  await page.getByRole('link', { name: 'Cancelled', exact: true }).click();
  await expect(page.locator('main')).toContainText('start one from an open theme');
  await r.api.dispose();
});

test('a theme and its dated alert start separate investigations and a busy theme links to the queue', async ({ page }) => {
  test.slow();
  const r = await reviewer(page);
  const busy = r.rows.find((row) => row.status === 'running')!;
  await page.goto(`/themes/${busy.theme.id}`);
  await button(page, 'Start investigation').click();
  await expect(page.locator('main').getByRole('alert')).toContainText('already running');
  await expect(page.getByRole('link', { name: 'Open the queue' })).toHaveAttribute('href', '/investigations');
  const direct = r.pending(1);
  await page.goto(`/themes/${direct.theme.id}`);
  await button(page, 'Start investigation').click();
  await expect(page).toHaveURL(/\/investigations\/\d+$/);
  const run = await r.read(page.url().split('/').slice(-2).join('/'));
  expect(run.theme.id).toBe(direct.theme.id);
  expect(run.alert_id).toBeNull();
  await page.goto('/themes');
  await page.getByRole('link', { name: 'Next themes' }).click();
  await expect(page.getByRole('link', { name: '! Alert' })).toBeVisible();
  const board = page.url();
  await page.getByRole('link', { name: '! Alert' }).click();
  await button(page, 'Investigate the week of 2026-11-09').click();
  await expect(page).toHaveURL(/\/investigations\/\d+$/);
  await expect(page.locator('main')).toContainText('Alert for the week of 2026-11-09');
  await expect(page.locator('main')).toContainText('the analysis service is not set up', { timeout: 25_000 });
  await page.goto(board);
  await button(page, 'Investigate the week of 2026-11-09').click();
  await expect(page).toHaveURL(/\/investigations\/\d+$/);
  await expect(page.locator('main')).toContainText('Alert for the week of 2026-11-09');
  await r.api.dispose();
});

test('viewer reads literal quotes, periods and deleted sources without editing controls', async ({ page }) => {
  const r = await reviewer(page, 'viewer');
  const waiting = r.pending(1);
  await r.show(waiting);
  await expect(page.locator('main form, main button')).toHaveCount(0);
  await expect(page.getByRole('heading', { name: 'Possible cause (a guess)' })).toBeVisible();
  await expect(page.getByText('The comments disagree: some are negative and some are not.')).toBeVisible();
  await expect(page.getByRole('complementary')).toContainText('25.0%');
  await expect(page.getByRole('complementary')).toContainText('50.0%');
  await expect(page.getByRole('link', { name: /^1 negative from 2026-11-09/ })).toHaveAttribute('href',
    `/comments?workspace=${r.workspace}&theme=${waiting.theme.id}&theme_sentiment=negative&from=2026-11-09&to=2026-11-15`);
  await page.goto(`/themes/${waiting.theme.id}`);
  await expect(page.locator('main form, main button')).toHaveCount(0);
  const [lost, approved] = r.rows.filter((row) => row.status === 'approved');
  await r.show(approved);
  await expect(page.locator('blockquote').last()).toContainText('<script>alert(1)</script> [link](https://example.invalid/)');
  await expect(page.locator('blockquote a, blockquote script')).toHaveCount(0);
  await expect(page.getByRole('link', { name: /^Comment / }).first()).toHaveAttribute('href', /^\/comments\/\d+$/);
  await expect(page.locator('main')).toContainText('2026-11-05 10:00 UTC · Rating 3');
  await r.show(lost);
  await expect(page.getByText('source deleted', { exact: true })).toHaveCount(2);
  await expect(page.getByText('No evidence remains for this draft.')).toBeVisible();
  await expect(page.getByRole('link', { name: /^Comment / })).toHaveCount(0);
  await r.api.dispose();
});

test('viewer downloads only approved files in the current workspace', async ({ page }) => {
  const r = await reviewer(page, 'viewer');
  const approved = r.rows.find((row) => row.status === 'approved')!;
  const waiting = r.pending(1);
  const foreign = (await r.read('investigations', true))[0];
  await r.show(waiting);
  await expect(page.getByRole('link', { name: /^Download / })).toHaveCount(0);
  await r.show(approved);
  for (const [format, label, extension, mime] of [['json', 'JSON', 'json', 'application/json'], ['markdown', 'Markdown', 'md', 'text/markdown']]) {
    const path = (id: number) => `/investigations/${id}/export?format=${format}`;
    const link = page.getByRole('link', { name: `Download ${label}` });
    await expect(link).toHaveAttribute('href', path(approved.id));
    const file = await page.request.get(path(approved.id));
    expect(file.status()).toBe(200);
    const filename = `investigation-${approved.id}.${extension}`;
    expect(file.headers()['content-disposition']).toBe(`attachment; filename="${filename}"`);
    expect(file.headers()['content-type'].split(';')[0]).toBe(mime);
    expect(file.headers()['x-content-type-options']).toBe('nosniff');
    expect(file.headers()['cache-control']).toContain('no-store');
    expect(await file.text()).toContain('source deleted');
    if (format === 'json') expect((await file.json()).id).toBe(approved.id);
    const [download] = await Promise.all([page.waitForEvent('download'), link.click()]);
    expect(download.suggestedFilename()).toBe(filename);
    for (const [id, status] of [[waiting.id, 409], [foreign.id, 404]]) {
      const refusal = await page.request.get(path(id));
      expect(refusal.status()).toBe(status);
      expect(refusal.headers()['content-disposition']).toBeUndefined();
    }
  }
  await r.api.dispose();
});

test('an approved draft can be downloaded after its investigation failed', async ({ page }) => {
  const r = await reviewer(page, 'viewer');
  const failed = r.rows.find((row) => row.status === 'failed' && row.decision === 'approved')!;
  await r.show(failed);
  await expect(page.locator('main')).toContainText('The draft was approved, but the investigation failed afterwards');
  const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('link', { name: 'Download Markdown' }).click()]);
  expect(download.suggestedFilename()).toBe(`investigation-${failed.id}.md`);
  await page.context().clearCookies();
  await page.getByRole('link', { name: 'Download JSON' }).click();
  await expect(page).toHaveURL(/\/login/);
  await r.api.dispose();
});

test('nothing can be downloaded from an investigation that failed before a decision', async ({ page }) => {
  const r = await reviewer(page, 'viewer');
  await r.show(r.rows.find((row) => row.status === 'failed' && !row.decision)!);
  await expect(page.getByRole('link', { name: /^Download / })).toHaveCount(0);
  await r.api.dispose();
});

test('a refused quote keeps all edits, and saving shows the masked draft and replacement evidence', async ({ page }) => {
  const r = await reviewer(page);
  const run = r.pending(1);
  await r.show(run);
  const newId = (await r.read(`themes/${run.theme.id}/segments?per_page=5`))[2].comment_id;
  const text = `${STORED_MARKER} Ada Lovelace`;
  await change(page).fill(text);
  await page.getByLabel(/^Possible cause/).fill(`${STORED_MARKER} Cold weather`);
  await page.getByLabel(/^Action text/).fill(`${STORED_MARKER} Check the route`);
  await page.getByLabel('Kind of action').selectOption('help_article');
  await page.getByLabel('Drop row 1').check();
  await page.getByLabel('Quote 2').fill('number 2');
  await page.getByLabel(/^Add a comment/).fill(String(newId));
  const added = page.getByLabel('Quote 3');
  await added.fill('An invented quotation');
  await button(page, 'Save').click();
  await expect(page.locator('main').getByRole('alert')).toContainText('Evidence row 3');
  await expect(added).toBeFocused();
  await expect(added).toHaveAccessibleDescription(/Evidence row 3/);
  await expect(added).toHaveValue('An invented quotation');
  await expect(change(page)).toHaveValue(text);
  await expect(page.getByLabel('Drop row 1')).toBeChecked();
  expect(page.url()).not.toContain(STORED_MARKER);
  await added.fill('Umbrella');
  await button(page, 'Save').click();
  await expect(page.getByRole('status').filter({ hasText: 'Masking changed' })).toBeVisible();
  await expect(change(page)).toHaveValue(/\[PER\]/);
  await expect(page.getByLabel('Quote 1')).toHaveValue('number 2');
  await page.reload();
  await expect(page.getByLabel('Quote 2')).toHaveValue('Umbrella');
  await expect(page.getByLabel('Kind of action')).toHaveValue('help_article');
  await expect(page.getByLabel(/^Possible cause/)).toHaveValue(/Cold weather/);
  await expect(page.getByLabel(/^Action text/)).toHaveValue(/Check the route/);
  await r.api.dispose();
});

test('unsaved edits stay while a figure is checked and leaving the page asks first', async ({ page }) => {
  const r = await reviewer(page);
  const run = r.pending(1);
  await page.goto('/investigations?status=awaiting_approval');
  await page.getByRole('link', { name: 'Next investigations' }).click();
  await page.getByRole('link', { name: `Investigation ${run.id}` }).click();
  const address = page.url();
  await change(page).fill('Not saved yet');
  const [figures] = await Promise.all([page.waitForEvent('popup'), page.getByRole('link', { name: /^2 mentions from 2026-11-09/ }).click()]);
  await expect(figures).toHaveURL(/\/comments\?/);
  await figures.close();
  let asked = 0;
  page.on('dialog', async (dialog) => {
    asked += 1;
    expect(dialog.type()).toBe('beforeunload');
    await dialog.dismiss();
  });
  await page.getByRole('link', { name: 'Themes', exact: true }).click();
  await expect.poll(() => asked).toBe(1);
  await page.evaluate(() => { setTimeout(() => history.back()); });
  await expect.poll(() => asked).toBe(2);
  expect(page.url()).toBe(address);
  await expect(change(page)).toHaveValue('Not saved yet');
  await r.api.dispose();
});

test('the second of two saves keeps its stale text and opens the new revision separately', async ({ page }) => {
  const r = await reviewer(page);
  const run = r.pending(1);
  const other = await page.context().newPage();
  await r.show(run);
  await r.show(run, other);
  await change(page).fill(`${STORED_MARKER} First edit`);
  await change(other).fill('My second edit');
  await button(page, 'Save').click();
  await expect(page.getByText('Draft saved.')).toBeVisible();
  await button(other, 'Save').click();
  await expect(other.locator('main').getByRole('alert')).toContainText('was saved again after you opened it');
  await expect(change(other)).toHaveValue('My second edit');
  const [fresh] = await Promise.all([other.waitForEvent('popup'), other.getByRole('link', { name: /latest draft/ }).click()]);
  await expect(change(fresh)).toHaveValue(/First edit/);
  await expect(change(other)).toHaveValue('My second edit');
  await r.api.dispose();
});

test('field, masking and session refusals keep the text and posts require the site origin', async ({ page }) => {
  const r = await reviewer(page);
  const run = r.pending(1);
  await r.show(run);
  const path = `/actions/investigations/${run.id}`;
  expect((await page.request.post(`${path}/approve`, { headers: { Origin: UNREACHABLE_WEB_ORIGIN }, data: { revision: 1, confirm: 'yes' } })).status()).toBe(403);
  expect((await page.request.post(`${path}/reject`, { headers: { Origin: WEB_ORIGIN }, data: { revision: 1 } })).status()).toBe(422);
  const text = 'Keep this change';
  await change(page).fill(text);
  await button(page, 'Save').click();
  await expect(page.locator('main').getByRole('alert')).toContainText('could not mask');
  await expect(change(page)).toHaveValue(text);
  await change(page).fill('x'.repeat(1201));
  await button(page, 'Save').click();
  await expect(change(page)).toHaveAccessibleDescription(/on one line .* 360 characters/);
  await expect(change(page)).toBeFocused();
  await expect(change(page)).toHaveValue('x'.repeat(1201));
  await r.limitRequests();
  await change(page).fill(text);
  await button(page, 'Save').click();
  await expect(page.locator('main').getByRole('alert')).toContainText('Too many attempts');
  await expect(change(page)).toHaveValue(text);
  await page.context().clearCookies();
  await button(page, 'Save').click();
  await expect(page.locator('main').getByRole('alert')).toContainText('session has ended');
  await expect(change(page)).toHaveValue(text);
  expect(page.url()).toBe(`${WEB_ORIGIN}/investigations/${run.id}`);
  await r.api.dispose();
});

for (const [action, decision, theme] of [['Approve', 'approved', 2], ['Reject', 'rejected', 3]] as const) {
  test(`${action} needs a saved draft and confirmation by keyboard at 320 pixels`, async ({ page }) => {
    const r = await reviewer(page);
    const run = r.pending(theme);
    await page.setViewportSize({ width: 320, height: 800 });
    await r.show(run);
    await narrow(page);
    async function tabTo(name: string) {
      for (let i = 0; i < 35; i++) {
        await page.keyboard.press('Tab');
        if (await page.locator(`${name}:focus`).count()) return;
      }
      throw new Error(`Tab did not reach ${name}`);
    }
    await expect(button(page, action)).toBeDisabled();
    await expect(change(page)).toBeEnabled();
    await tabTo('#changed');
    await page.keyboard.press('Control+a');
    await page.keyboard.type(`${STORED_MARKER} Checked dates`);
    await expect(page.getByText(/unsaved changes/)).toBeVisible();
    for (const label of ['Approve', 'Reject']) {
      await expect(button(page, label)).toBeDisabled();
      await expect(page.getByLabel(`Yes, ${label.toLowerCase()} this draft`)).toBeDisabled();
    }
    await tabTo('main button[type=submit]');
    await page.keyboard.press('Enter');
    await expect(page.getByText('Draft saved.')).toBeVisible();
    await expect(button(page, action)).toBeDisabled();
    await tabTo('main input[type=checkbox]:not([disabled]):not([name])');
    const tick = page.getByLabel(`Yes, ${action.toLowerCase()} this draft`);
    for (let i = 0; i < 12 && !(await tick.evaluate((el) => el === document.activeElement)); i++) await page.keyboard.press('Tab');
    await expect(tick).toBeFocused();
    await page.keyboard.press('Space');
    await page.keyboard.press('Tab');
    await expect(button(page, action)).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.locator('main')).toContainText(`${decision[0].toUpperCase() + decision.slice(1)} by editor`);
    await expect(page.locator('main form')).toHaveCount(0);
    const current = await r.read(`investigations/${run.id}`);
    expect(current.decision).toBe(decision);
    expect(current.draft.changed).toContain('Checked dates');
    await r.api.dispose();
  });
}
