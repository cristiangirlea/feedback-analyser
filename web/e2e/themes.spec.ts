import { readFileSync } from 'node:fs';
import { expect, test, type Page } from '@playwright/test';
import { COMMENTS_FILE, PASSWORD, SESSION_COOKIE, STORED_MARKER, WEB_ORIGIN, UNREACHABLE_WEB_ORIGIN, rawRequest, apiContext, unique, type Person } from './support';

test.use({ javaScriptEnabled: false });

type Theme = { id: number; status: string; member_count: number; name: string; version: number; named_by: string };
type Segment = { id: number; masked_text: string };
type List<T> = { data: T[]; meta: { total: number; next_cursor: string | null } };
const { person, owner, bulk } = JSON.parse(readFileSync(COMMENTS_FILE, 'utf8')) as {
  person: Person; owner: string; bulk: { workspace: number; owner: string; source: number };
};

async function review(page: Page, role = 'editor', large = false) {
  const api = await apiContext();
  const workspace = large ? bulk.workspace : person.own.id;
  const path = `/api/v1/workspaces/${workspace}`;
  const headers = { Authorization: `Bearer ${large ? bulk.owner : owner}` };
  const invited = await api.post(`${path}/members`, { headers, data: { role, email: `${unique(role)}@example.test` } });
  expect(invited.status()).toBe(201);
  const registered = await api.post('/api/v1/register', { data: { name: role, password: PASSWORD, invitation: (await invited.json()).data.secret } });
  expect(registered.status()).toBe(201);
  const token = (await registered.json()).data.token as string;
  await page.context().addCookies([{ name: SESSION_COOKIE, value: token, url: WEB_ORIGIN, httpOnly: true, secure: true, sameSite: 'Strict' }]);

  async function read<T>(address: string): Promise<T> {
    const response = await api.get(`${path}/themes${address}`, { headers: { Authorization: `Bearer ${token}` } });
    expect(response.status(), address).toBe(200);
    return response.json();
  }
  async function list<T>(address: string) {
    const rows: T[] = [];
    let cursor: string | null = null;
    do {
      const result: List<T> = await read(`${address}${cursor ? '&cursor=' + encodeURIComponent(cursor) : ''}`);
      rows.push(...result.data);
      cursor = result.meta.next_cursor;
      if (!cursor) expect(rows).toHaveLength(result.meta.total);
    } while (cursor);
    return rows;
  }
  async function theme(name: string) {
    const found = (await list<Theme>('?per_page=50')).find((row) => row.name === name);
    expect(found, name).toBeDefined();
    return found!;
  }
  async function show(name: string) {
    const current = await theme(name);
    await page.goto(`/themes/${current.id}`);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);
    return current;
  }
  const members = async (id: number) => (await list<Segment>(`/${id}/segments?per_page=50`)).map((row) => row.id);
  const button = (name: string) => page.getByRole('button', { name, exact: true });
  const link = (name: string) => page.getByRole('link', { name, exact: true });
  async function confirm(name: string) {
    await page.getByRole('checkbox', { name: /^Yes,/ }).check();
    await button(name).click();
  }
  async function post(id: number, action: string, form: Record<string, string | number>) {
    return page.request.post(`/actions/themes/${id}/${action}`, { headers: { Origin: WEB_ORIGIN }, form, maxRedirects: 0 });
  }
  async function remaining() {
    const answer = await api.get('/api/v1/me', { headers: { Authorization: `Bearer ${token}` } });
    expect(answer.status()).toBe(200);
    expect(answer.headers()['x-ratelimit-limit']).toBe('120');
    return Number(answer.headers()['x-ratelimit-remaining']);
  }
  return { api, token, path, read, list, theme, show, members, button, link, confirm, post, remaining };
}

async function join(page: Page, theme: number) {
  const result = await page.request.post(process.env.THEME_FIXTURE_ORIGIN!, { form: { theme } });
  expect(result.status()).toBe(200);
  return Number(await result.text());
}

test('viewer sees marked evidence and cannot accept', async ({ page }) => {
  const r = await review(page, 'viewer');
  const current = await r.show('Delivery');
  await expect(page.locator('main form')).toHaveCount(0);
  await expect(page.getByText('Late  <b>parcels</b>')).toBeVisible();
  await expect(page.locator('main b')).toHaveCount(0);
  await expect(page.getByTestId('masked-label').first()).toHaveText('[PERSON]');
  await expect(page.locator('main')).not.toContainText('##########');
  await page.getByRole('link', { name: 'Open comment' }).first().click();
  await expect(page.getByTestId('comment-text')).toContainText('[EMAIL]');
  expect((await r.post(current.id, 'accept', { version: current.version })).headers().location).toContain('error=forbidden');
  expect((await r.theme('Delivery')).version).toBe(current.version);
  await r.api.dispose();
});

test('accept returns to the list within the token budget and rejects a stale press', async ({ page }) => {
  const r = await review(page);
  const proposed = await r.theme('Delivery');
  const stale = await page.context().newPage();
  await stale.goto(`/themes/${proposed.id}`);
  const before = await r.remaining();
  await page.goto(`/themes/${proposed.id}`);
  await r.button('Accept theme').click();
  await expect(page.getByText('The theme is now active.')).toBeVisible();
  await expect(page).toHaveURL(/\/themes\?notice=accept$/);
  const used = before - await r.remaining() - 1;
  expect(used).toBeLessThanOrEqual(15);
  console.log('Open, accept and return:', used);
  await stale.getByRole('button', { name: 'Accept theme' }).click();
  await expect(stale.getByRole('alert')).toContainText('Nothing was changed');
  expect((await r.theme('Delivery')).status).toBe('active');
  await stale.close();
  await r.api.dispose();
});

test('rename clears a failed name and requires re-entry', async ({ page }) => {
  const r = await review(page);
  const shop = await r.show('Shop');
  const name = page.getByLabel('Theme name');
  await name.fill('x'.repeat(81));
  await r.button('Rename theme').click();
  await expect(name).toHaveAttribute('aria-invalid', 'true');
  await expect(name).toBeFocused();
  await expect(page.locator('#name-error')).toContainText('labels that replace personal details');
  await expect(name).toHaveValue('');
  await name.fill('Masking failure');
  await r.button('Rename theme').click();
  await expect(page.locator('#name-error')).toContainText('Enter the name again');
  await expect(name).toHaveValue('');
  await expect(name).toHaveAttribute('required', '');
  await r.button('Rename theme').click();
  await expect(name).toBeFocused();
  expect(page.url()).not.toContain('Masking');
  expect((await r.theme('Shop')).version).toBe(shop.version);
  await name.fill(`${STORED_MARKER} Ada Lovelace`);
  await r.button('Rename theme').click();
  await expect(page.getByRole('heading', { level: 1 })).toContainText('[PER]');
  expect(page.url()).not.toContain(STORED_MARKER);
  await r.api.dispose();
});

test('archive keeps members and an old address links to the current theme', async ({ page }) => {
  const r = await review(page);
  const depot = await r.show('Depot');
  await r.link('Archive theme').click();
  await r.confirm('Archive theme');
  await expect(page.locator('main form')).toHaveCount(0);
  expect((await r.theme('Depot')).status).toBe('archived');
  expect(await r.members(depot.id)).toHaveLength(1);
  await page.goto(`/themes/${depot.id}?version=${depot.version}`);
  await r.link('Open current theme').click();
  await expect(page.getByRole('alert')).toHaveCount(0);
  await r.link('All themes').click();
  await expect(page.getByRole('region', { name: 'Archived' })).toContainText('Depot');
  await r.api.dispose();
});

test('merge includes a member who joins after confirmation opens', async ({ page }) => {
  const r = await review(page);
  const packing = await r.show('Packing');
  const postage = await r.theme('Postage');
  const links = page.getByRole('link', { name: /^Merge into / });
  await expect(links).toHaveCount(6);
  await expect(links.last()).toHaveText('Merge into Dispatch');
  await r.link('Merge into Postage').click();
  await expect(page.getByLabel('Destination theme')).toHaveValue(`${postage.id}:${postage.version}`);
  await r.button('Review merge').click();
  await expect(page.locator('main form')).toContainText('Packing (1 segment)');
  await expect(page.locator('main form')).toContainText('Postage (1 segment)');
  await expect(page.locator('main form')).toContainText('including any that join before you confirm');
  await expect(page.locator('form[method=post] [name=suggestion_id]')).toHaveCount(1);
  const joined = await join(page, packing.id);
  await r.confirm('Merge themes');
  await expect(page.getByText('The themes were merged.')).toBeVisible();
  expect(await r.members(packing.id)).toHaveLength(0);
  expect(await r.members(postage.id)).toContain(joined);
  await r.api.dispose();
});

test('move and move back take precedence over earlier rules', async ({ page }) => {
  const r = await review(page);
  const source = await r.show('Returns');
  const destination = await r.theme('Exchange');
  const before = await r.members(source.id);
  const moved = before[0];
  const into = `${destination.id}:${destination.version}`;
  while (!await page.locator(`option[value="${into}"]`).count()) {
    await r.link('More active destinations').click();
  }
  await page.getByLabel('Destination theme').selectOption(into);
  await r.button('Move selected segments').click();
  await expect(page.locator('#move-error')).toBeVisible();
  await page.locator(`[name=segment-${moved}]`).check();
  await page.getByLabel('Destination theme').selectOption(into);
  await r.button('Move selected segments').click();
  expect(await r.members(source.id)).toEqual([before[1]]);
  expect(await r.members(destination.id)).toContain(moved);
  const current = await r.theme('Exchange');
  const back = await r.post(current.id, 'move', {
    version: current.version, into: `${source.id}:${(await r.theme('Returns')).version}`, [`segment-${moved}`]: 'yes',
  });
  expect(back.headers().location).toContain('notice=move');
  expect(await r.members(source.id)).toEqual(before);
  await r.api.dispose();
});

test('partial suggestion splits only its own parts and can be merged back', async ({ page }) => {
  const r = await review(page);
  const original = await r.show('Bags');
  const ids = await r.members(original.id);
  await r.link('Split this theme').click();
  const ticks = page.locator('[data-group] input');
  await expect(ticks).toHaveCount(2);
  await expect(ticks.first()).toBeChecked();
  await expect(ticks.last()).toBeChecked();
  await expect(page.locator('[data-group] [data-segment]')).toHaveCount(2);
  await expect(page.locator('[data-group] [data-segment]').first()).toHaveAttribute('data-segment', String(ids[0]));
  await expect(page.locator('[data-group] [data-segment]').last()).toHaveAttribute('data-segment', String(ids[1]));
  await r.confirm('Split theme');
  expect(await r.members(original.id)).toEqual([ids[2]]);
  const active = await r.list<Theme>('?status=active&per_page=50');
  const created = active.filter((row) => row.id > original.id && row.member_count === 1);
  const part = (await Promise.all(created.map(async (row) => ({ row, ids: await r.members(row.id) })))).find((item) => item.ids[0] === ids[0])!;
  const into = await r.theme('Bags');
  const result = await r.post(part.row.id, 'merge', { version: part.row.version, into: `${into.id}:${into.version}`, confirm: 'yes' });
  expect(result.headers().location).toContain('notice=merge');
  expect(await r.members(original.id)).toEqual([ids[0], ids[2]]);
  await r.api.dispose();
});

test('a joining member makes the changed split tick stale', async ({ page }) => {
  const r = await review(page);
  const source = await r.show('Baskets');
  const ids = await r.members(source.id);
  await r.link('Split theme').click();
  const groups = page.locator('[data-group] input');
  await groups.first().check();
  await groups.last().check();
  const joined = await join(page, source.id);
  expect((await r.theme('Baskets')).version).toBe(source.version);
  await r.confirm('Split theme');
  await expect(page.getByRole('alert')).toContainText('Nothing was changed');
  expect(await r.members(source.id)).toEqual([...ids, joined]);
  await r.api.dispose();
});

test('selecting every group leaves the theme empty', async ({ page }) => {
  const r = await review(page);
  const source = await r.show('Tracking');
  await r.link('Split theme').click();
  await expect(page.locator('main')).toContainText('this theme will be left empty');
  await r.confirm('Split theme');
  await expect(page.locator('#split-error')).toBeVisible();
  await expect(page.locator('[data-group] input').first()).toBeFocused();
  for (const tick of await page.locator('[data-group] input').all()) await tick.check();
  await r.confirm('Split theme');
  await expect(page.getByText('This theme is now empty.', { exact: false })).toBeVisible();
  expect(await r.members(source.id)).toEqual([]);
  await r.api.dispose();
});

test('six rows use marked spans even when masked text repeats', async ({ page }) => {
  const r = await review(page);
  const delivery = await r.theme('Delivery');
  await page.goto(`/themes/${delivery.id}?per_page=6`);
  const rows = page.locator('#segments ~ form [data-segment]');
  await expect(rows).toHaveCount(6);
  await expect(rows.nth(2).getByTestId('masked-label')).toHaveText('[EMAIL]');
  await expect(rows.nth(3).getByTestId('masked-label')).toHaveText('[EMAIL]');
  await expect(rows.nth(5).getByTestId('masked-label')).toHaveText('[PHONE]');
  await expect(page.locator('main')).not.toContainText('########');
  await r.api.dispose();
});

test('theme list paging follows the API cursors', async ({ page }) => {
  const r = await review(page, 'viewer', true);
  await page.goto('/themes');
  await r.link('Archived and merged themes').click();
  const section = page.getByRole('region', { name: 'proposed' });
  await expect(section.getByRole('link', { name: '5 themes' })).toBeVisible();
  await r.link('Next proposed themes').click();
  await r.link('Next proposed themes').click();
  await expect(r.link('Umbrellas 48')).toBeVisible();
  await r.api.dispose();
});

test('group counts open a paged list of only the offered members', async ({ page }) => {
  const r = await review(page, 'editor', true);
  const large = await r.show('Umbrellas 1');
  const split = await r.read<{ data: { groups: { ids: number[] }[] } }>(`/${large.id}/split`);
  const ids = split.data.groups[1].ids;
  await r.link('Split theme').click();
  await page.locator('[data-group="1"] a').first().click();
  const seen: number[] = [];
  do {
    seen.push(...await page.locator('[data-segment]').evaluateAll((nodes) => nodes.map((node) => Number(node.getAttribute('data-segment')))));
    if (!await r.link('Next segments').count()) break;
    await r.link('Next segments').click();
  } while (true);
  expect(seen).toEqual(ids);
  await expect(page.locator('[data-segment]')).toContainText('Umbrella number 101 leaked.');
  await r.api.dispose();
});

test('a long suggestion shows the number of surviving parts and offers five', async ({ page }) => {
  const r = await review(page, 'editor', true);
  await r.show('Umbrellas 1');
  await r.link('Split this theme').click();
  await expect(page.getByText('The run found 7 parts. Only the first five are shown.')).toBeVisible();
  await expect(page.locator('[data-group] input:checked')).toHaveCount(5);
  await r.api.dispose();
});

test('moving the last segment on a page offers the first page', async ({ page }) => {
  const r = await review(page, 'editor', true);
  const source = await r.theme('Umbrellas 1');
  await page.goto(`/themes/${source.id}?per_page=50#segments`);
  const rows = page.locator('#segments ~ form [data-segment]');
  const first = await rows.first().getAttribute('data-segment');
  await r.link('Next segments').click();
  await r.link('Next segments').click();
  await expect(rows).toHaveCount(1);
  await rows.getByRole('checkbox').check();
  await page.getByLabel('Destination theme').selectOption({ index: 1 });
  await r.button('Move selected segments').click();
  await expect(page.getByText('The selected segments were moved.')).toBeInViewport();
  await expect(page.getByText('No more segments on this page.')).toBeVisible();
  await r.link('First page of segments').click();
  await expect(rows).toHaveCount(50);
  await expect(rows.first()).toHaveAttribute('data-segment', first!);
  await r.api.dispose();
});

test('move preserves the member page and offers further destinations', async ({ page }) => {
  const r = await review(page, 'editor', true);
  const large = await r.show('Umbrellas 1');
  await r.link('Next segments').click();
  const rows = page.locator('#segments ~ form [data-segment]');
  const first = await rows.first().getAttribute('data-segment');
  const second = await rows.last().getAttribute('data-segment');
  await r.link('More proposed destinations').click();
  await expect(page.getByLabel('Destination theme')).toContainText('Umbrellas 46');
  await r.link('More active destinations').click();
  await expect(page.getByLabel('Destination theme')).toContainText('Umbrellas 3');
  await page.getByLabel('Destination theme').selectOption({ index: 1 });
  await r.button('Move selected segments').click();
  await expect(rows.first()).toHaveAttribute('data-segment', first!);
  await rows.first().getByRole('checkbox').check();
  await page.getByLabel('Destination theme').selectOption({ index: 1 });
  await r.button('Move selected segments').click();
  await expect(page.getByText('The selected segments were moved.')).toBeInViewport();
  await expect(rows.first()).toHaveAttribute('data-segment', second!);
  expect(await r.members(large.id)).not.toContain(Number(first));
  await r.api.dispose();
});

test('theme handlers enforce the origin, input bounds and confirmation', async ({ page }) => {
  const r = await review(page);
  const current = await r.theme('Refund');
  const url = `/actions/themes/${current.id}/accept`;
  const form = { Origin: WEB_ORIGIN, 'Content-Type': 'application/x-www-form-urlencoded' };
  for (const [headers, body, status] of [
    [{ ...form, Origin: 'https://other.example.test' }, 'version=1', 403],
    [{ ...form, 'Content-Type': 'application/json' }, '{}', 415],
    [form, 'x'.repeat(8193), 413],
    [form, 'version=%ff', 400],
  ] as const) {
    expect((await rawRequest('POST', url, headers, body)).status).toBe(status);
  }
  for (const action of ['archive', 'merge', 'split']) {
    const reply = await r.post(current.id, action, { version: current.version });
    expect(reply.headers().location).toContain('error=confirm');
  }
  await r.api.dispose();
});

test('theme handler clears a refused session on 401', async ({ page }) => {
  const r = await review(page);
  const current = await r.theme('Refund');
  await page.context().addCookies([{ name: SESSION_COOKIE, value: 'expired', url: WEB_ORIGIN }]);
  const reply = await r.post(current.id, 'archive', { version: current.version, confirm: 'yes' });
  expect(reply.headers().location).toBe('/login?expired=1');
  expect((await page.context().cookies()).find((c) => c.name === SESSION_COOKIE)).toBeUndefined();
  await r.api.dispose();
});

for (const action of ['archive', 'split']) {
  test(`the ${action} handler names the wait after the session check`, async ({ page }) => {
    const r = await review(page);
    const current = await r.theme('Refund');
    const remaining = await r.remaining();
    for (let i = 2; i < remaining; i++) {
      await r.api.get('/api/v1/me', { headers: { Authorization: `Bearer ${r.token}` } });
    }
    expect(await r.remaining()).toBe(1);
    const form = { version: current.version, confirm: 'yes', groups: 2 };
    const reply = await r.post(current.id, action, form);
    expect(reply.headers().location).toMatch(/error=rate&wait=[1-9][0-9]*$/);
    await r.api.dispose();
  });
}

test('theme handler reports an unreachable service', async ({ page }) => {
  const r = await review(page);
  const current = await r.theme('Refund');
  await page.context().addCookies([{ name: SESSION_COOKIE, value: r.token, url: UNREACHABLE_WEB_ORIGIN }]);
  const reply = await page.request.post(`${UNREACHABLE_WEB_ORIGIN}/actions/themes/${current.id}/archive`, {
    headers: { Origin: UNREACHABLE_WEB_ORIGIN }, form: { version: current.version, confirm: 'yes' }, maxRedirects: 0,
  });
  expect(reply.headers().location).toContain('error=unreachable');
  await r.api.dispose();
});

test.describe('with script', () => {
  test.use({ javaScriptEnabled: true });
  test('theme pages work with script enabled', async ({ page }) => {
    const r = await review(page);
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await r.show('Dispatch');
    await r.link('Split theme').click();
    await r.link('Back to theme').click();
    await r.link('Merge themes').click();
    await r.link('Back to theme').click();
    await r.link('Archive theme').click();
    await r.link('Back to theme').click();
    await r.link('All themes').click();
    await expect(page.getByRole('heading', { name: 'All themes', exact: true })).toBeVisible();
    expect(errors).toEqual([]);
    await r.api.dispose();
  });
});

test('a viewer opens every board count and returns with the same filter', async ({ page }) => {
  const r = await review(page, 'viewer', true);
  await page.setViewportSize({ width: 390, height: 800 });
  const before = await r.remaining();
  await page.goto('/themes');
  expect(before - await r.remaining() - 1).toBeLessThanOrEqual(5);
  await expect(page.getByTestId('workspace-role')).toHaveText('viewer');
  await page.getByLabel('From', { exact: true }).fill('2026-11-12');
  await page.getByLabel('To', { exact: true }).fill('2026-11-15');
  await page.getByLabel('Source').selectOption({ label: 'Bulk shop' });
  await page.getByRole('button', { name: 'Show' }).click();
  await expect(page.getByText('Alerts cover all comments', { exact: false })).toBeVisible();
  await expect(page.getByRole('rowgroup').filter({ hasText: 'New' })).toContainText('Umbrellas 44');
  await expect(page.getByRole('row', { name: /Umbrellas 44/ })).toContainText('50% (1)');
  await expect(page.getByRole('row', { name: /Umbrellas 44/ })).toContainText('! Alert');
  await expect(page.getByRole('columnheader')).toHaveCount(6);
  await expect(page.getByText('Counts can still change.', { exact: false })).toBeVisible();
  await expect(page.getByRole('rowheader', { name: 'Unassigned' })).toBeVisible();
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await page.getByRole('region', { name: 'Theme board' }).focus();
  await expect(page.getByRole('region', { name: 'Theme board' })).toBeFocused();
  const links = page.locator('main a[href^="/comments?"]');
  await expect(links).toHaveCount(10);
  for (let i = 0; i < 10; i++) {
    const link = links.nth(i);
    const count = (await link.innerText()).match(/\d+(?=\)|$| comment)/)![0];
    const remaining = i === 1 ? await r.remaining() : null;
    await link.click();
    if (remaining !== null) expect(remaining - await r.remaining() - 1).toBeLessThanOrEqual(6);
    await expect(page.getByTestId('comments-total')).toHaveText(count);
    await expect(page.getByLabel('From', { exact: true })).toHaveValue('2026-11-12');
    await expect(page.getByLabel('To', { exact: true })).toHaveValue('2026-11-15');
    await expect(page.getByLabel('Source')).toHaveValue(String(bulk.source));
    if (i !== 0) await expect(page.getByLabel('Search words')).toHaveCount(0);
    await r.link('Back to theme board').click();
    await expect(page.getByLabel('From', { exact: true })).toHaveValue('2026-11-12');
    await expect(page.getByLabel('To', { exact: true })).toHaveValue('2026-11-15');
    await expect(page.getByLabel('Source')).toHaveValue(String(bulk.source));
  }
  const fresh = await review(page, 'viewer', true);
  await fresh.link('Umbrellas 44').click();
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('Umbrellas 44');
  await fresh.api.dispose();
  await r.api.dispose();
});

test('the board keeps other filters and a source from a later page', async ({ page }) => {
  const r = await review(page, 'viewer', true);
  const headers = { Authorization: `Bearer ${bulk.owner}` };
  for (const name of ['Shop in town', 'Third shop']) {
    expect((await r.api.post(`${r.path}/sources`, { headers, data: { name: unique(name) } })).status()).toBe(201);
  }
  await page.goto('/themes?from=2026-12-01&to=2026-11-15&rating=3&language=en&label[0][name]=channel&label[0][value]=web');
  await expect(page.getByRole('alert')).toBeVisible();
  await expect(page.getByText('Rating 3.', { exact: false })).toContainText('channel = web');
  await r.link('More sources').click();
  await expect(page.getByText('Rating 3.', { exact: false })).toContainText('channel = web');
  await r.link('First sources').click();
  await expect(page.getByLabel('To', { exact: true })).toHaveValue('2026-11-15');
  await page.getByLabel('From', { exact: true }).fill('2026-11-12');
  await r.button('Show').click();
  await expect(page.locator('main a[href^="/comments?"]').first()).toHaveText('2 comments');
  await page.locator('main a[href^="/comments?"]').first().click();
  await expect(page.getByLabel('Rating')).toHaveValue('3');
  await expect(page.getByLabel('Language')).toHaveValue('en');
  await expect(page.getByTestId('active-filters')).toContainText('channel: web');
  await r.link('Back to theme board').click();
  await expect(page.getByText('Rating 3.', { exact: false })).toContainText('channel = web');
  await page.goto('/themes?rating=100000&language=en&label[0][name]=channel&label[0][value]=web');
  await expect(page.getByRole('alert')).toBeVisible();
  await r.button('Show').click();
  await expect(page.getByRole('alert')).toHaveCount(0);
  await expect(page.getByText('Language en.', { exact: false })).toContainText('channel = web');
  await page.goto('/themes');
  await r.link('More sources').click();
  await page.getByLabel('Source').selectOption({ index: 1 });
  const selected = await page.getByLabel('Source').inputValue();
  await r.button('Show').click();
  await expect(page.locator('main a[href^="/comments?"]').first()).toHaveText('0 comments');
  await expect(page.getByLabel('Source')).toHaveValue(selected);
  await page.locator('main a[href^="/comments?"]').first().click();
  await r.link('Back to theme board').click();
  await expect(page.getByLabel('Source')).toHaveValue(selected);
  await r.api.dispose();
});

test('theme passages retain masks and code point offsets in the full comment', async ({ page }) => {
  const r = await review(page, 'viewer');
  const delivery = await r.theme('Delivery');
  await page.goto(`/comments?theme=${delivery.id}`);
  await expect(page.getByText('Theme Delivery')).toBeVisible();
  await expect(page.locator('mark [data-testid="masked-label"]').last()).toHaveText('[EMAIL]');
  for (const passage of await page.getByTestId('masked-text').all()) {
    await expect(passage.locator('mark .sr-only')).toHaveText(['Theme passage begins.', 'Theme passage ends.']);
  }
  await expect(page.locator('[data-testid="comments"]')).not.toContainText('########');
  await r.link('Next comments').click();
  await expect(page.locator('mark').filter({ hasText: '😞 waited for the courier' })).toHaveCount(1);
  await expect(page.locator('mark [data-testid="masked-label"]')).toHaveText('[PHONE]');
  await expect(page.locator('mark .sr-only').first()).toHaveText('Theme passage begins.');
  await page.goto(`/comments?theme=${delivery.id}&theme_sentiment=negative&from=2026-12-01&to=2026-11-01`);
  await expect(page.getByTestId('filter-problem')).toBeVisible();
  await page.getByLabel('From', { exact: true }).fill('2026-10-01');
  await r.button('Show').click();
  await expect(page.locator('[name=theme_sentiment]')).toHaveValue('negative');
  await expect(page.locator('[name=theme]')).toHaveValue(String(delivery.id));
  await page.goto(`/comments?theme=${delivery.id}&q=late`);
  await expect(page.getByTestId('filter-problem')).toContainText('Choose a theme or search words');
  await r.api.dispose();
});

test.describe('theme board with script', () => {
  test.use({ javaScriptEnabled: true });
  test('shows all trend wordings and opens mixed and unassigned comments', async ({ page }) => {
    const r = await review(page, 'viewer', true);
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto('/themes');
    const table = page.getByRole('table');
    await expect(table.getByRole('row', { name: /Umbrellas 45/ })).toContainText('down 0.6x');
    await r.link('Next themes').click();
    await expect(table.getByRole('row', { name: /Umbrellas 44/ })).toContainText('up 2.1x');
    await expect(table).toContainText('2026-11-09');
    await expect(table).toContainText('! Alert');
    await r.link('Umbrellas 44').click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Umbrellas 44');
    await page.goBack();
    await page.getByRole('link', { name: '1 mixed mentions of Umbrellas 44' }).click();
    await expect(page.getByTestId('comments-total')).toHaveText('1');
    await expect(page.locator('mark')).toHaveCount(2);
    await expect(page.locator('mark .sr-only')).toHaveText([
      'Theme passage begins.', 'Theme passage ends.', 'Theme passage begins.', 'Theme passage ends.',
    ]);
    await r.link('Back to theme board').click();
    for (const [name, count, number] of [['2 mentions', '2', '8'], ['50% (1) negative mentions', '1', '8'], ['1 mixed mentions', '1', '9']]) {
      await r.link(`${name} of Unassigned`).click();
      await expect(page.getByTestId('comments-total')).toHaveText(count);
      await expect(page.getByTestId('comments')).toContainText(`Umbrella number ${number}`);
      await r.link('Back to theme board').click();
    }
    const rows = new Map<string, string>();
    for (let pageNumber = 0; pageNumber < 6; pageNumber++) {
      for (const row of await table.locator('tbody tr:has(a)').all()) {
        rows.set(await row.getByRole('rowheader').innerText(), await row.innerText());
      }
      if (rows.has('Umbrellas 47') && [...rows.values()].some((row) => row.includes('not enough data'))) break;
      const next = await r.link('Next themes').getAttribute('href');
      await r.link('Next themes').click();
      await expect(r.link('Next themes')).not.toHaveAttribute('href', next!);
    }
    expect(rows.get('Umbrellas 46')).toContain('flat');
    expect(rows.get('Umbrellas 47')).toContain('new');
    expect([...rows.values()].some((row) => row.includes('not enough data'))).toBe(true);
    expect(errors).toEqual([]);
    await r.api.dispose();
  });
});
