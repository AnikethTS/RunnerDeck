import { mkdirSync } from 'node:fs';
import { writeFile } from 'node:fs/promises';
import path from 'node:path';
import { test, expect } from '@playwright/test';
import { THEMES, expectNoViolations, useTheme } from './axe.js';

// https://github.com/AnikethTS/RunnerDeck/issues/313
// Runs axe over the dashboard, the runner page and Settings in both themes.
// The sign-in page is covered in login.spec.js, which owns the server that has
// a login enabled. Like dashboard.spec.js this drives the real PHP markup with
// no GitHub access; the queue is mocked empty so nothing walks live jobs.
//
// The file name matters. Specs run in file-name order on one shared server, and
// the first test in dashboard.spec.js performs the first-run setup, so this one
// has to sort after it. It still does the setup itself when the app is not yet
// configured, so running it on its own works.
const RUNNER_ID = 'runner-1';

test.beforeEach(async ({ page }) => {
  await page.route('**/api.php*action=queue*', (route) => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify({
      ok: true, label: 'self-hosted-runnerdeck', count: 0, truncated: false,
      hint: '', hint_action: '', jobs: [], live: [], message: '',
    }),
  }));
});

test.beforeAll(async ({ browser, baseURL }) => {
  const dir = path.join(process.env.RUNNERDECK_POOL_DIR, RUNNER_ID);
  mkdirSync(path.join(dir, '_work'), { recursive: true });
  await writeFile(path.join(dir, '.runner'), JSON.stringify({ agentName: 'e2e-a11y' }));
  await writeFile(path.join(dir, 'runner.log'), 'Listening for Jobs\n');

  const page = await browser.newPage({ baseURL });
  await page.goto('/');
  if (await page.getByRole('heading', { name: 'Set up RunnerDeck' }).isVisible()) {
    await page.locator('#setup-org').fill('e2e-org');
    await page.locator('#setup-form button[type="submit"]').click();
    await expect(page.locator('.stat-grid')).toBeVisible();
  }
  await page.close();
});

for (const theme of THEMES) {
  test.describe(`${theme} theme`, () => {
    test.beforeEach(async ({ page, baseURL }) => {
      await useTheme(page.context(), baseURL, theme);
    });

    test('dashboard has no axe violations', async ({ page }) => {
      await page.goto('/');
      await page.locator('#btn-refresh').click();
      await expect(page.locator(`tr[data-runner="${RUNNER_ID}"]`)).toBeVisible();
      await expectNoViolations(page);
    });

    test('runner page has no axe violations', async ({ page }) => {
      await page.goto(`/runner.php?id=${RUNNER_ID}`);
      await expect(page.locator('#runner-page')).toBeVisible();
      await expectNoViolations(page);
    });

    test('settings page has no axe violations on any tab', async ({ page }) => {
      await page.goto('/settings.php');
      const tabs = page.locator('[role="tab"]');
      await expect(tabs.first()).toBeVisible();
      const count = await tabs.count();
      expect(count).toBeGreaterThan(1);
      for (let i = 0; i < count; i += 1) {
        await tabs.nth(i).click();
        // The tabs mix radio inputs into the tablist; tracked in
        // https://github.com/AnikethTS/RunnerDeck/issues/344
        await expectNoViolations(page, { allow: ['aria-required-children'] });
      }
    });
  });
}
