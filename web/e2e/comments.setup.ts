import { writeFileSync } from 'node:fs';
import { test, expect } from '@playwright/test';
import { COMMENTS_FILE, apiSignIn, createPerson, createWorkspace, loadFirstAccount } from './support';

/*
 * Run by the check script before the comment pages are tested: a person with a workspace of
 * their own and two sources in it, and a second workspace of theirs with one source for more
 * labelled comments than a search looks through. The check script then stores synthetic,
 * already-masked comments in those sources through the app's own models, so the comment tests
 * see exact text and spans, and they read the file written here.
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

  const bulk = await createWorkspace(admin.api, person.sharedToken);
  const bulkToken = await apiSignIn(admin.api, person, bulk.id);
  const bulkSource = await admin.api.post(`/api/v1/workspaces/${bulk.id}/sources`, { data: { name: 'Bulk shop' }, headers: { Authorization: `Bearer ${bulkToken}` } });
  expect(bulkSource.status()).toBe(201);

  writeFileSync(COMMENTS_FILE, JSON.stringify({ person, sources, owner: token, bulk: { owner: bulkToken, workspace: bulk.id, source: ((await bulkSource.json()) as { data: { id: number } }).data.id } }));
  await admin.api.dispose();
});
