// Runner rows and status snapshots shared by the dashboard tests and the demo recording.
// The row markup mirrors what app/src/Presentation/DashboardView.php renders.

export function fixtureRunner(overrides = {}) {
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

export function escapeHtml(s) {
  return String(s).replace(/[&<>"']/g, (c) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
  }[c]));
}

export function fixtureRowHtml(r) {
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

export function fixtureSnapshot(runners) {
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
