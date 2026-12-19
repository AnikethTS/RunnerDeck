export const sortState = { key: null, dir: 1 };
export const selectedRunners = new Set();

export function matchesState(runner, state) {
  if (!state) return true;
  if (state === 'idle') return Boolean(runner.github) && !runner.github.busy;
  if (state === 'busy') return Boolean(runner.github && runner.github.busy);
  if (state === 'crashed') return Boolean(runner.crash_flagged);
  if (state === 'mismatch') return Boolean(runner.mismatch_flagged);
  if (state === 'attention') {
    return Boolean(runner.crash_flagged)
      || Boolean(runner.mismatch_flagged)
      || Boolean(runner.last_job_failed)
      || Boolean(runner.agent_behind);
  }
  return true;
}

export function filteredRunners(runners) {
  const q = (document.getElementById('runner-filter').value || '').trim().toLowerCase();
  const stateEl = document.getElementById('runner-state-filter');
  const state = stateEl ? stateEl.value : '';
  const targetEl = document.getElementById('runner-target-filter');
  const wanted = targetEl ? targetEl.value : '';
  return runners.filter((r) => {
    if (!matchesState(r, state)) return false;
    if (wanted && (r.target || '') !== wanted) return false;
    if (!q) return true;
    const version = (r.agent_version || '').toLowerCase();
    const labels = r.github && Array.isArray(r.github.labels)
      ? r.github.labels.join(' ').toLowerCase()
      : '';
    const target = (r.target || '').toLowerCase();
    return r.id.toLowerCase().includes(q)
      || r.agent_name.toLowerCase().includes(q)
      || version.includes(q)
      || labels.includes(q)
      || target.includes(q);
  });
}

function sortValue(runner, key) {
  if (key === 'id') return runner.id;
  if (key === 'target') return runner.target || '';
  if (key === 'status') return runner.github ? (runner.github.busy ? 2 : runner.github.status === 'online' ? 1 : 0) : -1;
  if (key === 'cpu') return runner.cpu_percent ?? -1;
  if (key === 'uptime') return runner.uptime_seconds ?? -1;
  if (key === 'crashes') return runner.crash_count_7d ?? 0;
  if (key === 'disk') return runner.disk_kb ?? -1;
  return '';
}

export function sortRunners(runners) {
  if (!sortState.key) return runners;
  const { key, dir } = sortState;
  return [...runners].sort((a, b) => {
    const av = sortValue(a, key);
    const bv = sortValue(b, key);
    if (av < bv) return -1 * dir;
    if (av > bv) return 1 * dir;
    return 0;
  });
}

export function updateSortIndicators() {
  document.querySelectorAll('.sortable .sort-caret').forEach((el) => {
    el.textContent = '';
  });
  document.querySelectorAll('.runner-table th[aria-sort]').forEach((th) => {
    th.removeAttribute('aria-sort');
  });
  if (sortState.key) {
    const control = document.querySelector(`.sortable[data-sort="${sortState.key}"]`);
    const caret = control?.querySelector('.sort-caret');
    if (caret) caret.textContent = sortState.dir === 1 ? ' ▲' : ' ▼';
    control?.closest('th').setAttribute('aria-sort', sortState.dir === 1 ? 'ascending' : 'descending');
  }
}

function rowMarkup(tr) {
  const clone = tr.cloneNode(true);
  clone.classList.remove('row-working', 'row-done', 'row-error');
  clone.removeAttribute('aria-busy');
  clone.querySelectorAll('.row-activity').forEach((note) => note.remove());
  const box = clone.querySelector('.row-select');
  if (box) box.checked = false;
  return clone.innerHTML;
}

function focusKey(rowsEl) {
  const active = document.activeElement;
  if (!active || !rowsEl.contains(active)) return null;
  const tr = active.closest('tr[data-runner]');
  if (!tr) return null;
  return { id: tr.dataset.runner, action: active.dataset.action || '' };
}

export function paintRows(rowsEl, snapshot, visibleRunners) {
  const scroller = rowsEl.closest('.runner-table-wrap');
  const scrollTop = scroller ? scroller.scrollTop : 0;
  const scrollLeft = scroller ? scroller.scrollLeft : 0;
  const pageX = window.scrollX;
  const pageY = window.scrollY;
  const focused = focusKey(rowsEl);

  const html = snapshot.view && typeof snapshot.view.rows_html === 'string'
    ? snapshot.view.rows_html
    : '';
  const wrap = document.createElement('tbody');
  wrap.innerHTML = html || rowsEl.innerHTML;
  const byId = new Map();
  wrap.querySelectorAll('tr[data-runner]').forEach((tr) => {
    byId.set(tr.dataset.runner, tr);
  });
  const existing = new Map();
  rowsEl.querySelectorAll('tr[data-runner]').forEach((tr) => {
    existing.set(tr.dataset.runner, tr);
  });
  const nodes = visibleRunners.map((r) => {
    const fresh = byId.get(r.id);
    if (!fresh) return null;
    const prev = existing.get(r.id);
    const checked = selectedRunners.has(r.id);
    if (prev && rowMarkup(prev) === rowMarkup(fresh)) {
      const box = prev.querySelector('.row-select');
      if (box) box.checked = checked;
      return prev;
    }
    const box = fresh.querySelector('.row-select');
    if (box) box.checked = checked;
    return fresh;
  }).filter(Boolean);
  if (!nodes.length) {
    const msg = (snapshot.runners && snapshot.runners.length)
      ? 'No runners match this filter.'
      : 'No runners in the pool yet.';
    rowsEl.innerHTML = `<tr class="empty-row"><td colspan="7" class="muted">${msg}</td></tr>`;
    return;
  }
  rowsEl.replaceChildren(...nodes);
  if (scroller) {
    scroller.scrollTop = scrollTop;
    scroller.scrollLeft = scrollLeft;
  }
  window.scrollTo(pageX, pageY);
  if (!focused) return;
  const row = rowsEl.querySelector(`tr[data-runner="${focused.id}"]`);
  const next = focused.action
    ? row?.querySelector(`[data-action="${focused.action}"]`)
    : row?.querySelector('.row-select');
  if (next && typeof next.focus === 'function') next.focus({ preventScroll: true });
}

export function updateBulkActionsBar(visibleRunners) {
  const bar = document.getElementById('bulk-actions-bar');
  const count = selectedRunners.size;
  bar.hidden = count === 0;
  if (count > 0) {
    document.getElementById('bulk-actions-count').textContent = `${count} selected`;
  }

  const selectAll = document.getElementById('select-all-runners');
  const visibleIds = visibleRunners.map((r) => r.id);
  selectAll.checked = visibleIds.length > 0 && visibleIds.every((id) => selectedRunners.has(id));
  selectAll.indeterminate = !selectAll.checked && visibleIds.some((id) => selectedRunners.has(id));
}
