#!/usr/bin/env bash
# Runs RunnerDeck with fake runners against PHP's built-in server, drives the
# dashboard, API, and live-log SSE stream at a steady rate, and records RSS,
# open file descriptors, and history SQLite database size. Fails when growth
# exceeds the configured thresholds.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

duration_min="${SOAK_DURATION_MINUTES:-180}"
warmup_s="${SOAK_WARMUP_SECONDS:-15}"
interval_s="${SOAK_INTERVAL_SECONDS:-5}"
sample_every="${SOAK_SAMPLE_EVERY:-6}"
port="${SOAK_PORT:-8090}"
sse_s="${SOAK_SSE_SECONDS:-3}"
max_rss_growth_kb="${SOAK_MAX_RSS_GROWTH_KB:-25600}"
max_fd_growth="${SOAK_MAX_FD_GROWTH:-10}"
max_db_growth_bytes="${SOAK_MAX_DB_GROWTH_BYTES:-1048576}"
out_dir="${SOAK_OUT_DIR:-}"

require_int() {
  local name="$1" val="$2"
  if ! [[ "$val" =~ ^[0-9]+$ ]]; then
    echo "soak: ${name} must be a non-negative integer (got '${val}')" >&2
    exit 1
  fi
}

require_int SOAK_DURATION_MINUTES "$duration_min"
require_int SOAK_WARMUP_SECONDS "$warmup_s"
require_int SOAK_INTERVAL_SECONDS "$interval_s"
require_int SOAK_SAMPLE_EVERY "$sample_every"
require_int SOAK_PORT "$port"
require_int SOAK_SSE_SECONDS "$sse_s"
require_int SOAK_MAX_RSS_GROWTH_KB "$max_rss_growth_kb"
require_int SOAK_MAX_FD_GROWTH "$max_fd_growth"
require_int SOAK_MAX_DB_GROWTH_BYTES "$max_db_growth_bytes"

if [ "$sample_every" -lt 1 ]; then
  echo "soak: SOAK_SAMPLE_EVERY must be >= 1" >&2
  exit 1
fi

scratch="$(mktemp -d)"
if [ -z "$out_dir" ]; then
  out_dir="${scratch}/out"
fi
mkdir -p "$out_dir" "${scratch}/pool/runner-1" "${scratch}/pool/runner-2" "${scratch}/storage/db"

csv_file="${out_dir}/soak-samples.csv"
server_log="${out_dir}/php-server.log"
pool_dir="${scratch}/pool"
db_file="${scratch}/storage/db/history.sqlite"
base_url="http://127.0.0.1:${port}"
server_pid=""

export RUNNERDECK_POOL_DIR="$pool_dir"
export RUNNERDECK_SETTINGS_FILE="${scratch}/storage/settings.json"
export RUNNERDECK_HISTORY_FILE="$db_file"
export RUNNERDECK_SCOPE="repo"
export RUNNERDECK_REPO="acme/widgets"
export PHP_CLI_SERVER_WORKERS=4

cleanup() {
  local status=$?
  trap - EXIT
  if [ -n "$server_pid" ]; then
    kill "$server_pid" 2>/dev/null || true
    wait "$server_pid" 2>/dev/null || true
  fi
  rm -rf "$scratch"
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

seed_runners() {
  local now
  now="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  for id in runner-1 runner-2; do
    printf '%s INFO fake runner %s started\n' "$now" "$id" > "${pool_dir}/${id}/runner.log"
  done
}

append_fake_log() {
  local log_file="${pool_dir}/runner-1/runner.log"
  local now size
  now="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  printf '%s INFO soak heartbeat tick=%d\n' "$now" "$1" >> "$log_file"
  size="$(wc -c < "$log_file" | tr -d '[:space:]')"
  if [ "$size" -gt 204800 ]; then
    tail -n 200 "$log_file" > "${log_file}.tmp"
    mv "${log_file}.tmp" "$log_file"
  fi
}

wait_for_server() {
  for _ in $(seq 1 30); do
    if curl -fsS "${base_url}/health.php" -o /dev/null 2>/dev/null; then
      return 0
    fi
    sleep 0.5
  done
  echo "soak: server never answered ${base_url}/health.php" >&2
  cat "$server_log" >&2 || true
  exit 1
}

tree_pids() {
  local parent="$1"
  echo "$parent"
  if command -v pgrep >/dev/null 2>&1; then
    pgrep -P "$parent" 2>/dev/null || true
  fi
}

measure_rss_kb() {
  local total=0 pid rss
  for pid in $(tree_pids "$server_pid"); do
    if [ -r "/proc/${pid}/status" ]; then
      rss="$(awk '/^VmRSS:/ {print $2}' "/proc/${pid}/status" 2>/dev/null || echo 0)"
      total=$((total + ${rss:-0}))
    fi
  done
  echo "$total"
}

measure_open_fds() {
  local total=0 pid count
  for pid in $(tree_pids "$server_pid"); do
    if [ -d "/proc/${pid}/fd" ]; then
      count="$(find "/proc/${pid}/fd" -mindepth 1 -maxdepth 1 2>/dev/null | wc -l | tr -d '[:space:]')"
      total=$((total + ${count:-0}))
    fi
  done
  echo "$total"
}

measure_db_bytes() {
  local total=0 f size
  for f in "$db_file" "${db_file}-wal" "${db_file}-shm"; do
    if [ -f "$f" ]; then
      size="$(wc -c < "$f" | tr -d '[:space:]')"
      total=$((total + ${size:-0}))
    fi
  done
  echo "$total"
}

measure_db_rows() {
  if [ -f "$db_file" ]; then
    # shellcheck disable=SC2016
    php -r '
      try {
        $pdo = new PDO("sqlite:" . $argv[1]);
        $r = $pdo->query("SELECT COUNT(*) FROM samples");
        echo $r === false ? 0 : (int) $r->fetchColumn();
      } catch (Throwable) {
        echo 0;
      }
    ' -- "$db_file" 2>/dev/null || echo 0
  else
    echo 0
  fi
}

requests=0
errors=0

hit_url() {
  local path="$1" code="000" rc=0
  requests=$((requests + 1))
  code="$(curl -sS --max-time 10 -o /dev/null -w '%{http_code}' "${base_url}${path}" 2>/dev/null)" || rc=$?
  if [ "$rc" -ne 0 ] || [ "${code:0:1}" = "4" ] || [ "${code:0:1}" = "5" ] || [ "$code" = "000" ]; then
    errors=$((errors + 1))
    echo "soak: error rc=${rc} http=${code} ${path}" >&2
  fi
}

exercise_cycle() {
  local tick="$1"
  append_fake_log "$tick"
  hit_url "/health.php"
  hit_url "/index.php"
  hit_url "/history.php"
  hit_url "/metrics.php"
  hit_url "/api.php?action=status"
  hit_url "/api.php?action=history"
  hit_url "/api.php?action=system"
  hit_url "/api.php?action=log&runner=runner-1"

  # Exercise the live-log SSE stream and ensure it returns HTTP 200 with bytes
  # before accepting curl's timeout exit code (28) on disconnect.
  if [ "$sse_s" -gt 0 ]; then
    requests=$((requests + 1))
    local sse_rc=0 sse_code="000" sse_body="${scratch}/sse.body"
    sse_code="$(curl -fsSN --max-time "$sse_s" -o "$sse_body" -w '%{http_code}' "${base_url}/log_stream.php?runner=runner-1" 2>/dev/null)" || sse_rc=$?
    if { [ "$sse_rc" -ne 0 ] && [ "$sse_rc" -ne 28 ]; } || [ "$sse_code" != "200" ] || [ ! -s "$sse_body" ]; then
      errors=$((errors + 1))
      echo "soak: error sse rc=${sse_rc} http=${sse_code} bytes=$(wc -c < "$sse_body" 2>/dev/null | tr -d '[:space:]' || echo 0) /log_stream.php?runner=runner-1" >&2
    fi
    rm -f "$sse_body"
  fi
}

median_of() {
  printf '%s\n' "$@" | sort -n | awk '{ a[NR] = $1 } END { print a[int((NR + 1) / 2)] }'
}

rss_samples=()
fd_samples=()
peak_rss=0
peak_fds=0
peak_db=0
peak_rows=0
last_db=0
last_rows=0

record_sample() {
  local elapsed_s="$1" rss fds db rows
  rss="$(measure_rss_kb)"
  fds="$(measure_open_fds)"
  db="$(measure_db_bytes)"
  rows="$(measure_db_rows)"
  rss_samples+=("$rss")
  fd_samples+=("$fds")
  last_db="$db"
  last_rows="$rows"
  [ "$rss" -gt "$peak_rss" ] && peak_rss="$rss"
  [ "$fds" -gt "$peak_fds" ] && peak_fds="$fds"
  [ "$db" -gt "$peak_db" ] && peak_db="$db"
  [ "$rows" -gt "$peak_rows" ] && peak_rows="$rows"
  printf '%d,%d,%d,%d,%d,%d,%d\n' "$elapsed_s" "$rss" "$fds" "$db" "$rows" "$requests" "$errors" >> "$csv_file"
}

seed_runners

php -S "127.0.0.1:${port}" -t "${root}/app/public" >"$server_log" 2>&1 &
server_pid=$!

wait_for_server

# Warm up caches and initialize SQLite before taking the baseline snapshot.
warmup_end=$(($(date +%s) + warmup_s))
tick=0
while [ "$(date +%s)" -lt "$warmup_end" ]; do
  tick=$((tick + 1))
  exercise_cycle "$tick"
  sleep 1
done

printf 'elapsed_s,rss_kb,open_fds,db_bytes,db_rows,requests,errors\n' > "$csv_file"
start_ts="$(date +%s)"
duration_s=$((duration_min * 60))
end_ts=$((start_ts + duration_s))

record_sample 0
base_db="$last_db"
base_rows="$last_rows"

echo "soak: initial rss=${rss_samples[0]}KB fds=${fd_samples[0]} db=${base_db}B rows=${base_rows}; running for ${duration_min}m"

loop_n=0
while [ "$(date +%s)" -lt "$end_ts" ]; do
  tick=$((tick + 1))
  loop_n=$((loop_n + 1))
  exercise_cycle "$tick"

  if [ $((loop_n % sample_every)) -eq 0 ]; then
    elapsed=$(($(date +%s) - start_ts))
    record_sample "$elapsed"
  fi

  if [ "$interval_s" -gt 0 ]; then
    sleep "$interval_s"
  fi
done

elapsed=$(($(date +%s) - start_ts))
record_sample "$elapsed"

# Compare medians of the first and last windows (up to 3 samples each) so a
# single GC spike or late worker warm-up does not dominate the delta.
win=3
n_samples="${#rss_samples[@]}"
if [ "$n_samples" -lt "$win" ]; then
  win="$n_samples"
fi
tail_start=$((n_samples - win))

base_rss="$(median_of "${rss_samples[@]:0:win}")"
final_rss="$(median_of "${rss_samples[@]:tail_start:win}")"
base_fds="$(median_of "${fd_samples[@]:0:win}")"
final_fds="$(median_of "${fd_samples[@]:tail_start:win}")"

rss_growth_kb=$((final_rss - base_rss))
fd_growth=$((final_fds - base_fds))
db_growth_bytes=$((last_db - base_db))
rows_growth=$((last_rows - base_rows))

result="PASS"
reasons=()
if [ "$rss_growth_kb" -gt "$max_rss_growth_kb" ]; then
  result="FAIL"
  reasons+=("RSS growth ${rss_growth_kb} KB exceeded threshold ${max_rss_growth_kb} KB")
fi
if [ "$fd_growth" -gt "$max_fd_growth" ]; then
  result="FAIL"
  reasons+=("open FD growth ${fd_growth} exceeded threshold ${max_fd_growth}")
fi
if [ "$db_growth_bytes" -gt "$max_db_growth_bytes" ]; then
  result="FAIL"
  reasons+=("history DB growth ${db_growth_bytes} B exceeded threshold ${max_db_growth_bytes} B")
fi
if [ "$errors" -gt 0 ]; then
  result="FAIL"
  reasons+=("${errors} HTTP/SSE request error(s) occurred")
fi

summary="$(cat <<EOF
### Soak test: ${result}

- **Duration:** ${elapsed}s (target: ${duration_min}m)
- **Requests:** ${requests} (errors: ${errors})
- **Samples:** ${n_samples} (baseline/final median window: ${win})

| Metric | Baseline | Final | Peak | Delta | Threshold |
|---|---:|---:|---:|---:|---:|
| RSS (KB) | ${base_rss} | ${final_rss} | ${peak_rss} | ${rss_growth_kb} | <= ${max_rss_growth_kb} growth |
| Open FDs | ${base_fds} | ${final_fds} | ${peak_fds} | ${fd_growth} | <= ${max_fd_growth} growth |
| History DB (B, incl. WAL/SHM) | ${base_db} | ${last_db} | ${peak_db} | ${db_growth_bytes} | <= ${max_db_growth_bytes} growth |
| History rows | ${base_rows} | ${last_rows} | ${peak_rows} | ${rows_growth} | informational |
EOF
)"

echo "$summary"
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
  {
    echo "$summary"
    if [ "${#reasons[@]}" -gt 0 ]; then
      echo
      echo "#### Failures"
      for r in "${reasons[@]}"; do
        echo "- ${r}"
      done
    fi
  } >> "$GITHUB_STEP_SUMMARY"
fi

if [ "$result" != "PASS" ]; then
  for r in "${reasons[@]}"; do
    echo "soak: FAIL: ${r}" >&2
  done
  exit 1
fi

echo "soak: PASS"
