import { readFileSync } from 'node:fs';
import { test, expect } from '@playwright/test';
import { COMMENTS_FILE, SESSION_COOKIE, WEB_ORIGIN, apiContext, apiSignIn, type Person } from './support';

/*
 * Run by the check script once it has started the API again with RETRIEVAL_TIMEOUT_MS=0, a search
 * setting it cannot search with, on the workspace and comments the comment tests used.
 */

const seeded = JSON.parse(readFileSync(COMMENTS_FILE, 'utf8')) as { person: Person; sources: [number, number] };
const own = seeded.person.own.id;
const [webShop] = seeded.sources;
const filter = `source=${webShop}&label%5B0%5D%5Bname%5D=channel&label%5B0%5D%5Bvalue%5D=web`;
let token = '';

test.beforeEach(async ({ page }) => {
  const api = await apiContext();
  try {
    token = await apiSignIn(api, seeded.person, own);
  } finally {
    await api.dispose();
  }
  await page.context().addCookies([{ name: SESSION_COOKIE, value: token, url: WEB_ORIGIN, httpOnly: true, secure: true, sameSite: 'Strict' }]);
});

async function apiAnswer(query: string): Promise<{ status: number; retryAfter: string | undefined }> {
  const api = await apiContext();
  try {
    const response = await api.get(`/api/v1/workspaces/${own}/comments?${query}`, { headers: { Authorization: `Bearer ${token}` } });
    return { status: response.status(), retryAfter: response.headers()['retry-after'] };
  } finally {
    await api.dispose();
  }
}

test('a refused filter is still a refusal with the filter kept in the form, and a search says it cannot run', async ({ page }) => {
  const refused = `q=late&${filter}&language=en%21`;
  expect((await apiAnswer(refused)).status).toBe(422);
  await page.goto(`/comments?workspace=${own}&${refused}`);
  const form = page.getByRole('search', { name: 'Filter comments' });
  await expect(page.getByTestId('filter-problem').locator('[data-field="language"]')).toBeVisible();
  await expect(page.getByTestId('service-problem')).toHaveCount(0);
  await expect(page.getByLabel('Search words')).toHaveValue('late');
  await expect(form.locator('select[name="source"]')).toHaveValue(String(webShop));
  await expect(form.locator('input[name="label[0][name]"]')).toHaveValue('channel');
  await expect(form.locator('input[name="label[0][value]"]')).toHaveValue('web');
  await expect(form.locator('input[name="language"]')).toHaveValue('en!');

  // A valid query that would search: the API's 503, which the page shows as a service problem.
  const searching = `q=late&${filter}&language=en`;
  expect(await apiAnswer(searching)).toEqual({ status: 503, retryAfter: '5' });
  await page.goto(`/comments?workspace=${own}&${searching}`);
  await expect(page.getByTestId('service-problem')).toBeVisible();
  await expect(page.getByTestId('filter-problem')).toHaveCount(0);
});
