import { mkdirSync } from 'node:fs';
import path from 'node:path';
import { test, expect } from '@playwright/test';
import { copyFile, readFile, rm, writeFile } from 'node:fs/promises';

// This suite drives the real PHP backend (php -S) and the real app.js in a
// real browser. It does NOT talk to GitHub: `gh` isn't authenticated in CI,
// so GithubClient degrades to health.logged_in === false, same as any fresh
// machine. Runner data for the richer UI tests (filter/sort/bulk/mismatch)
// is supplied by mocking `action=status` responses at the network level;
// `action=queue` is mocked empty so tests never walk live GitHub jobs
// (`view.rows_html` is the PHP table markup the UI swaps in) —
// see mockStatus() below. Mismatch badges require `mismatch_flagged: true`
// on that payload (the streak itself is counted in PHP). First-run setup and Settings, by contrast, hit
// the real Settings::save() code path with no mocking at all.
//
// Tests run serially in this one file: the first test performs real
// first-run setup, and everything after it depends on that configured
// state persisting across page loads (it does — Settings::save() writes
// storage/settings.json for real, per RUNNERDECK_SETTINGS_FILE).
test.describe.configure({ mode: 'serial' });

test.beforeEach(async ({ page }) => {
  await page.route('**/api.php*action=queue*', (route) => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify({
      ok: true,
      label: 'self-hosted-runnerdeck',
      count: 0,
      truncated: false,
      hint: '',
      hint_action: '',
      jobs: [],
      live: [],
      message: '',
    }),
  }));
});

function fixtureRunner(overrides = {}) {
  return {
    id: 'runner-base',
    configured: true,
    agent_name: 'e2e-runner-base',
    local_running: true,
    pid: 4242,
    log_tail: ['Listening for Jobs'],
    cpu_percent: 12.5,
    rss_kb: 204800,
    uptime_seconds: 305,
    github: { status: 'online', busy: false, labels: ['self-hosted-runnerdeck'], os: 'Linux' },
    ...overrides,
  };
}

function escapeHtml(s) {
  return String(s).replace(/[&<>"']/g, (c) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
  }[c]));
}

function fixtureRowHtml(r) {
  const id = escapeHtml(r.id);
  const name = escapeHtml(r.agent_name || '');
  const version = r.agent_version
    ? `<span class="agent-version">v${escapeHtml(r.agent_version)}</span>`
    : '';
  let github = '<span class="badge badge-muted">unknown</span>';
  if (r.github) {
    const st = r.github.status === 'online' ? 'good' : 'critical';
    github = `<span class="badge badge-${st}">${escapeHtml(r.github.status)}</span> `
      + `<span class="badge badge-${r.github.busy ? 'warning' : 'good'}">${r.github.busy ? 'busy' : 'idle'}</span>`;
    if (r.github.os) {
      github += ` <span class="os-chip">${escapeHtml(r.github.os)}</span>`;
    }
    if (r.github.labels && r.github.labels.length) {
      github += `<div class="label-chips">${r.github.labels.map((l) => `<span class="label-chip">${escapeHtml(l)}</span>`).join('')}</div>`;
    }
  }
  github += '<div class="live-job" hidden></div><div class="last-jobs" hidden></div>';
  if (r.mismatch_flagged) {
    github += '<div class="row-flag"><span class="badge badge-warning">local/GitHub status disagree</span></div>';
  }
  if (r.stuck_busy_flagged) {
    github += '<div class="row-flag"><span class="badge badge-critical">GitHub busy, process gone</span></div>';
  }
  let local = !r.configured
    ? '<span class="badge badge-muted">not configured</span>'
    : r.local_running
      ? `<span class="badge badge-good">running (pid ${r.pid})</span>`
      : '<span class="badge badge-critical">stopped</span>';
  if (r.disk_kb != null) {
    const text = r.disk_kb >= 1024 ? `${(r.disk_kb / 1024).toFixed(1)} MB disk` : `${r.disk_kb} KB disk`;
    local += `<span class="resource-usage disk-usage">${text}</span>`;
  }
  if (r.crash_flagged) {
    local += '<div class="row-flag"><span class="badge badge-critical">crashed unexpectedly</span></div>';
  }
  if (r.last_job_failed) {
    const job = r.last_job_name ? `last job failed: ${r.last_job_name}` : 'last job failed';
    local += `<div class="row-flag"><span class="badge badge-critical">${job}</span></div>`;
  }
  if (r.auto_restart_paused) {
    local += '<div class="row-flag"><span class="badge badge-warning">auto-restart paused</span></div>';
  }
  if (r.crash_count_7d) {
    const text = r.crash_count_7d === 1 ? '1 crash (7d)' : `${r.crash_count_7d} crashes (7d)`;
    local += `<div class="row-flag"><button type="button" class="crash-history-btn" data-action="crash-history">${text}</button></div>`;
  }
  const startDis = r.local_running ? ' disabled' : '';
  const stopDis = r.local_running ? '' : ' disabled';
  const drainDis = r.local_running ? '' : ' disabled';
  const log = escapeHtml((r.log_tail || []).join('\n') || '(no log yet)');
  return `<tr data-runner="${id}" data-agent-name="${name}">
    <td class="select-col"><input type="checkbox" class="row-select" data-runner="${id}" /></td>
    <td><span class="runner-name">${id}</span><span class="agent-name">${name}</span>${version}</td>
    <td class="runner-target">${escapeHtml(r.target || '')}</td>
    <td>${github}</td>
    <td>${local}</td>
    <td><pre class="log-preview">${log}</pre><button class="log-link" data-action="view-log">View live log</button></td>
    <td><div class="row-actions">
      <button class="btn btn-sm btn-good" data-action="start"${startDis}>Start</button>
      <button class="btn btn-sm btn-critical" data-action="stop"${stopDis} data-help="Stop this slot now. An in-progress job is interrupted.">Stop</button>
      <button class="btn btn-sm" data-action="drain"${drainDis} data-help="Wait until GitHub shows idle, then stop. Keeps the current job.">Drain</button>
      <a class="btn btn-sm runner-more" href="runner.php?id=${id}">More</a>
    </div></td>
  </tr>`;
}

function fixtureSnapshot(runners) {
  const running = runners.filter((r) => r.local_running);
  return {
    generated_at: Math.floor(Date.now() / 1000),
    health: { logged_in: false, org_access_ok: false, message: 'not logged in' },
    runners,
    stats: {
      total: runners.length,
      running: running.length,
      avg_cpu_percent: running.length ? 12.5 : null,
      total_rss_kb: running.length ? 204800 : null,
      total_disk_kb: runners.some((r) => r.disk_kb != null)
        ? runners.reduce((sum, r) => sum + (r.disk_kb || 0), 0)
        : null,
    },
    view: { rows_html: runners.map(fixtureRowHtml).join('') },
  };
}

async function openPool(page) {
  const menu = page.locator('details.pool-menu');
  if (!(await menu.evaluate((el) => el.open))) {
    await menu.locator('summary').click();
  }
}

async function openRunner(page, id) {
  const pool = process.env.RUNNERDECK_POOL_DIR;
  if (pool) {
    mkdirSync(path.join(pool, id, '_work'), { recursive: true });
  }
  await page.locator(`tr[data-runner="${id}"] a.runner-more`).click();
  await expect(page).toHaveURL(new RegExp(`runner\\.php\\?id=${id}`));
}

async function mockStatus(page, runners, extra = {}) {
  await page.route('**/api.php*action=status*', (route) => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify({ ...fixtureSnapshot(runners), ...extra }),
  }));
}

async function mockReadmeStatus(page, runners) {
  const snap = fixtureSnapshot(runners);
  snap.health = { logged_in: true, org_access_ok: true, message: '' };
  snap.system = {
    cpu_percent: 12.5,
    cpu_cores: 8,
    mem_percent: 20,
    mem_used_kb: 204800,
    mem_total_kb: 1024000,
  };
  snap.view.updated = 'updated 12:00:00 PM';
  snap.view.banner_text = '';
  snap.view.banner_hidden = true;
  await page.route('**/api.php*action=status*', (route) => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify(snap),
  }));
}

test('first-run setup configures the app and reaches the dashboard', async ({ page }) => {
  await page.goto('/');
  await expect(page.getByRole('heading', { name: 'Set up RunnerDeck' })).toBeVisible();

  await page.locator('#setup-org').fill('e2e-org');
  await page.locator('#setup-form button[type="submit"]').click();

  await expect(page.locator('.stat-grid')).toBeVisible();
  await expect(page.locator('.org-tag')).toContainText('e2e-org');
  await expect(page.locator('header.topbar img.logo')).toBeVisible();
  await page.locator('details.dash-fold > summary').click();
  await expect(page.locator('#chart-cpu-now')).toBeVisible();
  await expect(page.locator('#chart-cpu')).toBeVisible();
  await expect(page.locator('#hosting-warnings')).toHaveCount(0);
});

test('refresh renders runner rows from the API', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({ id: 'runner-base', agent_name: 'e2e-runner-base' }),
    fixtureRunner({ id: 'runner-1', agent_name: 'e2e-runner-1', local_running: false, pid: null, cpu_percent: null, rss_kb: null, github: { status: 'offline', busy: false, labels: [] } }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();

  await expect(page.locator('tr[data-runner="runner-base"]')).toBeVisible();
  await expect(page.locator('tr[data-runner="runner-1"]')).toBeVisible();
  await expect(page.locator('#stat-active')).toHaveText('1');
});

test('the filter box narrows the table to matching runners', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({ id: 'runner-base', agent_name: 'ci-worker' }),
    fixtureRunner({ id: 'runner-1', agent_name: 'deploy-box' }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await expect(page.locator('tr[data-runner]')).toHaveCount(2);

  await page.locator('#runner-filter').fill('deploy');

  await expect(page.locator('tr[data-runner]')).toHaveCount(1);
  await expect(page.locator('tr[data-runner="runner-1"]')).toBeVisible();
});

test('the filter box matches GitHub labels', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({ id: 'runner-base', agent_name: 'ci-worker', github: { status: 'online', busy: false, labels: ['self-hosted-runnerdeck'] } }),
    fixtureRunner({ id: 'runner-1', agent_name: 'deploy-box', github: { status: 'online', busy: false, labels: ['gpu'] } }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await page.locator('#runner-filter').fill('gpu');
  await expect(page.locator('tr[data-runner]')).toHaveCount(1);
  await expect(page.locator('tr[data-runner="runner-1"]')).toBeVisible();
});

test('the state filter narrows idle, busy, crashed, and mismatch rows', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({
      id: 'idle-one',
      agent_name: 'idle-one',
      github: { status: 'online', busy: false, labels: [] },
    }),
    fixtureRunner({
      id: 'busy-one',
      agent_name: 'busy-one',
      github: { status: 'online', busy: true, labels: [] },
    }),
    fixtureRunner({
      id: 'crash-one',
      agent_name: 'crash-one',
      local_running: false,
      pid: null,
      crash_flagged: true,
      github: { status: 'offline', busy: false, labels: [] },
    }),
    fixtureRunner({
      id: 'mismatch-one',
      agent_name: 'mismatch-one',
      mismatch_flagged: true,
      github: { status: 'offline', busy: false, labels: [] },
    }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await expect(page.locator('tr[data-runner]')).toHaveCount(4);

  await page.locator('#runner-state-filter').selectOption('busy');
  await expect(page.locator('tr[data-runner]')).toHaveCount(1);
  await expect(page.locator('tr[data-runner="busy-one"]')).toBeVisible();

  await page.locator('#runner-state-filter').selectOption('idle');
  await expect(page.locator('tr[data-runner]')).toHaveCount(3);
  await expect(page.locator('tr[data-runner="busy-one"]')).toHaveCount(0);

  await page.locator('#runner-state-filter').selectOption('crashed');
  await expect(page.locator('tr[data-runner]')).toHaveCount(1);
  await expect(page.locator('tr[data-runner="crash-one"]')).toBeVisible();

  await page.locator('#runner-state-filter').selectOption('mismatch');
  await expect(page.locator('tr[data-runner]')).toHaveCount(1);
  await expect(page.locator('tr[data-runner="mismatch-one"]')).toBeVisible();

  await page.locator('#runner-state-filter').selectOption('');
  await page.locator('#runner-filter').fill('crash');
  await page.locator('#runner-state-filter').selectOption('crashed');
  await expect(page.locator('tr[data-runner]')).toHaveCount(1);
  await expect(page.locator('tr[data-runner="crash-one"]')).toBeVisible();
});

test('the tab title counts busy and offline runners from the poll', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({
      id: 'busy-one',
      agent_name: 'busy-one',
      github: { status: 'online', busy: true, labels: [], os: 'Linux' },
    }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await expect(page).toHaveTitle('RunnerDeck · 1 busy');

  await page.locator('#runner-filter').fill('not-a-runner');
  await expect(page).toHaveTitle('RunnerDeck · 1 busy');

  await page.unroute('**/api.php*action=status*');
  await mockStatus(page, [
    fixtureRunner({
      id: 'busy-one',
      agent_name: 'busy-one',
      github: { status: 'online', busy: true, labels: [], os: 'Linux' },
    }),
    fixtureRunner({
      id: 'off-one',
      agent_name: 'off-one',
      github: { status: 'offline', busy: false, labels: [], os: 'Linux' },
    }),
  ]);
  await page.locator('#btn-refresh').click();
  await expect(page).toHaveTitle('RunnerDeck · 1 busy · 1 offline');

  await page.unroute('**/api.php*action=status*');
  await mockStatus(page, [fixtureRunner({ id: 'idle-one', agent_name: 'idle-one' })]);
  await page.locator('#btn-refresh').click();
  await expect(page).toHaveTitle('RunnerDeck');
});

test('a filter that hides every runner says so', async ({ page }) => {
  await mockStatus(page, [fixtureRunner({ id: 'runner-1', agent_name: 'alpha' })]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await page.locator('#runner-filter').fill('zzz-no-match');
  await expect(page.locator('#runner-rows .empty-row')).toHaveText('No runners match this filter.');
  await expect(page.locator('#runner-filter-count')).toHaveText('0 of 1');
  await page.locator('#runner-filter').fill('');
  await expect(page.locator('tr[data-runner="runner-1"]')).toBeVisible();
  await expect(page.locator('#runner-rows .empty-row')).toHaveCount(0);
  await page.locator('#runner-state-filter').selectOption('busy');
  await expect(page.locator('#runner-rows .empty-row')).toHaveText('No runners match this filter.');
  await expect(page.locator('#runner-filter-count')).toHaveText('0 of 1');
});

test('needs attention and the filter count', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({ id: 'ok-one', agent_name: 'ok-one' }),
    fixtureRunner({ id: 'crash-one', agent_name: 'crash-one', crash_flagged: true }),
    fixtureRunner({ id: 'behind-one', agent_name: 'behind-one', agent_behind: true }),
    fixtureRunner({ id: 'failed-one', agent_name: 'failed-one', last_job_failed: true }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await expect(page.locator('#runner-filter-count')).toBeHidden();
  await page.locator('#runner-state-filter').selectOption('attention');
  await expect(page.locator('tr[data-runner]')).toHaveCount(3);
  await expect(page.locator('tr[data-runner="ok-one"]')).toHaveCount(0);
  await expect(page.locator('#runner-filter-count')).toHaveText('3 of 4');
  await page.locator('#runner-filter').fill('behind');
  await expect(page.locator('#runner-filter-count')).toHaveText('1 of 4');
});

test('the find box, status filter, and sort survive a reload', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({ id: 'runner-2', agent_name: 'zzz-last' }),
    fixtureRunner({ id: 'runner-1', agent_name: 'aaa-first' }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await page.locator('#runner-filter').fill('aaa');
  await page.locator('#runner-state-filter').selectOption('idle');
  await page.locator('th.sortable[data-sort="id"]').click();
  await page.reload();
  await expect(page.locator('#runner-filter')).toHaveValue('aaa');
  await expect(page.locator('#runner-state-filter')).toHaveValue('idle');
  await expect(page.locator('th.sortable[data-sort="id"]')).toHaveAttribute('aria-sort', 'ascending');
});

test('clicking a sortable column header reorders the table', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({ id: 'runner-2', agent_name: 'zzz-last' }),
    fixtureRunner({ id: 'runner-1', agent_name: 'aaa-first' }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await expect(page.locator('tr[data-runner]')).toHaveCount(2);

  await page.locator('th.sortable[data-sort="id"]').click();

  const ids = await page.locator('tr[data-runner]').evaluateAll(
    (rows) => rows.map((r) => r.getAttribute('data-runner')),
  );
  expect(ids).toEqual(['runner-1', 'runner-2']);
});

test('selecting runners shows the bulk-actions bar with an accurate count', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({ id: 'runner-base', agent_name: 'e2e-runner-base' }),
    fixtureRunner({ id: 'runner-1', agent_name: 'e2e-runner-1' }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await expect(page.locator('#bulk-actions-bar')).toBeHidden();

  await page.locator('tr[data-runner="runner-base"] input.row-select').check();
  await page.locator('tr[data-runner="runner-1"] input.row-select').check();
  await expect(page.locator('#bulk-actions-bar')).toBeVisible();
  await expect(page.locator('#bulk-actions-count')).toHaveText('2 selected');

  await page.locator('tr[data-runner="runner-1"] input.row-select').uncheck();
  await expect(page.locator('#bulk-actions-count')).toHaveText('1 selected');
});

test('a persistent local/GitHub status disagreement gets flagged', async ({ page }) => {
  // Streak counting lives in CrashState on the server. The UI just renders
  // mismatch_flagged from the status payload (this suite mocks that JSON).
  await mockStatus(page, [
    fixtureRunner({
      id: 'runner-base',
      agent_name: 'e2e-runner-base',
      local_running: false,
      pid: null,
      cpu_percent: null,
      rss_kb: null,
      github: { status: 'online', busy: false, labels: [] },
      mismatch_flagged: true,
    }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();

  await expect(page.locator('tr[data-runner="runner-base"] .row-flag')).toBeVisible();
  await expect(page.locator('tr[data-runner="runner-base"] .row-flag')).toContainText('disagree');
});

// https://github.com/AnikethTS/RunnerDeck/issues/41
test('JSON export includes filtered-out runners and uses the latest snapshot', async ({ page }) => {
  const runners = [
    fixtureRunner({ id: 'runner-base', agent_name: 'ci-worker' }),
    fixtureRunner({ id: 'runner-1', agent_name: 'deploy-box', github: { status: 'offline', busy: false, labels: ['custom-label'] } }),
  ];
  await mockStatus(page, runners);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await page.locator('#runner-filter').fill('deploy');
  await expect(page.locator('tr[data-runner]')).toHaveCount(1);

  async function exportRunners() {
    const pending = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Export' }).click();
    const download = await pending;
    expect(download.suggestedFilename()).toMatch(/^runnerdeck-runners-\d{4}-\d{2}-\d{2}T.*\.json$/);
    expect(await download.failure()).toBeNull();
    return JSON.parse(await readFile(await download.path(), 'utf8'));
  }

  expect(await exportRunners()).toEqual(runners);
  runners[0].cpu_percent = 55;
  runners.push(fixtureRunner({ id: 'runner-2', agent_name: 'new-worker' }));
  await page.locator('#btn-refresh').click();
  expect(await exportRunners()).toEqual(runners);
  await expect(page.locator('a[download^="runnerdeck-runners-"]')).toHaveCount(0);
});

test('CSV export quotes commas and covers an empty pool', async ({ page }) => {
  const runners = [
    fixtureRunner({ id: 'runner-base', agent_name: 'ci, "worker"' }),
  ];
  await mockStatus(page, runners);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  const pending = page.waitForEvent('download');
  await page.getByRole('button', { name: 'CSV', exact: true }).click();
  const download = await pending;
  expect(download.suggestedFilename()).toMatch(/^runnerdeck-runners-\d{4}-\d{2}-\d{2}T.*\.csv$/);
  const csv = await readFile(await download.path(), 'utf8');
  expect(csv.split('\r\n')[0]).toBe(
    'id,agent_name,local_running,github_status,busy,cpu_percent,rss_kb,uptime_seconds',
  );
  expect(csv).toContain('"ci, ""worker"""');
  expect(csv).toContain('runner-base');
  expect(csv).toContain('true,online,false,12.5,204800,305');

  await mockStatus(page, []);
  await page.locator('#btn-refresh').click();
  const emptyPending = page.waitForEvent('download');
  await page.getByRole('button', { name: 'CSV', exact: true }).click();
  const empty = await emptyPending;
  const emptyCsv = await readFile(await empty.path(), 'utf8');
  expect(emptyCsv.trim()).toBe(
    'id,agent_name,local_running,github_status,busy,cpu_percent,rss_kb,uptime_seconds',
  );
});

test('JSON export supports an empty runner pool', async ({ page }) => {
  await mockStatus(page, []);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  const pending = page.waitForEvent('download');
  await page.getByRole('button', { name: 'Export' }).click();
  const download = await pending;
  expect(await download.failure()).toBeNull();
  expect(JSON.parse(await readFile(await download.path(), 'utf8'))).toEqual([]);
});

// https://github.com/AnikethTS/RunnerDeck/issues/26
test('dashboard shortcuts focus the filter and reuse Refresh', async ({ page }) => {
  await mockStatus(page, []);
  await page.goto('/');
  await page.locator('#btn-refresh').focus();
  await page.keyboard.press('/');
  await expect(page.locator('#runner-filter')).toBeFocused();
  await expect(page.locator('#runner-filter')).toHaveValue('');
  await page.keyboard.type('/r');
  await expect(page.locator('#runner-filter')).toHaveValue('/r');
  await page.evaluate(() => {
    window.refreshClicks = 0;
    document.getElementById('btn-refresh').addEventListener('click', () => window.refreshClicks++);
  });
  await page.locator('#btn-refresh').focus();
  await page.keyboard.press('r');
  await expect.poll(() => page.evaluate(() => window.refreshClicks)).toBe(1);
});

test('shortcuts leave editable controls, modifiers and composition alone', async ({ page }) => {
  await mockStatus(page, []);
  await page.goto('/');
  const results = await page.evaluate(() => {
    let clicks = 0;
    document.getElementById('btn-refresh').addEventListener('click', () => clicks++);
    const results = [];
    for (const tag of ['input', 'textarea', 'select', 'div']) {
      const element = document.createElement(tag);
      if (tag === 'div') element.contentEditable = 'true';
      document.body.appendChild(element);
      element.focus();
      for (const key of ['/', 'r']) {
        const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true });
        element.dispatchEvent(event);
        results.push(!event.defaultPrevented && document.activeElement === element && clicks === 0);
      }
      element.remove();
    }
    const button = document.getElementById('btn-refresh');
    button.focus();
    for (const flag of ['ctrlKey', 'metaKey', 'altKey', 'isComposing', 'repeat']) {
      for (const key of ['/', 'r']) {
        const event = new KeyboardEvent('keydown', { key, [flag]: true, bubbles: true, cancelable: true });
        button.dispatchEvent(event);
        results.push(!event.defaultPrevented && document.activeElement === button && clicks === 0);
      }
    }
    return results;
  });
  expect(results).toHaveLength(18);
  expect(results.every(Boolean)).toBe(true);
});

// https://github.com/AnikethTS/RunnerDeck/issues/40
async function mockLogStream(page) {
  await page.addInitScript(() => {
    window.logStreams = [];
    window.EventSource = class {
      constructor(url) {
        this.url = url;
        this.closed = false;
        window.logStreams.push(this);
      }
      close() {
        this.closed = true;
        sessionStorage.setItem('log-stream-closed', '1');
      }
    };
  });
}

async function emitLogLine(page, line) {
  await page.evaluate((data) => window.logStreams.at(-1).onmessage({ data }), line);
}

test('log search highlights existing and streamed text, and resets on reopening', async ({ page }) => {
  await mockStatus(page, [fixtureRunner()]);
  await mockLogStream(page);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  const open = page.locator('[data-action="view-log"]');
  await open.click();
  const search = page.getByRole('searchbox', { name: 'Search log' });
  const body = page.locator('#log-modal-body');
  await expect(search).toBeVisible();
  await emitLogLine(page, 'ERROR: first error');
  await emitLogLine(page, 'ready');
  await search.fill('error');
  await expect(body.locator('mark')).toHaveText(['ERROR', 'error']);
  await emitLogLine(page, 'another Error');
  await expect(body.locator('mark')).toHaveText(['ERROR', 'error', 'Error']);
  await search.fill('ready');
  await expect(body.locator('mark')).toHaveText(['ready']);
  await search.fill('absent');
  await expect(body.locator('mark')).toHaveCount(0);
  await search.fill('');
  await expect(body).toHaveText('ERROR: first error\nready\nanother Error\n', { useInnerText: false });
  await expect(body.locator('mark')).toHaveCount(0);
  await search.fill('error');
  await page.locator('#log-modal-close').click();
  expect(await page.evaluate(() => window.logStreams[0].closed)).toBe(true);
  await open.click();
  await expect(search).toHaveValue('');
  await expect(body).toBeEmpty();
  await emitLogLine(page, 'new log');
  await expect(body).toHaveText('new log\n', { useInnerText: false });
});

// https://github.com/AnikethTS/RunnerDeck/issues/56
test('log stream stops retrying and redirects when the session expires', async ({ page }) => {
  await mockStatus(page, [fixtureRunner()]);
  await mockLogStream(page);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await page.locator('[data-action="view-log"]').click();

  await page.unroute('**/api.php*action=status*');
  await page.route('**/api.php*action=status*', (route) => route.fulfill({
    status: 401,
    contentType: 'application/json',
    body: JSON.stringify({ ok: false, message: 'unauthorized' }),
  }));
  await page.route('**/login.php', (route) => route.fulfill({
    status: 200,
    contentType: 'text/html',
    body: '<!doctype html><title>Login</title>',
  }));

  await page.evaluate(() => window.logStreams.at(-1).onerror());
  await page.waitForURL('**/login.php');
  expect(await page.evaluate(() => sessionStorage.getItem('log-stream-closed'))).toBe('1');
});

test('log search treats markup and regex characters as literal text', async ({ page }) => {
  await mockStatus(page, [fixtureRunner()]);
  await mockLogStream(page);
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await page.locator('[data-action="view-log"]').click();
  const search = page.getByRole('searchbox', { name: 'Search log' });
  const body = page.locator('#log-modal-body');
  const line = '<img src=x onerror="window.logHtmlExecuted=true"> & [.*+?^${}()|\\] İ ERROR';
  await emitLogLine(page, line);
  for (const query of ['<img', '[.*+?^${}()|\\]', 'error']) {
    await search.fill(query);
    await expect(body.locator('mark')).toHaveText(query === 'error' ? ['error', 'ERROR'] : [query]);
    expect(await body.textContent()).toBe(line + '\n');
    await expect(body.locator('img, script')).toHaveCount(0);
    expect(await page.evaluate(() => window.logHtmlExecuted)).toBeUndefined();
  }
  const bounds = await search.boundingBox();
  expect(bounds.x).toBeGreaterThanOrEqual(0);
  expect(bounds.x + bounds.width).toBeLessThanOrEqual(390);
  await expect(page.locator('#log-modal-close')).toBeInViewport();
});

// https://github.com/AnikethTS/RunnerDeck/issues/45
test('Local process sorts independently by CPU and uptime, including absent values', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({ id: 'long', uptime_seconds: 100, cpu_percent: 20 }),
    fixtureRunner({ id: 'zero', uptime_seconds: 0, cpu_percent: 90 }),
    fixtureRunner({ id: 'missing', uptime_seconds: undefined, cpu_percent: 30 }),
    fixtureRunner({ id: 'stopped', uptime_seconds: null, cpu_percent: null, local_running: false }),
    fixtureRunner({ id: 'short', uptime_seconds: 9, cpu_percent: 10 }),
  ]);
  await page.goto('/');
  const uptime = page.getByRole('button', { name: 'Sort by uptime', exact: true });
  const cpu = page.getByRole('button', { name: 'Sort by CPU', exact: true });
  await page.locator('#btn-refresh').click();
  await expect(page.locator('tr[data-runner]')).toHaveCount(5);
  const rows = () => page.locator('tr[data-runner]').evaluateAll((els) => els.map((el) => el.dataset.runner));
  await uptime.click();
  expect(await rows()).toEqual(['missing', 'stopped', 'zero', 'short', 'long']);
  await expect(uptime.locator('.sort-caret')).toHaveText('▲');
  await expect(cpu.locator('.sort-caret')).toBeEmpty();
  await expect(uptime.locator('xpath=ancestor::th')).toHaveAttribute('aria-sort', 'ascending');
  await uptime.press('Enter');
  expect(await rows()).toEqual(['long', 'short', 'zero', 'missing', 'stopped']);
  await expect(uptime.locator('.sort-caret')).toHaveText('▼');
  await cpu.click();
  expect(await rows()).toEqual(['stopped', 'short', 'long', 'missing', 'zero']);
  await expect(cpu.locator('.sort-caret')).toHaveText('▲');
  await expect(uptime.locator('.sort-caret')).toBeEmpty();
  await cpu.press('Space');
  expect(await rows()).toEqual(['zero', 'missing', 'long', 'short', 'stopped']);
  await expect(cpu.locator('.sort-caret')).toHaveText('▼');
  await page.locator('th[data-sort="id"]').click();
  expect(await rows()).toEqual(['long', 'missing', 'short', 'stopped', 'zero']);
  await expect(cpu.locator('.sort-caret')).toBeEmpty();
  await expect(page.locator('th[aria-sort]')).toHaveCount(1);
  await expect(page.locator('thead th')).toHaveCount(7);
});

test('configured targets appear on the add dialog and the target filter', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({ id: 'runner-base', target: 'e2e-org' }),
    fixtureRunner({ id: 'runner-1', agent_name: 'e2e-runner-1', target: 'e2e-org' }),
  ], { targets: ['e2e-org', 'widgets'] });
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await expect(page.locator('#runner-target-filter')).toBeVisible();
  await page.locator('#runner-target-filter').selectOption('widgets');
  await expect(page.locator('#runner-rows tr[data-runner]')).toHaveCount(0);
  await page.locator('#runner-target-filter').selectOption('');
  await expect(page.locator('#runner-rows tr[data-runner]')).toHaveCount(2);
  await page.locator('#btn-add-runner').click();
  await expect(page.locator('#add-runner-target')).toBeVisible();
  await expect(page.locator('#add-runner-target option')).toHaveText(['e2e-org', 'widgets']);
});

test('settings warns before leaving unsaved changes and stays quiet after a save', async ({ page }) => {
  await page.goto('/settings.php');
  await page.locator('#settings-label').fill('self-hosted-dirty');
  page.once('dialog', (dialog) => dialog.dismiss());
  await page.getByRole('link', { name: 'Dashboard' }).click();
  await expect(page).toHaveURL(/settings\.php/);

  page.once('dialog', (dialog) => dialog.accept());
  await page.getByRole('link', { name: 'Dashboard' }).click();
  await expect(page).toHaveURL(/index\.php/);

  await page.goto('/settings.php');
  let warned = false;
  page.once('dialog', () => { warned = true; });
  await page.locator('#settings-save').click();
  await expect(page).toHaveURL(/index\.php/);
  expect(warned).toBe(false);
});

test('totp setup copies the secret without display spaces', async ({ page, context }) => {
  await context.grantPermissions(['clipboard-read', 'clipboard-write']);
  await page.goto('/totp_setup.php');
  await page.getByRole('button', { name: /Generate/ }).click();
  const shown = (await page.locator('#totp-secret').innerText()).replace(/\s+/g, '');
  await page.getByRole('button', { name: 'Copy' }).click();
  await expect(page.getByRole('button', { name: 'Copied' })).toBeVisible();
  expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(shown);
});

test('settings page toggles scope fields and persists a change', async ({ page }) => {
  await page.goto('/settings.php');
  await expect(page.getByRole('radio', { name: 'GitHub' })).toBeVisible();
  await page.getByRole('radio', { name: 'GitHub' }).focus();
  await page.keyboard.press('ArrowDown');
  await expect(page.locator('input[name="auto_clear_work"]')).toBeVisible();
  await page.keyboard.press('ArrowUp');
  await expect(page.locator('#settings-org-field')).toBeVisible();
  await expect(page.locator('#settings-github-app-id')).toBeVisible();
  await expect(page.locator('#settings-repo-field')).toBeHidden();

  await page.getByRole('radio', { name: 'Pool' }).click();
  await expect(page.locator('input[name="auto_clear_work"]')).toBeVisible();
  await expect(page.locator('#settings-slot-cpu')).toBeVisible();

  await page.getByRole('radio', { name: 'Alerts' }).click();
  await expect(page.locator('input[name="syslog"]')).toBeVisible();

  await page.getByRole('radio', { name: 'Access' }).click();
  await expect(page.locator('#settings-session-idle')).toBeVisible();

  await page.getByRole('radio', { name: 'Host' }).click();
  await expect(page.locator('#this-host')).toBeVisible();
  await expect(page.locator('#this-host')).toContainText('php -S');
  await expect(page.locator('a[href="download_bundle.php"]')).toBeVisible();
  await expect(page.locator('input[name="include_secrets"]')).toBeVisible();

  await page.getByRole('radio', { name: 'GitHub' }).click();
  await page.locator('#settings-scope').selectOption('repo');
  await expect(page.locator('#settings-org-field')).toBeHidden();
  await expect(page.locator('#settings-repo-field')).toBeVisible();

  await page.locator('#settings-repo').fill('e2e-org/e2e-repo');
  await page.locator('#settings-save').click();

  await expect(page).toHaveURL(/index\.php(?:#.*)?$/);
  await expect(page.locator('.org-tag')).toContainText('e2e-org/e2e-repo');
});

test('metrics.php serves prometheus text without github', async ({ request }) => {
  const res = await request.get('/metrics.php');
  expect(res.ok()).toBeTruthy();
  const body = await res.text();
  expect(body).toContain('runnerdeck_runners');
  expect(body).toContain('runnerdeck_webhook_outbox');
});

test('dashboard shows watch heartbeat banner from status view', async ({ page }) => {
  const runner = fixtureRunner();
  await mockStatus(page, [runner], {
    view: {
      rows_html: fixtureRowHtml(runner),
      banner_hidden: false,
      banner_text: 'watch-auto-restart.php has not ticked — auto-restart is idle.',
    },
  });
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await expect(page.locator('#health-banner')).toBeVisible();
  await expect(page.locator('#health-banner')).toContainText('watch-auto-restart.php');
});

test('settings page shows a validation error and keeps entered values', async ({ page }) => {
  await page.goto('/settings.php');
  await page.locator('#settings-scope').selectOption('org');
  await page.locator('#settings-org').fill('e2e-org');
  await page.getByRole('radio', { name: 'Alerts' }).click();
  // A scheme browsers accept as a valid URL (so native type="url" validation
  // doesn't block the submit) but that our own scheme allowlist rejects —
  // this exercises the server-side check, not the browser's.
  await page.locator('#settings-crash-webhook-url').fill('ftp://example.com');
  await page.locator('#settings-save').click();

  await expect(page).toHaveURL(/settings\.php(?:#.*)?$/);
  await expect(page.locator('.setup-error')).toContainText('crash webhook url must start with');
  await expect(page.locator('#settings-org')).toHaveValue('e2e-org');
});

test('settings page test-webhook button reports delivery failure', async ({ page }) => {
  await page.goto('/settings.php');
  await page.getByRole('radio', { name: 'Alerts' }).click();
  await page.locator('#settings-crash-webhook-url').fill('https://127.0.0.1:1/unreachable');
  await page.locator('#settings-test-webhook').click();

  await expect(page.locator('#settings-test-webhook-result')).toBeVisible();
  await expect(page.locator('#settings-test-webhook-result')).toContainText('Delivery failed');
  await expect(page.locator('#settings-test-webhook-result')).toHaveClass(/setup-error/);
});

test('settings page has a theme toggle that persists to the dashboard', async ({ page }) => {
  await page.goto('/settings.php');
  await expect(page.locator('#btn-theme-toggle')).toBeVisible();

  await page.locator('#btn-theme-toggle').click();
  const theme = await page.locator('html').getAttribute('data-theme');
  expect(theme).toMatch(/^(dark|light)$/);

  await page.goto('/');
  await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
  await expect(page.locator('#btn-theme-toggle')).toBeVisible();
});

test('dashboard shows recent errors from the status snapshot', async ({ page }) => {
  await mockStatus(page, [fixtureRunner()], {
    errors: [{
      time: '2026-09-22T18:00:00+00:00',
      action: 'process.start',
      message: 'failed to start <runner-1>',
      runner: 'runner-1',
      stderr: 'nohup: failed',
    }],
  });
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await page.locator('#app-log').evaluate((el) => { el.open = true; });

  await expect(page.locator('#app-log summary')).toContainText('Recent log');
  await expect(page.locator('#app-log-download')).toHaveAttribute('href', 'download_applog.php');
  await expect(page.locator('#app-log-count')).toContainText('(1)');
  await expect(page.locator('#app-log-body')).toContainText('failed to start <runner-1>');
  await expect(page.locator('#app-log-body')).toContainText('process.start');
  await expect(page.locator('#app-log-body')).toContainText('nohup: failed');
  await expect(page.locator('#app-log-level')).toBeVisible();
  await expect(page.locator('#btn-clear-applog')).toBeVisible();
});

test('recent log level filter hides info lines', async ({ page }) => {
  await mockStatus(page, [fixtureRunner()], {
    errors: [
      {
        time: '2026-09-22T18:00:00+00:00',
        action: 'process.start',
        message: 'failed to start',
        level: 'error',
      },
      {
        time: '2026-09-22T18:01:00+00:00',
        action: 'process.stop',
        message: 'stopped ok',
        level: 'info',
      },
    ],
  });
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await page.locator('#app-log').evaluate((el) => { el.open = true; });
  await expect(page.locator('#app-log-body')).toContainText('failed to start');
  await expect(page.locator('#app-log-body')).toContainText('stopped ok');
  await page.locator('#app-log-level').selectOption('error');
  await expect(page.locator('#app-log-body .app-log-item[data-level="error"]')).toBeVisible();
  await expect(page.locator('#app-log-body .app-log-item[data-level="info"]')).toBeHidden();
});

test('github OS chip is on the row', async ({ page }) => {
  await mockStatus(page, [fixtureRunner()]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await expect(page.locator('tr[data-runner="runner-base"] .os-chip')).toHaveText('Linux');
});

test('a runner with recent crash history shows a count badge, a healthy one shows none', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({ id: 'flaky', crash_count_7d: 3 }),
    fixtureRunner({ id: 'stable', crash_count_7d: 0 }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();

  const flakyRow = page.locator('tr[data-runner="flaky"]');
  const stableRow = page.locator('tr[data-runner="stable"]');
  await expect(flakyRow.getByText('3 crashes (7d)')).toBeVisible();
  await expect(stableRow.getByText(/crashes? \(7d\)/)).toHaveCount(0);
});

test('clicking the crash-history badge lists timestamps', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({
      id: 'flaky',
      crash_count_7d: 2,
      crash_at_7d: [1700000000, 1699900000],
    }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await page.locator('tr[data-runner="flaky"] button[data-action="crash-history"]').click();

  await expect(page.locator('#crash-history-modal')).toBeVisible();
  await expect(page.locator('#crash-history-list li')).toHaveCount(2);
});

test('crash count sort puts the flakiest runner first', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({ id: 'stable', crash_count_7d: 0 }),
    fixtureRunner({ id: 'flaky', crash_count_7d: 4 }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await page.locator('button.sortable[data-sort="crashes"]').click();
  await page.locator('button.sortable[data-sort="crashes"]').click();

  const ids = await page.locator('tr[data-runner]').evaluateAll(
    (rows) => rows.map((r) => r.getAttribute('data-runner')),
  );
  expect(ids[0]).toBe('flaky');
});

test('disk usage and drain/clear-work controls render', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({
      id: 'fat',
      local_running: false,
      pid: null,
      disk_kb: 2048,
      can_clear_work: true,
    }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();

  await expect(page.getByText('2.0 MB disk')).toBeVisible();
  await expect(page.locator('#stat-pool-disk')).toHaveText('2 MB');
  await expect(page.locator('#stat-pool-disk-sub')).toHaveText('across 1 slot');
  await expect(page.locator('tr[data-runner="fat"] button[data-action="drain"]')).toBeDisabled();
  await expect(page.locator('tr[data-runner="fat"] a.runner-more')).toHaveAttribute('href', 'runner.php?id=fat');
  await openPool(page);
  await expect(page.locator('#btn-drain-all')).toBeVisible();
  await expect(page.locator('#btn-rolling-restart-all')).toBeVisible();
  await expect(page.locator('#btn-rolling-upgrade')).toBeVisible();
  await expect(page.locator('#btn-maintenance')).toBeVisible();
  await expect(page.locator('#btn-safe-reboot')).toBeVisible();
  await expect(page.locator('tr[data-runner="fat"] a.runner-more')).toBeVisible();
});

test('destructive actions ask first and cancel does not post', async ({ page }) => {
  await mockStatus(page, [fixtureRunner({ id: 'runner-1', agent_name: 'e2e-1', can_clear_work: true })]);
  const posts = [];
  await page.route('**/api.php*', async (route) => {
    if (route.request().method() !== 'POST') {
      await route.fallback();
      return;
    }
    posts.push(route.request().url());
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ ok: true, message: 'ok' }),
    });
  });
  await page.goto('/');
  await page.locator('#btn-refresh').click();

  const ask = async (click, label) => {
    await click();
    await expect(page.locator('#confirm-modal')).toBeVisible();
    await expect(page.locator('#confirm-modal-ok')).toHaveText(label);
    await expect(page.locator('#confirm-modal-cancel')).toBeFocused();
    await page.locator('#confirm-modal-cancel').click();
    await expect(page.locator('#confirm-modal')).toBeHidden();
    expect(posts).toEqual([]);
  };

  await ask(() => page.locator('#btn-stop-all').click(), 'Stop all');
  await ask(async () => {
    await openPool(page);
    await page.locator('#btn-drain-all').click();
  }, 'Drain');
  await ask(async () => {
    await openPool(page);
    await page.locator('#btn-rolling-upgrade').click();
  }, 'Upgrade');
  await ask(
    () => page.locator('tr[data-runner="runner-1"] button[data-action="stop"]').click(),
    'Stop',
  );
  await ask(async () => {
    await openRunner(page, 'runner-1');
    await page.locator('#runner-page button[data-action="clear-work"]').click();
  }, 'Clear');
  await ask(async () => {
    await page.locator('#runner-page button[data-action="delete"]').click();
  }, 'Delete');

  await page.goto('/');
  await page.locator('#btn-stop-all').click();
  await page.locator('#confirm-modal-ok').click();
  await expect.poll(() => posts.length).toBe(1);
  expect(posts[0]).toContain('action=stop_all');
});

test('rolling restart posts the selected slots', async ({ page }) => {
  const runners = [
    fixtureRunner({ id: 'runner-1', agent_name: 'e2e-1' }),
    fixtureRunner({ id: 'runner-2', agent_name: 'e2e-2' }),
  ];
  await mockStatus(page, runners);
  const posts = [];
  await page.route('**/api.php*action=*rolling_restart*', async (route) => {
    posts.push({
      url: route.request().url(),
      body: route.request().postData() || '',
    });
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ ok: true, message: 'restarted' }),
    });
  });
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await openRunner(page, 'runner-1');
  await page.locator('#runner-page button[data-action="rolling-restart"]').click();
  await page.locator('#confirm-modal-ok').click();
  await expect.poll(() => posts.length).toBe(1);
  expect(posts[0].url).toContain('action=rolling_restart');
  expect(posts[0].body).toContain('runner=runner-1');
  expect(posts[0].body).toContain('timeout=');

  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await page.locator('tr[data-runner="runner-1"] input.row-select').check();
  await page.locator('tr[data-runner="runner-2"] input.row-select').check();
  await page.locator('#btn-bulk-rolling-restart').click();
  await page.locator('#confirm-modal-ok').click();
  await expect.poll(() => posts.length).toBe(2);
  expect(posts[1].url).toContain('action=bulk_rolling_restart');
  expect(posts[1].body).toMatch(/runners=runner-1%2Crunner-2|runners=runner-2%2Crunner-1/);
});

test('runner page shows the live job and searches the log', async ({ page }) => {
  await mockStatus(page, [fixtureRunner({ id: 'runner-1', agent_name: 'e2e-1' })]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await openRunner(page, 'runner-1');
  const name = await page.locator('#runner-page').getAttribute('data-agent-name');
  await page.unroute('**/api.php*action=queue*');
  await page.route('**/api.php*action=queue*', (route) => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify({
      ok: true,
      live: [{
        name: 'build',
        workflow: 'CI',
        repo: 'acme/app',
        html_url: 'https://example.test/job/10',
        runner_name: name || 'runner-1',
        duration: '4m',
      }],
      jobs: [],
      recent: [
        {
          name: 'lint',
          conclusion: 'success',
          repo: 'acme/app',
          html_url: 'https://example.test/job/8',
          runner_name: name || 'runner-1',
          duration: '1m',
        },
        {
          name: 'test',
          conclusion: 'failure',
          repo: 'acme/app',
          html_url: 'https://example.test/job/7',
          runner_name: name || 'runner-1',
          duration: '2m',
        },
        {
          name: 'other',
          conclusion: 'success',
          html_url: 'https://example.test/job/6',
          runner_name: 'someone-else',
        },
      ],
    }),
  }));
  await page.reload();
  await expect(page.locator('#runner-page .live-job a')).toHaveAttribute('href', 'https://example.test/job/10');
  await expect(page.locator('#runner-page .live-job')).toContainText('build');
  await expect(page.locator('#runner-page .last-jobs a')).toHaveCount(2);
  await expect(page.locator('#runner-page .last-jobs')).toContainText('lint');
  await expect(page.locator('#runner-page .last-jobs')).toContainText('failure');
  await expect(page.locator('#runner-page .last-jobs')).not.toContainText('other');
  await page.locator('#runner-log-search').fill('this-will-not-match');
  await expect(page.locator('#runner-log-search-status')).toHaveText('No matches');
  await page.locator('#runner-log-search').fill('');
  await expect(page.locator('#runner-log-search-status')).toHaveText('');
});

test('pause auto-restart posts the slot flag', async ({ page }) => {
  await mockStatus(page, [fixtureRunner({ id: 'runner-1', agent_name: 'e2e-1' })]);
  const posts = [];
  await page.route('**/api.php*action=pause_auto_restart*', async (route) => {
    posts.push(route.request().postData() || '');
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ ok: true, paused: true, message: 'paused' }),
    });
  });
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await openRunner(page, 'runner-1');
  await page.locator('#runner-page button[data-action="pause-auto-restart"]').click();
  await expect.poll(() => posts.length).toBe(1);
  expect(posts[0]).toContain('runner=runner-1');
  expect(posts[0]).toContain('paused=1');
});

test('drain wait shows remaining seconds from the status poll', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({
      id: 'runner-1',
      github: { status: 'online', busy: true, labels: [], os: 'Linux' },
    }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await page.evaluate(() => {
    window.__DRAIN_TIMEOUT__ = 4;
  });
  await page.locator('tr[data-runner="runner-1"] button[data-action="drain"]').click();
  await page.locator('#confirm-modal-ok').click();
  await expect(page.locator('tr[data-runner="runner-1"] button[data-action="drain"]'))
    .toHaveText(/Busy · \d+s/);
  await expect(page.locator('#confirm-modal')).toBeVisible({ timeout: 8000 });
  await page.locator('#confirm-modal-cancel').click();
  await expect(page.locator('tr[data-runner="runner-1"] button[data-action="drain"]')).toHaveText('Drain');
});

test('runner rows show the local agent version', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({ id: 'runner-base', agent_name: 'e2e-runner-base', agent_version: '2.321.0' }),
    fixtureRunner({ id: 'runner-old', agent_name: 'stale-box', agent_version: '2.300.0' }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();

  await expect(page.locator('tr[data-runner="runner-base"] .agent-version')).toHaveText('v2.321.0');
  await expect(page.locator('tr[data-runner="runner-old"] .agent-version')).toHaveText('v2.300.0');

  await page.locator('#runner-filter').fill('2.300');
  await expect(page.locator('tr[data-runner]')).toHaveCount(1);
  await expect(page.locator('tr[data-runner="runner-old"]')).toBeVisible();
});

test('queued jobs panel lists waiting work and a start hint', async ({ page }) => {
  await mockStatus(page, [
    fixtureRunner({ id: 'runner-1', agent_name: 'e2e-runner-base', local_running: false, pid: null }),
  ]);
  await page.unroute('**/api.php*action=queue*');
  await page.route('**/api.php*action=queue*', (route) => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify({
      ok: true,
      label: 'self-hosted-runnerdeck',
      count: 1,
      truncated: false,
      hint: '1 stopped slot(s) can pick these up.',
      hint_action: 'start',
      jobs: [{
        id: 9,
        name: 'lint',
        workflow: 'CI',
        repo: 'acme/app',
        html_url: 'https://example.test/job/9',
        status: 'queued',
        waited: '45s',
      }],
      live: [{
        id: 10,
        name: 'build',
        workflow: 'CI',
        repo: 'acme/app',
        html_url: 'https://example.test/job/10',
        runner_name: 'e2e-runner-base',
        duration: '4m',
      }],
      recent: [{
        id: 8,
        name: 'unit',
        workflow: 'CI',
        repo: 'acme/app',
        html_url: 'https://example.test/job/8',
        runner_name: 'e2e-runner-base',
        conclusion: 'success',
        duration: '1m',
      }],
      message: '',
    }),
  }));
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await expect(page.locator('#queue-panel')).toBeVisible();
  await expect(page.locator('#queue-count')).toHaveText('1');
  await expect(page.locator('#queue-jobs')).toContainText('lint');
  await expect(page.locator('#queue-jobs a')).toHaveAttribute('href', 'https://example.test/job/9');
  await expect(page.locator('#queue-hint')).toContainText('stopped slot');
  await expect(page.locator('#queue-hint-btn')).toHaveText('Start idle slots');
  await expect(page.locator('tr[data-runner="runner-1"] .live-job')).toContainText('build');
  await expect(page.locator('tr[data-runner="runner-1"] .live-job')).toContainText('CI');
  await expect(page.locator('tr[data-runner="runner-1"] .live-job')).toContainText('4m');
  await expect(page.locator('tr[data-runner="runner-1"] .live-job a')).toHaveAttribute(
    'href',
    'https://example.test/job/10',
  );
  await expect(page.locator('tr[data-runner="runner-1"] .last-jobs')).toContainText('unit');
  await expect(page.locator('tr[data-runner="runner-1"] .last-jobs')).toContainText('success');
});

async function assertNoHorizontalOverflow(page) {
  const extra = await page.evaluate(
    () => Math.ceil(document.documentElement.scrollWidth - window.innerWidth),
  );
  expect(extra).toBeLessThanOrEqual(1);
}

test('dashboard layout stays aligned and does not overflow at 1280px', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await page.goto('/');
  await expect(page.locator('.topbar-inner')).toBeVisible();
  await expect(page.locator('.topbar-brand')).toBeVisible();
  await expect(page.locator('.page-nav-link[aria-current="page"]')).toHaveText('Dashboard');
  const statCols = await page.locator('.stat-grid').evaluate(
    (el) => getComputedStyle(el).gridTemplateColumns.split(' ').length,
  );
  expect(statCols).toBe(7);
  await assertNoHorizontalOverflow(page);
});

test('dashboard and settings are usable at 390px', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/');
  await expect(page.locator('.stat-grid')).toBeVisible();
  const statCols = await page.locator('.stat-grid').evaluate(
    (el) => getComputedStyle(el).gridTemplateColumns.split(' ').length,
  );
  expect(statCols).toBe(1);
  await expect(page.locator('#btn-add-runner')).toBeVisible();
  await assertNoHorizontalOverflow(page);

  await page.goto('/settings.php');
  await expect(page.getByRole('radio', { name: 'GitHub' })).toBeVisible();
  const tabDir = await page.locator('.settings-tabs').evaluate(
    (el) => getComputedStyle(el).flexDirection,
  );
  expect(tabDir).toBe('row');
  await page.getByRole('radio', { name: 'Pool' }).click();
  await expect(page.locator('#settings-slot-cpu')).toBeVisible();
  await expect(page.locator('#settings-autoscale-min')).toBeVisible();
  await assertNoHorizontalOverflow(page);
});

test('history charts stack on a phone-sized viewport', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/history.php');
  const cols = await page.locator('.history-grid').evaluate(
    (el) => getComputedStyle(el).gridTemplateColumns.split(' ').length,
  );
  expect(cols).toBe(1);
  await assertNoHorizontalOverflow(page);
});

test('header nav stays on one row and reaches History at 390px', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/');
  await expect(page.locator('.topbar-brand')).toBeVisible();
  const wrap = await page.locator('.page-nav').evaluate(
    (el) => getComputedStyle(el).flexWrap,
  );
  expect(wrap).toBe('nowrap');
  await page.locator('.page-nav a[href="history.php"]').click();
  await expect(page).toHaveURL(/history\.php/);
  await expect(page.locator('.page-nav-link[aria-current="page"]')).toHaveText('History');
  await assertNoHorizontalOverflow(page);
});

test('ops pages do not overflow at 390px', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/outbox.php');
  await expect(page.locator('.ops-main')).toBeVisible();
  await assertNoHorizontalOverflow(page);
  await page.goto('/crashes.php');
  await expect(page.locator('.ops-main')).toBeVisible();
  await assertNoHorizontalOverflow(page);
});

async function enableDarkMode(page) {
  const baseURL = test.info().project.use.baseURL;
  await page.context().addCookies([{
    name: 'runnerdeck-theme',
    value: 'dark',
    url: `${baseURL}/`,
  }]);
  await page.emulateMedia({ colorScheme: 'dark' });
}

async function expectReadmeShot(page, name, opts = {}) {
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  await page.addStyleTag({
    content: 'html,body,*{scrollbar-width:none!important} *::-webkit-scrollbar{display:none!important}',
  });
  // Font rounding on Linux can make a full-page shot one pixel taller than the
  // committed still. Clip to that still so the comparison is the same rectangle.
  const still = await readFile(`.github/screenshots/${name}.png`);
  const shot = { ...opts };
  if (opts.fullPage) {
    shot.clip = {
      x: 0,
      y: 0,
      width: still.readUInt32BE(16),
      height: still.readUInt32BE(20),
    };
  }
  await page.mouse.move(0, 0);
  await page.evaluate(() => {
    const el = document.activeElement;
    if (el && typeof el.blur === 'function') el.blur();
  });
  await expect(page).toHaveScreenshot(`${name}.png`, shot);
  const src = `.github/screenshots/${name}.png`;
  const dest = `docs/screenshots/${name}.png`;
  if (test.info().config.updateSnapshots !== 'none') {
    await copyFile(src, dest);
    return;
  }
  const committed = await readFile(src);
  const published = await readFile(dest);
  expect(
    committed.equals(published),
    `${name}.png must be identical in .github/screenshots and docs/screenshots`,
  ).toBe(true);
}

const THEME_TIP = 'Switch between light and dark. Saved in a cookie.';

async function helpTexts(page) {
  return page.locator('[data-help]').evaluateAll(
    (els) => els.map((el) => el.getAttribute('data-help')),
  );
}

async function expectExactTips(page, texts) {
  const actual = await helpTexts(page);
  expect([...actual].sort()).toEqual([...texts].sort());
}

async function hoverEveryVisibleTip(page) {
  const tips = page.locator('[data-help]');
  const count = await tips.count();
  for (let i = 0; i < count; i += 1) {
    const tip = tips.nth(i);
    if (!(await tip.isVisible()) || await tip.isDisabled()) {
      continue;
    }
    const text = await tip.getAttribute('data-help');
    await tip.hover();
    const float = page.locator('#help-float');
    await expect(float).toBeVisible();
    await expect(float).toHaveText(text);
    const box = await float.boundingBox();
    const view = page.viewportSize();
    expect(box).not.toBeNull();
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.y).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(view.width + 1);
    expect(box.y + box.height).toBeLessThanOrEqual(view.height + 1);
  }
}

async function expectQuiet(page, selector) {
  const loc = page.locator(selector);
  const count = await loc.count();
  expect(count, selector).toBeGreaterThan(0);
  for (let i = 0; i < count; i += 1) {
    const el = loc.nth(i);
    await expect(el).not.toHaveAttribute('data-help', /.+/);
    if ((await el.isVisible()) && !(await el.isDisabled())) {
      await el.hover();
      await expect(page.locator('#help-float')).toBeHidden();
    }
  }
}

test('hover tips show only where the label hides a consequence', async ({ page }) => {
  test.setTimeout(60_000);
  const runner = fixtureRunner({
    id: 'runner-1',
    agent_name: 'e2e-1',
    local_running: true,
    crash_count_7d: 2,
  });
  await mockStatus(page, [runner]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await openPool(page);
  await page.locator('tr[data-runner="runner-1"] input.row-select').check();
  await expect(page.locator('#bulk-actions-bar')).toBeVisible();
  await page.locator('#app-log summary').click();

  const dashboardTips = [
    THEME_TIP,
    'How many slots on this host have a local runner process up.',
    'Whether org/repo is reachable. Subtitle is remaining GitHub API quota when known.',
    'Average CPU across running runner processes, not the whole machine.',
    'RSS of running runner processes added together.',
    'Whole-machine CPU. New starts are refused when this host is under pressure.',
    'Whole-machine RAM used. Same pressure check as System CPU.',
    'Disk used by runner slot directories on this host, including _work.',
    'SIGTERM every local runner process now. Jobs in progress are interrupted.',
    'Wait until each slot is idle on GitHub, then stop it. Busy slots keep the job.',
    'Drain and start slots one at a time so the pool is not all-offline at once.',
    'Replace each slot’s runner package with GitHub’s current download, one at a time.',
    'Refuse new starts until you resume. Running slots keep going.',
    'Drain the pool, then mark this host safe to reboot. Does not reboot the OS.',
    'How many runner slots this host should have (1–30). Apply adds or removes slots.',
    'Stop the selected slots now. Jobs in progress are interrupted.',
    'Wait for GitHub idle, then stop the selected slots.',
    'Drain and start the selected slots one at a time.',
    'Deregister and remove the selected slots from this host.',
    'Clear _work on selected idle slots. Refuses while the process is running.',
    'Stop this slot now. An in-progress job is interrupted.',
    'Wait until GitHub shows idle, then stop. Keeps the current job.',
    'Wipe current and rotated app logs, then write one cleared line.',
  ];
  await expectExactTips(page, dashboardTips);
  await hoverEveryVisibleTip(page);
  await expectQuiet(page, '#pool-size-form button[type="submit"]');
  await page.locator('details.pool-menu').evaluate((el) => {
    el.open = false;
  });

  for (const selector of [
    '.page-nav-link',
    '.topbar-enterprise',
    '#btn-add-runner',
    '#btn-start-all',
    '#btn-refresh',
    '#btn-export',
    '#btn-export-csv',
    '#btn-bulk-start',
    '#runner-filter',
    '#runner-state-filter',
    'tr[data-runner] button[data-action="start"]',
    'tr[data-runner] button[data-action="view-log"]',
    'tr[data-runner] a.runner-more',
    '.crash-history-btn',
    '#app-log-download',
    '#app-log-level',
  ]) {
    await expectQuiet(page, selector);
  }

  const info = page.locator('.stat-grid .help-tip').first();
  await info.click();
  await expect(info).toHaveClass(/help-open/);
  await expect(page.locator('#help-float')).toBeVisible();
  await info.click();
  await expect(info).not.toHaveClass(/help-open/);
  await expect(page.locator('#help-float')).toBeHidden();
  await info.click();
  await page.locator('#btn-refresh').click();
  await expect(info).not.toHaveClass(/help-open/);

  await page.locator('#btn-stop-all').focus();
  await expect(page.locator('#help-float')).toHaveText(dashboardTips[8]);
  await page.locator('#runner-filter').focus();
  await expect(page.locator('#help-float')).toBeHidden();

  await page.unroute('**/api.php*action=status*');
  await mockStatus(page, [runner], { maintenance: true });
  await page.locator('#btn-refresh').click();
  await openPool(page);
  const maint = page.locator('#btn-maintenance');
  await expect(maint).toHaveText('Resume host');
  await expect(maint).toHaveAttribute('data-help', 'Allow this host to start runners again.');
  await maint.hover();
  await expect(page.locator('#help-float')).toHaveText('Allow this host to start runners again.');

  await page.unroute('**/api.php*action=queue*');
  for (const [action, label] of [['start', 'Start idle slots'], ['add', 'Add runner']]) {
    await page.unroute('**/api.php*action=queue*').catch(() => {});
    await page.route('**/api.php*action=queue*', (route) => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({
        ok: true,
        label: 'self-hosted-runnerdeck',
        count: 1,
        truncated: false,
        hint: 'Jobs are waiting.',
        hint_action: action,
        jobs: [],
        live: [],
        message: '',
      }),
    }));
    await page.locator('#btn-refresh').click();
    const hintBtn = page.locator('#queue-hint-btn');
    await expect(hintBtn).toBeVisible();
    await expect(hintBtn).toHaveText(label);
    await expectQuiet(page, '#queue-hint-btn');
  }

  const pool = process.env.RUNNERDECK_POOL_DIR;
  mkdirSync(path.join(pool, 'runner-1'), { recursive: true });
  await writeFile(path.join(pool, 'runner-1', '.runner'), JSON.stringify({ agentName: 'e2e-1' }));
  await page.goto('/runner.php?id=runner-1');
  await expect(page.locator('#runner-page')).toBeVisible();
  await expectExactTips(page, [
    THEME_TIP,
    'Stop this slot now. An in-progress job is interrupted.',
    'Wait until GitHub shows idle, then stop. Keeps the current job.',
    'Stop then start this slot immediately.',
    'Wait for idle, then start again so this slot is not double-busy.',
    'Hold auto-restart for this slot only. Crashes still flag.',
    'Delete this slot’s _work directory. Refuses while running.',
    'GitHub still says busy but the process is gone. Clear that stuck flag.',
    'Deregister on GitHub and remove this slot from the host.',
  ]);
  await hoverEveryVisibleTip(page);
  for (const selector of [
    '.page-nav-link',
    '.topbar-enterprise',
    '#runner-page button[data-action="start"]',
    '#runner-page button[data-action="rename"]',
    '#runner-page button[data-action="view-log"]',
    '#runner-log-search',
    '.runner-back a',
  ]) {
    await expectQuiet(page, selector);
  }

  await page.goto('/settings.php');
  await expectExactTips(page, [
    THEME_TIP,
    'Watch starts a slot whose process died if you did not stop it. Pause AR skips that slot.',
    'Needs watch-auto-restart.php. Starts idle slots when GitHub jobs wait on this label.',
    'RFC5424 datagram to /dev/log. Fail-open if the socket is missing.',
    'JSON of settings only. Omits TOTP and the crash webhook URL.',
    'Settings plus slot flags, Pause AR, roster, host mode, and 7-day crashes. No TOTP.',
    'Same host bundle, with the crash webhook URL if you tick the box and a passphrase if you set one.',
    'Merge a settings or host-bundle JSON onto this box. Does not replace login or binaries.',
  ]);
  for (const tab of ['pool', 'alerts', 'host']) {
    await page.locator(`#tab-${tab}`).click();
    await hoverEveryVisibleTip(page);
  }
  for (const selector of [
    '.page-nav-link',
    '.topbar-enterprise',
    '#settings-save',
    '#settings-test-webhook',
  ]) {
    await expectQuiet(page, selector);
  }

  for (const href of ['history.php', 'crashes.php']) {
    await page.goto(`/${href}`);
    await expectExactTips(page, [THEME_TIP]);
    await hoverEveryVisibleTip(page);
    await expectQuiet(page, '.page-nav-link');
    await expectQuiet(page, '.topbar-enterprise');
  }

  const storage = path.dirname(pool);
  const outboxPath = path.join(storage, 'webhook_outbox.json');
  const bundleDir = path.join(storage, 'bundles');
  const bundlePath = path.join(bundleDir, 'host-2026-12-01.json');
  mkdirSync(bundleDir, { recursive: true });
  await writeFile(outboxPath, JSON.stringify({
    items: [{
      id: 'a'.repeat(64),
      url: 'https://hooks.example.test/webhook',
      event: 'crash',
      message: 'down',
      runner: 'runner-1',
      attempts: 1,
      next_at: Math.floor(Date.now() / 1000) + 30,
      created_at: Math.floor(Date.now() / 1000),
      last_error: 'timeout',
    }],
  }));
  await writeFile(bundlePath, '{}\n');
  try {
    await page.goto('/outbox.php');
    await expectExactTips(page, [
      THEME_TIP,
      'Remove this item so it will not retry. A later real event can enqueue again.',
    ]);
    await hoverEveryVisibleTip(page);
    await expectQuiet(page, '.page-nav-link');

    await page.goto('/bundles.php');
    await expectExactTips(page, [
      THEME_TIP,
      'Download this day’s JSON. TOTP is never in the file.',
      'Delete this snapshot file. Does not change running settings.',
    ]);
    await hoverEveryVisibleTip(page);
    await expectQuiet(page, '.page-nav-link');
  } finally {
    await rm(outboxPath, { force: true });
    await rm(bundlePath, { force: true });
  }
});

test('README dashboard screenshot stays current', async ({ page }) => {
  await enableDarkMode(page);
  await mockReadmeStatus(page, [
    fixtureRunner({ id: 'runner-base', agent_name: 'e2e-runner-base' }),
    fixtureRunner({
      id: 'runner-1',
      agent_name: 'e2e-runner-1',
      local_running: false,
      pid: null,
      cpu_percent: null,
      rss_kb: null,
      github: { status: 'offline', busy: false, labels: [] },
    }),
  ]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await expect(page.locator('tr[data-runner="runner-base"]')).toBeVisible();
  await expect(page.locator('#health-banner')).toBeHidden();
  await expectReadmeShot(page, 'dashboard', { fullPage: true });
});

test('README settings screenshot stays current', async ({ page }) => {
  await enableDarkMode(page);
  await page.goto('/settings.php');
  await expect(page.getByRole('radio', { name: 'GitHub' })).toBeVisible();
  await expectReadmeShot(page, 'settings', { fullPage: true });
});

test('README add-runner screenshot stays current', async ({ page }) => {
  await enableDarkMode(page);
  await mockReadmeStatus(page, [fixtureRunner()]);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await page.locator('#btn-add-runner').click();
  await expect(page.locator('#add-runner-modal')).toBeVisible();
  await expectReadmeShot(page, 'add-runner');
});

test('README live-log screenshot stays current', async ({ page }) => {
  await enableDarkMode(page);
  await mockReadmeStatus(page, [fixtureRunner()]);
  await mockLogStream(page);
  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await page.locator('tr[data-runner="runner-base"] .log-link').click();
  await expect(page.locator('#log-modal')).toBeVisible();
  await emitLogLine(page, 'Listening for Jobs');
  await emitLogLine(page, '2026-10-27 Job succeeded');
  await expect(page.locator('#log-modal-body')).toContainText('Listening for Jobs');
  await expectReadmeShot(page, 'live-log');
});

test('runner page shows the fixture runner and a missing id', async ({ page }) => {
  const runner = fixtureRunner({
    id: 'runner-1',
    agent_name: 'e2e-1',
    local_running: true,
    log_tail: ['Listening for Jobs'],
  });
  await mockStatus(page, [runner]);
  const pool = process.env.RUNNERDECK_POOL_DIR;
  const dir = path.join(pool, runner.id);
  mkdirSync(dir, { recursive: true });
  await writeFile(path.join(dir, '.runner'), JSON.stringify({ agentName: runner.agent_name }));
  await writeFile(path.join(dir, 'runner.log'), `${runner.log_tail[0]}\n`);

  await page.goto(`/runner.php?id=${runner.id}`);
  await expect(page.locator('#runner-page')).toHaveAttribute('data-agent-name', runner.agent_name);
  await expect(page.locator('#runner-log')).toContainText(runner.log_tail[0]);
  await expect(page.locator('#runner-page button[data-action="start"]')).toBeEnabled();
  await expect(page.locator('#runner-page button[data-action="stop"]')).toBeDisabled();

  const missing = await page.goto('/runner.php?id=missing');
  expect(missing.status()).toBeLessThan(500);
  await expect(page.getByRole('heading', { name: 'Runner not on this host' })).toBeVisible();
  await expect(page.getByText('missing is not a slot on this host.')).toBeVisible();
  await expect(page.locator('body')).not.toContainText('Fatal error');
});

test('browser notifications fire once after the toggle is turned on', async ({ page }) => {
  await page.addInitScript(() => {
    window.__notes = [];
    window.__permissionAsks = 0;
    class FakeNotification {
      static permission = 'default';
      static requestPermission() {
        window.__permissionAsks += 1;
        FakeNotification.permission = 'granted';
        return Promise.resolve('granted');
      }
      constructor(title, opts) {
        window.__notes.push({ title, body: opts && opts.body ? opts.body : '' });
      }
    }
    window.Notification = FakeNotification;
  });
  const crashed = fixtureRunner({
    id: 'runner-1',
    agent_name: 'e2e-1',
    crash_flagged: true,
    local_running: false,
    pid: null,
  });
  await mockStatus(page, [crashed]);
  await page.route('**/api.php*action=queue*', (route) => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify({
      ok: true,
      label: 'self-hosted-runnerdeck',
      count: 1,
      truncated: false,
      hint: '',
      hint_action: '',
      wait_alert_minutes: 5,
      jobs: [{ name: 'slow-job', repo: 'e2e-org/e2e-repo', workflow: 'CI', waited: '6m', waited_sec: 360 }],
      live: [],
      message: '',
    }),
  }));

  await page.goto('/');
  await page.locator('#btn-refresh').click();
  await expect(page.locator('#notify-toggle')).not.toBeChecked();
  expect(await page.evaluate(() => window.__permissionAsks)).toBe(0);
  expect(await page.evaluate(() => window.__notes)).toEqual([]);

  await page.locator('#notify-toggle').check();
  await expect(page.locator('#notify-toggle')).toBeChecked();
  expect(await page.evaluate(() => window.__permissionAsks)).toBe(1);

  await page.locator('#btn-refresh').click();
  await expect.poll(() => page.evaluate(() => window.__notes.length)).toBe(2);
  const notes = await page.evaluate(() => window.__notes);
  expect(notes.map((note) => note.title).sort()).toEqual(['Queue wait', 'Runner crashed']);

  await page.locator('#btn-refresh').click();
  await page.waitForTimeout(300);
  expect(await page.evaluate(() => window.__notes.length)).toBe(2);
});
