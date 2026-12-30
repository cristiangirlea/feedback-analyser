import { readFileSync } from 'node:fs';
import { expect, test, type Page } from '@playwright/test';
import { COMMENTS_FILE, PASSWORD, SESSION_COOKIE, STORED_MARKER, WEB_ORIGIN, rawRequest, apiContext, unique, type Person } from './support';

test.use({ javaScriptEnabled: false });

type Theme = { id: number; status: string; member_count: number; name: string; version: number; named_by: string };
type Segment = { id: number; masked_text: string };
type List<T> = { data: T[]; meta: { total: number; next_cursor: string | null } };
const { person, owner, bulk } = JSON.parse(readFileSync(COMMENTS_FILE, 'utf8')) as {
  person: Person; owner: string; bulk: { workspace: number; owner: string };
};
const path = `/api/v1/workspaces/${person.own.id}`;

async function signIn(page: Page, token: string) {
  await page.context().addCookies([{ name: SESSION_COOKIE, value: token, url: WEB_ORIGIN, httpOnly: true, secure: true, sameSite: 'Strict' }]);
}

test('theme review and edits without script agree with the API', async ({ page }) => {
  test.setTimeout(90_000);
  const api = await apiContext();
  const headers = (token: string) => ({ Authorization: `Bearer ${token}` });
  async function invite(role: string, workspace = path, token = owner) {
    const invited = await api.post(`${workspace}/members`, { headers: headers(token), data: { role, email: `${unique(role)}@example.test` } });
    expect(invited.status()).toBe(201);
    const registered = await api.post('/api/v1/register', { data: { name: role, password: PASSWORD, invitation: (await invited.json()).data.secret } });
    expect(registered.status()).toBe(201);
    return (await registered.json()).data.token as string;
  }
  const editor = await invite('editor');
  const reader = await invite('viewer');
  async function read<T>(address: string): Promise<T> {
    const response = await api.get(`${path}/themes${address}`, { headers: headers(reader) });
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
  async function members(id: number) {
    return list<Segment>(`/${id}/segments?per_page=2`);
  }
  async function check(id: number, status: string, count: number) {
    const current = (await read<{ data: Theme }>(`/${id}`)).data;
    expect(current.status).toBe(status);
    expect(current.member_count).toBe(count);
    const rows = await members(id);
    expect(rows).toHaveLength(count);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(current.name);
    await expect(page.getByRole('link', { name: `${count} segment${count === 1 ? '' : 's'}`, exact: true })).toBeVisible();
    await expect(page.getByRole('link', { name: `${count} in this theme` })).toBeVisible();
    const seen: number[] = [];
    do {
      seen.push(...await page.locator('#segments ~ * [data-segment], #segments ~ ul > [data-segment]').evaluateAll((nodes) => nodes.map((node) => Number(node.getAttribute('data-segment')))));
      const next = page.getByRole('link', { name: 'Next segments' });
      if (!await next.count()) break;
      await next.click();
    } while (true);
    expect(seen).toEqual(rows.map((row) => row.id));
    await page.goto('/themes');
    const section = page.getByRole('region', { name: status });
    const all = await list<Theme>(`?status=${status}`);
    const displayed: number[] = [];
    do {
      await expect(section.getByRole('link', { name: `${all.length} theme${all.length === 1 ? '' : 's'}` })).toBeVisible();
      const row = section.locator(`[data-theme="${id}"]`);
      if (await row.count()) {
        await expect(row).toContainText(current.name);
        await expect(row).toContainText(`${count} segment`);
        await expect(row).toContainText(current.named_by === 'person' ? 'a person' : 'the model');
      }
      displayed.push(...await section.locator('[data-theme]').evaluateAll((nodes) => nodes.map((node) => Number(node.getAttribute('data-theme')))));
      const next = section.getByRole('link', { name: `Next ${status} themes` });
      if (!await next.count()) break;
      await next.click();
    } while (true);
    expect(displayed).toEqual(all.map((theme) => theme.id));
    await signIn(page, await invite('editor'));
    await page.goto(`/themes/${id}`);
  }
  const button = (name: string) => page.getByRole('button', { name, exact: true });
  const link = (name: string) => page.getByRole('link', { name, exact: true });
  async function confirm(name: string) {
    await page.getByRole('checkbox', { name: /^Yes,/ }).check();
    await button(name).click();
  }
  try {
    await signIn(page, person.sharedToken);
    await page.goto('/');
    await link('Themes').click();
    await expect(page.getByText('There are no themes yet.', { exact: false })).toBeVisible();

    await signIn(page, reader);
    await page.goto('/themes');
    const proposed = (await list<Theme>('?status=proposed'))[0];
    const [shop, depot, refund] = await list<Theme>('?status=active');
    await link('Delivery').click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Delivery');
    await expect(page.locator('main form')).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Split this theme' })).toHaveCount(0);
    const url = `/actions/themes/${proposed.id}/accept`;
    const form = { Origin: WEB_ORIGIN, 'Content-Type': 'application/x-www-form-urlencoded' };
    for (const [headers, body, status] of [
      [{ ...form, Origin: 'https://other.example.test' }, 'version=1', 403],
      [{ ...form, 'Content-Type': 'application/json' }, '{}', 415],
      [form, 'x'.repeat(8193), 413],
      [form, 'version=%ff', 400],
    ] as const) {
      expect((await rawRequest('POST', url, headers, body)).status).toBe(status);
    }
    const refused = await page.request.post(`/actions/themes/${proposed.id}/accept`, {
      headers: { Origin: WEB_ORIGIN }, form: { version: proposed.version },
    });
    expect(await refused.text()).toContain('Your role in this workspace does not allow this.');
    expect((await read<{ data: Theme }>(`/${proposed.id}`)).data.version).toBe(proposed.version);

    await signIn(page, editor);
    await page.reload();
    await expect(page.getByText('Late  <b>parcels</b>')).toBeVisible();
    await expect(page.getByText('Keywords: delivery')).toBeVisible();
    await expect(page.getByTestId('masked-label').first()).toHaveText('[PERSON]');
    await expect(page.locator('main')).not.toContainText('##########');
    await page.getByRole('link', { name: 'Open comment' }).first().click();
    await expect(page.getByTestId('comment-text')).toContainText('[EMAIL]');
    await page.goBack();

    const stale = await page.context().newPage();
    await stale.goto(`/themes/${proposed.id}`);
    await button('Accept theme').click();
    await check(proposed.id, 'active', 3);
    const accepted = (await read<{ data: Theme }>(`/${proposed.id}`)).data;
    await stale.getByRole('button', { name: 'Accept theme' }).click();
    await expect(stale.getByRole('alert')).toContainText('Nothing was changed');
    expect((await read<{ data: Theme }>(`/${proposed.id}`)).data.version).toBe(accepted.version);
    await stale.close();

    const name = page.getByLabel('Theme name');
    await name.fill('x'.repeat(81));
    await button('Rename theme').click();
    await expect(name).toHaveAttribute('aria-invalid', 'true');
    await expect(name).toHaveAttribute('aria-describedby', 'name-error');
    await expect(name).toBeFocused();
    await expect(page.locator('#name-error')).toContainText('1 to 80');
    await name.fill('Masking failure');
    await button('Rename theme').click();
    await expect(page.locator('#name-error')).toContainText('Nothing was saved. Try again.');
    await name.fill(`${STORED_MARKER} Ada Lovelace`);
    await button('Rename theme').click();
    await expect(page.getByRole('heading', { level: 1 })).toContainText('[PER]');
    await check(proposed.id, 'active', 3);
    await link('Split this theme').click();
    const offered = (await read<{ data: { groups: number[][] } }>(`/${proposed.id}/split?groups=2`)).data.groups;
    const before = await members(proposed.id);
    const suggestions = (await read<{ data: { suggestions: { id: number }[] } }>(`/${proposed.id}`)).data.suggestions;
    await expect(page.locator('form[method=post] [name=suggestion_id]')).toHaveValue(String(suggestions[0].id));
    const groupsForm = page.locator('form[method=post]');
    await expect(groupsForm.locator('input[type=hidden]')).toHaveCount(3);
    await expect(groupsForm.locator('[name=groups]')).toHaveValue('2');
    for (const [index, group] of offered.entries()) {
      const shown = page.locator(`[data-group="${index}"]`);
      await expect(shown.getByRole('checkbox')).toBeChecked();
      await expect(shown).toContainText(`${group.length} segment`);
      expect(await shown.locator('[data-segment]').evaluateAll((nodes) => nodes.map((node) => Number(node.getAttribute('data-segment'))))).toEqual(group);
      for (const id of group) {
        const text = before.find((row) => row.id === id)!.masked_text.replace('##########', '[EMAIL]');
        await expect(shown.locator(`[data-segment="${id}"]`)).toContainText(text);
      }
    }
    for (const [index, group] of offered.entries()) {
      await page.locator(`[data-group="${index}"] a`).first().click();
      await expect(page.locator('[data-segment]')).toHaveCount(group.length);
      await expect(link('Next segments')).toHaveCount(0);
      await page.goBack();
    }
    await page.locator('[name=group0]').uncheck();
    await page.locator('[name=group1]').uncheck();
    await confirm('Split theme');
    await expect(page.locator('[name=group0]')).toHaveAttribute('aria-describedby', 'split-error');
    await expect(page.locator('[name=group0]')).toBeFocused();
    await page.locator('[name=group0]').check();
    await page.locator('[name=group1]').uncheck();
    await confirm('Split theme');
    await check(proposed.id, 'active', 1);
    const staleSplit = await page.request.post(`/actions/themes/${proposed.id}/split`, {
      headers: { Origin: WEB_ORIGIN }, form: { version: accepted.version, groups: 2, group0: 'yes', confirm: 'yes' },
    });
    expect(await staleSplit.text()).toContain('Nothing was changed');
    expect((await members(proposed.id)).map((row) => row.id)).toEqual(offered[1]);
    const created = (await list<Theme>('?status=active')).find((theme) => ![proposed, shop, depot, refund].some((old) => old.id === theme.id))!;
    expect((await members(created.id)).map((row) => row.id)).toEqual(offered[0]);

    await page.goto(`/themes/${shop.id}`);
    const staleMerge = await page.request.post(`/actions/themes/${shop.id}/merge`, {
      headers: { Origin: WEB_ORIGIN }, form: { version: shop.version, into: `${depot.id}:${depot.version + 1}`, confirm: 'yes' },
    });
    expect(await staleMerge.text()).toContain('Nothing was changed');
    await link('Merge into Depot').click();
    await expect(page.getByLabel('Destination theme')).toHaveValue(`${depot.id}:${depot.version}`);
    await page.getByLabel('Destination theme').selectOption({ label: `Refund (active, theme ${refund.id})` });
    await button('Review merge').click();
    await expect(page.locator('form[method=post] [name=suggestion_id]')).toHaveCount(0);
    await page.goBack();
    await page.getByLabel('Destination theme').selectOption(`${depot.id}:${depot.version}`);
    await button('Review merge').click();
    const merge = (await read<{ data: { suggestions: { id: number }[] } }>(`/${shop.id}`)).data.suggestions;
    await expect(page.locator('form[method=post] [name=suggestion_id]')).toHaveValue(String(merge[0].id));
    await expect(page.locator('main form')).toContainText('Shop (1 segment)');
    await expect(page.locator('main form')).toContainText('Depot (1 segment)');
    await confirm('Merge themes');
    await check(shop.id, 'merged', 0);
    await link('Depot').click();
    await check(depot.id, 'active', 2);

    await page.goto(`/themes/${refund.id}`);
    const moved = (await members(refund.id))[0];
    const movePath = `/actions/themes/${refund.id}/move`;
    const currentDepot = (await read<{ data: Theme }>(`/${depot.id}`)).data;
    const into = `${depot.id}:${currentDepot.version}`;
    const staleMove = await page.request.post(movePath, {
      headers: { Origin: WEB_ORIGIN }, form: { version: refund.version, into: `${depot.id}:${depot.version}`, [`segment-${moved.id}`]: 'yes' },
    });
    expect(await staleMove.text()).toContain('Nothing was changed');
    for (const value of ['no', '']) {
      const bad = await page.request.post(movePath, {
        headers: { Origin: WEB_ORIGIN }, form: { version: refund.version, into, [`segment-${moved.id}`]: value },
      });
      expect(await bad.text()).toContain('Choose at least one segment to move.');
    }
    expect(await members(refund.id)).toEqual([moved]);
    await page.getByLabel('Destination theme').selectOption(into);
    await button('Move selected segments').click();
    await expect(page.locator('input[type=checkbox]')).toHaveAttribute('aria-describedby', 'move-error');
    await expect(page.locator('input[type=checkbox]')).toBeFocused();
    await page.locator('input[type=checkbox]').check();
    await page.getByLabel('Destination theme').selectOption(into);
    await button('Move selected segments').click();
    await check(refund.id, 'active', 0);
    expect((await members(depot.id)).map((row) => row.id)).toContain(moved.id);
    await page.goto(`/themes/${depot.id}`);
    await check(depot.id, 'active', 3);
    const conflict = await page.request.post(`/actions/themes/${depot.id}/move`, {
      headers: { Origin: WEB_ORIGIN }, form: {
        version: (await read<{ data: Theme }>(`/${depot.id}`)).data.version,
        into: `${refund.id}:${(await read<{ data: Theme }>(`/${refund.id}`)).data.version}`,
        [`segment-${moved.id}`]: 'yes',
      },
    });
    expect(await conflict.text()).toContain('This change conflicts with an earlier edit.');
    expect(await members(refund.id)).toHaveLength(0);
    for (const action of ['archive', 'merge', 'split']) {
      const unconfirmed = await page.request.post(`/actions/themes/${depot.id}/${action}`, {
        headers: { Origin: WEB_ORIGIN }, form: { version: currentDepot.version },
      });
      expect(await unconfirmed.text()).toContain('Confirm the change before submitting it.');
    }
    await link('Archive theme').click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Archive theme?');
    await confirm('Archive theme');
    await check(depot.id, 'archived', 3);
    await expect(page.locator('main form')).toHaveCount(0);

    const workspace = `/api/v1/workspaces/${bulk.workspace}`;
    const bulkReader = await invite('viewer', workspace, bulk.owner);
    const bulkPath = `${workspace}/themes`;
    const firstPage: List<Theme> = await (await api.get(bulkPath, { headers: headers(bulkReader) })).json();
    const large = firstPage.data[0];
    const split = await api.get(`${bulkPath}/${large.id}/split?groups=2`, { headers: headers(bulkReader) });
    const groups = (await split.json()).data.groups as number[][];
    await signIn(page, await invite('editor', workspace, bulk.owner));
    await page.goto(`/themes/${large.id}`);
    await link('Split theme').click();
    await page.locator('[data-group="1"] a').first().click();
    await expect(page.locator('[data-segment]')).toHaveAttribute('data-segment', String(groups[1][0]));
    await link('Next segments').click();
    await link('Next segments').click();
    await expect(page.locator('[data-segment]')).toContainText('Umbrella number 101 leaked.');
    await expect(link('Next segments')).toHaveCount(0);
    await signIn(page, await invite('editor', workspace, bulk.owner));
    await page.goto(`/themes/${large.id}`);
    await link('Next segments').click();
    const second = await page.locator('[data-segment]').first().getAttribute('data-segment');
    await link('More proposed destinations').click();
    await expect(page.getByLabel('Destination theme')).toContainText('Umbrellas 48');
    await page.getByLabel('Destination theme').selectOption({ index: 1 });
    await button('Move selected segments').click();
    await expect(page.locator('[data-segment]').first()).toHaveAttribute('data-segment', second!);
    await expect(page.locator('input[type=checkbox]').first()).toBeFocused();
    await expect(page.getByLabel('Destination theme')).toContainText('Umbrellas 48');
    await link('More active destinations').click();
    await expect(page.getByLabel('Destination theme')).toContainText('Umbrellas 5');
    await link('Merge themes').click();
    await link('More active destinations').click();
    await expect(page.getByLabel('Destination theme')).toContainText('Umbrellas 5');
  } finally {
    await api.dispose();
  }
});
