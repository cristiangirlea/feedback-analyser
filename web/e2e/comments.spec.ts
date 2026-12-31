import { readFileSync } from 'node:fs';
import { test, expect, type Page } from '@playwright/test';
import { COMMENTS_FILE, LIST_PAGE_SIZE, PASSWORD, SESSION_COOKIE, WEB_ORIGIN, apiContext, apiSignIn, type Person } from './support';

/*
 * The comment pages against the real API. The comments were stored by the check script, through
 * the app's own models, in the workspace the set-up made: six synthetic, already-masked comments
 * in two sources (see app/tests/E2e/seed_comments.php). Every list is compared with the API's own
 * answer for the same filter: its number, and the ids it opens in their order.
 */

type Seeded = { person: Person; sources: [number, number]; bulk: { workspace: number; source: number } };
const seeded = JSON.parse(readFileSync(COMMENTS_FILE, 'utf8')) as Seeded;
const [webShop, phoneSurvey] = seeded.sources;
const own = seeded.person.own.id;

// A label filter as the address and the API write it: the column travels as a value.
function label(n: number, column: string, value: string): string {
  return `label%5B${n}%5D%5Bname%5D=${encodeURIComponent(column)}&label%5B${n}%5D%5Bvalue%5D=${encodeURIComponent(value)}`;
}

// A token of its own for each test: the API limits the requests of one token per minute, and every page costs a few.
let token = '';

async function signedIn(page: Page, workspaceId = own): Promise<void> {
  const api = await apiContext();
  try {
    token = await apiSignIn(api, seeded.person, workspaceId);
  } finally {
    await api.dispose();
  }
  await page.context().addCookies([{ name: SESSION_COOKIE, value: token, url: WEB_ORIGIN, httpOnly: true, secure: true, sameSite: 'Strict' }]);
}

type ApiList = { total: number; ids: string[] };

// The API's answer for a filter, asked directly: its total, and every id it lists in order, following its cursor.
async function apiList(query: string): Promise<ApiList> {
  const api = await apiContext();
  try {
    const ids: string[] = [];
    let total = -1;
    let cursor: string | null = null;
    for (let pages = 0; pages < 20; pages += 1) {
      const address: string = `/api/v1/workspaces/${own}/comments?${query}${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ''}`;
      const response = await api.get(address, { headers: { Authorization: `Bearer ${token}` } });
      expect(response.status(), query).toBe(200);
      const body = (await response.json()) as { data: { id: number }[]; meta: { total: number; next_cursor: string | null } };
      if (total < 0) total = body.meta.total;
      ids.push(...body.data.map((comment) => String(comment.id)));
      cursor = body.meta.next_cursor;
      if (!cursor) return { total, ids };
    }
    throw new Error('the API list did not end');
  } finally {
    await api.dispose();
  }
}

// Every comment the list shows for the page's address, in order, following its "next" links; and how many pages it took.
async function listed(page: Page): Promise<{ ids: string[]; pages: number }> {
  const ids: string[] = [];
  for (let pages = 1; pages <= 20; pages += 1) {
    const shown = page.getByTestId('comments').locator('li[data-comment]');
    expect(await shown.count()).toBeLessThanOrEqual(LIST_PAGE_SIZE);
    for (const id of await shown.evaluateAll((items) => items.map((item) => item.getAttribute('data-comment') ?? ''))) ids.push(id);
    const next = page.getByRole('link', { name: 'Next comments' });
    if ((await next.count()) === 0) return { ids, pages };
    // Opened by its address, so the next page is read only once it has loaded.
    await page.goto((await next.getAttribute('href')) ?? '');
  }
  throw new Error('the list did not end');
}

async function total(page: Page): Promise<number> {
  return Number((await page.getByTestId('comments-total').innerText()).trim());
}

// The page's number and its rows, in order, are the API's for the same filter.
async function agreesWithApi(page: Page, query: string, expected: number): Promise<{ pages: number }> {
  const answer = await apiList(query);
  expect(answer.total, query).toBe(expected);
  expect(answer.ids, query).toHaveLength(expected);
  expect(await total(page), query).toBe(expected);
  if (expected === 0) {
    await expect(page.getByTestId('no-comments')).toBeVisible();
    return { pages: 1 };
  }
  const shown = await listed(page);
  expect(shown.ids, query).toEqual(answer.ids);
  return { pages: shown.pages };
}

test.beforeEach(async ({ page }) => {
  await signedIn(page);
});

test('the count of a source opens its comments, and the list is the one the API gives', async ({ page }) => {
  await page.goto(`/sources/${webShop}`);
  const count = page.getByTestId('source-comments');
  await expect(count).toHaveText('3');

  await count.click();
  await expect(page).toHaveURL(new RegExp(`/comments\\?workspace=${own}&source=${webShop}$`));
  // The list is paged at the API's page size; together the pages hold the API's rows in its order.
  await agreesWithApi(page, `source=${webShop}`, 3);
});

test('the filter is the page address: each one lists the rows the API lists for it, in its order', async ({ page }) => {
  const cases: [string, number][] = [
    ['', 6],
    [`source=${phoneSurvey}`, 3],
    ['rating=2', 2],
    ['language=fr', 1],
    ['from=2026-11-10&to=2026-11-20', 2],
    [label(0, 'channel', 'web'), 2],
    [`source=${webShop}&rating=2&${label(0, 'channel', 'app')}`, 1],
    [label(0, '0', 'zero'), 1],
    ['rating=3', 0],
  ];
  for (const [query, expected] of cases) {
    await page.goto(`/comments?workspace=${own}${query === '' ? '' : `&${query}`}`);
    await agreesWithApi(page, query, expected);
  }

  // The number links to the very list it counts.
  await page.goto(`/comments?workspace=${own}&rating=2`);
  await expect(page.getByTestId('comments-total')).toHaveAttribute('href', `/comments?workspace=${own}&rating=2`);
});

test('a label on a comment narrows the list to that label, through the address, whatever the column is called', async ({ page }) => {
  await page.goto(`/comments?workspace=${own}&rating=2`);
  expect(await total(page)).toBe(2);
  await page.locator('a[data-label-column="channel"]', { hasText: 'channel: app' }).click();
  await expect(page).toHaveURL(new RegExp(`/comments\\?workspace=${own}&rating=2&${label(0, 'channel', 'app')}$`));
  await agreesWithApi(page, `rating=2&${label(0, 'channel', 'app')}`, 1);
  await expect(page.getByTestId('active-filters')).toContainText('channel: app');

  // A column named like a number and one with a bracket: each filter reads back as its own column.
  for (const [column, value] of [
    ['a]b', 'odd'],
    ['0', 'zero'],
  ]) {
    await page.goto(`/comments?workspace=${own}&q=refund`);
    await page.locator(`a[data-label-column="${column}"]`).click();
    await expect(page.getByTestId('active-filters')).toContainText(`${column}: ${value}`);
    await agreesWithApi(page, `q=refund&${label(0, column, value)}`, 1);
  }
});

test('search goes through the API: a word is found over several pages in the API order, a word everyone uses is not searched for', async ({ page }) => {
  await page.goto(`/comments?workspace=${own}`);
  await page.getByLabel('Search words').fill('courier');
  await page.getByRole('button', { name: 'Show' }).click();
  await expect(page).toHaveURL(new RegExp(`/comments\\?q=courier.*workspace=${own}|/comments\\?workspace=${own}.*q=courier`));
  await agreesWithApi(page, 'q=courier', 1);
  await expect(page.getByTestId('comments')).toContainText('waited for the courier');

  // Three comments say "late": more than one page, each page from the one search the first opened.
  await page.goto(`/comments?workspace=${own}&q=late`);
  const late = await agreesWithApi(page, 'q=late', 3);
  expect(late.pages).toBeGreaterThanOrEqual(2);

  // Word forms match, and the search stays inside the rest of the filter.
  await page.goto(`/comments?workspace=${own}&q=deliveries&source=${phoneSurvey}`);
  await agreesWithApi(page, `q=deliveries&source=${phoneSurvey}`, 1);
  await page.goto(`/comments?workspace=${own}&q=late&source=${webShop}`);
  await agreesWithApi(page, `q=late&source=${webShop}`, 1);

  await page.goto(`/comments?workspace=${own}&q=the`);
  expect(await total(page)).toBe(0);
  await expect(page.getByTestId('no-comments')).toHaveText('The search words are all too common to search for. Try more particular words.');
});

test('masked parts are shown as the labels of their spans, also after an emoji, and never as what the text holds there', async ({ page }) => {
  await page.goto(`/comments?workspace=${own}&source=${webShop}&rating=5`);
  const item = page.getByTestId('comments').locator('li[data-comment]');
  await expect(item).toHaveCount(1);
  // The text holds hashes where the e-mail address was; the span says what it was.
  await expect(item.getByTestId('masked-text')).toHaveText('Great fit, thank you [PERSON], write to [EMAIL].');
  await expect(item.getByTestId('masked-label')).toHaveText(['[PERSON]', '[EMAIL]']);
  expect(await page.content()).not.toContain('####');

  // Offsets are code points: the label after a combining mark and an emoji sits where the API says.
  await page.goto(`/comments?workspace=${own}&q=courier`);
  await expect(page.getByTestId('masked-text')).toHaveText('Zoe\u{0308} \u{1F61E} waited for the courier; call [PHONE].');

  // A comment's own page: its text with labels, and where it came from.
  await page.getByRole('link', { name: 'Open' }).click();
  await expect(page).toHaveURL(/\/comments\/[0-9]+$/);
  await expect(page.getByTestId('comment-text')).toHaveText('Zoe\u{0308} \u{1F61E} waited for the courier; call [PHONE].');
  await expect(page.getByTestId('comment-source')).toHaveText('Web shop');
  await expect(page.getByTestId('comment-date')).toHaveText('2026-11-20 10:00 UTC');
  await expect(page.getByTestId('comment-rating')).toHaveText('2');
  await expect(page.getByTestId('comment-labels')).toHaveText('channel: app');
  // It came from no import of a file, so none is named.
  await expect(page.getByTestId('comment-import')).toHaveCount(0);

  await page.getByTestId('comment-source').click();
  await expect(page).toHaveURL(new RegExp(`/comments\\?workspace=${own}&source=${webShop}$`));
  expect(await total(page)).toBe(3);
});

test('a list address keeps its workspace: opened in another workspace it shows none of that workspace\'s rows', async ({ page }) => {
  // The menu's address is the current workspace's list, and says so once opened.
  await page.goto('/comments?rating=2');
  await expect(page).toHaveURL(new RegExp(`/comments\\?workspace=${own}&rating=2$`));

  // The count link of the unfiltered list, copied in one workspace and opened after switching to the other.
  await page.goto(`/comments?workspace=${own}`);
  const link = (await page.getByTestId('comments-total').getAttribute('href')) ?? '';
  expect(link).toBe(`/comments?workspace=${own}`);
  await signedIn(page, seeded.person.shared.id);
  await page.goto(link);
  await expect(page.getByTestId('other-workspace')).toHaveText(
    'This address is of a list in another workspace than the one you are signed in to. Switch to that workspace to see it.',
  );
  await expect(page.getByTestId('comments')).toHaveCount(0);
  await expect(page.getByTestId('comments-total')).toHaveCount(0);
});

test('a second page opened in another workspace leads to that filter in the current workspace from its first page', async ({ page }) => {
  await page.goto(`/comments?workspace=${own}&q=late`);
  const second = (await page.getByRole('link', { name: 'Next comments' }).getAttribute('href')) ?? '';
  expect(new URL(second, WEB_ORIGIN).searchParams.get('cursor')).toBeTruthy();

  const shared = seeded.person.shared.id;
  await signedIn(page, shared);
  await page.goto(second);
  await expect(page.getByTestId('other-workspace')).toBeVisible();
  const here = page.getByRole('link', { name: 'This filter in the current workspace' });
  const address = new URL((await here.getAttribute('href')) ?? '', WEB_ORIGIN);
  expect(address.searchParams.get('workspace')).toBe(String(shared));
  expect(address.searchParams.get('q')).toBe('late');
  expect(address.searchParams.has('cursor')).toBe(false);

  // The other workspace's cursor would be refused here; without it the list opens at its start.
  await here.click();
  await expect(page.getByTestId('comments-total')).toBeVisible();
  await expect(page.getByTestId('filter-problem')).toHaveCount(0);
  await expect(page.getByLabel('Search words')).toHaveValue('late');
});

test('a refused field is shown and marked, the rest of the sent filter stays in the form, and nothing else is written from it', async ({ page }) => {
  await page.goto(`/comments?workspace=${own}&${label(0, 'channel', 'app')}`);
  const form = page.getByRole('search', { name: 'Filter comments' });
  await form.locator('select[name="source"]').selectOption(String(webShop));
  await form.locator('input[name="language"]').fill('en!');
  await page.getByRole('button', { name: 'Show' }).click();

  await expect(page.getByTestId('filter-problem').locator('[data-field="language"]')).toBeVisible();
  await expect(form.locator('select[name="source"]')).toHaveValue(String(webShop));
  await expect(form.locator('input[name="label[0][name]"]')).toHaveValue('channel');
  await expect(form.locator('input[name="label[0][value]"]')).toHaveValue('app');
  // The refused value stays, marked, so it can be corrected.
  await expect(form.locator('input[name="language"]')).toHaveValue('en!');
  await expect(form.locator('input[name="language"]')).toHaveAttribute('aria-invalid', 'true');
  await expect(form.locator('select[name="source"]')).not.toHaveAttribute('aria-invalid');
  // No caption or link is written from a refused query.
  await expect(page.getByTestId('active-filters')).toHaveCount(0);
  await expect(page.getByTestId('comments-total')).toHaveCount(0);

  // Corrected and sent again, the whole filter applies: one comment of the web shop is labelled app.
  await form.locator('input[name="language"]').fill('en');
  await page.getByRole('button', { name: 'Show' }).click();
  await expect(page.getByTestId('active-filters')).toContainText('channel: app');
  expect(await total(page)).toBe(1);
});

test('a rating the number control sends but the API refuses stays in the field, marked', async ({ page }) => {
  await page.goto(`/comments?workspace=${own}`);
  const form = page.getByRole('search', { name: 'Filter comments' });
  await form.locator('input[name="rating"]').fill('100000');
  await page.getByRole('button', { name: 'Show' }).click();

  await expect(page).toHaveURL(/[?&]rating=100000(&|$)/);
  await expect(page.getByTestId('filter-problem').locator('[data-field="rating"]')).toBeVisible();
  await expect(form.locator('input[name="rating"]')).toHaveValue('100000');
  await expect(form.locator('input[name="rating"]')).toHaveAttribute('aria-invalid', 'true');
});

test('a search asked to narrow its label filters keeps every label and the words in the form', async ({ page }) => {
  const bulk = seeded.bulk.workspace;
  await signedIn(page, bulk);
  await page.goto(`/comments?workspace=${bulk}&${label(0, 'product', 'Bulk')}&${label(1, 'channel', 'web')}`);
  expect(await total(page)).toBe(101);
  const form = page.getByRole('search', { name: 'Filter comments' });
  await page.getByLabel('Search words').fill('umbrella');
  await page.getByRole('button', { name: 'Show' }).click();

  await expect(page.getByTestId('filter-problem').locator('[data-field="label"]')).toContainText('narrow the filter');
  await expect(page.getByLabel('Search words')).toHaveValue('umbrella');
  const labels = await form.locator('input[type="hidden"][name^="label["]').evaluateAll((items) => items.map((item) => [(item as HTMLInputElement).name, (item as HTMLInputElement).value]));
  expect(labels).toEqual([
    ['label[0][name]', 'product'],
    ['label[0][value]', 'Bulk'],
    ['label[1][name]', 'channel'],
    ['label[1][value]', 'web'],
  ]);
});

test('a query header a client writes is replaced by the address, and no answer carries it back', async ({ page }) => {
  const named: string[] = [];
  page.on('response', (response) => {
    named.push(...Object.keys(response.headers()).filter((name) => name.includes('request-query')));
  });
  for (const written of ['q=parcel', 'made-up-key q=parcel']) {
    await page.setExtraHTTPHeaders({ 'x-request-query': written });
    await page.goto(`/comments?workspace=${own}&q=late`);
    await expect(page.getByLabel('Search words'), written).toHaveValue('late');
    // Three comments say "late" and one says "parcel": the count is the address's search.
    expect(await total(page), written).toBe(3);
    // Bytes that are no UTF-8: the API refuses them as sent, and would search the framework's rewriting of them.
    await page.goto(`/comments?workspace=${own}&q=late%FF`);
    await expect(page.getByTestId('filter-problem').locator('[data-field="q"]'), written).toBeVisible();
    await expect(page.getByTestId('comments-total'), written).toHaveCount(0);
  }
  await page.setExtraHTTPHeaders({});
  expect(named).toEqual([]);
});

test('a comment that does not exist, and an address the list cannot read, say so', async ({ page }) => {
  await page.goto('/comments/999999999');
  await expect(page.getByTestId('service-problem')).toHaveText('This comment does not exist.');

  // The API's own words, as it gave them.
  await page.goto(`/comments?workspace=${own}&cursor=not-one`);
  await expect(page.getByTestId('filter-problem').locator('[data-field="cursor"]')).toHaveText('The cursor is not one this list gave out.');

  await page.goto(`/comments?workspace=${own}&label%5Bchannel%5D=web`);
  await expect(page.getByTestId('filter-problem').locator('[data-field="label"]')).toContainText('Each label filter is label[n][name]=column');

  await page.goto('/comments?workspace=mine');
  await expect(page.getByTestId('filter-problem')).toHaveText('The workspace in the address is not one.');
});

type Applied = {
  theme: number | 'none' | null;
  theme_sentiment: string | null;
  q: string | null;
  source: number | null;
  import: number | null;
  from: string | null;
  to: string | null;
  rating: number | null;
  language: string | null;
  label: { name: string; value: string }[];
  sort: 'id' | 'best_match';
  cursor: string | null;
};
type Outcome = { applied: Applied; total: number } | { errors: Record<string, string> };

// What the API makes of a query string, asked directly: the query it applied, or its first word on each field it refused.
async function apiOutcome(query: string): Promise<Outcome> {
  const api = await apiContext();
  try {
    const response = await api.get(`/api/v1/workspaces/${own}/comments?${query}`, { headers: { Authorization: `Bearer ${token}` } });
    const body = (await response.json()) as { meta?: { query: Applied; total: number }; errors?: Record<string, string[]> };
    if (response.status() === 422) return { errors: Object.fromEntries(Object.entries(body.errors ?? {}).map(([field, messages]) => [field, messages[0]])) };
    expect(response.status(), query).toBe(200);
    if (!body.meta) throw new Error(`no meta for ${query}`);
    return { applied: body.meta.query, total: body.meta.total };
  } finally {
    await api.dispose();
  }
}

// What the page shows for the same query string: the query its form and caption say, or the refusals it shows.
async function pageOutcome(page: Page): Promise<Outcome> {
  const service = page.getByTestId('service-problem');
  if ((await service.count()) > 0) throw new Error(`the page could not list: ${await service.innerText()}`);
  const problem = page.getByTestId('filter-problem');
  if ((await problem.count()) > 0) {
    await expect(page.getByTestId('comments-total')).toHaveCount(0);
    const shown = await problem.locator('[data-field]').evaluateAll((items) => items.map((item) => [item.getAttribute('data-field') ?? '', item.textContent ?? '']));
    return { errors: Object.fromEntries(shown) };
  }
  const form = page.getByRole('search', { name: 'Filter comments' });
  const value = async (name: string): Promise<string> => form.locator(`[name="${name}"]`).inputValue();
  const orNull = (text: string) => (text === '' ? null : text);
  const orNumber = (text: string) => (text === '' ? null : Number(text));
  const hidden = await form.locator('input[type="hidden"][name^="label["]').evaluateAll((items) => items.map((item) => (item as HTMLInputElement).value));
  const pairs: { name: string; value: string }[] = [];
  for (let n = 0; n < hidden.length; n += 2) pairs.push({ name: hidden[n], value: hidden[n + 1] });
  const caption = await page.getByTestId('comments-total').locator('xpath=..').innerText();
  const next = page.getByRole('link', { name: 'Next comments' });
  const nextCursor = (await next.count()) > 0 ? new URL((await next.getAttribute('href')) ?? '', WEB_ORIGIN).searchParams.get('cursor') : null;
  const theme = await form.locator('[name=theme]').count() ? await value('theme') : '';
  return {
    applied: {
      q: theme ? null : orNull(await value('q')),
      theme: theme === 'none' ? 'none' : orNumber(theme),
      theme_sentiment: await form.locator('[name=theme_sentiment]').count() ? await value('theme_sentiment') : null,
      source: orNumber(await value('source')),
      import: (await form.locator('[name="import"]').count()) > 0 ? orNumber(await value('import')) : null,
      from: orNull(await value('from')),
      to: orNull(await value('to')),
      rating: orNumber(await value('rating')),
      language: orNull(await value('language')),
      label: pairs,
      sort: caption.includes('best match first') ? 'best_match' : 'id',
      // A cursor is sealed afresh for every answer, so only whether there is one can be compared.
      cursor: nextCursor === null ? null : 'given',
    },
    total: await total(page),
  };
}

// A second reader of the seeded workspace, signed in here: the API counts a person's requests per
// minute, and the table below makes more of them than the other tests leave the first person.
async function signedInAsSecondReader(page: Page): Promise<void> {
  const api = await apiContext();
  try {
    const owner = await apiSignIn(api, seeded.person, own);
    const invited = await api.post(`/api/v1/workspaces/${own}/members`, {
      data: { email: `reader-${Date.now().toString(36)}@example.test`, role: 'viewer' },
      headers: { Authorization: `Bearer ${owner}` },
    });
    expect(invited.status()).toBe(201);
    const { secret } = ((await invited.json()) as { data: { secret: string } }).data;
    const registered = await api.post('/api/v1/register', { data: { name: 'Second reader', password: PASSWORD, invitation: secret } });
    expect(registered.status()).toBe(201);
    token = ((await registered.json()) as { data: { token: string } }).data.token;
  } finally {
    await api.dispose();
  }
  await page.context().addCookies([{ name: SESSION_COOKIE, value: token, url: WEB_ORIGIN, httpOnly: true, secure: true, sameSite: 'Strict' }]);
}

test('the page and the API read one query string the same way: the same applied query, or the same refusal', async ({ page }) => {
  await signedInAsSecondReader(page);
  const six =Array.from({ length: 6 }, (_, n) => label(n, `c${n}`, 'v')).join('&');
  const cases = [
    'theme=none',
    'theme=99999&theme_sentiment=mixed',
    'theme=none&q=late',
    'q=late&q=parcel',
    'q=&q=late',
    'q=%20%20%20',
    `q=${'%20'.repeat(997)}late`,
    'q=late%FF',
    'q=%EF%BF%BD',
    'q=+LaTe+',
    label(100, 'channel', 'app'),
    'label%5B01%5D%5Bname%5D=channel&label%5B01%5D%5Bvalue%5D=app',
    'label%5B0%5D%5Bname%5D=channel&label%5B0%5D%5Bvalue%5D=app&label%5B0%5D%5Bvalue%5D=web',
    'label%5B%5D%5Bname%5D=channel&label%5B0%5D%5Bvalue%5D=app',
    six,
    `source=${webShop}&source=${webShop}`,
    `rating=2&${label(3, 'channel', 'app')}&${label(1, 'product', 'Shoes')}`,
  ];
  for (const query of cases) {
    const fromApi = await apiOutcome(query);
    await page.goto(`/comments?workspace=${own}&${query}`);
    const fromPage = await pageOutcome(page);
    if ('applied' in fromApi) fromApi.applied.cursor = fromApi.applied.cursor === null ? null : 'given';
    expect(fromPage, query).toEqual(fromApi);
  }

  // The redirect that adds the workspace keeps every byte of the rest.
  await page.goto('/comments?q=late%FF');
  await expect(page).toHaveURL(new RegExp(`/comments\\?workspace=${own}&q=late%FF$`));
  expect(await pageOutcome(page)).toEqual(await apiOutcome('q=late%FF'));

  // Blank search words are no search, and the page does not call the list ranked.
  await page.goto(`/comments?workspace=${own}&q=%20%20%20`);
  expect(await total(page)).toBe(6);
  await expect(page.getByTestId('comments-total').locator('xpath=..')).toHaveText('6 comments in this filter.');
  await expect(page.getByLabel('Search words')).toHaveValue('');
});
