import { test, expect, type Locator, type Page } from '@playwright/test';
import { mainQuestion, reader } from './seed_questions';
import {
  MATCHED_QUESTION, SESSION_COOKIE, STORED_MARKER, UNREACHABLE_WEB_ORIGIN, WEB_ORIGIN, apiSignIn, createPerson, loadFirstAccount,
  revokeDuringRequest, sessionToken,
} from './support';

const narrow = async (page: Page) => expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
const form = (page: Page) => page.getByRole('form', { name: 'Ask a question' });
const ask = (page: Page) => page.getByRole('button', { name: 'Ask', exact: true });
const useSession = (page: Page, value: string) => page.context().addCookies([
  { name: SESSION_COOKIE, value, url: WEB_ORIGIN, httpOnly: true, secure: true, sameSite: 'Strict' },
]);
const question = (page: Page) => page.getByLabel('Question', { exact: true });

async function tabTo(page: Page, target: Locator) {
  for (let n = 0; n < 24 && !await target.evaluate((node) => node === document.activeElement); n++) {
    await page.keyboard.press('Tab');
  }
  await expect(target).toBeFocused();
}

test.use({ viewport: { width: 320, height: 640 } });

test('a viewer pages through history in order and cannot open a question from another workspace', async ({ page }) => {
  const r = await reader(page, 'viewer');
  await page.goto('/');
  await page.getByRole('link', { name: 'Ask', exact: true }).click();
  await expect(page.getByTestId('workspace-role')).toHaveText('viewer');
  await narrow(page);
  const seen: string[] = [];
  for (let n = 0; n < r.history.length; n++) {
    const rows = page.locator('main ol li');
    await expect(rows.first()).toBeVisible();
    for (const item of await rows.all()) {
      const expected = r.history[seen.length];
      await expect(item.locator('a')).toHaveAttribute('href', `/ask/${expected.id}`);
      await expect(item).toContainText(expected.outcome === 'answered' ? 'Answered' : 'No answer');
      await expect(item).toContainText(expected.feedback ? `Rated ${expected.feedback}` : 'Not rated');
      await expect(item).toContainText('UTC');
      seen.push(await item.locator('a').innerText());
    }
    const next = page.getByRole('link', { name: 'Next questions' });
    if (!await next.count()) break;
    await next.click();
  }
  expect(seen).toEqual(r.history.map((item) => item.masked_question));
  await page.getByRole('link', { name: 'First page' }).click();
  await expect(page.getByRole('link', { name: seen[0] })).toBeVisible();
  const [foreign] = await r.read('questions', true);
  await page.goto(`/ask/${foreign.id}`);
  await expect(page.locator('main').getByRole('alert')).toHaveText('This question does not exist.');
  await expect(page.locator('main')).not.toContainText(foreign.masked_question);
  await r.api.dispose();
});

test('a viewer reads answers and ratings, and can neither ask nor rate', async ({ page }) => {
  const editor = await reader(page);
  const rated = editor.find('Question ');
  const path = `/ask/${rated.id}`;
  await page.goto(path);
  await page.getByRole('button', { name: 'Up', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Up', exact: true })).toHaveAttribute('aria-pressed', 'true');

  const r = await reader(page, 'viewer');
  const nothingToSend = async () => {
    await expect(page.getByTestId('workspace-role')).toHaveText('viewer');
    await expect(page.locator('main').locator('form:not([role="search"]), textarea, a[href^="/ask?"][href*="rating="]')).toHaveCount(0);
    await expect(page.getByRole('link', { name: /^Ask with/ })).toHaveCount(0);
    await expect(page.getByRole('button', { name: /^(Ask|Up|Down)/ })).toHaveCount(0);
  };
  await page.goto(`/ask?workspace=${r.workspace}&rating=3`);
  await expect(page.locator('main')).toContainText('An editor can ask questions. You can read the answers.');
  await expect(page.locator('main ol li').filter({ has: page.locator(`a[href="${path}"]`) })).toContainText('Rated up');
  await nothingToSend();
  await narrow(page);
  await page.locator(`main a[href="${path}"]`).click();
  await expect(page.locator('main')).toContainText('Claim Umbrella number 26 leaked.');
  await expect(page.locator('main')).toContainText('Rated up');
  await nothingToSend();
  await page.goto(`/ask/${r.main.id}`);
  await expect(page.locator('main')).toContainText('Not rated');
  await expect(page.locator('main')).toContainText('Retrieval confidence is medium.');
  await expect(page.locator('#citation-1 a')).toBeVisible();
  await nothingToSend();
  await page.goto(`/comments?workspace=${r.workspace}&rating=3`);
  await expect(page.getByRole('link', { name: 'Back to theme board' })).toBeVisible();
  await nothingToSend();
  await page.goto(`/comments?workspace=${r.workspace}&q=umbrella&rating=3`);
  await expect(page.getByTestId('comments-total')).toBeVisible();
  await nothingToSend();

  // The handlers themselves, called with the viewer's cookie, are refused by the API.
  const headers = { Origin: WEB_ORIGIN };
  const asked = { workspace: String(r.workspace), question: mainQuestion };
  const script = await page.request.post('/actions/ask', { headers: { ...headers, Accept: 'application/json' }, form: asked });
  expect(script.status()).toBe(403);
  expect(await script.json()).toEqual({ code: 'forbidden', wait: null });
  const plain = await page.request.post('/actions/ask', { headers, maxRedirects: 0, form: asked });
  const rate = await page.request.post(`/actions/ask/${rated.id}/feedback`, { headers, maxRedirects: 0, form: { feedback: 'down' } });
  for (const [answer, location] of [[plain, '/ask?error=forbidden'], [rate, `${path}?error=forbidden#rating`]] as const) {
    expect(answer.headers().location).toBe(location);
    await page.goto(location);
    await expect(page.locator('main').getByRole('alert').filter({ hasText: 'Your role in this workspace does not allow this.' })).toHaveCount(1);
  }
  const after = await r.read('questions?per_page=50');
  expect(after).toEqual(r.history);
  expect(r.find('Question ').feedback).toBe('up');
  await editor.api.dispose();
  await r.api.dispose();
});

test('both claims link to their numbered citations and every surviving quote opens its comment', async ({ page }) => {
  const r = await reader(page);
  const path = `/ask/${r.main.id}`;
  await page.goto(path);
  const links = page.locator('a[href^="#citation-"]');
  await expect(links).toHaveText(['[1]', '[2]', '[1]']);
  expect(await links.first().locator('..').locator('bdi').textContent()).toBe('  Two leaks.\nOne in November.  ');
  for (const [index, n] of [1, 2, 1].entries()) {
    await links.nth(index).click();
    await expect(page).toHaveURL(new RegExp(`#citation-${n}$`));
    const item = page.locator(`#citation-${n}`);
    await expect(item).toContainText('Bulk shop');
    await expect(item).toContainText('Rating 3');
    await expect(item).toContainText('2026-11');
    const quote = await item.locator('blockquote').innerText();
    await item.getByRole('link').click();
    await expect(page.getByTestId('comment-text')).toContainText(quote);
    await page.goto(path);
  }
  const literal = 'Umbrella number 26 leaked. <script>alert(1)</script> [link](https://example.invalid/)';
  await page.goto(`/ask/${r.find('Question ').id}`);
  for (const text of [`Question ${literal}`, `Claim ${literal}`]) {
    const value = page.locator('main bdi').filter({ hasText: text });
    await expect(value.first()).toBeVisible();
  }
  await expect(page.locator('main blockquote')).toContainText(literal);
  await expect(page.locator('main a[href*="example.invalid"], main script')).toHaveCount(0);
  await expect(page.locator('#citation-2')).toContainText('source deleted');
  await expect(page.locator('#citation-2 a')).toHaveCount(0);
  await narrow(page);
  await page.locator('#citation-1 a').click();
  await expect(page.getByTestId('comment-text')).toContainText(literal);
  await page.goto(`/ask/${r.find('When did the first').id}`);
  await expect(links).toHaveText(['[1]', '[1]']);
  await expect(page.locator('main')).toContainText('It leaked again.');
  await expect(page.getByTestId('figures').getByRole('link').nth(1)).toHaveText('3');
  await page.goto(`/ask/${r.find('Where was').id}`);
  await expect(page.locator('main').getByRole('alert')).toHaveText('All the sources for this answer have been deleted.');
  await expect(page.locator('main')).toContainText('It leaked at the top.');
  await r.api.dispose();
});

test('each figure opens its exact rows and the question survives paging and filtering until cleared', async ({ page }) => {
  test.slow();
  const r = await reader(page);
  const detail = await r.read(`questions/${r.main.id}`);
  for (const [index, part] of ['cited', 'read', 'in_filters'].entries()) {
    await page.goto(`/ask/${r.main.id}`);
    const link = page.getByTestId('figures').getByRole('link').nth(index);
    const figure = detail.figures[part];
    await expect(link).toHaveText(String(figure.count));
    await expect(link).toHaveAttribute('href', `/comments?workspace=${r.workspace}&${figure.query}`);
    const rows: { id: number }[] = await r.read(`comments?${figure.query}&per_page=50`);
    await link.click();
    const seen: number[] = [];
    for (let n = 0; n < rows.length; n++) {
      await expect(page.getByTestId('comments-total')).toHaveText(String(figure.count));
      seen.push(...await page.locator('[data-comment]').evaluateAll((items) => items.map((item) => Number(item.getAttribute('data-comment')))));
      if (part !== 'in_filters') {
        const query = new URL(page.url()).searchParams;
        expect(query.get('part')).toBe(part);
        expect(query.get('question')).toBe(String(r.main.id));
        await expect(page.getByRole('link', { name: 'Back to the question' })).toHaveAttribute('href', `/ask/${r.main.id}`);
        await expect(page.getByLabel('Search words')).toHaveCount(0);
        await expect(page.locator('main')).toContainText('Remove the question to search by words.');
      }
      const next = page.getByRole('link', { name: 'Next comments' });
      if (!await next.count()) break;
      await page.goto((await next.getAttribute('href'))!);
    }
    expect(seen).toHaveLength(figure.count);
    expect(seen).toEqual(rows.map((item) => item.id));
    if (part === 'read') {
      expect(new URL(page.url()).searchParams.has('cursor')).toBe(true);
      await page.getByLabel('Language', { exact: true }).fill('en');
      await page.getByRole('button', { name: 'Show' }).click();
      const query = new URL(page.url()).searchParams;
      expect(query.get('part')).toBe(part);
      expect(query.get('question')).toBe(String(r.main.id));
      expect(query.get('language')).toBe('en');
      await page.getByRole('link', { name: 'Clear the filter' }).click();
      await expect(page.getByLabel('Search words')).toBeVisible();
      expect(new URL(page.url()).search).toBe(`?workspace=${r.workspace}`);
    }
  }
  await page.goto(`/comments?workspace=${r.workspace}&q=umbrella&rating=3`);
  await expect(page.getByRole('link', { name: 'Ask with these filters' })).toHaveAttribute('href', `/ask?workspace=${r.workspace}&rating=3`);
  await page.goto(`/comments?workspace=${r.workspace}&question=${r.main.id}&part=read&q=test`);
  await expect(page.getByTestId('filter-problem')).toContainText('Choose a question or search words');
  await r.api.dispose();
});

test('each refusal explains the decision and reopens the saved filters without the question', async ({ page }) => {
  const r = await reader(page);
  const cases = [
    ['Why did the fabric', 'no usable comments', true],
    ['Do the handles', 'not close enough', true],
    ['What about the seams', 'supported by the comments', false],
  ] as const;
  for (const [prefix, reason, skipped] of cases) {
    await page.goto(`/ask/${r.find(prefix).id}`);
    await expect(page.locator('main')).toContainText('I found no comments that answer this.');
    await expect(page.locator('main')).toContainText(reason);
    await expect(page.locator('main')).not.toContainText('Retrieval confidence');
    await expect(page.getByText(/model was not asked/)).toHaveCount(skipped ? 1 : 0);
    await expect(page.getByTestId('figures').getByRole('link')).toHaveText(['0', skipped ? '0' : '3', '3']);
    await page.getByRole('link', { name: 'Ask with these filters' }).click();
    await expect(question(page)).toHaveValue('');
    await expect(page.getByLabel('From')).toHaveValue('2026-11-01');
    await expect(page.getByLabel('Rating')).toHaveValue('3');
    await expect(form(page)).toContainText('channel = web');
    await expect(form(page)).toContainText('Umbrellas 44');
  }
  await page.goto(`/ask/${await r.seedUnmatched()}`);
  await expect(page.getByTestId('figures').getByRole('link')).toHaveCount(2);
  await expect(page.getByTestId('figures')).toContainText('0 in the filters');
  await expect(page.locator('main')).toContainText('An unmatched language or label was not kept');
  await r.api.dispose();
});

for (const enabled of [true, false]) {
  test.describe(enabled ? 'with script' : 'without script', () => {
    test.use({ javaScriptEnabled: enabled });

    test('an editor rates, changes and removes the shared rating by keyboard', async ({ page }) => {
      const r = await reader(page);
      await page.goto(`/ask/${r.main.id}`);
      for (const [choice, feedback] of [['Up', 'up'], ['Down', 'down'], ['Down', null]] as const) {
        const button = page.getByRole('button', { name: choice, exact: true });
        await tabTo(page, button);
        await Promise.all([page.waitForEvent('load'), page.keyboard.press('Enter')]);
        for (const name of ['Up', 'Down']) {
          await expect(page.getByRole('button', { name, exact: true })).toHaveAttribute('aria-pressed', String(name.toLowerCase() === feedback));
        }
        expect((await r.read(`questions/${r.main.id}`)).feedback).toBe(feedback);
      }
      await narrow(page);
      await r.api.dispose();
    });

    test('a rating that is not saved says so where the page opens', async ({ page }) => {
      const r = await reader(page);
      await page.goto(`/ask/${r.find('Question ').id}`);
      // A foreign value in the button stands for any refusal.
      await page.route('**/feedback', (route) => route.continue({ postData: 'feedback=sideways' }));
      await page.getByRole('button', { name: 'Up', exact: true }).click();
      const alert = page.locator('main').getByRole('alert').filter({ hasText: 'Choose Up or Down' });
      await expect(alert).toBeInViewport();
      await r.api.dispose();
    });
  });
}


test('a double press sends one question and a model failure keeps the form and text private', async ({ page }) => {
  const r = await reader(page);
  const marker = 'private-ask-example';
  const text = MATCHED_QUESTION;
  expect(text).toContain(marker);
  const urls: string[] = [];
  page.on('request', (request) => urls.push(request.url()));
  const detail = await r.read(`questions/${r.main.id}`);
  await page.goto(`/comments?workspace=${r.workspace}&${detail.figures.in_filters.query}`);
  await page.getByRole('link', { name: 'Ask with these filters' }).click();
  await expect(form(page)).toHaveAttribute('data-interactive', 'true');
  await question(page).fill(text);
  let release!: () => void;
  const pending = new Promise<void>((done) => { release = done; });
  let posts = 0;
  await page.route('**/actions/ask', async (route) => {
    posts++;
    await pending;
    await route.continue();
  });
  const reply = page.waitForResponse('**/actions/ask');
  await ask(page).dblclick();
  await expect(ask(page)).toBeDisabled();
  await expect(form(page).getByRole('status')).toContainText('four minutes');
  release();
  const response = await reply;
  expect(response.status()).toBe(503);
  expect(await response.text()).not.toContain(marker);
  await expect(page.locator('main').getByRole('alert')).toContainText('answer model is not set up');
  expect(posts).toBe(1);
  await expect(ask(page)).toBeEnabled();
  await expect(question(page)).toHaveValue(text);
  await expect(page.getByLabel('Rating')).toHaveValue('3');
  await expect(form(page)).toContainText('channel = web');
  await expect(form(page)).toContainText('Umbrellas 44');
  expect(urls.some((url) => decodeURIComponent(url).includes(marker))).toBe(false);
  expect(JSON.stringify(await page.context().cookies())).not.toContain(marker);
  expect(await page.title()).not.toContain(marker);
  await narrow(page);
  await r.api.dispose();
});

test('an editor submits by keyboard and lands on the stored masked question', async ({ page }) => {
  const r = await reader(page);
  const urls: string[] = [];
  page.on('request', (request) => urls.push(request.url()));
  await page.goto('/ask');
  await expect(form(page)).toHaveAttribute('data-interactive', 'true');
  await expect(form(page).getByRole('link', { name: 'theme board', exact: true })).toHaveAttribute('href', '/themes');
  await tabTo(page, question(page));
  await page.keyboard.type(`${STORED_MARKER} Ada Lovelace`);
  await tabTo(page, page.getByLabel('Language'));
  await page.keyboard.type('absent');
  await tabTo(page, ask(page));
  const loaded = page.waitForRequest((request) => request.isNavigationRequest() && /\/ask\/\d+$/.test(request.url()));
  await page.keyboard.press('Enter');
  await loaded;
  await expect(page).toHaveURL(/\/ask\/\d+$/);
  await expect(page.locator('main')).toContainText('[PER]');
  await expect(page.locator('main')).not.toContainText('Lovelace');
  expect(urls.some((url) => /Lovelace/.test(decodeURIComponent(url)) || url.includes(STORED_MARKER))).toBe(false);
  await narrow(page);
  await r.api.dispose();
});

test('an answer that comes after the person moved on leaves the new page alone', async ({ page }) => {
  const r = await reader(page);
  await page.goto('/ask');
  await expect(form(page)).toHaveAttribute('data-interactive', 'true');
  await question(page).fill(`${STORED_MARKER} Did anyone wait?`);
  await page.getByLabel('Language').fill('absent');
  let release!: () => void;
  const pending = new Promise<void>((done) => { release = done; });
  await page.route('**/actions/ask', async (route) => {
    await pending;
    await route.continue();
  });
  const opened: string[] = [];
  page.on('request', (request) => { if (request.isNavigationRequest()) opened.push(new URL(request.url()).pathname); });
  const reply = page.waitForResponse('**/actions/ask');
  await ask(page).click();
  await page.getByRole('link', { name: 'Comments', exact: true }).click();
  const words = page.getByLabel('Search words');
  await words.fill('half a thought');
  release();
  const response = await reply;
  expect(response.status()).toBe(201);
  const { id } = await response.json();
  // Long enough for the page to act on the answer.
  await page.waitForTimeout(1000);
  expect(opened).toEqual([]);
  await expect(page).toHaveURL(/\/comments/);
  await expect(words).toHaveValue('half a thought');
  await page.goto('/ask');
  await expect(page.locator('main ol li a').first()).toHaveAttribute('href', `/ask/${id}`);
  await r.api.dispose();
});

test('a session that ends during the wait leaves the newer one of another tab alone', async ({ page }) => {
  const other = await reader(page);
  const newer = await sessionToken(page);
  const r = await reader(page);
  await page.goto('/ask');
  await expect(form(page)).toHaveAttribute('data-interactive', 'true');
  const text = `${STORED_MARKER} Who was signed in?`;
  await question(page).fill(text);
  await page.getByLabel('Language').fill('absent');
  const revoked = await revokeDuringRequest(await sessionToken(page), r.workspace);
  const reply = page.waitForResponse('**/actions/ask');
  await ask(page).click();
  await revoked.once(() => useSession(page, newer));
  expect((await reply).status()).toBe(401);
  await expect(page.locator('main').getByRole('alert')).toContainText('session has ended');
  await expect(question(page)).toHaveValue(text);
  expect(await sessionToken(page)).toBe(newer);
  await other.api.dispose();
  await r.api.dispose();
});

test.describe('ordinary question post', () => {
  test.use({ javaScriptEnabled: false });
  test('without script a failed question stays in its tab and a stored refusal opens by id', async ({ page, context }) => {
    const r = await reader(page);
    const text = `${STORED_MARKER} What happened to my umbrella?`;
    await page.goto('/ask');
    await question(page).fill(text);
    await page.getByLabel('Language').fill('en!');
    const [failure] = await Promise.all([context.waitForEvent('page'), ask(page).click()]);
    await expect(failure.locator('main').getByRole('alert')).toContainText('Check the filters');
    await expect(failure.locator('main')).not.toContainText(text);
    await expect(question(page)).toHaveValue(text);
    await expect(page.getByLabel('Language')).toHaveValue('en!');
    await page.getByLabel('Language').fill('absent');
    const [answer] = await Promise.all([context.waitForEvent('page'), ask(page).click()]);
    await expect(answer).toHaveURL(/\/ask\/\d+$/);
    await expect(answer.locator('main')).toContainText(text);
    await expect(answer.locator('main')).toContainText('I found no comments that answer this.');
    await r.api.dispose();
  });

  test('without script a session that ends during the wait leaves the newer one alone', async ({ page, context }) => {
    const other = await reader(page);
    const newer = await sessionToken(page);
    const r = await reader(page);
    await page.goto('/ask');
    const text = `${STORED_MARKER} Who was signed in here?`;
    await question(page).fill(text);
    await page.getByLabel('Language').fill('absent');
    const revoked = await revokeDuringRequest(await sessionToken(page), r.workspace);
    const [answer] = await Promise.all([
      context.waitForEvent('page'), ask(page).click({ noWaitAfter: true }), revoked.once(() => useSession(page, newer)),
    ]);
    await expect(answer).toHaveURL(/\/login\?expired=1$/);
    await expect(question(page)).toHaveValue(text);
    expect(await sessionToken(page)).toBe(newer);
    await other.api.dispose();
    await r.api.dispose();
  });
});

test('a lost reply offers history and never repeats the request', async ({ page }) => {
  const r = await reader(page);
  await page.goto(`/ask?workspace=${r.workspace}`);
  await expect(form(page)).toHaveAttribute('data-interactive', 'true');
  const text = `${STORED_MARKER} Where did the reply go?`;
  let storedId: number | undefined;
  await question(page).fill(text);
  await page.getByLabel('Language').fill('absent');
  let posts = 0;
  await page.route('**/actions/ask', async (route) => {
    posts++;
    const response = await route.fetch();
    expect(response.status()).toBe(201);
    storedId = (await response.json()).id;
    await route.abort('connectionclosed');
  });
  await ask(page).click();
  await expect(page.locator('main').getByRole('alert')).toContainText('may still be saved');
  await expect(question(page)).toHaveValue(text);
  const [history] = await Promise.all([
    page.context().waitForEvent('page'), page.getByRole('link', { name: 'Check earlier questions' }).click(),
  ]);
  const latest = history.locator('main ol li a').first();
  await expect(latest).toHaveAttribute('href', `/ask/${storedId}`);
  await expect(latest).toHaveText(text);
  await expect(question(page)).toHaveValue(text);
  expect(posts).toBe(1);
  await r.api.dispose();
});


test('question and filter errors focus the field and both posts require the site origin', async ({ page }) => {
  test.slow();
  const r = await reader(page);
  const post = (path: string) => page.request.post(path, { headers: { Origin: 'https://example.invalid' }, form: {} });
  expect((await post('/actions/ask')).status()).toBe(403);
  expect((await post(`/actions/ask/${r.main.id}/feedback`)).status()).toBe(403);
  const changed = await page.request.post('/actions/ask', {
    headers: { Origin: WEB_ORIGIN, Accept: 'application/json' },
    form: { workspace: '9999999', question: mainQuestion },
  });
  expect(changed.status()).toBe(409);
  expect(await changed.json()).toMatchObject({ code: 'changed' });
  await page.goto(`/ask?workspace=${r.workspace}&label%5B0%5D%5Bname%5D=channel&label%5B0%5D%5Bvalue%5D=web`);
  await expect(form(page)).toHaveAttribute('data-interactive', 'true');
  await question(page).fill('🧵'.repeat(513));
  await ask(page).click();
  await expect(question(page)).toBeFocused();
  await expect(question(page)).toHaveAccessibleDescription(/Shorten the question/);
  await question(page).fill(mainQuestion);
  await ask(page).click();
  await expect(page.getByRole('group', { name: 'Filters' })).toBeFocused();
  await expect(page.getByRole('group', { name: 'Filters' })).toHaveAccessibleDescription(/100 comments/);
  await expect(question(page)).toHaveValue(mainQuestion);
  await r.limitRequests();
  await ask(page).click();
  await expect(page.locator('main').getByRole('alert')).toContainText('Too many attempts');
  await expect(question(page)).toHaveValue(mainQuestion);
  await page.context().clearCookies();
  await ask(page).click();
  await expect(page.locator('main').getByRole('alert')).toContainText('session has ended');
  await expect(question(page)).toHaveValue(mainQuestion);
  await r.api.dispose();
});

test('an empty workspace explains why it cannot answer yet and an unreachable service keeps text out of the reply', async ({ page }) => {
  const admin = await loadFirstAccount();
  const person = await createPerson(admin, 'viewer');
  const token = await apiSignIn(admin.api, person, person.own.id);
  await useSession(page, token);
  await page.goto('/ask');
  await expect(page.getByText('No questions yet.')).toBeVisible();
  await expect(form(page)).toHaveAttribute('data-interactive', 'true');
  await question(page).fill(mainQuestion);
  await ask(page).click();
  await expect(form(page).getByRole('alert')).toContainText('This workspace is not ready for questions.');
  await expect(question(page)).toHaveValue(mainQuestion);
  const response = await page.request.post(`${UNREACHABLE_WEB_ORIGIN}/actions/ask`, {
    headers: { Origin: UNREACHABLE_WEB_ORIGIN, Accept: 'application/json', Cookie: `${SESSION_COOKIE}=${token}` },
    form: { workspace: person.own.id, question: mainQuestion },
  });
  expect(response.status()).toBe(503);
  expect(await response.json()).toEqual({ code: 'unreachable', wait: null });
  await admin.api.dispose();
});
