import { readFileSync } from 'node:fs';
import { test, expect, type Page } from '@playwright/test';
import { COMMENTS_FILE, LIST_PAGE_SIZE, SESSION_COOKIE, WEB_ORIGIN, apiContext, apiSignIn, type Person } from './support';

/*
 * The comment pages against the real API. The comments were stored by the check script, through
 * the app's own models, in the workspace the set-up made: five synthetic, already-masked
 * comments in two sources (see app/tests/E2e/seed_comments.php). Every number is compared with
 * the API's own answer for the same filter, and with the rows it opens.
 */

type Seeded = { person: Person; sources: [number, number] };
const seeded = JSON.parse(readFileSync(COMMENTS_FILE, 'utf8')) as Seeded;
const [webShop, phoneSurvey] = seeded.sources;

// A token of its own for each test: the API limits the requests of one token per minute, and every page costs a few.
let token = '';

async function signedIn(page: Page): Promise<void> {
  const api = await apiContext();
  try {
    token = await apiSignIn(api, seeded.person, seeded.person.own.id);
  } finally {
    await api.dispose();
  }
  await page.context().addCookies([{ name: SESSION_COOKIE, value: token, url: WEB_ORIGIN, httpOnly: true, secure: true, sameSite: 'Strict' }]);
}

// The API's total for a filter, asked directly.
async function apiTotal(query: string): Promise<number> {
  const api = await apiContext();
  try {
    const response = await api.get(`/api/v1/workspaces/${seeded.person.own.id}/comments?${query}`, { headers: { Authorization: `Bearer ${token}` } });
    expect(response.status(), query).toBe(200);
    return ((await response.json()) as { meta: { total: number } }).meta.total;
  } finally {
    await api.dispose();
  }
}

// Every comment the list shows for the page's address, following its "next" links.
async function listedIds(page: Page): Promise<string[]> {
  const ids: string[] = [];
  for (let pages = 0; pages < 20; pages += 1) {
    const shown = page.getByTestId('comments').locator('li[data-comment]');
    expect(await shown.count()).toBeLessThanOrEqual(LIST_PAGE_SIZE);
    for (const id of await shown.evaluateAll((items) => items.map((item) => item.getAttribute('data-comment') ?? ''))) ids.push(id);
    const next = page.getByRole('link', { name: 'Next comments' });
    if ((await next.count()) === 0) return ids;
    // Opened by its address, so the next page is read only once it has loaded.
    await page.goto((await next.getAttribute('href')) ?? '');
  }
  throw new Error('the list did not end');
}

async function total(page: Page): Promise<number> {
  return Number((await page.getByTestId('comments-total').innerText()).trim());
}

test.beforeEach(async ({ page }) => {
  await signedIn(page);
});

test('the count of a source opens its comments, and the number and the list agree with the API', async ({ page }) => {
  await page.goto(`/sources/${webShop}`);
  const count = page.getByTestId('source-comments');
  await expect(count).toHaveText('3');

  await count.click();
  await expect(page).toHaveURL(new RegExp(`/comments\\?source=${webShop}$`));
  expect(await total(page)).toBe(3);
  expect(await apiTotal(`source=${webShop}`)).toBe(3);

  // The list is paged at the API's page size; together the pages hold as many rows as the number says.
  const ids = await listedIds(page);
  expect(ids).toHaveLength(3);
  expect(new Set(ids).size).toBe(3);
});

test('the filter is the page address: each one lists what the API counts for it', async ({ page }) => {
  const cases: [string, number][] = [
    [`source=${phoneSurvey}`, 2],
    ['rating=2', 2],
    ['language=fr', 1],
    ['from=2026-11-10&to=2026-11-20', 2],
    ['label%5Bchannel%5D=web', 2],
    [`source=${webShop}&rating=2&label%5Bchannel%5D=app`, 1],
    ['rating=3', 0],
  ];
  for (const [query, expected] of cases) {
    await page.goto(`/comments?${query}`);
    expect(await total(page), query).toBe(expected);
    expect(await apiTotal(query), query).toBe(expected);
    if (expected === 0) {
      await expect(page.getByTestId('no-comments')).toHaveText('No comment matches this filter.');
    } else {
      expect(await listedIds(page), query).toHaveLength(expected);
    }
  }

  // The number links to the very list it counts.
  await page.goto('/comments?rating=2');
  await expect(page.getByTestId('comments-total')).toHaveAttribute('href', '/comments?rating=2');
});

test('a label on a comment narrows the list to that label, through the address', async ({ page }) => {
  await page.goto('/comments');
  expect(await total(page)).toBe(5);
  await page.goto('/comments?rating=2');
  expect(await total(page)).toBe(2);
  await page.locator('a[data-label-column="channel"]', { hasText: 'channel: app' }).click();
  await expect(page).toHaveURL(/\/comments\?rating=2&label%5Bchannel%5D=app$/);
  expect(await total(page)).toBe(1);
  expect(await apiTotal('rating=2&label%5Bchannel%5D=app')).toBe(1);
  await expect(page.getByTestId('active-filters')).toContainText('channel: app');
});

test('search goes through the API: a word is found, a word everyone uses is not searched for', async ({ page }) => {
  await page.goto('/comments');
  await page.getByLabel('Search words').fill('courier');
  await page.getByRole('button', { name: 'Show' }).click();
  await expect(page).toHaveURL(/\/comments\?q=courier/);
  expect(await total(page)).toBe(1);
  expect(await apiTotal('q=courier')).toBe(1);
  await expect(page.getByTestId('comments')).toContainText('waited for the courier');

  // Word forms match, and the search stays inside the rest of the filter.
  await page.goto(`/comments?q=deliveries&source=${phoneSurvey}`);
  expect(await total(page)).toBe(1);
  await page.goto(`/comments?q=late&source=${webShop}`);
  expect(await total(page)).toBe(1);
  expect(await apiTotal(`q=late&source=${webShop}`)).toBe(1);

  await page.goto('/comments?q=the');
  expect(await total(page)).toBe(0);
  await expect(page.getByTestId('no-comments')).toHaveText('The search words are all too common to search for. Try more particular words.');
});

test('masked parts are shown as the labels of their spans, also after an emoji, and never as what the text holds there', async ({ page }) => {
  await page.goto(`/comments?source=${webShop}&rating=5`);
  const item = page.getByTestId('comments').locator('li[data-comment]');
  await expect(item).toHaveCount(1);
  // The text holds hashes where the e-mail address was; the span says what it was.
  await expect(item.getByTestId('masked-text')).toHaveText('Great fit, thank you [PERSON], write to [EMAIL].');
  await expect(item.getByTestId('masked-label')).toHaveText(['[PERSON]', '[EMAIL]']);
  expect(await page.content()).not.toContain('####');

  // Offsets are code points: the label after a combining mark and an emoji sits where the API says.
  await page.goto('/comments?q=courier');
  await expect(page.getByTestId('masked-text')).toHaveText('Zoë \u{1F61E} waited for the courier; call [PHONE].');

  // A comment's own page: its text with labels, and where it came from.
  await page.getByRole('link', { name: 'Open' }).click();
  await expect(page).toHaveURL(/\/comments\/[0-9]+$/);
  await expect(page.getByTestId('comment-text')).toHaveText('Zoë \u{1F61E} waited for the courier; call [PHONE].');
  await expect(page.getByTestId('comment-source')).toHaveText('Web shop');
  await expect(page.getByTestId('comment-date')).toHaveText('2026-11-20 10:00 UTC');
  await expect(page.getByTestId('comment-rating')).toHaveText('2');
  await expect(page.getByTestId('comment-labels')).toHaveText('channel: app');
  // It came from no import of a file, so none is named.
  await expect(page.getByTestId('comment-import')).toHaveCount(0);

  await page.getByTestId('comment-source').click();
  await expect(page).toHaveURL(new RegExp(`/comments\\?source=${webShop}$`));
  expect(await total(page)).toBe(3);
});

test('a comment that does not exist, and an address the list cannot read, say so', async ({ page }) => {
  await page.goto('/comments/999999999');
  await expect(page.getByTestId('service-problem')).toHaveText('This comment does not exist.');

  await page.goto('/comments?cursor=not-one');
  await expect(page.getByTestId('filter-problem')).toHaveText('The page in the address is not one this list gave out. Start again from the first page.');
});
