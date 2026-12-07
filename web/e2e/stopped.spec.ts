import { test, expect } from '@playwright/test';
import { SESSION_COOKIE, STOPPED_STATE_FILE } from './support';

// The check script stops the API before this project runs.
test.use({ storageState: STOPPED_STATE_FILE });

test('with the API stopped, signing out still clears the cookie and says the token was not revoked', async ({ page }) => {
  const before = (await page.context().cookies()).find((c) => c.name === SESSION_COOKIE);
  expect(before).toBeDefined();

  await page.goto('/');
  await expect(page.locator('main').getByRole('alert')).toHaveText('The service cannot be reached just now. Try again in a moment.');

  await page.getByRole('button', { name: 'Sign out' }).click();
  await expect(page).toHaveURL(/\/login\?notice=unrevoked$/);
  await expect(page.getByTestId('sign-out-warning')).toHaveText(
    'You are signed out in this browser, but the service could not be told. The old session stays valid there until it expires or is revoked.',
  );
  expect((await page.context().cookies()).find((c) => c.name === SESSION_COOKIE)).toBeUndefined();

  // The browser holds nothing to come back with.
  await page.goto('/');
  await expect(page).toHaveURL(/\/login$/);
});
