import { test, expect, type Page } from '@playwright/test';
import { FAILED_UPLOAD_HOURS, HOLD_MARKER, RESUME_MARKER, SESSION_COOKIE, STORED_MARKER, WEB_ORIGIN, createPerson, loadFirstAccount, rawRequest, type Admin, type Person } from './support';

/*
 * Sources, uploads and the import report, through the site and against the real API with its
 * queue worker. What the API holds afterwards is read from the API itself.
 */

let admin: Admin;

// Sentences that must never be shown: one in the text column, one in a column nobody chose.
const WRITTEN = 'Ada Lovelace of 12 Example Road wrote this';
const PRIVATE = 'ada.private@example.test';

test.beforeAll(async () => {
  admin = await loadFirstAccount();
});

test.afterAll(async () => {
  await admin.api.dispose();
});

let counter = 0;
function unique(label: string): string {
  counter += 1;
  return `${label} ${Date.now().toString(36)}-${counter}`;
}

// Puts a token from the API into the browser as the site's own cookie would be.
async function signedIn(page: Page, person: Person): Promise<void> {
  await page.context().addCookies([{ name: SESSION_COOKIE, value: person.sharedToken, url: WEB_ORIGIN, httpOnly: true, secure: true, sameSite: 'Strict' }]);
}

async function api<T>(person: Person, path: string, expected = 200): Promise<T> {
  const response = await admin.api.get(`/api/v1/workspaces/${person.shared.id}${path}`, { headers: { Authorization: `Bearer ${person.sharedToken}` } });
  expect(response.status(), path).toBe(expected);
  return (expected === 200 ? await response.json() : {}) as T;
}

type ApiImport = { id: number; status: string; rows: { read: number; new: number; duplicate: number; rejected: number } };

// Every import of a source, following the API's cursor.
async function apiImports(person: Person, sourceId: number): Promise<ApiImport[]> {
  const rows: ApiImport[] = [];
  let cursor: string | null = null;
  do {
    const query: string = cursor ? `?cursor=${encodeURIComponent(cursor)}` : '';
    const page: { data: ApiImport[]; meta: { next_cursor: string | null } } = await api(person, `/sources/${sourceId}/imports${query}`);
    rows.push(...page.data);
    cursor = page.meta.next_cursor;
  } while (cursor);
  return rows;
}

async function createSource(page: Page, name: string): Promise<number> {
  await page.goto('/sources');
  await page.getByLabel('Name').fill(name);
  await page.getByRole('button', { name: 'Create source' }).click();
  await expect(page).toHaveURL(/\/sources\?notice=created$/);
  await expect(page.getByTestId('page-notice')).toHaveText('The source was created.');
  const link = page.getByRole('link', { name, exact: true });
  await expect(link).toBeVisible();
  return Number((await link.getAttribute('href'))?.split('/').pop());
}

// Uploads a file to a source through the upload page; the browser lands where the handler sends it.
async function uploadFile(page: Page, sourceId: number, fileName: string, content: string): Promise<void> {
  await page.goto(`/sources/${sourceId}/upload`);
  await page.getByLabel('File', { exact: true }).setInputFiles({ name: fileName, mimeType: 'text/csv', buffer: Buffer.from(content, 'utf8') });
  await page.getByRole('button', { name: 'Upload', exact: true }).click();
}

function importIdOf(page: Page): number {
  const match = /\/imports\/([0-9]+)/.exec(new URL(page.url()).pathname);
  if (!match) throw new Error(`not the page of an import: ${page.url()}`);
  return Number(match[1]);
}

// Chooses the comment column and starts; the worker reads the file, so the report is reloaded until it has.
async function startAndWait(page: Page, choose: Record<string, string> = { 'Comment text': 'comment' }): Promise<number> {
  await expect(page).toHaveURL(/\/imports\/[0-9]+\/mapping$/);
  const id = importIdOf(page);
  for (const [label, column] of Object.entries(choose)) {
    await page.getByLabel(label, { exact: true }).selectOption({ label: column });
  }
  await page.getByRole('button', { name: 'Start the import' }).click();
  await expect(page).toHaveURL(new RegExp(`/imports/${id}$`));
  await waitUntilRead(page);
  return id;
}

async function waitUntilRead(page: Page, timeout = 20_000): Promise<void> {
  await expect(async () => {
    await page.reload();
    await expect(page.getByTestId('import-status')).not.toHaveAttribute('data-status', /^(queued|running)$/);
    // Not in a hurry: every look costs the API a few calls, and it limits them per minute.
  }).toPass({ timeout, intervals: [500, 1000, 2000, 4000] });
}

// Until masking has stored every row of the import on the page, and finished it.
async function waitUntilStored(page: Page): Promise<void> {
  await expect(async () => {
    await page.reload();
    await expect(page.getByTestId('import-status')).toHaveAttribute('data-status', 'finished');
  }).toPass({ timeout: 30_000, intervals: [1000, 2000, 4000] });
}

async function counts(page: Page): Promise<Record<string, string>> {
  const read: Record<string, string> = {};
  for (const name of ['read', 'new', 'duplicate', 'rejected']) {
    read[name] = (await page.getByTestId(`count-${name}`).innerText()).trim();
  }
  return read;
}

test('an editor makes a source, uploads a file, chooses its columns from the preview and reads the report: bad rows by line and reason, and no content', async ({ page }) => {
  const editor = await createPerson(admin, 'editor');
  await signedIn(page, editor);
  const shown: string[] = [];
  const keep = async () => shown.push(await page.content());

  const sourceName = unique('Support desk');
  const sourceId = await createSource(page, sourceName);
  await keep();

  const file = [
    'ticket,comment,email,stars',
    `T-1,"${WRITTEN}, twice",${PRIVATE},4`,
    `T-2,,${PRIVATE},5`,
    `T-3,"${WRITTEN} again",${PRIVATE},many`,
    `T-4,"A second line\nin one cell",${PRIVATE},2`,
    `T-5,"${WRITTEN} once more",${PRIVATE},3,one too many`,
    `T-6,=SUM(A1:A9),${PRIVATE},1`,
    '',
  ].join('\n');

  await page.getByRole('link', { name: `Upload a file to ${sourceName}` }).click();
  await expect(page).toHaveURL(new RegExp(`/sources/${sourceId}/upload$`));
  await page.getByLabel('File', { exact: true }).setInputFiles({ name: 'march export.csv', mimeType: 'text/csv', buffer: Buffer.from(file, 'utf8') });
  await page.getByRole('button', { name: 'Upload', exact: true }).click();

  // The chooser is built from the file's own columns, and shows no value of any cell.
  await expect(page).toHaveURL(/\/imports\/[0-9]+\/mapping$/);
  const text = page.getByLabel('Comment text', { exact: true });
  await expect(text.locator('option')).toHaveText(['Choose a column', 'ticket', 'comment', 'email', 'stars']);
  // A column of email addresses cannot be stored unmasked, as the id or as a label.
  await expect(page.getByLabel('External id', { exact: true }).locator('option', { hasText: 'email' })).toBeDisabled();
  await expect(page.getByLabel('Label 1', { exact: true }).locator('option', { hasText: 'comment' })).toBeDisabled();
  await expect(text.locator('option', { hasText: 'email' })).toBeEnabled();
  await keep();

  const importId = await startAndWait(page, { 'Comment text': 'comment', 'External id': 'ticket', Rating: 'stars' });
  await keep();

  // The file is told by when it came, its format and its size; the name it had is nowhere.
  await expect(page.getByTestId('import-file')).toHaveText(/^Uploaded [0-9-]+ [0-9:]+ UTC, CSV file, [0-9]+ bytes$/);
  await expect(page.getByTestId('import-status')).toHaveText('Read; its new rows wait for masking');
  expect(await counts(page)).toEqual({ read: '6', new: '3', duplicate: '0', rejected: '3' });

  // The bad rows: file, line and reason. The API's list page holds two, so the third is on the next page.
  await expect(page.getByRole('heading', { name: 'Bad rows' })).toBeVisible();
  await expect(page.getByTestId('rows-total')).toHaveText('3');
  const rows = page.getByTestId('rows').locator('tbody tr');
  await expect(rows).toHaveText([/^\s*3\s*Bad row\s*The comment text is empty/, /^\s*4\s*Bad row\s*The rating is not a whole number from 0 to 100/]);
  await page.getByRole('link', { name: 'Next rows' }).click();
  await expect(page).toHaveURL(new RegExp(`/imports/${importId}\\?show=rejected&cursor=`));
  await expect(rows).toHaveText([/^\s*7\s*Bad row\s*The row could not be read as a row of this file/]);
  await expect(page.getByTestId('rows-total')).toHaveText('3');
  await expect(page.getByRole('link', { name: 'Next rows' })).toHaveCount(0);
  await keep();

  // A reason narrows the list, and the address says so; the count is of the same filter.
  await rows.first().getByRole('link').click();
  await expect(page).toHaveURL(new RegExp(`/imports/${importId}\\?show=rejected&reason=malformed_row$`));
  await expect(page.getByTestId('rows-total')).toHaveText('1');
  await expect(rows).toHaveCount(1);

  // Every number opens its rows.
  await page.getByTestId('count-new').click();
  await expect(page).toHaveURL(new RegExp(`/imports/${importId}\\?show=new$`));
  await expect(page.getByRole('heading', { name: 'New rows' })).toBeVisible();
  await expect(page.getByTestId('rows-total')).toHaveText('3');
  await expect(rows).toHaveText([/2\s*New; waits for masking/, /5\s*New; waits for masking/]);
  await keep();

  // The source lists the import with the same figures.
  await page.getByRole('link', { name: 'The source of this import' }).click();
  await expect(page.getByRole('heading', { name: sourceName })).toBeVisible();
  await expect(page.getByTestId('imports').locator('tbody tr')).toHaveText([/UTC\s*CSV, [0-9]+ bytes\s*Read; its new rows wait for masking\s*3\s*3/]);
  await expect(page.getByTestId('saved-mapping')).toContainText('comment');
  await keep();

  // Nothing any page showed held a word of a comment or of the column nobody chose.
  expect(shown.length).toBeGreaterThan(5);
  for (const html of shown) {
    for (const secret of [WRITTEN, 'Lovelace', 'Example Road', PRIVATE, 'ada.private', 'A second line', 'SUM(A1', 'march export']) {
      expect(html).not.toContain(secret);
    }
  }

  // The API holds what the pages said, and its answers hold no content either.
  const report = await api<{ data: ApiImport }>(editor, `/imports/${importId}`);
  expect(report.data.rows).toEqual({ read: 6, new: 3, duplicate: 0, rejected: 3 });
  const bad = await api<{ data: { line: number; reason: string }[]; meta: { total: number } }>(editor, `/imports/${importId}/rows`);
  expect(bad.meta.total).toBe(3);
  expect(JSON.stringify([report, bad])).not.toContain('Lovelace');
});

test('importing the same file twice adds nothing', async ({ page }) => {
  const editor = await createPerson(admin, 'editor');
  await signedIn(page, editor);
  const sourceId = await createSource(page, unique('Survey'));
  const file = `comment\nThe parcel was late ${STORED_MARKER}\nNobody answered the phone ${STORED_MARKER}\n`;

  await uploadFile(page, sourceId, 'answers.csv', file);
  const first = await startAndWait(page);
  expect(await counts(page)).toEqual({ read: '2', new: '2', duplicate: '0', rejected: '0' });
  // A row is seen before once it is stored.
  await waitUntilStored(page);

  // The same bytes again, under another name: the site answers with the first import.
  await uploadFile(page, sourceId, 'answers again.csv', file);
  await expect(page).toHaveURL(new RegExp(`/imports/${first}\\?notice=same-file$`));
  await expect(page.getByTestId('page-notice')).toHaveText('This file was uploaded to this source before. This is the import it made then; nothing was added.');
  expect(await counts(page)).toEqual({ read: '2', new: '2', duplicate: '0', rejected: '0' });

  const imports = await apiImports(editor, sourceId);
  expect(imports.map((item) => item.id)).toEqual([first]);
  expect(imports[0].rows).toEqual({ read: 2, new: 2, duplicate: 0, rejected: 0 });

  // The same rows in a file that differs by a byte: a second import, and every row seen before.
  await uploadFile(page, sourceId, 'answers once more.csv', `${file}\n`);
  const second = await startAndWait(page);
  expect(second).not.toBe(first);
  expect(await counts(page)).toEqual({ read: '2', new: '0', duplicate: '2', rejected: '0' });
  await expect(page.getByTestId('import-status')).toHaveText('Finished');
});

test('three identical answers stay three', async ({ page }) => {
  const editor = await createPerson(admin, 'editor');
  await signedIn(page, editor);
  const sourceId = await createSource(page, unique('Pulse survey'));

  const great = `Great ${STORED_MARKER}`;
  await uploadFile(page, sourceId, 'pulse.csv', ['comment', great, great, great, ''].join('\n'));
  const importId = await startAndWait(page);

  expect(await counts(page)).toEqual({ read: '3', new: '3', duplicate: '0', rejected: '0' });
  await page.getByTestId('count-new').click();
  await expect(page.getByTestId('rows-total')).toHaveText('3');

  const report = await api<{ data: ApiImport }>(editor, `/imports/${importId}`);
  expect(report.data.rows).toEqual({ read: 3, new: 3, duplicate: 0, rejected: 0 });

  // Once those are stored, a later file with four of them adds the fourth and no other.
  await waitUntilStored(page);
  await uploadFile(page, sourceId, 'pulse later.csv', ['comment', great, great, great, great, ''].join('\n'));
  await startAndWait(page);
  expect(await counts(page)).toEqual({ read: '4', new: '1', duplicate: '3', rejected: '0' });
});

test('a viewer reads sources and reports, and cannot upload, start or delete', async ({ page, browser }) => {
  const editor = await createPerson(admin, 'editor');
  const viewer = await createPerson(admin, 'viewer');
  const editorContext = await browser.newContext();
  const editorPage = await editorContext.newPage();
  await signedIn(editorPage, editor);
  const sourceName = unique('Read only');
  const sourceId = await createSource(editorPage, sourceName);
  await uploadFile(editorPage, sourceId, 'waiting.csv', 'comment\nfine\n');
  await expect(editorPage).toHaveURL(/\/imports\/[0-9]+\/mapping$/);
  const waiting = importIdOf(editorPage);

  // An editor uploads, and does not delete: no link, no form, and the handler is refused.
  await editorPage.goto('/sources');
  await expect(editorPage.getByRole('link', { name: `Upload a file to ${sourceName}` })).toBeVisible();
  await expect(editorPage.getByRole('link', { name: `Delete ${sourceName}` })).toHaveCount(0);
  await editorPage.goto(`/sources/${sourceId}/delete`);
  await expect(editorPage.getByTestId('not-allowed')).toHaveText('Your role in this workspace does not allow this.');
  const byEditor = await editorPage.request.post(`/actions/sources/${sourceId}/delete`, { headers: { Origin: WEB_ORIGIN }, maxRedirects: 0, form: { confirm: 'yes' } });
  expect(byEditor.headers().location).toBe(`/sources/${sourceId}/delete?error=forbidden`);
  await editorContext.close();

  await signedIn(page, viewer);
  await page.goto('/sources');
  await expect(page.getByRole('link', { name: sourceName, exact: true })).toBeVisible();
  await expect(page.getByRole('link', { name: /^Upload a file/ })).toHaveCount(0);
  await expect(page.getByRole('link', { name: /^Delete/ })).toHaveCount(0);
  await expect(page.getByRole('form', { name: 'New source' })).toHaveCount(0);

  // The pages of the forms say no, and hold no form.
  for (const path of [`/sources/${sourceId}/upload`, `/sources/${sourceId}/delete`, `/imports/${waiting}/mapping`]) {
    await page.goto(path);
    await expect(page.getByTestId('not-allowed')).toHaveText('Your role in this workspace does not allow this.');
    await expect(page.locator('main form')).toHaveCount(0);
  }

  // The report is there to read.
  await page.goto(`/imports/${waiting}`);
  await expect(page.getByTestId('import-status')).toHaveText('Uploaded; waiting for its columns to be chosen');
  await expect(page.getByRole('link', { name: 'Choose its columns' })).toHaveCount(0);

  // The handlers themselves, called with the viewer's cookie, are refused by the API.
  const headers = { Origin: WEB_ORIGIN };
  const upload = await page.request.post(`/actions/upload/${sourceId}`, {
    headers,
    maxRedirects: 0,
    multipart: { file: { name: 'smuggled.csv', mimeType: 'text/csv', buffer: Buffer.from('comment\nfrom a viewer\n') } },
  });
  expect(upload.status()).toBe(303);
  expect(upload.headers().location).toBe(`/sources/${sourceId}/upload?error=forbidden`);

  const start = await page.request.post(`/actions/imports/${waiting}/start`, { headers, maxRedirects: 0, form: { text: '0' } });
  expect(start.status()).toBe(303);
  expect(start.headers().location).toBe(`/imports/${waiting}/mapping?error=forbidden`);

  const remove = await page.request.post(`/actions/sources/${sourceId}/delete`, { headers, maxRedirects: 0, form: { confirm: 'yes' } });
  expect(remove.status()).toBe(303);
  expect(remove.headers().location).toBe(`/sources/${sourceId}/delete?error=forbidden`);

  const create = await page.request.post('/actions/sources', { headers, maxRedirects: 0, form: { name: 'From a viewer' } });
  expect(create.headers().location).toBe('/sources?error=forbidden');

  // Nothing changed at the API: one import, still waiting, and the source still there.
  const imports = await apiImports(editor, sourceId);
  expect(imports.map((item) => [item.id, item.status])).toEqual([[waiting, 'uploaded']]);
});

test('deleting a source asks first, then removes the source with its imports', async ({ page }) => {
  // Deleting is for an owner; the name is kept so the rest reads as before.
  const editor = await createPerson(admin, 'owner');
  await signedIn(page, editor);
  const doomedName = unique('Doomed');
  const keptName = unique('Kept');
  const doomed = await createSource(page, doomedName);
  const kept = await createSource(page, keptName);

  await uploadFile(page, doomed, 'old.csv', 'comment\nfine\n""\n');
  const doomedImport = await startAndWait(page);
  await uploadFile(page, kept, 'kept.csv', 'comment\nfine\n');
  const keptImport = await startAndWait(page);

  // The link leads to a question, not to a deletion.
  await page.goto('/sources');
  await page.getByRole('link', { name: `Delete ${doomedName}` }).click();
  await expect(page).toHaveURL(new RegExp(`/sources/${doomed}/delete$`));
  await expect(page.getByRole('heading', { name: `Delete ${doomedName}?` })).toBeVisible();
  expect((await apiImports(editor, doomed)).map((item) => item.id)).toEqual([doomedImport]);

  // Without the tick the handler refuses, whatever the browser would have done.
  const unconfirmed = await page.request.post(`/actions/sources/${doomed}/delete`, { headers: { Origin: WEB_ORIGIN }, maxRedirects: 0, form: {} });
  expect(unconfirmed.headers().location).toBe(`/sources/${doomed}/delete?error=confirm`);
  await api(editor, `/sources/${doomed}`);

  await page.getByLabel('Yes, delete this source and everything that came from it').check();
  await page.getByRole('button', { name: 'Delete source' }).click();
  await expect(page).toHaveURL(/\/sources\?notice=deleted$/);
  await expect(page.getByTestId('page-notice')).toHaveText('The source was deleted, with its imports and everything that came from them.');
  await expect(page.getByRole('link', { name: doomedName, exact: true })).toHaveCount(0);
  await expect(page.getByRole('link', { name: keptName, exact: true })).toBeVisible();

  // Gone at the API: the source, its import and the rows of that import. The other source is whole.
  await api(editor, `/sources/${doomed}`, 404);
  await api(editor, `/imports/${doomedImport}`, 404);
  await api(editor, `/imports/${doomedImport}/rows`, 404);
  expect((await apiImports(editor, kept)).map((item) => item.id)).toEqual([keptImport]);

  // The page of the deleted import says so.
  await page.goto(`/imports/${doomedImport}`);
  await expect(page.getByTestId('service-problem')).toHaveText('This import does not exist.');
});

test('a file that is not text, and a mapping that names no text column, are refused with a message of the site', async ({ page }) => {
  const editor = await createPerson(admin, 'editor');
  await signedIn(page, editor);
  const sourceId = await createSource(page, unique('Strict'));

  // A zip archive called .csv, sent as text/csv: the API reads the bytes, not the label.
  await page.goto(`/sources/${sourceId}/upload`);
  await page.getByLabel('File', { exact: true }).setInputFiles({ name: 'feedback.csv', mimeType: 'text/csv', buffer: Buffer.from([0x50, 0x4b, 0x03, 0x04, 0x14, 0, 0, 0, 8, 0]) });
  await page.getByRole('button', { name: 'Upload', exact: true }).click();
  await expect(page).toHaveURL(new RegExp(`/sources/${sourceId}/upload\\?error=file$`));
  const input = page.getByLabel('File', { exact: true });
  await expect(input).toHaveAttribute('aria-invalid', 'true');
  await expect(input).toHaveAccessibleDescription('Choose a CSV or JSON text file.');
  expect(await apiImports(editor, sourceId)).toEqual([]);

  // A real file; the handler is then sent a form that chooses nothing, and one that chooses a column twice.
  await uploadFile(page, sourceId, 'real.csv', 'comment,stars\nfine,4\n');
  await expect(page).toHaveURL(/\/imports\/[0-9]+\/mapping$/);
  const importId = importIdOf(page);
  const headers = { Origin: WEB_ORIGIN };
  for (const [form, code] of [
    [{}, 'text'],
    [{ text: '0', rating: '0' }, 'twice'],
    [{ text: '7' }, 'column'],
    [{ text: 'comment' }, 'column'],
  ] as const) {
    const answer = await page.request.post(`/actions/imports/${importId}/start`, { headers, maxRedirects: 0, form });
    expect(answer.headers().location, JSON.stringify(form)).toBe(`/imports/${importId}/mapping?error=${code}`);
  }
  await page.goto(`/imports/${importId}/mapping?error=text`);
  await expect(page.getByLabel('Comment text', { exact: true })).toHaveAccessibleDescription('Choose the column that holds the comment text.');
  expect((await apiImports(editor, sourceId)).map((item) => item.status)).toEqual(['uploaded']);
});

test('the upload handler checks the origin and the kind of request itself, and carries the security headers', async ({ page }) => {
  const editor = await createPerson(admin, 'editor');
  await signedIn(page, editor);
  const sourceId = await createSource(page, unique('Guarded'));
  const cookie = `${SESSION_COOKIE}=${editor.sharedToken}`;
  const boundary = '----e2e';
  const body = `--${boundary}\r\nContent-Disposition: form-data; name="file"; filename="x.csv"\r\nContent-Type: text/csv\r\n\r\ncomment\nfine\n\r\n--${boundary}--\r\n`;
  const multipart = `multipart/form-data; boundary=${boundary}`;
  const path = `/actions/upload/${sourceId}`;

  const foreign = await rawRequest('POST', path, { Cookie: cookie, Origin: 'https://elsewhere.example.invalid', 'Content-Type': multipart }, body);
  const noOrigin = await rawRequest('POST', path, { Cookie: cookie, 'Content-Type': multipart }, body);
  const notMultipart = await rawRequest('POST', path, { Cookie: cookie, Origin: WEB_ORIGIN, 'Content-Type': 'text/csv' }, 'comment\nfine\n');
  const anonymous = await rawRequest('POST', path, { Origin: WEB_ORIGIN, 'Content-Type': multipart }, body);

  expect(foreign.status).toBe(403);
  expect(noOrigin.status).toBe(403);
  expect(notMultipart.status).toBe(415);
  expect(anonymous.status).toBe(303);
  expect(anonymous.headers.location).toBe('/login');

  // This route is left out of the proxy file, so its headers come from the production entry alone.
  for (const answer of [foreign, notMultipart, anonymous]) {
    expect(answer.headers['x-content-type-options']).toBe('nosniff');
    expect(answer.headers['x-frame-options']).toBe('DENY');
    expect(String(answer.headers['content-security-policy'])).toContain("frame-ancestors 'none'");
  }
  expect(await apiImports(editor, sourceId)).toEqual([]);

  // The same request from this site goes through, and another workspace's source is answered as missing.
  const accepted = await rawRequest('POST', path, { Cookie: cookie, Origin: WEB_ORIGIN, 'Content-Type': multipart }, body);
  expect(accepted.status).toBe(303);
  expect(accepted.headers.location).toMatch(/^\/imports\/[0-9]+\/mapping$/);

  const outsider = await createPerson(admin, 'viewer');
  const foreignSource = await admin.api.post(`/api/v1/workspaces/${outsider.own.id}/sources`, {
    headers: { Authorization: `Bearer ${await ownToken(outsider)}` },
    data: { name: 'Elsewhere' },
  });
  expect(foreignSource.status()).toBe(201);
  const elsewhere = (await foreignSource.json()).data.id as number;
  const crossed = await rawRequest('POST', `/actions/upload/${elsewhere}`, { Cookie: cookie, Origin: WEB_ORIGIN, 'Content-Type': multipart }, body);
  expect(crossed.headers.location).toBe('/sources?error=missing');
  await page.goto(`/sources/${elsewhere}`);
  await expect(page.getByTestId('service-problem')).toHaveText('This source does not exist.');
});

// A token for the person's own workspace, where they are the owner.
async function ownToken(person: Person): Promise<string> {
  const response = await admin.api.post('/api/v1/login', { data: { email: person.email, password: person.password, workspace_id: person.own.id } });
  expect(response.status()).toBe(200);
  return (await response.json()).data.token as string;
}

test('a file whose first row is a comment is refused as column names, and read whole once the box is unticked', async ({ page }) => {
  const editor = await createPerson(admin, 'editor');
  await signedIn(page, editor);
  const sourceId = await createSource(page, unique('No headings'));
  const first = `${WRITTEN} in the very first row of a file that has no headings at all`;
  const file = `${first}\nStill waiting for an answer\n`;
  const shown: string[] = [];

  // With the box ticked, as it is when the page opens, the first row would become a column name: too long to be one.
  await page.goto(`/sources/${sourceId}/upload`);
  const box = page.getByLabel('The first row holds the column names');
  await expect(box).toBeChecked();
  await page.getByLabel('File', { exact: true }).setInputFiles({ name: 'no headings.csv', mimeType: 'text/csv', buffer: Buffer.from(file, 'utf8') });
  await page.getByRole('button', { name: 'Upload', exact: true }).click();
  await expect(page).toHaveURL(new RegExp(`/sources/${sourceId}/upload[?]error=names$`));
  await expect(page.getByLabel('File', { exact: true })).toHaveAccessibleDescription(
    'A column name in the file is longer than 64 characters or holds a control character, so it may be text and not a name. If the first row is not column names, untick the box and upload again.',
  );
  shown.push(await page.content());
  expect(await apiImports(editor, sourceId)).toEqual([]);

  // Unticked: the columns are named by position, and the first row is a row.
  await box.uncheck();
  await page.getByLabel('File', { exact: true }).setInputFiles({ name: 'no headings.csv', mimeType: 'text/csv', buffer: Buffer.from(file, 'utf8') });
  await page.getByRole('button', { name: 'Upload', exact: true }).click();
  await expect(page).toHaveURL(/[/]imports[/][0-9]+[/]mapping$/);
  await expect(page.getByLabel('Comment text', { exact: true }).locator('option')).toHaveText(['Choose a column', 'column_1']);
  shown.push(await page.content());

  const importId = await startAndWait(page, { 'Comment text': 'column_1' });
  expect(await counts(page)).toEqual({ read: '2', new: '2', duplicate: '0', rejected: '0' });
  await page.getByTestId('count-new').click();
  await expect(page.getByTestId('rows').locator('tbody tr')).toHaveText([/^[^0-9]*1[^0-9]*New; waits for masking/, /^[^0-9]*2[^0-9]*New; waits for masking/]);
  shown.push(await page.content());
  await page.goto(`/sources/${sourceId}`);
  await expect(page.getByTestId('saved-mapping')).toContainText('column_1');
  shown.push(await page.content());

  // Neither the sentence nor the name of the file is on any page, or in what the API says of the source and the import.
  const stored = JSON.stringify([await api(editor, `/sources/${sourceId}`), await api(editor, `/imports/${importId}`), await api(editor, `/imports/${importId}/preview`)]);
  for (const text of [...shown, stored]) {
    for (const secret of ['Lovelace', 'Example Road', 'Still waiting', 'no headings']) {
      expect(text).not.toContain(secret);
    }
  }
});

test('a file above one mebibyte goes through the site to the API and is read by the worker', async ({ page }) => {
  test.setTimeout(180_000);
  const editor = await createPerson(admin, 'editor');
  await signedIn(page, editor);
  const sourceId = await createSource(page, unique('Large file'));

  // Four thousand rows of some three hundred bytes each.
  const rows = Array.from({ length: 4000 }, (_, index) => `"Row ${index + 1}: ${'the parcel was late again '.repeat(12).trim()}"`);
  const file = Buffer.from(`comment\n${rows.join('\n')}\n`, 'utf8');
  expect(file.byteLength).toBeGreaterThan(1024 * 1024);

  await uploadFile(page, sourceId, 'large.csv', file.toString('utf8'));
  await expect(page).toHaveURL(/[/]imports[/][0-9]+[/]mapping$/);
  const importId = importIdOf(page);
  await page.getByLabel('Comment text', { exact: true }).selectOption({ label: 'comment' });
  await page.getByRole('button', { name: 'Start the import' }).click();
  await expect(page).toHaveURL(new RegExp(`/imports/${importId}$`));
  await waitUntilRead(page, 150_000);

  expect(await counts(page)).toEqual({ read: '4000', new: '4000', duplicate: '0', rejected: '0' });
  await expect(page.getByTestId('import-file')).toContainText(/CSV file, 1[.][0-9] MB$/);
  const report = await api<{ data: ApiImport & { size_bytes: number } }>(editor, `/imports/${importId}`);
  expect(report.data.size_bytes).toBe(file.byteLength);
  expect(report.data.rows).toEqual({ read: 4000, new: 4000, duplicate: 0, rejected: 0 });
});

test('the same file uploaded again with the box unticked is a new upload, and the first row it showed as a column name is gone', async ({ page }) => {
  const editor = await createPerson(admin, 'editor');
  await signedIn(page, editor);
  const sourceId = await createSource(page, unique('Second thoughts'));
  // Short enough to pass for a column name.
  const file = 'Ada Lovelace waited\nStill waiting for an answer\n';

  // Left ticked, the first row is taken for a column name and shown as one.
  await uploadFile(page, sourceId, 'feedback.csv', file);
  await expect(page).toHaveURL(/[/]imports[/][0-9]+[/]mapping$/);
  const first = importIdOf(page);
  await expect(page.getByLabel('Comment text', { exact: true }).locator('option')).toHaveText(['Choose a column', 'Ada Lovelace waited']);

  // Back, and the same bytes again with the box unticked: not the import from before.
  await page.goto(`/sources/${sourceId}/upload`);
  await page.getByLabel('The first row holds the column names').uncheck();
  await page.getByLabel('File', { exact: true }).setInputFiles({ name: 'feedback.csv', mimeType: 'text/csv', buffer: Buffer.from(file, 'utf8') });
  await page.getByRole('button', { name: 'Upload', exact: true }).click();
  await expect(page).toHaveURL(/[/]imports[/][0-9]+[/]mapping$/);
  const second = importIdOf(page);
  expect(second).not.toBe(first);
  await expect(page.getByLabel('Comment text', { exact: true }).locator('option')).toHaveText(['Choose a column', 'column_1']);
  expect(await page.content()).not.toContain('Lovelace');

  // The first upload is gone at the API, and nothing of its column name is kept with the source.
  await api(editor, `/imports/${first}`, 404);
  expect((await apiImports(editor, sourceId)).map((item) => item.id)).toEqual([second]);

  await startAndWait(page, { 'Comment text': 'column_1' });
  expect(await counts(page)).toEqual({ read: '2', new: '2', duplicate: '0', rejected: '0' });
  await page.goto(`/sources/${sourceId}`);
  await expect(page.getByTestId('saved-mapping')).toContainText('column_1');
  expect(await page.content()).not.toContain('Lovelace');
  expect(JSON.stringify(await api(editor, `/sources/${sourceId}`))).not.toContain('Lovelace');
});

test('a file with no rows is started with the columns saved for its source, and without them the page says there is nothing to map', async ({ page }) => {
  const editor = await createPerson(admin, 'editor');
  await signedIn(page, editor);
  const empty = { name: 'empty.json', mimeType: 'application/json', buffer: Buffer.from('[]', 'utf8') };

  // A source that has no columns saved: nothing to choose from, and nothing to start.
  const fresh = await createSource(page, unique('Nothing yet'));
  await page.goto(`/sources/${fresh}/upload`);
  await page.getByLabel('File', { exact: true }).setInputFiles(empty);
  await page.getByRole('button', { name: 'Upload', exact: true }).click();
  await expect(page).toHaveURL(/[/]imports[/][0-9]+[/]mapping$/);
  await expect(page.getByTestId('no-rows')).toHaveText('This file has no rows, so there is nothing to map and nothing to import. Upload a file that has rows.');
  await expect(page.locator('main form')).toHaveCount(0);
  expect((await apiImports(editor, fresh)).map((item) => item.status)).toEqual(['uploaded']);

  // A source whose first file gave it its columns.
  const sourceId = await createSource(page, unique('Has columns'));
  await uploadFile(page, sourceId, 'first.json', '[{"comment": "The parcel was late"}]');
  await startAndWait(page);
  expect(await counts(page)).toEqual({ read: '1', new: '1', duplicate: '0', rejected: '0' });

  await page.goto(`/sources/${sourceId}/upload`);
  await page.getByLabel('File', { exact: true }).setInputFiles(empty);
  await page.getByRole('button', { name: 'Upload', exact: true }).click();
  await expect(page).toHaveURL(/[/]imports[/][0-9]+[/]mapping$/);
  const importId = importIdOf(page);
  await expect(page.getByTestId('no-rows')).toHaveText(
    'This file has no rows, so there are no columns to choose. It can be started with the columns saved for this source, and will finish with nothing imported.',
  );
  await page.getByRole('button', { name: 'Start the import' }).click();
  await expect(page).toHaveURL(new RegExp(`/imports/${importId}$`));
  await waitUntilRead(page);

  await expect(page.getByTestId('import-status')).toHaveText('Finished');
  expect(await counts(page)).toEqual({ read: '0', new: '0', duplicate: '0', rejected: '0' });
  const report = await api<{ data: ApiImport }>(editor, `/imports/${importId}`);
  expect([report.data.status, report.data.rows.read]).toEqual(['finished', 0]);
});

test('a row whose masking keeps running out of time holds its import until an editor skips it, and the import then finishes with that row skipped', async ({ page, browser }) => {
  const editor = await createPerson(admin, 'editor');
  const viewer = await createPerson(admin, 'viewer');
  await signedIn(page, editor);
  const sourceId = await createSource(page, unique('Held'));
  await uploadFile(page, sourceId, 'held.csv', ['comment', `"${WRITTEN} ${HOLD_MARKER}"`, ''].join('\n'));
  const importId = await startAndWait(page);

  // The worker masks it through the stub bridge, where its job runs out of time; with no retries left the import is held.
  await expect(async () => {
    await page.reload();
    await expect(page.getByTestId('import-held')).toBeVisible();
  }).toPass({ timeout: 30_000, intervals: [1000, 2000, 4000] });
  await expect(page.getByTestId('import-status')).toHaveAttribute('data-status', 'parsed');
  await expect(page.getByTestId('held-line')).toHaveText('2');
  await expect(page.getByTestId('import-held')).toContainText('masking it kept running out of time');
  expect(await page.content()).not.toContain('Lovelace');
  // The deadline is the API's, the hours this stack keeps a failed upload after the hold began, not a fixed duration.
  const shown = await api<{ data: { held: { id: string; since: string; until: string } } }>(editor, `/imports/${importId}`);
  expect(Date.parse(shown.data.held.until) - Date.parse(shown.data.held.since)).toBe(FAILED_UPLOAD_HOURS * 3_600_000);
  // The full time, seconds included: the page never shows a deadline earlier than the API's.
  await expect(page.getByTestId('held-until')).toHaveText(shown.data.held.until.replace(/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})(\.\d+)?Z$/, '$1 $2 UTC'));
  await expect(page.getByTestId('held-until')).toHaveText(/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC$/);
  const hold = shown.data.held.id;

  // A viewer sees the hold without the buttons, and the handler refuses one.
  const viewerContext = await browser.newContext();
  const viewerPage = await viewerContext.newPage();
  await signedIn(viewerPage, viewer);
  await viewerPage.goto(`/imports/${importId}`);
  await expect(viewerPage.getByTestId('held-line')).toHaveText('2');
  await expect(viewerPage.getByTestId('hold-skip')).toHaveCount(0);
  await expect(viewerPage.getByTestId('hold-resume')).toHaveCount(0);
  const byViewer = await viewerPage.request.post(`/actions/imports/${importId}/skip`, { headers: { Origin: WEB_ORIGIN }, maxRedirects: 0, form: { confirm: '1', hold } });
  expect(byViewer.headers().location).toBe(`/imports/${importId}?error=forbidden`);
  await viewerContext.close();

  // The editor skips it; the run that queues finds nothing more to mask and finishes the import.
  await expect(page.getByTestId('hold-resume')).toBeVisible();
  await page.getByTestId('hold-skip').click();
  await expect(page).toHaveURL(new RegExp(`/imports/${importId}\\?notice=skip$`));
  await expect(page.getByTestId('page-notice')).toHaveText('The row was skipped: it is listed as a bad row, and masking goes on with the next rows.');
  await expect(async () => {
    await page.reload();
    await expect(page.getByTestId('import-status')).toHaveAttribute('data-status', 'finished');
  }).toPass({ timeout: 30_000, intervals: [1000, 2000, 4000] });
  await expect(page.getByTestId('import-held')).toHaveCount(0);
  expect(await counts(page)).toEqual({ read: '1', new: '0', duplicate: '0', rejected: '1' });
  await expect(page.getByTestId('rows').locator('tbody tr')).toHaveText([/^\s*2\s*Bad row; skipped by a maintainer\s*Masking the text kept running out of time/]);

  // Pressed again from a page loaded before: the hold is over, and the page says so.
  const again = await page.request.post(`/actions/imports/${importId}/skip`, { headers: { Origin: WEB_ORIGIN }, maxRedirects: 0, form: { confirm: '1', hold } });
  expect(again.headers().location).toBe(`/imports/${importId}?error=not-held`);

  const report = await api<{ data: { status: string; held: unknown; rows: { rejected: number } } }>(editor, `/imports/${importId}`);
  expect([report.data.status, report.data.held, report.data.rows.rejected]).toEqual(['finished', null, 1]);
});

test('a held row an editor tries again is masked and stored, and a viewer cannot try it again', async ({ page, browser }) => {
  const editor = await createPerson(admin, 'editor');
  const viewer = await createPerson(admin, 'viewer');
  await signedIn(page, editor);
  const sourceId = await createSource(page, unique('Resumed'));
  await uploadFile(page, sourceId, 'resumed.csv', ['comment', `"${WRITTEN} ${RESUME_MARKER}"`, ''].join('\n'));
  const importId = await startAndWait(page);

  // Its first job runs out of time at the stub bridge; with no retries left the import is held.
  await expect(async () => {
    await page.reload();
    await expect(page.getByTestId('import-held')).toBeVisible();
  }).toPass({ timeout: 30_000, intervals: [1000, 2000, 4000] });
  await expect(page.getByTestId('held-line')).toHaveText('2');
  const shown = await api<{ data: { held: { id: string } } }>(editor, `/imports/${importId}`);

  // A viewer's direct post to the resume route, with the hold's id, is refused, and the hold stays.
  const viewerContext = await browser.newContext();
  const viewerPage = await viewerContext.newPage();
  await signedIn(viewerPage, viewer);
  const byViewer = await viewerPage.request.post(`/actions/imports/${importId}/resume`, {
    headers: { Origin: WEB_ORIGIN },
    maxRedirects: 0,
    form: { confirm: '1', hold: shown.data.held.id },
  });
  expect(byViewer.headers().location).toBe(`/imports/${importId}?error=forbidden`);
  await viewerContext.close();
  const still = await api<{ data: { status: string; held: { id: string } | null } }>(editor, `/imports/${importId}`);
  expect([still.data.status, still.data.held?.id]).toEqual(['parsed', shown.data.held.id]);

  // The editor tries it again; the bridge answers this time, and the row is stored, not skipped.
  await page.getByTestId('hold-resume').click();
  await expect(page).toHaveURL(new RegExp(`/imports/${importId}\\?notice=resume$`));
  await expect(page.getByTestId('page-notice')).toHaveText('Masking tries the row again.');
  await expect(async () => {
    await page.reload();
    await expect(page.getByTestId('import-status')).toHaveAttribute('data-status', 'finished');
  }).toPass({ timeout: 30_000, intervals: [1000, 2000, 4000] });
  await expect(page.getByTestId('import-held')).toHaveCount(0);
  expect(await counts(page)).toEqual({ read: '1', new: '1', duplicate: '0', rejected: '0' });
  expect(await page.content()).not.toContain('Lovelace');

  const report = await api<{ data: { status: string; held: unknown; rows: { new: number; rejected: number } } }>(editor, `/imports/${importId}`);
  expect([report.data.status, report.data.held, report.data.rows.new, report.data.rows.rejected]).toEqual(['finished', null, 1, 0]);
  const rows = await api<{ data: unknown[] }>(editor, `/imports/${importId}/rows?show=new`);
  expect(rows.data).toEqual([{ line: 2, status: 'stored', reason: null, skipped: false }]);
});
