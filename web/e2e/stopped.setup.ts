import { test } from '@playwright/test';
import { STOPPED_STATE_FILE, createPerson, loadFirstAccount, signIn } from './support';

// Signing in needs the API, so the browser for the API-stopped checks is signed in while it still runs.
test('leave a signed-in browser for the checks with the API stopped', async ({ page }) => {
  const admin = await loadFirstAccount();
  const person = await createPerson(admin, 'viewer');
  await signIn(page, person, person.shared.id);
  await page.context().storageState({ path: STOPPED_STATE_FILE });
  await admin.api.dispose();
});
