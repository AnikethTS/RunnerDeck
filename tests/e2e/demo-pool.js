// A pool that looks like real use, for the README screenshots and the demo
// recording. Nothing here talks to GitHub: the tests answer the dashboard's
// status and queue requests with these snapshots, and the rows are rendered by
// the real DashboardView (tools/site/demo-view.php).
import { execFileSync } from 'node:child_process';
import path from 'node:path';

const VIEW_SCRIPT = path.resolve(import.meta.dirname, '../../tools/site/demo-view.php');
const LABELS = ['self-hosted-runnerdeck', 'linux-x64'];

function runner(id, overrides = {}) {
  return {
    id,
    configured: true,
    agent_name: `ci-${id}`,
    agent_version: '2.335.0',
    local_running: true,
    pid: 20000 + Number(id.slice(-2)) * 37,
    log_tail: ['2026-12-29 09:14:02Z: Listening for Jobs'],
    cpu_percent: 4,
    rss_kb: 168 * 1024,
    uptime_seconds: 3 * 3600 + 240,
    disk_kb: DISK_MB[id] * 1024,
    github: { status: 'online', busy: false, labels: LABELS, os: 'Linux' },
    ...overrides,
  };
}

const DISK_MB = {
  'runner-01': 1840, 'runner-02': 2210, 'runner-03': 960, 'runner-04': 1320, 'runner-05': 310,
};

const BUSY = { status: 'online', busy: true, labels: LABELS, os: 'Linux' };

/** Each stage is the pool a moment later in the demo recording. */
export function demoRunners(stage = 'steady') {
  const one = runner('runner-01', { uptime_seconds: 2 * 86400 + 5 * 3600, cpu_percent: 2 });
  const two = runner('runner-02', {
    uptime_seconds: 86400 + 3600,
    cpu_percent: 6,
    github: BUSY,
    log_tail: ['2026-12-29 09:21:40Z: Running job: test (chromium)'],
  });
  const three = runner('runner-03', { uptime_seconds: 11 * 3600, cpu_percent: 3 });
  const four = runner('runner-04', { uptime_seconds: 7 * 3600, cpu_percent: 1 });
  const crashed = (r) => ({
    ...r,
    local_running: false,
    pid: null,
    cpu_percent: null,
    rss_kb: null,
    uptime_seconds: null,
    github: { status: 'offline', busy: false, labels: LABELS, os: 'Linux' },
    crash_flagged: true,
    just_flagged: stage === 'crash',
    last_job_failed: true,
    last_job_name: 'test (chromium)',
    crash_count_7d: 1,
    crash_at_7d: [Math.floor(Date.now() / 1000) - 60],
    log_tail: ['2026-12-29 09:26:11Z: Runner process exited with code 137 (out of memory)'],
  });
  const five = runner('runner-05', {
    uptime_seconds: 42,
    cpu_percent: 11,
    disk_kb: 310 * 1024,
    ephemeral: true,
    extra_labels: ['gpu'],
    github: { status: 'online', busy: false, labels: [...LABELS, 'gpu'], os: 'Linux' },
    log_tail: ['2026-12-29 09:23:50Z: Connected to GitHub'],
  });

  switch (stage) {
    case 'start':
      return [one, two, three, four];
    case 'added':
      return [one, two, three, four, five];
    case 'job':
      return [one, two, { ...three, github: BUSY, cpu_percent: 58, log_tail: ['Running job: deploy (production)'] }, four, five];
    case 'crash':
      return [one, crashed(two), { ...three, github: BUSY, cpu_percent: 61 }, four, five];
    case 'draining':
      return [{ ...one, github: BUSY }, crashed(two), { ...three, github: BUSY, cpu_percent: 40 }, four, five];
    case 'drained':
      return [{
        ...one,
        local_running: false,
        pid: null,
        cpu_percent: null,
        rss_kb: null,
        uptime_seconds: null,
        github: { status: 'offline', busy: false, labels: LABELS, os: 'Linux' },
      }, crashed(two), three, four, five];
    default: // the README pool: a crash and a job running
      return [
        one,
        { ...crashed(two), just_flagged: false },
        { ...three, github: BUSY, cpu_percent: 58, log_tail: ['Running job: deploy (production)'] },
        four,
      ];
  }
}

export function demoSnapshot(runners) {
  const running = runners.filter((r) => r.local_running);
  const cpu = running.map((r) => r.cpu_percent);
  return {
    generated_at: Math.floor(Date.now() / 1000),
    health: { logged_in: true, org_access_ok: true, message: 'OK' },
    targets: [],
    runners,
    stats: {
      total: runners.length,
      running: running.length,
      avg_cpu_percent: cpu.length ? cpu.reduce((a, b) => a + b, 0) / cpu.length : null,
      total_rss_kb: running.reduce((sum, r) => sum + r.rss_kb, 0) || null,
      total_disk_kb: runners.reduce((sum, r) => sum + (r.disk_kb || 0), 0),
    },
    system: {
      cpu_percent: 27.4,
      cpu_cores: 16,
      mem_percent: 38,
      mem_used_kb: 12.1 * 1024 * 1024,
      mem_total_kb: 32 * 1024 * 1024,
    },
  };
}

/** The status API response: the snapshot plus the rows the real view renders. */
export function demoStatus(stage) {
  const snapshot = demoSnapshot(demoRunners(stage));
  const view = JSON.parse(execFileSync('php', [VIEW_SCRIPT], {
    input: JSON.stringify(snapshot),
    encoding: 'utf8',
  }));
  return { ...snapshot, view };
}

/** The queue API response. A busy runner shows the job it is running. */
export function demoQueue(stage) {
  // runner-02 is busy until it crashes; runner-03 runs the deploy from the "job" stage on.
  const live = [];
  if (['job', 'draining', 'default'].includes(stage)) {
    live.push({
      runner_name: 'ci-runner-03',
      name: 'deploy (production)',
      workflow: 'Release',
      duration: '1m 12s',
      repo: 'acme/web',
    });
  }
  if (stage === 'crash') {
    live.push({
      runner_name: 'ci-runner-03',
      name: 'deploy (production)',
      workflow: 'Release',
      duration: '1m 40s',
      repo: 'acme/web',
    });
  }
  if (['start', 'added', 'job'].includes(stage)) {
    live.push({
      runner_name: 'ci-runner-02',
      name: 'test (chromium)',
      workflow: 'CI',
      duration: '3m 40s',
      repo: 'acme/web',
    });
  }
  // A job waits for a free runner once the pool is busy.
  const waiting = ['job', 'crash', 'default'].includes(stage)
    ? [{ name: 'test (firefox)', repo: 'acme/web', workflow: 'CI', waited: '18s', waited_sec: 18 }]
    : [];
  return {
    ok: true,
    label: 'self-hosted-runnerdeck',
    count: waiting.length,
    truncated: false,
    hint: '',
    hint_action: '',
    jobs: waiting,
    live,
    recent: [],
    message: '',
  };
}
