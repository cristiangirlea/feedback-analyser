import { createHash, createHmac, randomBytes } from 'node:crypto';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import http, { type IncomingHttpHeaders } from 'node:http';
import { request as playwrightRequest, type APIRequestContext, type Page, expect } from '@playwright/test';
import pg from 'pg';

function required(name: string): string {
  const value = process.env[name];
  if (!value) throw new Error(`${name} is not set`);
  return value;
}

export const WEB_ORIGIN = required('WEB_ORIGIN');
export const API_ORIGIN = required('API_ORIGIN');
export const UNREACHABLE_WEB_ORIGIN = required('UNREACHABLE_WEB_ORIGIN');
// What the check script set on the API, so the tests know what a right answer looks like.
export const TOKEN_TTL_MINUTES = Number(required('TOKEN_TTL_MINUTES'));
export const LIST_PAGE_SIZE = Number(required('LIST_PAGE_SIZE'));
export const FAILED_UPLOAD_HOURS = Number(required('FAILED_UPLOAD_HOURS'));
// An address no part of the stack has; the check script looks for it in the API proxy's log.
export const CLAIMED_ADDRESS = required('CLAIMED_ADDRESS');
// A text holding it runs out of time at the stack's stub bridge, every time.
export const HOLD_MARKER = required('HOLD_MARKER');
// A text holding it runs out of time once, and is masked when it is tried again.
export const RESUME_MARKER = required('RESUME_MARKER');
// A text holding it is masked at once, so its row is stored.
export const STORED_MARKER = required('STORED_MARKER');
// The one question a seeded comment has the vector of.
export const MATCHED_QUESTION = required('MATCHED_QUESTION');
export const ADDRESS_SIGN_IN_LIMIT = Number(required('ADDRESS_SIGN_IN_LIMIT'));
export const SESSION_COOKIE = 'fa_session';
// Visibly fake; the API wants 12 characters or more.
export const PASSWORD = 'not-a-real-password-1';
// A browser kept signed in for the checks that run after the API has been stopped.
export const STOPPED_STATE_FILE = '/tmp/fa-e2e-stopped-state.json';
// The person and sources the comment set-up made; the check script stores comments there.
export const COMMENTS_FILE = '/tmp/fa-e2e-comments.json';

export async function fixtureDatabase(): Promise<pg.Client> {
  const client = new pg.Client({
    host: required('FIXTURE_DB_HOST'),
    database: required('FIXTURE_DB_NAME'),
    user: required('FIXTURE_DB_USER'),
    password: required('FIXTURE_DB_PASSWORD'),
  });
  await client.connect();
  return client;
}

/**
 * Revokes a token in an open transaction: the API still accepts it, until a request locks its row
 * and waits. `once` then runs what it is given and commits, so that request alone finds the token revoked.
 */
export async function revokeDuringRequest(token: string, workspace: number): Promise<{ once: (act: () => Promise<void>) => Promise<void> }> {
  const client = await fixtureDatabase();
  await client.query('begin');
  await client.query("select set_config('app.workspace_id', $1, true)", [String(workspace)]);
  const prefix = token.split('_')[1];
  const revoked = await client.query('update api_tokens set revoked_at = now() where prefix = $1', [prefix]);
  expect(revoked.rowCount).toBe(1);
  return {
    async once(act) {
      try {
        await expect.poll(async () => (await client.query(
          'select 1 from pg_locks where not granted and pg_backend_pid() = any(pg_blocking_pids(pid))',
        )).rowCount, { timeout: 20_000 }).toBeGreaterThan(0);
        await act();
        await client.query('commit');
      } finally {
        await client.end();
      }
    },
  };
}

/**
 * Sets the sign-in count of the address the API sees this site's requests from to the given hits,
 * its window ending the given seconds from now by the database's clock, so a test starts from a
 * known state. The
 * key is the one the API stores: an HMAC under its application key of the throttle's hashed key.
 */
export async function setAddressHits(hits: number, seconds: number): Promise<void> {
  const throttleKey = createHash('md5').update(`authaddress:${required('SITE_ADDRESS_AT_API')}`).digest('hex');
  const key = createHmac('sha256', required('RATE_LIMIT_SECRET')).update(throttleKey).digest('hex');
  const client = await fixtureDatabase();
  try {
    await client.query(
      `insert into rate_limits (key, hits, resets_at) values ($1, $2, clock_timestamp() + make_interval(secs => $3))
       on conflict (key) do update set hits = excluded.hits, resets_at = excluded.resets_at`,
      [key, hits, seconds],
    );
  } finally {
    await client.end();
  }
}

export async function addOldComment(workspace: number): Promise<void> {
  const client = await fixtureDatabase();
  try {
    await client.query('begin');
    await client.query("select set_config('app.workspace_id', $1, true)", [String(workspace)]);
    const source = await client.query("insert into sources (workspace_id, name) values ($1, 'Reviews') returning id", [workspace]);
    await client.query(
      "insert into comments (workspace_id, source_id, masked_text, commented_at, dedup_key) values ($1, $2, 'Parcel', '2000-01-01', 'old')",
      [workspace, source.rows[0].id],
    );
    await client.query('commit');
  } finally {
    await client.end();
  }
}

export type Person = {
  name: string;
  email: string;
  password: string;
  shared: { id: number; name: string; role: string };
  own: { id: number; name: string };
  sharedToken: string;
};

let counter = 0;
export function unique(label: string): string {
  counter += 1;
  // The random part keeps two test processes from making the same name in the same millisecond.
  return `${label}-${Date.now().toString(36)}-${counter}-${randomBytes(3).toString('hex')}`;
}

export async function apiContext(): Promise<APIRequestContext> {
  return playwrightRequest.newContext({ baseURL: API_ORIGIN, extraHTTPHeaders: { Accept: 'application/json' } });
}

async function call<T>(api: APIRequestContext, method: 'POST' | 'GET', path: string, token: string | null, data?: unknown, expected = 200): Promise<T> {
  const response = await api.fetch(`/api/v1${path}`, {
    method,
    data,
    headers: token ? { Authorization: `Bearer ${token}` } : {},
  });
  if (response.status() !== expected) {
    throw new Error(`${method} ${path} answered ${response.status()}: ${await response.text()}`);
  }
  return (await response.json()) as T;
}

export type Admin = { api: APIRequestContext; token: string; name: string; email: string; workspace: { id: number; name: string } };

// Written once by the global set-up, because a worker that restarts after a failure must not register again.
const ADMIN_FILE = '/tmp/fa-e2e-admin.json';

export async function saveFirstAccount(): Promise<void> {
  // A later run in the same runner (the checks with the API stopped) reuses the account.
  if (existsSync(ADMIN_FILE)) return;
  const api = await apiContext();
  const admin = await registerFirstAccount(api);
  writeFileSync(ADMIN_FILE, JSON.stringify({ token: admin.token, name: admin.name, email: admin.email, workspace: admin.workspace }));
  await api.dispose();
}

export async function loadFirstAccount(): Promise<Admin> {
  const saved = JSON.parse(readFileSync(ADMIN_FILE, 'utf8')) as Omit<Admin, 'api'>;
  return { ...saved, api: await apiContext() };
}

// The installation's first account; registration is closed after it. It has one workspace only.
export async function registerFirstAccount(api: APIRequestContext): Promise<Admin> {
  const workspaceName = unique('Shared');
  const email = `${unique('admin')}@example.test`;
  const name = 'First Admin';
  const answer = await call<{ data: { token: string; workspace: { id: number } } }>(
    api,
    'POST',
    '/register',
    null,
    { name, email, password: PASSWORD, workspace_name: workspaceName },
    201,
  );
  return { api, token: answer.data.token, name, email, workspace: { id: answer.data.workspace.id, name: workspaceName } };
}

// A person invited into the shared workspace with a role, who then creates a workspace of their own.
export async function createPerson(admin: Admin, role: 'viewer' | 'editor' | 'owner'): Promise<Person> {
  const email = `${unique('person')}@example.test`;
  const name = `Person ${unique('n')}`;
  const invited = await call<{ data: { secret: string } }>(
    admin.api,
    'POST',
    `/workspaces/${admin.workspace.id}/members`,
    admin.token,
    { email, role },
    201,
  );
  const registered = await call<{ data: { token: string } }>(
    admin.api,
    'POST',
    '/register',
    null,
    { name, password: PASSWORD, invitation: invited.data.secret },
    201,
  );
  const own = await createWorkspace(admin.api, registered.data.token);
  return {
    name,
    email,
    password: PASSWORD,
    shared: { id: admin.workspace.id, name: admin.workspace.name, role },
    own,
    sharedToken: registered.data.token,
  };
}

export async function createWorkspace(api: APIRequestContext, token: string): Promise<{ id: number; name: string }> {
  const name = unique('Own');
  const made = await call<{ data: { id: number } }>(api, 'POST', '/workspaces', token, { name }, 201);
  return { id: made.data.id, name };
}

// A token straight from the API, for a workspace, without going through the site.
export async function apiSignIn(api: APIRequestContext, person: Person, workspaceId: number): Promise<string> {
  const answer = await call<{ data: { token: string } }>(api, 'POST', '/login', null, {
    email: person.email,
    password: person.password,
    workspace_id: workspaceId,
  });
  return answer.data.token;
}

export type TokenRow = { prefix: string; revoked_at: string | null };

// Every token row of a workspace the bearer may see, following the cursor to the end.
export async function apiTokens(api: APIRequestContext, token: string, workspaceId: number): Promise<TokenRow[]> {
  const rows: TokenRow[] = [];
  let cursor: string | null = null;
  do {
    const query: string = cursor ? `?cursor=${encodeURIComponent(cursor)}` : '';
    const page: { data: TokenRow[]; meta: { next_cursor: string | null } } = await call(api, 'GET', `/workspaces/${workspaceId}/tokens${query}`, token);
    rows.push(...page.data);
    cursor = page.meta.next_cursor;
  } while (cursor);
  return rows;
}

export async function apiStatus(api: APIRequestContext, token: string, path = '/me'): Promise<number> {
  const response = await api.get(`/api/v1${path}`, { headers: { Authorization: `Bearer ${token}` } });
  return response.status();
}

// The form posts natively until the page is interactive; a sign-in that goes through the script waits for that.
export async function openSignIn(page: Page, origin = ''): Promise<void> {
  await page.goto(`${origin}/login`);
  await expect(page.getByRole('form', { name: 'Sign in' })).toHaveAttribute('data-interactive', 'true');
}

// Signs in through the screen, choosing the workspace the API asks about.
export async function signIn(page: Page, person: Person, workspaceId: number, password = person.password): Promise<void> {
  await openSignIn(page);
  await page.getByLabel('Email').fill(person.email);
  await page.getByLabel('Password').fill(password);
  await page.getByRole('button', { name: 'Sign in' }).click();
  await page.getByLabel('Workspace').selectOption(String(workspaceId));
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.getByTestId('user-name')).toHaveText(person.name);
}

export async function sessionToken(page: Page): Promise<string> {
  const cookie = (await page.context().cookies()).find((c) => c.name === SESSION_COOKIE);
  if (!cookie) throw new Error('no session cookie');
  return cookie.value;
}

export type RawAnswer = { status: number; headers: IncomingHttpHeaders; body: string };

// A request written header by header, Host included, which a browser or its test client would not allow.
export function rawRequest(method: string, path: string, headers: Record<string, string>, body: string | Buffer = ''): Promise<RawAnswer> {
  const site = new URL(WEB_ORIGIN);
  return new Promise((resolve, reject) => {
    const request = http.request(
      { host: site.hostname, port: site.port, method, path, headers: { ...headers, 'Content-Length': String(Buffer.byteLength(body)) } },
      (response) => {
        const chunks: Buffer[] = [];
        response.on('data', (chunk: Buffer) => chunks.push(chunk));
        response.on('end', () => resolve({ status: response.statusCode ?? 0, headers: response.headers, body: Buffer.concat(chunks).toString('utf8') }));
      },
    );
    request.on('error', reject);
    request.end(body);
  });
}
