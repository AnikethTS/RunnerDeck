// Plays the dashboard through about twenty seconds of use and records it: add a runner, a
// job starts, a runner crashes, and one is drained. The page is the real dashboard; only the
// status and queue answers come from tests/e2e/demo-pool.js, because nothing here talks to
// GitHub. The video is saved to DEMO_VIDEO (default demo.webm) for build-demo.sh.
import { test, expect } from '@playwright/test';
import { demoQueue, demoStatus } from '../../tests/e2e/demo-pool.js';

const OUT = process.env.DEMO_VIDEO || 'demo.webm';

// The recording has no mouse pointer, so draw one that follows the real one.
const POINTER = `
  window.addEventListener('DOMContentLoaded', () => {
    const dot = document.createElement('div');
    dot.style.cssText = 'position:fixed;z-index:99999;width:18px;height:18px;margin:-3px 0 0 -3px;'
      + 'border-radius:50%;background:rgba(255,255,255,.85);border:2px solid #111;pointer-events:none;'
      + 'box-shadow:0 0 0 3px rgba(212,168,75,.55);left:-40px;top:-40px';
    document.body.append(dot);
    window.addEventListener('mousemove', (e) => {
      dot.style.left = e.clientX + 'px';
      dot.style.top = e.clientY + 'px';
    }, true);
  });
`;

async function glideTo(page, locator) {
  const box = await locator.boundingBox();
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2, { steps: 20 });
  await page.waitForTimeout(150);
}

async function click(page, locator) {
  await glideTo(page, locator);
  await locator.click();
}

test('record the dashboard demo', async ({ page }) => {
  let stage = 'start';
  await page.addInitScript(POINTER);
  await page.context().addCookies([{ name: 'runnerdeck-theme', value: 'dark', url: 'http://127.0.0.1:8093/' }]);
  await page.route('**/api.php*action=status*', (route) => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify(demoStatus(stage)),
  }));
  await page.route('**/api.php*action=queue*', (route) => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify(demoQueue(stage)),
  }));
  await page.route('**/api.php*action=add_runner*', (route) => {
    stage = 'added';
    return route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ ok: true, message: 'Added ci-runner-05 (starting)' }),
    });
  });
  await page.route('**/api.php*action=stop*', (route) => {
    stage = 'drained';
    return route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ ok: true, message: 'Stopped ci-runner-01' }),
    });
  });
  const refresh = page.locator('#btn-refresh');

  await page.goto('/');
  await refresh.click();
  await expect(page.locator('tr[data-runner]')).toHaveCount(4);
  await page.mouse.move(640, 420);
  await page.waitForTimeout(1500);

  // Add a runner.
  await click(page, page.locator('#btn-add-runner'));
  await expect(page.locator('#add-runner-modal')).toBeVisible();
  await page.locator('#add-runner-name').focus();
  await page.locator('#add-runner-name').pressSequentially('ci-runner-05', { delay: 70 });
  await page.locator('#add-runner-labels').focus();
  await page.locator('#add-runner-labels').pressSequentially('gpu', { delay: 90 });
  await page.waitForTimeout(500);
  await click(page, page.locator('#add-runner-form button[type="submit"]'));
  await expect(page.locator('tr[data-runner="runner-05"]')).toBeVisible();
  await page.waitForTimeout(1500);

  // A job starts on runner-03 and another waits in the queue.
  stage = 'job';
  await click(page, refresh);
  await expect(page.locator('tr[data-runner="runner-03"] .live-job')).toContainText('deploy (production)');
  await page.waitForTimeout(1800);

  // runner-02 crashes.
  stage = 'crash';
  await click(page, refresh);
  await expect(page.locator('tr[data-runner="runner-02"]')).toContainText('crashed unexpectedly');
  await page.waitForTimeout(1400);
  await click(page, page.locator('tr[data-runner="runner-02"] .crash-history-btn'));
  await expect(page.locator('#crash-history-modal')).toBeVisible();
  await page.waitForTimeout(1300);
  await click(page, page.locator('#crash-history-close'));
  await page.waitForTimeout(300);

  // Drain runner-01: it finishes its job, then stops.
  stage = 'draining';
  await click(page, refresh);
  await click(page, page.locator('tr[data-runner="runner-01"] [data-action="drain"]'));
  await page.locator('#confirm-modal-ok').first().waitFor({ state: 'visible' });
  await page.waitForTimeout(900);
  await click(page, page.locator('#confirm-modal-ok').first());
  await page.waitForTimeout(2500);
  stage = 'drained'; // GitHub now reports it idle, so the dashboard stops it
  await expect(page.locator('tr[data-runner="runner-01"]')).toContainText('stopped', { timeout: 12_000 });
  await page.mouse.move(640, 620, { steps: 20 });
  await page.mouse.wheel(0, -900);
  await page.waitForTimeout(1600);

  await page.close();
  await page.video().saveAs(OUT);
});
