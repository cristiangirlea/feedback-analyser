import { test, expect, type Page } from '@playwright/test';
import {
  ADDRESS_SIGN_IN_LIMIT,
  CLAIMED_ADDRESS,
  LIST_PAGE_SIZE,
  PASSWORD,
  SESSION_COOKIE,
  TOKEN_TTL_MINUTES,
  UNREACHABLE_WEB_ORIGIN,
  WEB_ORIGIN,
  addOldComment,
  apiSignIn,
  apiStatus,
  apiTokens,
  createPerson,
  createWorkspace,
  fixtureDatabase,
  setAddressHits,
  loadFirstAccount,
  openSignIn,
  rawRequest,
  sessionToken,
  signIn,
  unique,
  type Admin,
  type Person,
} from './support';

let admin: Admin;

const FORM = 'application/x-www-form-urlencoded';
const CREDENTIALS = 'The email or password is wrong.';
const UNREACHABLE = 'The service cannot be reached just now. Try again in a moment.';
// The most pages of the workspace list the site follows; the same number as in src/lib/session.ts.
const WORKSPACE_PAGES = 20;

// Next.js adds its own empty alert for route announcements, so the form's is found inside the form.
function formAlert(page: Page) {
  return page.getByRole('form', { name: 'Sign in' }).getByRole('alert');
}

test.beforeAll(async () => {
  admin = await loadFirstAccount();
});

test.afterAll(async () => {
  await admin.api.dispose();
});

async function viewer(): Promise<Person> {
  return createPerson(admin, 'viewer');
}

// Puts a token from the API into the browser as the site's own cookie would be.
async function installToken(page: Page, token: string): Promise<void> {
  await page.context().addCookies([{ name: SESSION_COOKIE, value: token, url: WEB_ORIGIN, httpOnly: true, secure: true, sameSite: 'Strict' }]);
}

function expectSecurityHeaders(headers: Record<string, string | string[] | undefined>, what: string): void {
  expect(String(headers['content-security-policy']), what).toContain("frame-ancestors 'none'");
  expect(String(headers['content-security-policy']), what).toContain("object-src 'none'");
  expect(headers['x-content-type-options'], what).toBe('nosniff');
  expect(headers['referrer-policy'], what).toBe('same-origin');
  expect(headers['x-frame-options'], what).toBe('DENY');
  expect(headers['permissions-policy'], what).toBe('camera=(), microphone=(), geolocation=()');
}

test('someone who is not signed in is sent to sign-in', async ({ page }) => {
  await page.goto('/');
  await expect(page).toHaveURL(/\/login$/);
  await expect(page.getByRole('heading', { name: 'Sign in' })).toBeVisible();
});

test('sign-in works from the keyboard and the shell shows name, workspace and role', async ({ page }) => {
  const person = await viewer();
  await openSignIn(page);

  await page.keyboard.press('Tab');
  await expect(page.getByLabel('Email')).toBeFocused();
  await page.keyboard.type(person.email);
  await page.keyboard.press('Tab');
  await expect(page.getByLabel('Password')).toBeFocused();
  await page.keyboard.type(person.password);
  await page.keyboard.press('Enter');

  // The person has two workspaces, so the API asks which one.
  const choice = page.getByLabel('Workspace');
  await expect(choice).toBeVisible();
  await expect(choice).toBeFocused();
  await expect(choice).toHaveAccessibleDescription('Choose a workspace to sign in to.');
  await choice.selectOption(String(person.shared.id));
  await page.keyboard.press('Tab');
  await expect(page.getByRole('button', { name: 'Sign in' })).toBeFocused();
  await page.keyboard.press('Enter');

  await expect(page.getByTestId('user-name')).toHaveText(person.name);
  await expect(page.getByTestId('workspace-name')).toHaveText(person.shared.name);
  await expect(page.getByTestId('workspace-role')).toHaveText('viewer');
  await expect(page.getByRole('heading', { name: person.shared.name })).toBeVisible();
  await expect(page.getByText('Nothing is imported yet.')).toBeVisible();
});

test('with JavaScript off, sign-in works or fails as the page is served, and no address ever holds the password', async ({ browser }) => {
  const person = await viewer();
  const wrong = 'wrong-password-without-script-1';
  const context = await browser.newContext({ javaScriptEnabled: false });
  const page = await context.newPage();
  const addresses: string[] = [];
  page.on('request', (request) => addresses.push(request.url()));
  page.on('framenavigated', (frame) => addresses.push(frame.url()));

  const form = page.getByRole('form', { name: 'Sign in' });
  const button = page.getByRole('button', { name: 'Sign in' });

  await page.goto(`${WEB_ORIGIN}/login`);
  await expect(form).toHaveAttribute('method', 'post');
  await expect(form).toHaveAttribute('action', '/session/login');
  // Nothing on the page is altered below: the button works in the markup the server sent.
  await expect(form).not.toHaveAttribute('data-interactive');
  await expect(button).toBeEnabled();

  // A wrong password, sent with Enter: the handler answers the form post with a redirect, and the page says why.
  await page.getByLabel('Email').fill(admin.email);
  await page.getByLabel('Password').fill(wrong);
  await page.getByLabel('Password').press('Enter');
  await expect(page).toHaveURL(`${WEB_ORIGIN}/login?error=credentials`);
  await expect(page.getByTestId('sign-in-problem')).toHaveText(CREDENTIALS);

  // Several workspaces: there is no list to choose from without the script, and the page says so.
  await page.getByLabel('Email').fill(person.email);
  await page.getByLabel('Password').fill(person.password);
  await button.click();
  await expect(page).toHaveURL(`${WEB_ORIGIN}/login?error=workspace`);
  await expect(page.getByTestId('sign-in-problem')).toHaveText('This account has more than one workspace. Choose one to sign in to.');

  // The first account has one workspace, so the same click signs it in.
  await page.getByLabel('Email').fill(admin.email);
  await page.getByLabel('Password').fill(PASSWORD);
  await button.click();
  await expect(page.getByTestId('user-name')).toHaveText(admin.name);
  await expect(page).toHaveURL(`${WEB_ORIGIN}/`);

  expect(addresses.length).toBeGreaterThan(3);
  for (const address of addresses) {
    expect(address).not.toContain(wrong);
    expect(address).not.toContain(PASSWORD);
    expect(address).not.toContain('password=');
  }
  await context.close();
});

test('a wrong password and an unknown address get the same single message, tied to nothing about the account', async ({ page }) => {
  const person = await viewer();
  const attempt = async () => {
    const [response] = await Promise.all([
      page.waitForResponse((r) => r.url().endsWith('/session/login') && r.request().method() === 'POST'),
      page.getByRole('button', { name: 'Sign in' }).click(),
    ]);
    return response;
  };

  await openSignIn(page);
  await page.getByLabel('Email').fill(person.email);
  await page.getByLabel('Password').fill('another-wrong-password-9');
  const first = await attempt();
  expect(first.status()).toBe(401);
  await expect(formAlert(page)).toHaveText(CREDENTIALS);
  await expect(page.getByLabel('Workspace')).toHaveCount(0);

  // The first alert is marked. The form drops its message when it is sent, so the alert read
  // after the second answer is a new element without the mark, not the first one still standing.
  await formAlert(page).evaluate((element) => element.setAttribute('data-seen', 'first'));
  await page.getByLabel('Email').fill('nobody-here@example.test');
  const second = await attempt();
  expect(second.status()).toBe(401);
  expect(await second.json()).toEqual(await first.json());
  await expect(formAlert(page)).toHaveText(CREDENTIALS);
  await expect(formAlert(page)).not.toHaveAttribute('data-seen');
  await expect(page.getByLabel('Workspace')).toHaveCount(0);
  await expect(page).toHaveURL(/\/login$/);
});

test('empty fields give an error next to the field, and focus moves to it', async ({ page }) => {
  await openSignIn(page);
  await page.getByRole('button', { name: 'Sign in' }).click();
  const email = page.getByLabel('Email');
  await expect(email).toHaveAttribute('aria-invalid', 'true');
  await expect(email).toHaveAccessibleDescription('Enter your email address.');
  await expect(email).toBeFocused();
  await expect(page.getByLabel('Password')).toHaveAccessibleDescription('Enter your password.');

  // Only the control with the problem is marked.
  await email.fill('someone@example.test');
  await page.getByRole('button', { name: 'Sign in' }).click();
  const password = page.getByLabel('Password');
  await expect(password).toHaveAttribute('aria-invalid', 'true');
  await expect(password).toBeFocused();
  await expect(email).not.toHaveAttribute('aria-invalid');
});

test('the sign-in handler answers in its own words and hands on nothing the API wrote', async ({ page }) => {
  const person = await viewer();
  const headers = { Origin: WEB_ORIGIN };

  // A control character in the address is what the API refuses with a field error of its own.
  const invalid = await page.request.post('/session/login', { headers, data: { email: 'bad\u0001address@example.test', password: person.password } });
  expect(invalid.status()).toBe(422);
  expect(await invalid.json()).toEqual({ error: 'field', fields: { email: 'Enter a valid email address.' } });

  const choice = await page.request.post('/session/login', { headers, data: { email: person.email, password: person.password } });
  expect(choice.status()).toBe(422);
  expect(await choice.json()).toEqual({
    error: 'workspace',
    message: 'Choose a workspace to sign in to.',
    workspaces: [
      { id: person.shared.id, name: person.shared.name, role: 'viewer' },
      { id: person.own.id, name: person.own.name, role: 'owner' },
    ],
  });

  const wrong = await page.request.post('/session/login', { headers, data: { email: person.email, password: 'wrong-password-for-words-1' } });
  expect(wrong.status()).toBe(401);
  expect(await wrong.json()).toEqual({ error: 'credentials', message: CREDENTIALS });
});

// One attempt through the sign-in page, with the times just before it was sent and just after its
// answer arrived, on the clock that only runs forward, and the wall clock's time beside it.
async function attemptSignIn(page: Page) {
  const sent = performance.now();
  const wall = Date.now();
  const [response] = await Promise.all([
    page.waitForResponse((r) => r.url().endsWith('/session/login') && r.request().method() === 'POST'),
    page.getByRole('button', { name: 'Sign in' }).click(),
  ]);
  const received = performance.now();
  await expect(page.getByRole('button', { name: 'Sign in' })).toBeEnabled();
  return { response, sent, received, wall };
}

test('too many attempts for one email says to try again later, with no time the API did not give', async ({ page }) => {
  const person = await viewer();
  await openSignIn(page);
  await page.getByLabel('Email').fill(person.email);
  await page.getByLabel('Password').fill('wrong-password-again-1');

  let last = await attemptSignIn(page);
  expect(last.response.status()).toBe(401);
  for (let tries = 0; tries < 30 && last.response.status() !== 429; tries += 1) last = await attemptSignIn(page);

  // The email's own budget refused; its numbers are hidden, so no time in the answer or on the page.
  expect(last.response.status()).toBe(429);
  expect(last.response.headers()['retry-after']).toBeUndefined();
  await expect(formAlert(page)).toHaveText('Too many attempts. Try again later.');

  // A form posted without script goes to a sign-in page whose address carries no wait.
  const posted = await page.request.post(`${WEB_ORIGIN}/session/login`, {
    headers: { Origin: WEB_ORIGIN },
    form: { email: person.email, password: 'wrong-password-again-1' },
    maxRedirects: 0,
  });
  expect(posted.status()).toBe(303);
  expect(posted.headers().location).toBe('/login?error=rate');
});

test('too many attempts from one address says to wait, with the delay the API gives', async ({ page }) => {
  // The address budget is set one below its limit, used up, measured, and then waited out, so the tests after this one can sign in.
  test.setTimeout(120_000);
  await openSignIn(page);

  // Through this site, so they come from the address the API sees the browser's requests from.
  const scripted = (email: string) =>
    page.request.post(`${WEB_ORIGIN}/session/login`, {
      headers: { Origin: WEB_ORIGIN },
      data: { email, password: 'wrong-password-again-1' },
      maxRedirects: 0,
    });

  // A known state, whatever the suite did before: one attempt left, the window ending this many seconds from now.
  const FULL_FOR = 40;
  const set = performance.now();
  await setAddressHits(ADDRESS_SIGN_IN_LIMIT - 1, FULL_FOR);

  await page.getByLabel('Email').fill(`${unique('nobody')}@example.test`);
  await page.getByLabel('Password').fill('wrong-password-again-1');

  // The last attempt is let through to the credential check, so the API counts to the configured limit, not below it.
  const last = await attemptSignIn(page);
  expect(last.response.status()).toBe(401);
  await expect(formAlert(page)).toHaveText(CREDENTIALS);

  type Attempt = Awaited<ReturnType<typeof attemptSignIn>>;
  // The delay the page shows, which must also be the Retry-After of the answer it came from.
  const shownFor = async (limited: Attempt) => {
    expect(limited.response.status()).toBe(429);
    await expect(formAlert(page)).toHaveText(/^Too many attempts\. Wait \d+ seconds? and try again\.$/);
    const shown = Number(/Wait (\d+) /.exec((await formAlert(page).textContent()) ?? '')?.[1]);
    expect(limited.response.headers()['retry-after']).toBe(String(shown));
    return shown;
  };

  let earlier = await attemptSignIn(page);
  let shownEarlier = await shownFor(earlier);
  // No more than the fixture set, and less by no more than the time since; a second is allowed for whole seconds.
  expect(shownEarlier).toBeLessThanOrEqual(FULL_FOR);
  expect(shownEarlier).toBeGreaterThanOrEqual(FULL_FOR - Math.ceil((earlier.received - set) / 1000) - 1);

  // A form posted without script goes to a sign-in page whose address carries the wait.
  const posted = await page.request.post(`${WEB_ORIGIN}/session/login`, {
    headers: { Origin: WEB_ORIGIN },
    form: { email: `${unique('nobody')}@example.test`, password: 'wrong-password-again-1' },
    maxRedirects: 0,
  });
  expect(posted.status()).toBe(303);
  expect(posted.headers().location).toMatch(/^\/login\?error=rate&wait=\d+$/);

  // The API's delay runs down with the clock, so a refusal some seconds later must show less, by
  // the time that passed. That time lies between the two bounds below, however long the runner
  // paused; a second is allowed on each side for the API's whole seconds. The API counts on the
  // wall clock, so a measurement during which the wall clock was reset proves nothing and is
  // taken again, three times at most.
  for (let round = 1; ; round += 1) {
    await page.waitForTimeout(6_000);
    const later = await attemptSignIn(page);
    const shownLater = await shownFor(later);
    const reset = Math.abs(later.wall - earlier.wall - (later.sent - earlier.sent)) > 500;
    if (!reset) {
      const least = Math.floor((later.sent - earlier.received) / 1000) - 1;
      const most = Math.ceil((later.received - earlier.sent) / 1000) + 1;
      expect(least).toBeGreaterThanOrEqual(4);
      expect(shownEarlier - shownLater).toBeGreaterThanOrEqual(least);
      expect(shownEarlier - shownLater).toBeLessThanOrEqual(most);
    } else {
      expect(round, 'the wall clock was reset during every measurement').toBeLessThan(3);
    }
    earlier = later;
    shownEarlier = shownLater;
    if (!reset) break;
  }

  // Once the delay has passed, the address may try again.
  await page.waitForTimeout((shownEarlier + 1) * 1000);
  expect((await scripted(`${unique('nobody')}@example.test`)).status()).toBe(401);
});

test('the session cookie is HttpOnly, Secure, SameSite=Strict, lives as long as the token, and the token is in no script-readable place', async ({ page }) => {
  const person = await viewer();
  // Every answer passes through here before the page gets it, so its body is read while it
  // certainly exists. A body that cannot be read throws, and the test fails: it was not searched.
  const texts: string[] = [];
  let unread = 0;
  await page.route('**/*', async (route) => {
    unread += 1;
    const response = await route.fetch({ maxRedirects: 0 });
    const headers = Object.entries(response.headers())
      .filter(([name]) => name !== 'set-cookie')
      .map(([name, value]) => `${name}: ${value}`)
      .join('\n');
    texts.push(`${route.request().url()}\n${headers}\n${await response.text()}`);
    unread -= 1;
    await route.fulfill({ response });
  });
  await signIn(page, person, person.shared.id);

  const cookies = await page.context().cookies();
  const cookie = cookies.find((c) => c.name === SESSION_COOKIE);
  expect(cookie).toBeDefined();
  expect(cookie).toMatchObject({ httpOnly: true, secure: true, sameSite: 'Strict', path: '/' });
  // The token's own expiry, which the check script set to something other than the API's default and the site's fallback.
  expect(TOKEN_TTL_MINUTES).not.toBe(43200);
  const seconds = cookie!.expires - Date.now() / 1000;
  expect(Math.abs(seconds - TOKEN_TTL_MINUTES * 60)).toBeLessThan(120);
  expect(cookies.filter((c) => !c.httpOnly)).toEqual([]);

  const token = cookie!.value;
  const visible = await page.evaluate(() => ({
    cookie: document.cookie,
    local: JSON.stringify(localStorage),
    session: JSON.stringify(sessionStorage),
    html: document.documentElement.outerHTML,
  }));
  for (const text of Object.values(visible)) expect(text).not.toContain(token);
  expect(visible.cookie).toBe('');

  // Every answer of the sign-in flow: pages, scripts and the handler's two answers.
  await page.unrouteAll({ behavior: 'wait' });
  expect(unread).toBe(0);
  expect(texts.filter((text) => text.includes('/session/login')).length).toBeGreaterThanOrEqual(2);
  for (const text of texts) expect(text.includes(token), text.split('\n')[0]).toBe(false);
});

test('switching workspace changes the workspace and the role, and the old token stops working', async ({ page }) => {
  const person = await viewer();
  await signIn(page, person, person.shared.id);
  await expect(page.getByTestId('workspace-role')).toHaveText('viewer');
  const before = await sessionToken(page);

  await page.getByRole('link', { name: 'Switch workspace' }).click();
  await expect(page.getByRole('radio')).toHaveCount(2);
  await expect(page.getByLabel(`${person.shared.name} (viewer), current`)).toBeDisabled();

  // A wrong password is refused next to the field and keeps the current workspace.
  await page.getByLabel(`${person.own.name} (owner)`).check();
  await page.getByLabel('Password').fill('wrong-password-for-switch-1');
  await page.getByRole('button', { name: 'Switch' }).click();
  await expect(page.getByLabel('Password')).toHaveAccessibleDescription(CREDENTIALS);
  await expect(page.getByLabel('Password')).toHaveAttribute('aria-invalid', 'true');
  await expect(page.getByLabel('Password')).toBeFocused();
  await expect(page.getByRole('radiogroup')).not.toHaveAttribute('aria-invalid');
  await expect(page.getByLabel(`${person.own.name} (owner)`)).toBeChecked();
  expect(await sessionToken(page)).toBe(before);

  await page.getByLabel('Password').fill(person.password);
  await page.getByRole('button', { name: 'Switch' }).click();

  await expect(page.getByTestId('workspace-name')).toHaveText(person.own.name);
  await expect(page.getByTestId('workspace-role')).toHaveText('owner');
  await expect(page.getByTestId('user-name')).toHaveText(person.name);
  const after = await sessionToken(page);
  expect(after).not.toBe(before);
  expect(await apiStatus(admin.api, before)).toBe(401);
  expect(await apiStatus(admin.api, after)).toBe(200);
});

test('a switch error is tied to the control it is about, and a service failure is a page-level alert', async ({ page }) => {
  const person = await viewer();
  await signIn(page, person, person.shared.id);
  await page.getByRole('link', { name: 'Switch workspace' }).click();

  // The form sent with a workspace the person does not belong to: the API refuses it at sign-in.
  const answer = await page.request.post('/session/switch', {
    headers: { Origin: WEB_ORIGIN },
    form: { workspace_id: '999999999', password: person.password },
    maxRedirects: 0,
  });
  expect(answer.status()).toBe(303);
  expect(answer.headers().location).toBe('/workspaces?error=workspace');
  await page.goto(answer.headers().location);
  const group = page.getByRole('radiogroup');
  await expect(group).toHaveAttribute('aria-invalid', 'true');
  await expect(group).toHaveAccessibleDescription('Choose one of your workspaces.');
  await expect(page.getByLabel(`${person.own.name} (owner)`)).toBeFocused();
  await expect(page.getByLabel('Password')).not.toHaveAttribute('aria-invalid');
  await expect(page.getByLabel('Password')).toHaveAccessibleDescription('');

  // A failure of the service is about no control.
  for (const [code, text] of [
    ['unreachable', UNREACHABLE],
    ['switch', `${NOT_SWITCHED} Try again in a moment.`],
    ['rate&wait=17', 'Too many attempts. Wait 17 seconds and try again.'],
    ['rate', 'Too many attempts. Try again later.'],
  ]) {
    await page.goto(`/workspaces?error=${code}`);
    await expect(page.locator('main').getByRole('alert')).toHaveText(text);
    await expect(page.getByRole('radiogroup')).not.toHaveAttribute('aria-invalid');
    await expect(page.getByLabel('Password')).not.toHaveAttribute('aria-invalid');
    await expect(page.getByLabel('Password')).toHaveAccessibleDescription('');
  }
});

// Makes exactly `requests` calls with a token, 20 at a time so they finish well inside the minute,
// and expects the API to report `leave` left after the last one it counted. The limiter counts
// every hit once, so the remaining-requests header (the smaller of the token's and the person's
// count) takes each value from `leave` up once; the smallest is that of the last call counted.
async function spend(token: string, requests: number, leave: number): Promise<void> {
  const remaining: number[] = [];
  let next = 0;
  const worker = async () => {
    while (next < requests) {
      next++;
      const answer = await admin.api.get('/api/v1/me', { headers: { Authorization: `Bearer ${token}` } });
      expect(answer.status()).toBe(200);
      remaining.push(Number(answer.headers()['x-ratelimit-remaining']));
    }
  };
  await Promise.all(Array.from({ length: Math.min(20, requests) }, worker));
  expect(Math.min(...remaining), `requests left after spending ${requests}`).toBe(leave);
  expect(remaining.sort((a, b) => a - b)).toEqual(Array.from({ length: requests }, (_, i) => leave + i));
}

const NOT_SWITCHED = 'The workspace was not switched, because your current session could not be ended. You are still in the same workspace.';

test('a workspace switch is all or nothing: when the old token cannot be revoked, the new one is revoked, the cookie stays and the page says so', async ({ page }) => {
  const person = await viewer();
  const old = await apiSignIn(admin.api, person, person.shared.id);
  await installToken(page, old);

  // The API allows a token 120 requests a minute. After 119 here, the handler's one read of the
  // person is the last allowed, and the revocation that follows the new sign-in is refused.
  await spend(old, 119, 1);

  const answer = await page.request.post('/session/switch', {
    headers: { Origin: WEB_ORIGIN },
    form: { workspace_id: String(person.own.id), password: person.password },
    maxRedirects: 0,
  });
  expect(answer.status()).toBe(303);
  expect(answer.headers().location).toBe(`/workspaces?error=switch&to=${person.own.id}`);
  expect(answer.headers()['set-cookie']).toBeUndefined();
  expect(await sessionToken(page)).toBe(old);

  // Following the redirect, the API still refuses this token's requests, and the message is there all the same.
  await page.goto(answer.headers().location);
  await expect(page.getByTestId('service-problem')).toHaveText(/^Too many attempts\./);
  await expect(page.getByTestId('switch-problem')).toHaveText(`${NOT_SWITCHED} Try again in a moment.`);
  expect(await sessionToken(page)).toBe(old);
  // Limited, not revoked: the old session is the one that goes on.
  expect(await apiStatus(admin.api, old)).toBe(429);

  // The token issued for the other workspace is the only other one there, and it is revoked.
  const reader = await apiSignIn(admin.api, person, person.own.id);
  const others = (await apiTokens(admin.api, reader, person.own.id)).filter((row) => !reader.startsWith(`${row.prefix}_`));
  expect(others).toHaveLength(1);
  expect(others[0].revoked_at).not.toBeNull();
});

test('when the new token cannot be withdrawn either, the person is told a sign-in may still be active', async ({ page }) => {
  const person = await viewer();
  const old = await apiSignIn(admin.api, person, person.shared.id);
  const second = await apiSignIn(admin.api, person, person.shared.id);
  const third = await apiSignIn(admin.api, person, person.own.id);
  await installToken(page, old);

  // The API allows a person 300 requests a minute over all tokens, and this person has made one
  // (creating a workspace). After 298 more, the handler's read of the person is the last allowed:
  // the old token's revocation is refused, and so is the withdrawal of the new one.
  // The count reported is the smaller of the token's and the person's, so each step is checked.
  await spend(old, 119, 1);
  await spend(second, 100, 20);
  await spend(third, 79, 1);

  const answer = await page.request.post('/session/switch', {
    headers: { Origin: WEB_ORIGIN },
    form: { workspace_id: String(person.own.id), password: person.password },
    maxRedirects: 0,
  });
  expect(answer.status()).toBe(303);
  expect(answer.headers().location).toBe(`/workspaces?error=switch-live&to=${person.own.id}`);
  expect(answer.headers()['set-cookie']).toBeUndefined();
  expect(await sessionToken(page)).toBe(old);

  await page.goto(answer.headers().location);
  await expect(page.getByTestId('switch-problem')).toHaveText(
    `${NOT_SWITCHED} A sign-in for the other workspace was made and could not be withdrawn, so it may still be active. You, or an owner of that workspace, can revoke it in the token list of that workspace through the API; otherwise it ends when it expires.`,
  );
  expect(await apiStatus(admin.api, old)).toBe(429);
});

test('the current workspace and the switcher do not depend on one page of a list', async ({ page }) => {
  const person = await viewer();
  const extra = [];
  for (let n = 0; n < 3; n += 1) extra.push(await createWorkspace(admin.api, person.sharedToken));
  const last = extra[extra.length - 1];
  const all = [person.shared.id, person.own.id, ...extra.map((w) => w.id)];
  // More memberships than the API puts on one page, and the one signed in to is on the last page.
  expect(all.length).toBeGreaterThan(2 * LIST_PAGE_SIZE);

  await installToken(page, await apiSignIn(admin.api, person, last.id));
  await page.goto('/');
  await expect(page.getByTestId('user-name')).toHaveText(person.name);
  await expect(page.getByTestId('workspace-name')).toHaveText(last.name);
  await expect(page.getByTestId('workspace-role')).toHaveText('owner');

  await page.getByRole('link', { name: 'Switch workspace' }).click();
  await expect(page.getByRole('radio')).toHaveCount(all.length);
  await expect(page.getByLabel(`${last.name} (owner), current`)).toBeDisabled();
  await expect(page.getByLabel(`${person.shared.name} (viewer)`)).toBeEnabled();
  await expect(page.getByTestId('workspaces-more')).toHaveCount(0);

  // Switching to a workspace and back to the last one goes through the same screens.
  await page.getByLabel(`${extra[0].name} (owner)`).check();
  await page.getByLabel('Password').fill(person.password);
  await page.getByRole('button', { name: 'Switch' }).click();
  await expect(page.getByTestId('workspace-name')).toHaveText(extra[0].name);
});

test('beyond the most pages the site follows, the switcher says there are more', async ({ page }) => {
  const person = await viewer();
  const cap = WORKSPACE_PAGES * LIST_PAGE_SIZE;
  let last = person.own;
  // More than the site lists, and more than the first page of /me (50 here) holds.
  for (let n = 0; n < 50; n += 1) last = await createWorkspace(admin.api, person.sharedToken);

  await installToken(page, await apiSignIn(admin.api, person, last.id));
  await page.goto('/workspaces');
  // The current workspace is beyond what is listed, and is still the one shown.
  await expect(page.getByTestId('workspace-name')).toHaveText(last.name);
  await expect(page.getByRole('radio')).toHaveCount(cap);
  await expect(page.getByTestId('workspaces-more')).toHaveText(
    `You have more than ${cap} workspaces; only that many are listed here.`,
  );
  await expect(page.getByRole('radiogroup')).toHaveAccessibleDescription(new RegExp(`You have more than ${cap}`));
});

test('signing out revokes the token at the API and clears the cookie', async ({ page }) => {
  const person = await viewer();
  await signIn(page, person, person.shared.id);
  const token = await sessionToken(page);
  expect(await apiStatus(admin.api, token)).toBe(200);

  await page.getByRole('button', { name: 'Sign out' }).click();
  await expect(page).toHaveURL(/\/login$/);
  await expect(page.getByTestId('sign-out-warning')).toHaveCount(0);
  expect((await page.context().cookies()).find((c) => c.name === SESSION_COOKIE)).toBeUndefined();
  expect(await apiStatus(admin.api, token)).toBe(401);
});

test('a token revoked at the API sends the person back to sign-in, and that response clears the cookie', async ({ page }) => {
  const person = await viewer();
  await signIn(page, person, person.shared.id);
  const token = await sessionToken(page);

  const revoked = await admin.api.post('/api/v1/logout', { headers: { Authorization: `Bearer ${token}` } });
  expect(revoked.status()).toBe(204);

  // The answer to the very request that met the refused token carries the clearing cookie.
  const answer = await page.request.get('/', { maxRedirects: 0 });
  expect(answer.status()).toBe(303);
  expect(answer.headers().location).toBe(`${WEB_ORIGIN}/login?expired=1`);
  expect(answer.headers()['set-cookie']).toMatch(/^fa_session=;.*Max-Age=0/i);
  expectSecurityHeaders(answer.headers(), 'the redirect of an ended session');
  expect((await page.context().cookies()).find((c) => c.name === SESSION_COOKIE)).toBeUndefined();

  await page.goto('/login?expired=1');
  await expect(page.getByRole('status')).toHaveText('Your session has ended. Sign in again.');
});

test('a revoked token in the browser lands on sign-in with the notice', async ({ page }) => {
  const person = await viewer();
  await signIn(page, person, person.shared.id);
  const token = await sessionToken(page);
  await admin.api.post('/api/v1/logout', { headers: { Authorization: `Bearer ${token}` } });

  await page.reload();
  await expect(page).toHaveURL(/\/login\?expired=1$/);
  await expect(page.getByRole('status')).toHaveText('Your session has ended. Sign in again.');
  expect((await page.context().cookies()).find((c) => c.name === SESSION_COOKIE)).toBeUndefined();
});

test('no GET changes the session: a navigation from another origin to the old clearing address leaves it intact', async ({ page }) => {
  const person = await viewer();
  await signIn(page, person, person.shared.id);
  const token = await sessionToken(page);

  // A page on another origin sends the browser to the address that used to clear the cookie.
  await page.goto(`${UNREACHABLE_WEB_ORIGIN}/login`);
  const [answer] = await Promise.all([
    page.waitForResponse((r) => r.url() === `${WEB_ORIGIN}/session/expired`),
    page.evaluate((target) => {
      window.location.href = target;
    }, `${WEB_ORIGIN}/session/expired`),
  ]);
  expect(answer.status()).toBe(404);
  expect(await answer.headerValue('set-cookie')).toBeNull();
  await page.waitForURL(`${WEB_ORIGIN}/session/expired`);

  expect(await sessionToken(page)).toBe(token);
  await page.goto('/');
  await expect(page.getByTestId('user-name')).toHaveText(person.name);
  expect(await apiStatus(admin.api, token)).toBe(200);

  // Nor does any other GET under /session.
  for (const path of ['/session/logout', '/session/login', '/session/switch']) {
    const got = await page.request.get(path, { maxRedirects: 0 });
    expect(got.status(), path).toBe(405);
    expect(got.headers()['set-cookie'], path).toBeUndefined();
  }
  expect(await apiStatus(admin.api, token)).toBe(200);
});

test('every response carries the security headers, scripts use the nonce, and nothing leaves the site', async ({ page }) => {
  const person = await viewer();
  const hosts = new Set<string>();
  page.on('request', (request) => {
    if (request.url().startsWith('http')) hosts.add(new URL(request.url()).origin);
  });

  const login = await page.goto('/login');
  const policy = login!.headers()['content-security-policy'];
  expectSecurityHeaders(login!.headers(), 'the sign-in page');
  const scriptSrc = policy.split('; ').find((d) => d.startsWith('script-src'))!;
  expect(scriptSrc).not.toContain('unsafe-inline');
  expect(scriptSrc).not.toContain('unsafe-eval');
  expect(scriptSrc).toMatch(/'nonce-[A-Za-z0-9+/=]+'/);
  expect(policy).toContain("default-src 'self'");

  const nonce = /'nonce-([^']+)'/.exec(scriptSrc)![1];
  // Browsers hide the attribute once parsed; the property keeps the value.
  const scripts = await page.evaluate(() => Array.from(document.scripts, (script) => ({ nonce: script.nonce, src: script.getAttribute('src') })));
  expect(scripts.length).toBeGreaterThan(0);
  expect(scripts.filter((script) => script.nonce !== nonce)).toEqual([]);

  // What the proxy file does not write itself: the framework's redirect, a missing page, a handler's answer, a file.
  const redirect = await page.request.get('/login/', { maxRedirects: 0 });
  expect(redirect.status()).toBe(308);
  expect(redirect.headers().location).toBe('/login');
  expectSecurityHeaders(redirect.headers(), 'a trailing-slash redirect');
  const slashes = await rawRequest('GET', '//login', {});
  expect(slashes.status).toBe(308);
  expectSecurityHeaders(slashes.headers, 'a repeated-slash redirect');

  const missing = await page.request.get('/no-such-page');
  expect(missing.status()).toBe(404);
  expectSecurityHeaders(missing.headers(), 'a 404');

  const handler = await page.request.post('/session/login', { headers: { Origin: WEB_ORIGIN }, data: { email: '', password: '' } });
  expect(handler.status()).toBe(422);
  expectSecurityHeaders(handler.headers(), "a handler's answer");

  const refused = await page.request.post('/session/logout', { headers: { Origin: 'https://other.example.invalid', 'Content-Type': FORM }, maxRedirects: 0 });
  expect(refused.status()).toBe(403);
  expectSecurityHeaders(refused.headers(), "a handler's refusal");

  const file = scripts.map((script) => script.src).find((src) => src?.startsWith('/_next/static/'));
  expect(file).toBeTruthy();
  const asset = await page.request.get(file!);
  expect(asset.status()).toBe(200);
  expectSecurityHeaders(asset.headers(), 'a static file');

  await signIn(page, person, person.shared.id);
  const home = await page.goto('/');
  expectSecurityHeaders(home!.headers(), 'the home page');
  expect(home!.headers()['cache-control']).toContain('no-store');

  expect([...hosts]).toEqual([WEB_ORIGIN]);
});

test('a state-changing request is accepted only from the configured origin, whatever Host says', async ({ page }) => {
  const person = await viewer();
  await signIn(page, person, person.shared.id);
  const token = await sessionToken(page);
  const site = new URL(WEB_ORIGIN);
  const base = { 'Content-Type': FORM, Cookie: `${SESSION_COOKIE}=${token}` };
  const signOut = (headers: Record<string, string>) => rawRequest('POST', '/session/logout', { ...base, ...headers });

  const refusals: [string, Record<string, string>][] = [
    ['no Origin', {}],
    ['a null Origin', { Origin: 'null' }],
    ['another scheme', { Origin: `https://${site.host}` }],
    ['another port', { Origin: `${site.protocol}//${site.hostname}:3001` }],
    ['no port', { Origin: `${site.protocol}//${site.hostname}` }],
    ['another host', { Origin: 'https://other.example.invalid' }],
    ['a longer host', { Origin: `${site.protocol}//${site.hostname}.other.example.invalid:${site.port}` }],
    ['a trailing slash', { Origin: `${WEB_ORIGIN}/` }],
    // A proxy that routes any host here would make these two agree; that proves nothing.
    ['another host that Host agrees with', { Origin: 'http://other.example.invalid:3000', Host: 'other.example.invalid:3000' }],
    ['another scheme that Host agrees with', { Origin: `https://${site.host}`, Host: site.host }],
  ];
  for (const [what, headers] of refusals) {
    const answer = await signOut(headers);
    expect(answer.status, what).toBe(403);
    expect(answer.headers['set-cookie'], what).toBeUndefined();
  }

  const login = await page.request.post('/session/login', {
    headers: { Origin: 'https://other.example.invalid' },
    data: { email: person.email, password: person.password },
  });
  expect(login.status()).toBe(403);
  const switched = await page.request.post('/session/switch', {
    headers: { Origin: 'https://other.example.invalid' },
    form: { workspace_id: String(person.own.id), password: person.password },
    maxRedirects: 0,
  });
  expect(switched.status()).toBe(403);

  expect(await apiStatus(admin.api, token)).toBe(200);
  expect(await sessionToken(page)).toBe(token);

  // The site's own origin is accepted even when a proxy has rewritten Host to an inner name.
  const accepted = await signOut({ Origin: WEB_ORIGIN, Host: 'web.internal.example.invalid:3000' });
  expect(accepted.status).toBe(303);
  expect(accepted.headers.location).toBe('/login');
  expect(await apiStatus(admin.api, token)).toBe(401);
});

test('a handler answers a controlled 4xx for a request it does not take, and the session is untouched', async ({ page }) => {
  const person = await viewer();
  await signIn(page, person, person.shared.id);
  const token = await sessionToken(page);
  const base = { Origin: WEB_ORIGIN, Cookie: `${SESSION_COOKIE}=${token}` };
  const json = { ...base, 'Content-Type': 'application/json' };
  const form = { ...base, 'Content-Type': FORM };

  const cases: [string, string, Record<string, string>, string | Buffer, number, string][] = [
    ['the switch handler with JSON', '/session/switch', json, JSON.stringify({ workspace_id: person.own.id, password: person.password }), 415, 'content_type'],
    ['the switch handler with a multipart body', '/session/switch', { ...base, 'Content-Type': 'multipart/form-data; boundary=x' }, '--x--', 415, 'content_type'],
    ['the switch handler with no content type', '/session/switch', base, 'workspace_id=1', 415, 'content_type'],
    ['the sign-out handler with JSON', '/session/logout', json, '{}', 415, 'content_type'],
    ['the sign-in handler with text', '/session/login', { ...base, 'Content-Type': 'text/plain' }, 'email=a', 415, 'content_type'],
    ['the sign-in handler with JSON that does not parse', '/session/login', json, '{"email":', 400, 'malformed'],
    ['the sign-in handler with JSON that is no object', '/session/login', json, '[1,2]', 400, 'malformed'],
    ['the sign-in handler with a body that is not UTF-8', '/session/login', json, Buffer.from([0x7b, 0xff, 0xfe, 0x7d]), 400, 'malformed'],
    ['the sign-in handler with a body that is too long', '/session/login', json, JSON.stringify({ email: 'a'.repeat(9000), password: 'x' }), 413, 'too_large'],
    ['the switch handler with a body that is too long', '/session/switch', form, `password=${'a'.repeat(9000)}`, 413, 'too_large'],
    // Bytes that are plain text on the wire and decode to something that is not UTF-8.
    ['the sign-out handler with percent-encoding that does not decode', '/session/logout', form, 'bad=%FF', 400, 'malformed'],
    ['the switch handler with percent-encoding that does not decode', '/session/switch', form, `workspace_id=${person.own.id}&password=%C3`, 400, 'malformed'],
    ['the sign-in handler with a form whose percent sign starts no byte', '/session/login', form, 'email=a%zz&password=x', 400, 'malformed'],
  ];
  for (const [what, path, headers, body, status, error] of cases) {
    const answer = await rawRequest('POST', path, headers, body);
    expect(answer.status, what).toBe(status);
    expect(String(answer.headers['content-type']), what).toContain('application/json');
    expect((JSON.parse(answer.body) as { error: string }).error, what).toBe(error);
    expect(answer.headers['set-cookie'], what).toBeUndefined();
  }

  // Values of the wrong kind in a body that does parse are refused the same controlled way.
  const typed = await rawRequest('POST', '/session/login', json, JSON.stringify({ email: ['a'], password: { a: 1 }, workspace_id: 'x' }));
  expect(typed.status).toBe(422);
  const odd = await rawRequest('POST', '/session/switch', form, 'workspace_id=abc&password=x');
  expect(odd.status).toBe(303);
  expect(odd.headers.location).toBe('/workspaces?error=workspace');

  expect(await apiStatus(admin.api, token)).toBe(200);
  expect(await sessionToken(page)).toBe(token);
});

// The check script reads the log of the proxy in front of the API after the run: every call this
// server made carries the connection's address, and the address written below appears nowhere.
test('an address the browser writes into X-Forwarded-For is not handed on', async ({ page }) => {
  const person = await viewer();
  const answer = await page.request.post('/session/login', {
    headers: { Origin: WEB_ORIGIN, 'X-Forwarded-For': CLAIMED_ADDRESS, 'X-Client-Address': CLAIMED_ADDRESS },
    data: { email: person.email, password: 'wrong-password-for-address-1' },
  });
  expect(answer.status()).toBe(401);
});

test('when the API cannot be reached, sign-in and the shell say so', async ({ page, context }) => {
  const person = await viewer();
  await signIn(page, person, person.shared.id);
  const token = await sessionToken(page);

  await openSignIn(page, UNREACHABLE_WEB_ORIGIN);
  await page.getByLabel('Email').fill(person.email);
  await page.getByLabel('Password').fill(person.password);
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(formAlert(page)).toHaveText(UNREACHABLE);

  await context.addCookies([
    { name: SESSION_COOKIE, value: token, url: UNREACHABLE_WEB_ORIGIN, httpOnly: true, sameSite: 'Strict' },
  ]);
  await page.goto(`${UNREACHABLE_WEB_ORIGIN}/`);
  await expect(page.locator('main').getByRole('alert')).toHaveText(UNREACHABLE);
  // An unreachable API is not an expired session: the token stays.
  expect(await apiStatus(admin.api, token)).toBe(200);
});

for (const javaScriptEnabled of [true, false]) {
  test(`erase a private workspace with script ${javaScriptEnabled ? 'on' : 'off'}`, async ({ browser }) => {
    const person = await viewer();
    const context = await browser.newContext({ baseURL: WEB_ORIGIN, javaScriptEnabled });
    try {
      const page = await context.newPage();
      await installToken(page, person.sharedToken);
      await page.goto('/workspaces');
      await expect(page.getByRole('link', { name: 'Erase this workspace' })).toHaveCount(0);
      await page.goto('/workspaces/erase');
      await expect(page.getByTestId('not-allowed')).toContainText('Your role');
      await expect(page.getByRole('button', { name: 'Erase workspace' })).toHaveCount(0);

      if (!javaScriptEnabled) {
        const me = await admin.api.get('/api/v1/me', { headers: { Authorization: 'Bearer ' + person.sharedToken } });
        const id = (await me.json()).data.user.id;
        const removed = await admin.api.delete('/api/v1/workspaces/' + admin.workspace.id + '/members/' + id, {
          headers: { Authorization: 'Bearer ' + admin.token },
        });
        expect(removed.status()).toBe(204);
      }
      const token = await apiSignIn(admin.api, person, person.own.id);
      await installToken(page, token);
      await page.goto('/workspaces');
      await page.getByRole('link', { name: 'Erase this workspace' }).click();
      await expect(page.getByRole('heading', { name: `Erase ${person.own.name}?` })).toBeVisible();
      await expect(page.getByText(/nightly backups/)).toBeVisible();
      await expect(page.getByText(/only workspace/)).toHaveCount(javaScriptEnabled ? 0 : 1);
      const form = page.getByRole('form', { name: 'Erase workspace' });
      await form.getByLabel('Workspace name').fill(person.own.name + ' ');
      await form.getByLabel('Password').fill('incorrect');
      await form.getByRole('button').click();
      await expect(form.getByRole('alert')).toHaveCount(2);
      await expect(form.getByLabel('Password')).toHaveValue('');
      await form.getByLabel('Workspace name').fill(person.own.name);
      await form.getByLabel('Password').fill(person.password);
      await form.getByRole('button').click();
      await expect(page).toHaveURL(/\/login\?notice=erased$/);
      await expect(page.getByText('The workspace has been erased. You are signed out.')).toBeVisible();
      expect((await context.cookies()).some((cookie) => cookie.name === SESSION_COOKIE)).toBe(false);
      expect(await apiStatus(admin.api, token)).toBe(401);
      expect(await apiStatus(admin.api, person.sharedToken)).toBe(javaScriptEnabled ? 200 : 401);
    } finally {
      await context.close();
    }
  });
}

for (const javaScriptEnabled of [true, false]) {
  test(`export a workspace with script ${javaScriptEnabled ? 'on' : 'off'}`, async ({ browser }) => {
    const context = await browser.newContext({ baseURL: WEB_ORIGIN, javaScriptEnabled });
    try {
      const page = await context.newPage();
      const link = page.getByRole('link', { name: 'Download workspace ZIP' });
      const person = await viewer();
      for (const member of [person, await createPerson(admin, 'editor')]) {
        await installToken(page, member.sharedToken);
        await page.goto('/workspaces');
        await expect(page.getByText('Your role in this workspace does not allow you to export it.')).toBeVisible();
        await expect(link).toHaveCount(0);
        const refused = await context.request.get(`/workspaces/${member.shared.id}/export`);
        expect(refused.status()).toBe(403);
      }

      await installToken(page, await apiSignIn(admin.api, person, person.own.id));
      await page.goto('/workspaces/erase');
      await page.getByRole('link', { name: 'export this workspace' }).click();
      await expect(page).toHaveURL(/\/workspaces#export$/);
      await expect(page.getByText(/masked comments, labels, sentiment/)).toBeVisible();
      await expect(page.getByText(/leaves out uploads/)).toBeVisible();
      await expect(page.getByRole('link', { name: 'Erase this workspace' })).toBeVisible();
      const stale = await context.request.get(`/workspaces/${person.shared.id}/export`, { maxRedirects: 0 });
      expect(stale.headers().location).toContain('export-changed');
      const [file] = await Promise.all([page.waitForEvent('download'), link.click()]);
      expect(file.suggestedFilename()).toMatch(new RegExp(`^workspace-${person.own.id}-[0-9]{4}-[0-9]{2}-[0-9]{2}[.]zip$`));
      const chunks = [];
      for await (const chunk of await file.createReadStream()) chunks.push(chunk);
      const bytes = Buffer.concat(chunks);
      expect(bytes.includes(Buffer.from('comments.jsonl'))).toBe(true);
      expect(bytes.subarray(-22, -18).toString()).toBe('PK\x05\x06');
    } finally {
      await context.close();
    }
  });
}

test('the browser reports a failed workspace export if the API stops between files', async ({ page }) => {
  const person = await viewer();
  const id = person.own.id;
  await installToken(page, await apiSignIn(admin.api, person, id));
  const client = await fixtureDatabase();
  try {
    await client.query("select set_config('app.workspace_id', $1, false)", [String(id)]);
    // Enough bytes to start the download before an unreadable keyword interrupts the next file.
    await client.query("insert into sources (workspace_id, name) select $1, md5(n::text) from generate_series(1, 1000) n", [id]);
    await client.query(`insert into themes (workspace_id, name, status, named_by, keywords)
      values ($1, 'Delivery', 'active', 'person', '[null]')`, [id]);
  } finally {
    await client.end();
  }
  await page.goto('/workspaces');
  const [file] = await Promise.all([
    page.waitForEvent('download'), page.getByRole('link', { name: 'Download workspace ZIP' }).click(),
  ]);
  expect(await file.failure()).toBeTruthy();
});

test('comment retention previews before saving and switches off without script', async ({ browser }) => {
  const person = await viewer();
  const context = await browser.newContext({ baseURL: WEB_ORIGIN, javaScriptEnabled: false });
  try {
    const page = await context.newPage();
    await installToken(page, await apiSignIn(admin.api, person, person.own.id));
    await page.goto('/workspaces');
    await page.getByRole('link', { name: 'Comment retention' }).click();
    await expect(page.getByText('Automatic deletion is off.')).toBeVisible();
    await expect(page.getByText(/nightly backups/)).toBeVisible();
    await expect(page.getByText(/cancelled, even if it is waiting for approval/)).toBeVisible();
    const field = page.getByLabel(/Months to keep comments/);
    await field.fill('1.5');
    await page.getByRole('button', { name: 'Preview deletion' }).click();
    await expect(field).toHaveAttribute('aria-invalid', 'true');
    await expect(field).toHaveAccessibleDescription('Enter a whole number from 1 to 120.');
    await field.fill('12');
    await page.getByRole('button', { name: 'Preview deletion' }).click();
    await expect(page.getByText('Automatic deletion is off.')).toBeVisible();
    const form = page.getByRole('form', { name: 'Confirm retention' });
    await expect(form).toContainText(/0 comments dated before \d{4}-\d\d-\d\d at 00:00 UTC/);
    await expect(field).toHaveCount(0);
    const shown = {
      workspace_id: String(person.own.id), action: 'confirm', months: '12', count: '0',
      before: await form.locator('input[name=before]').inputValue(),
      proof: await form.locator('input[name=proof]').inputValue(),
    };
    for (const change of [{ months: '1' }, { count: '1' }, { before: '2000-01-01' }, { proof: 'a'.repeat(64) }]) {
      const changed = await page.request.post('/actions/workspaces/retention', {
        headers: { Origin: WEB_ORIGIN }, maxRedirects: 0, form: { ...shown, ...change },
      });
      expect(changed.headers().location).toBe('/workspaces/retention?error=changed');
    }
    await addOldComment(person.own.id);
    await form.getByRole('button', { name: 'Confirm 12 months' }).click();
    await expect(page.getByText('Automatic deletion is off.')).toBeVisible();
    await expect(page.getByText(/Check the new figures/)).toBeVisible();
    await expect(form).toContainText('1 comment dated before');
    await form.getByRole('button', { name: 'Confirm 12 months' }).click();
    await expect(page.getByText('Comments are kept for 12 months.')).toBeVisible();
    await page.getByRole('button', { name: 'Switch off automatic deletion' }).click();
    await expect(page.getByText('Automatic deletion is off.')).toBeVisible();
    await expect(page.getByTestId('page-notice')).toHaveText('Setting saved.');
  } finally {
    await context.close();
  }
});

test('comment retention is read only for editors and viewers without script', async ({ browser }) => {
  const context = await browser.newContext({ baseURL: WEB_ORIGIN, javaScriptEnabled: false });
  try {
    const page = await context.newPage();
    for (const role of ['editor', 'viewer'] as const) {
      const person = await createPerson(admin, role);
      await installToken(page, person.sharedToken);
      await page.goto('/workspaces');
      await page.getByRole('link', { name: 'Comment retention' }).click();
      await expect(page.getByText('Automatic deletion is off.')).toBeVisible();
      await expect(page.getByText('Only an owner can change this setting.')).toBeVisible();
      await expect(page.getByRole('button', { name: 'Preview deletion' })).toHaveCount(0);
      await page.goto('/workspaces/retention?months=3');
      await expect(page.getByRole('form', { name: 'Confirm retention' })).toHaveCount(0);
    }
  } finally {
    await context.close();
  }
});
