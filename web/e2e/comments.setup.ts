import { writeFileSync } from 'node:fs';
import { test, expect } from '@playwright/test';
import { COMMENTS_FILE, apiSignIn, createPerson, loadFirstAccount } from './support';

/*
 * Run by the check script before the comment pages are tested: a person with a workspace of
 * their own and two sources in it. The check script then stores synthetic, already-masked
 * comments in those sources through the app's own models (the masking stage that will store
 * them is not built yet), and the comment tests read the file written here.
 */
test('a workspace with two sources for the comment pages', async () => {
  const admin = await loadFirstAccount();
  const person = await createPerson(admin, 'viewer');
  const token = await apiSignIn(admin.api, person, person.own.id);

  const sources: number[] = [];
  for (const name of ['Web shop', 'Phone survey']) {
    const made = await admin.api.post(`/api/v1/workspaces/${person.own.id}/sources`, { data: { name }, headers: { Authorization: `Bearer ${token}` } });
    expect(made.status()).toBe(201);
    sources.push(((await made.json()) as { data: { id: number } }).data.id);
  }

  writeFileSync(COMMENTS_FILE, JSON.stringify({ person, sources }));
  await admin.api.dispose();
});
